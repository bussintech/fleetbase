<?php

namespace App\Support\RoutePriority;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\DriverMatching;
use Fleetbase\FleetOps\Support\OrderOffers;
use Illuminate\Support\Carbon;

/**
 * Finds the driver who should get the first offer: one who has taken an order on the same route
 * at the same time of day (today, or on earlier days within the lookback), is online, has not
 * turned this order down and has not switched route priority off.
 *
 * A driver switches it off with `route_priority: false` in their meta. A driver already carrying
 * `max_orders` unfinished orders is skipped. A nearby pickup (another restaurant within the pickup
 * radius) counts as the same route, so a driver can collect from restaurants side by side.
 */
class RoutePriorityMatcher
{
    /**
     * How many of the company's recent assigned orders are compared at most.
     */
    public const CANDIDATE_LIMIT = 300;

    public function preferredDriver(Order $order, RoutePrioritySettings $settings): ?Driver
    {
        $route = $this->route($order);
        if (!$route) {
            return null;
        }
        [$pickup, $dropoff, $time] = $route;

        $candidates = Order::withoutGlobalScopes()
            ->with(['payload.pickup', 'payload.dropoff', 'payload.waypoints'])
            ->where('company_uuid', $order->company_uuid)
            ->where('uuid', '!=', $order->uuid)
            ->whereNotNull('driver_assigned_uuid')
            ->where('status', '!=', 'canceled')
            ->whereNull('deleted_at')
            ->where('created_at', '>=', now()->subDays($settings->int('lookback_days')))
            ->latest('created_at')
            ->limit(self::CANDIDATE_LIMIT)
            ->get();

        // Best (lowest) score per driver.
        $scores = [];
        foreach ($candidates as $candidate) {
            $other = $this->route($candidate);
            if (!$other) {
                continue;
            }
            $score = RouteSimilarity::score($pickup, $dropoff, $time, $other[0], $other[1], $other[2], $settings);
            if ($score === null) {
                continue;
            }
            $driver = $candidate->driver_assigned_uuid;
            if (!isset($scores[$driver]) || $score < $scores[$driver]) {
                $scores[$driver] = $score;
            }
        }
        if (!$scores) {
            return null;
        }
        asort($scores);

        $declined = OrderOffers::declinedDrivers($order);
        $eligible = $this->eligibleDrivers($order, array_keys($scores));

        foreach (array_keys($scores) as $driverUuid) {
            $driver = $eligible[$driverUuid] ?? null;
            if ($driver && !in_array($driverUuid, $declined, true) && data_get($driver->meta, 'route_priority') !== false
                && $this->activeOrders($order, $driverUuid) < $settings->int('max_orders')) {
                return $driver;
            }
        }

        return null;
    }

    /**
     * How many unfinished orders the driver carries now. With the new order it must stay within
     * `max_orders`, so nobody is given more than they can manage.
     */
    protected function activeOrders(Order $order, string $driverUuid): int
    {
        return Order::withoutGlobalScopes()
            ->where('driver_assigned_uuid', $driverUuid)
            ->where('uuid', '!=', $order->uuid)
            ->whereNull('deleted_at')
            ->whereNotIn('status', DriverMatching::freeJobStatuses($order->company_uuid))
            ->count();
    }

    /**
     * Online drivers, not on a break, that pass the order's own matching filters (company,
     * vehicle type and so on). No distance limit: a driver on the same route may be across town
     * right now. Their status may be busy, since they may be driving the matching order.
     *
     * @return array<string, Driver>
     */
    protected function eligibleDrivers(Order $order, array $driverUuids): array
    {
        $query = Driver::query()
            ->withoutGlobalScopes()
            ->whereIn('uuid', $driverUuids)
            ->where('online', 1)
            ->whereNull('break_started_at')
            ->whereNull('deleted_at');

        return DriverMatching::forOrder($query, $order)->get()->keyBy('uuid')->all();
    }

    /**
     * [pickup [lat, lng], drop-off [lat, lng], time] for the order, or null without both places.
     */
    public function route(Order $order): ?array
    {
        $payload = $order->payload;
        $pickup  = $payload?->getPickupOrFirstWaypoint()?->location;
        $dropoff = $payload?->getDropoffOrLastWaypoint()?->location;
        if (!$pickup || !$dropoff) {
            return null;
        }

        $coords = fn ($point) => [(float) $point->getLat(), (float) $point->getLng()];
        if ($coords($pickup) === [0.0, 0.0] || $coords($dropoff) === [0.0, 0.0]) {
            return null;
        }

        $time = Carbon::parse($order->scheduled_at ?? $order->created_at ?? now())->setTimezone(config('app.timezone'));

        return [$coords($pickup), $coords($dropoff), $time];
    }
}
