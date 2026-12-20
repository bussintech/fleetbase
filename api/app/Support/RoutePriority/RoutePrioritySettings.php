<?php

namespace App\Support\RoutePriority;

use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\ServiceArea;
use Fleetbase\FleetOps\Support\AdhocDispatch\AdhocDispatch;
use Fleetbase\Models\Company;

/**
 * Settings for "fast bud først" (route priority), kept as company options under
 * `atethat.route_priority.*`, so an administrator can change them without a code change.
 * An area (Fleet-Ops service area) can override any of them, kept under
 * `atethat.route_priority.areas.<service area public id>`. An order uses the area its pickup lies in.
 *
 * - enabled          whether the priority round runs at all (otherwise the fallback runs at once)
 * - window           seconds the preferred driver has the order to themselves (default 30)
 * - pickup_radius    metres between the two pickups for the routes to count as the same (default 500)
 * - dropoff_radius   metres between the two drop-offs (default 1000)
 * - time_window      minutes between the two orders' times of day (default 30)
 * - lookback_days    how far back a driver's earlier orders count (default 14)
 * - max_orders       most unfinished orders a driver may carry, this one included, to get the
 *                    head start (default 2, so a driver can pick up from two restaurants side by side)
 * - fallback         the strategy used once the priority round is over (default broadcast)
 */
class RoutePrioritySettings
{
    public const PREFIX = 'atethat.route_priority.';

    /**
     * Each setting's default and allowed range.
     *
     * @var array<string, array{default: int, min: int, max: int}>
     */
    public const NUMERIC = [
        'window'         => ['default' => 30, 'min' => 5, 'max' => 300],
        'pickup_radius'  => ['default' => 500, 'min' => 50, 'max' => 10000],
        'dropoff_radius' => ['default' => 1000, 'min' => 50, 'max' => 20000],
        'time_window'    => ['default' => 30, 'min' => 5, 'max' => 240],
        'lookback_days'  => ['default' => 14, 'min' => 1, 'max' => 90],
        'max_orders'     => ['default' => 2, 'min' => 1, 'max' => 10],
    ];

    public const KEYS = ['enabled', 'fallback', 'window', 'pickup_radius', 'dropoff_radius', 'time_window', 'lookback_days', 'max_orders'];

    public function __construct(protected array $values = [])
    {
    }

    public static function forCompany(?Company $company, ?string $areaPublicId = null): self
    {
        $values = [];
        foreach (self::KEYS as $key) {
            $values[$key] = $company?->getOption(self::PREFIX . $key);
        }

        if ($areaPublicId) {
            $area = data_get(static::areaOverrides($company), $areaPublicId, []);
            foreach (self::KEYS as $key) {
                if (is_array($area) && array_key_exists($key, $area) && $area[$key] !== null) {
                    $values[$key] = $area[$key];
                }
            }
        }

        return new self($values);
    }

    /**
     * Settings for an order: its company's, with the overrides of the area its pickup lies in.
     */
    public static function forOrder(Order $order): self
    {
        return static::forCompany($order->company, static::areaFor($order));
    }

    /**
     * The public id of the service area the order's pickup lies in, among areas with overrides.
     */
    public static function areaFor(Order $order): ?string
    {
        $overrides = static::areaOverrides($order->company);
        if (!$overrides) {
            return null;
        }

        $pickup = $order->payload?->getPickupOrFirstWaypoint()?->location;
        if (!$pickup) {
            return null;
        }
        $wkt = sprintf('POINT(%s %s)', $pickup->getLng(), $pickup->getLat());

        try {
            return ServiceArea::where('company_uuid', $order->company_uuid)
                ->whereIn('public_id', array_keys($overrides))
                ->whereNotNull('border')
                ->whereRaw('MBRContains(`border`, ST_GeomFromText(?))', [$wkt])
                ->whereRaw('ST_Contains(`border`, ST_GeomFromText(?))', [$wkt])
                ->value('public_id');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, array> overrides by service area public id
     */
    public static function areaOverrides(?Company $company): array
    {
        $areas = $company?->getOption(self::PREFIX . 'areas');

        return is_array($areas) ? $areas : [];
    }

    public function enabled(): bool
    {
        $value = $this->values['enabled'] ?? null;

        return $value === null ? true : filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    public function int(string $key): int
    {
        $spec  = self::NUMERIC[$key];
        $value = $this->values[$key] ?? null;
        $value = is_numeric($value) ? (int) $value : $spec['default'];

        return max($spec['min'], min($spec['max'], $value));
    }

    public function fallback(): string
    {
        $name = $this->values['fallback'] ?? null;

        return is_string($name) && $name !== RoutePriorityStrategy::NAME && AdhocDispatch::has($name)
            ? $name
            : AdhocDispatch::BROADCAST;
    }

    /**
     * Every setting as it applies now, for showing in the administration.
     */
    public function toArray(): array
    {
        $out = ['enabled' => $this->enabled(), 'fallback' => $this->fallback()];
        foreach (array_keys(self::NUMERIC) as $key) {
            $out[$key] = $this->int($key);
        }

        return $out;
    }

    /**
     * Keep only known keys with valid values. Numbers are kept within range.
     */
    public static function clean(array $input): array
    {
        $out = [];
        foreach (self::NUMERIC as $key => $spec) {
            if (array_key_exists($key, $input) && is_numeric($input[$key])) {
                $out[$key] = max($spec['min'], min($spec['max'], (int) $input[$key]));
            }
        }
        if (array_key_exists('enabled', $input)) {
            $out['enabled'] = filter_var($input['enabled'], FILTER_VALIDATE_BOOLEAN);
        }
        if (array_key_exists('fallback', $input) && is_string($input['fallback']) && AdhocDispatch::has($input['fallback']) && $input['fallback'] !== RoutePriorityStrategy::NAME) {
            $out['fallback'] = $input['fallback'];
        }

        return $out;
    }

    /**
     * Save the company's settings.
     */
    public static function save(Company $company, array $input): self
    {
        foreach (static::clean($input) as $key => $value) {
            $company->setOption(self::PREFIX . $key, $value);
        }

        return self::forCompany($company);
    }

    /**
     * Save an area's overrides. Keys left out fall back to the company's settings; an empty
     * set removes the area's overrides.
     */
    public static function saveArea(Company $company, string $areaPublicId, array $input): self
    {
        $areas = static::areaOverrides($company);
        $clean = static::clean($input);
        if ($clean) {
            $areas[$areaPublicId] = $clean;
        } else {
            unset($areas[$areaPublicId]);
        }
        $company->setOption(self::PREFIX . 'areas', $areas);

        return self::forCompany($company, $areaPublicId);
    }
}
