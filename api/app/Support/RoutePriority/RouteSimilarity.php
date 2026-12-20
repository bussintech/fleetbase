<?php

namespace App\Support\RoutePriority;

use Carbon\CarbonInterface;

/**
 * Whether two orders run the same route at the same time of day. Pure arithmetic, so it can be
 * tested without a database.
 */
class RouteSimilarity
{
    /**
     * Metres between two coordinates (haversine).
     */
    public static function metres(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r    = 6371000;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a    = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * $r * asin(min(1, sqrt($a)));
    }

    /**
     * Minutes between two times of day, ignoring the date, across midnight too (23:50 and 00:10 are 20 apart).
     */
    public static function minutesApartInDay(CarbonInterface $a, CarbonInterface $b): int
    {
        $ma   = $a->hour * 60 + $a->minute;
        $mb   = $b->hour * 60 + $b->minute;
        $diff = abs($ma - $mb);

        return (int) min($diff, 1440 - $diff);
    }

    /**
     * A score from 0 (identical) to 3 (at the limits) when both routes and times are within the
     * settings, or null when they are not the same route and time.
     *
     * @param array{0: float, 1: float} $pickupA
     * @param array{0: float, 1: float} $dropoffA
     * @param array{0: float, 1: float} $pickupB
     * @param array{0: float, 1: float} $dropoffB
     */
    public static function score(array $pickupA, array $dropoffA, CarbonInterface $timeA, array $pickupB, array $dropoffB, CarbonInterface $timeB, RoutePrioritySettings $settings): ?float
    {
        $pickup  = self::metres($pickupA[0], $pickupA[1], $pickupB[0], $pickupB[1]);
        $dropoff = self::metres($dropoffA[0], $dropoffA[1], $dropoffB[0], $dropoffB[1]);
        $minutes = self::minutesApartInDay($timeA, $timeB);

        $pr = $settings->int('pickup_radius');
        $dr = $settings->int('dropoff_radius');
        $tw = $settings->int('time_window');

        if ($pickup > $pr || $dropoff > $dr || $minutes > $tw) {
            return null;
        }

        return $pickup / $pr + $dropoff / $dr + $minutes / $tw;
    }
}
