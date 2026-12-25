<?php

namespace App\Support\RoutePriority;

use App\Jobs\ExpireRoutePriorityOffer;
use Fleetbase\FleetOps\Contracts\AdhocDispatchStrategy;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\OrderOffer;
use Fleetbase\FleetOps\Notifications\OrderPing;
use Fleetbase\FleetOps\Support\AdhocDispatch\AdhocDispatch;
use Fleetbase\FleetOps\Support\AdhocDispatch\SequentialStrategy;
use Fleetbase\FleetOps\Support\OrderOffers;
use Illuminate\Support\Facades\Log;

/**
 * "Fast bud først": a driver who already drives the same route at the same time of day is offered
 * the order alone for a short window (30 seconds by default). If they decline or don't answer in
 * time, the order goes to the company's fallback strategy (everyone nearby at once by default).
 *
 * The priority offer is marked in the order's meta (`route_priority_offer`), so the strategy
 * knows whether it is still in the priority round.
 */
class RoutePriorityStrategy implements AdhocDispatchStrategy
{
    public const NAME = 'route_priority';

    public function __construct(protected RoutePriorityMatcher $matcher)
    {
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function label(): string
    {
        return 'Fast bud først (samme rute og tidspunkt)';
    }

    public function description(): string
    {
        return 'Et bud, der allerede kører samme rute på samme tid, får tilbudet alene i et kort tidsrum, derefter går det videre til de andre.';
    }

    public function listsOpenly(): bool
    {
        // Drivers see the order only while they hold an offer, so nobody else sees it during the
        // priority round. The fallback round records an offer for every driver it pings.
        return false;
    }

    public function dispatch(Order $order): void
    {
        if (OrderOffer::where('order_uuid', $order->uuid)->exists()) {
            return;
        }

        $settings = RoutePrioritySettings::forOrder($order);
        if (!$settings->enabled() || !$this->offerToPreferred($order, $settings)) {
            $this->fallback($order, $settings)->dispatch($order);
        }
    }

    public function redispatch(Order $order, bool $testing = false): int
    {
        $settings = RoutePrioritySettings::forOrder($order);
        $priority = $this->priorityOffer($order);

        if ($priority && $priority->status === OrderOffer::PENDING) {
            // The expiry job was lost: close the round now if its time is up.
            return $priority->expires_at?->isPast() && $this->expire($priority) ? 1 : 0;
        }

        if (!OrderOffer::where('order_uuid', $order->uuid)->exists()) {
            $this->dispatch($order);

            return OrderOffer::where('order_uuid', $order->uuid)->where('status', OrderOffer::PENDING)->count();
        }

        return $this->fallback($order, $settings)->redispatch($order, $testing);
    }

    public function accept(Order $order, Driver $driver): bool
    {
        $priority = $this->priorityOffer($order);
        if ($priority && $priority->status === OrderOffer::PENDING) {
            // Only the preferred driver may take it during the window.
            return OrderOffers::acceptPending($order, $driver);
        }

        return $this->fallback($order, RoutePrioritySettings::forOrder($order))->accept($order, $driver);
    }

    public function decline(Order $order, Driver $driver): bool
    {
        $priority = $this->priorityOffer($order);
        if ($priority && $priority->status === OrderOffer::PENDING && $priority->driver_uuid === $driver->uuid) {
            if (!OrderOffers::declinePending($order, $driver)) {
                return false;
            }
            $this->startFallback($order);

            return true;
        }

        return $this->fallback($order, RoutePrioritySettings::forOrder($order))->decline($order, $driver);
    }

    /**
     * Close a priority offer whose window has run out, and offer the order to everyone else.
     */
    public function expire(OrderOffer $offer): bool
    {
        $expired = OrderOffer::where('uuid', $offer->uuid)
            ->where('status', OrderOffer::PENDING)
            ->where('expires_at', '<=', now())
            ->update(['status' => OrderOffer::EXPIRED, 'responded_at' => now()]) > 0;

        if ($expired && ($order = Order::withoutGlobalScopes()->where('uuid', $offer->order_uuid)->first())) {
            OrderOffers::announceClosed($order, [$offer->driver_uuid], OrderOffer::EXPIRED);
            $this->startFallback($order);
        }

        return $expired;
    }

    protected function offerToPreferred(Order $order, RoutePrioritySettings $settings): bool
    {
        $driver = $this->matcher->preferredDriver($order, $settings);
        if (!$driver) {
            return false;
        }

        $window = $settings->int('window');
        $offer  = OrderOffers::record($order, $driver, now()->addSeconds($window));
        $order->updateMeta('route_priority_offer', $offer->uuid);

        try {
            $driver->notify(new OrderPing($order, $offer->distance, $offer->expires_at));
        } catch (\Throwable $exception) {
            Log::warning('Unable to send a route priority offer', ['order' => $order->public_id, 'error' => $exception->getMessage()]);
        }

        ExpireRoutePriorityOffer::dispatch($offer->uuid)->delay(now()->addSeconds($window + 1));

        return true;
    }

    /**
     * The priority round is over: hand the order to the fallback strategy.
     */
    protected function startFallback(Order $order): void
    {
        $order->refresh();
        if ($order->started || $order->driver_assigned_uuid || in_array($order->status, ['completed', 'canceled'], true)) {
            return;
        }

        $fallback = $this->fallback($order, RoutePrioritySettings::forOrder($order));
        if ($fallback instanceof SequentialStrategy) {
            // Its dispatch() does nothing once an offer exists, so ask for the next driver directly.
            $fallback->offerNext($order);
        } else {
            $fallback->dispatch($order);
        }
    }

    protected function priorityOffer(Order $order): ?OrderOffer
    {
        $uuid = $order->getMeta('route_priority_offer');

        return $uuid ? OrderOffer::where('uuid', $uuid)->where('order_uuid', $order->uuid)->first() : null;
    }

    protected function fallback(Order $order, RoutePrioritySettings $settings): AdhocDispatchStrategy
    {
        return AdhocDispatch::strategy($settings->fallback());
    }
}
