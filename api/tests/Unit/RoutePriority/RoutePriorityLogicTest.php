<?php

namespace Tests\Unit\RoutePriority;

use App\Support\RoutePriority\RoutePrioritySettings;
use App\Support\RoutePriority\RouteSimilarity;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

/**
 * The arithmetic behind "fast bud først": distances, times of day and the settings' limits.
 */
class RoutePriorityLogicTest extends TestCase
{
    // Two restaurants about 150 m apart in Silkeborg, and a drop-off about 2 km away.
    private const PICKUP_A  = [56.1697, 9.5451];
    private const PICKUP_B  = [56.1710, 9.5460];
    private const DROPOFF_A = [56.1560, 9.5700];
    private const DROPOFF_B = [56.1565, 9.5705];

    public function test_metres_between_points(): void
    {
        $m = RouteSimilarity::metres(...array_merge(self::PICKUP_A, self::PICKUP_B));
        $this->assertGreaterThan(100, $m);
        $this->assertLessThan(200, $m);
        $this->assertSame(0.0, RouteSimilarity::metres(56.0, 9.0, 56.0, 9.0));
    }

    public function test_minutes_apart_ignore_date_and_wrap_midnight(): void
    {
        $this->assertSame(15, RouteSimilarity::minutesApartInDay(Carbon::parse('2026-12-01 18:00'), Carbon::parse('2026-12-14 18:15')));
        $this->assertSame(20, RouteSimilarity::minutesApartInDay(Carbon::parse('2026-12-01 23:50'), Carbon::parse('2026-12-02 00:10')));
    }

    public function test_neighbouring_restaurants_same_time_match(): void
    {
        $score = RouteSimilarity::score(
            self::PICKUP_A, self::DROPOFF_A, Carbon::parse('2026-12-20 18:00'),
            self::PICKUP_B, self::DROPOFF_B, Carbon::parse('2026-12-20 18:10'),
            new RoutePrioritySettings()
        );
        $this->assertNotNull($score);
    }

    public function test_too_far_or_too_late_does_not_match(): void
    {
        $s = new RoutePrioritySettings();
        $this->assertNull(RouteSimilarity::score(self::PICKUP_A, self::DROPOFF_A, Carbon::parse('18:00'), [56.20, 9.60], self::DROPOFF_B, Carbon::parse('18:00'), $s));
        $this->assertNull(RouteSimilarity::score(self::PICKUP_A, self::DROPOFF_A, Carbon::parse('18:00'), self::PICKUP_B, self::DROPOFF_B, Carbon::parse('19:00'), $s));
    }

    public function test_closer_match_scores_lower(): void
    {
        $s     = new RoutePrioritySettings();
        $t     = Carbon::parse('18:00');
        $exact = RouteSimilarity::score(self::PICKUP_A, self::DROPOFF_A, $t, self::PICKUP_A, self::DROPOFF_A, $t, $s);
        $near  = RouteSimilarity::score(self::PICKUP_A, self::DROPOFF_A, $t, self::PICKUP_B, self::DROPOFF_B, $t->copy()->addMinutes(10), $s);
        $this->assertSame(0.0, $exact);
        $this->assertGreaterThan($exact, $near);
    }

    public function test_defaults_and_limits(): void
    {
        $default = new RoutePrioritySettings();
        $this->assertSame(30, $default->int('window'));
        $this->assertSame(2, $default->int('max_orders'));
        $this->assertTrue($default->enabled());

        $clamped = new RoutePrioritySettings(['window' => 2, 'max_orders' => 50, 'enabled' => 'false']);
        $this->assertSame(5, $clamped->int('window'));
        $this->assertSame(10, $clamped->int('max_orders'));
        $this->assertFalse($clamped->enabled());
    }

    public function test_clean_keeps_known_numeric_values_in_range(): void
    {
        $clean = RoutePrioritySettings::clean(['window' => '45', 'max_orders' => 0, 'unknown' => 1, 'pickup_radius' => 'abc']);
        $this->assertSame(['window' => 45, 'max_orders' => 1], $clean);
    }

    public function test_tighter_area_setting_stops_a_match(): void
    {
        // An area with a smaller pickup radius than the ~150 m between the restaurants.
        $area = new RoutePrioritySettings(['pickup_radius' => 100]);
        $this->assertNull(RouteSimilarity::score(
            self::PICKUP_A, self::DROPOFF_A, Carbon::parse('18:00'),
            self::PICKUP_B, self::DROPOFF_B, Carbon::parse('18:00'),
            $area
        ));
    }
}
