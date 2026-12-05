<?php

namespace App\Services\Trip;

use App\Models\AiConfig;

/**
 * How many towns one trip may be based in.
 *
 * WHY IT DEPENDS ON THE NUMBER OF DAYS.
 *
 * A flat `max_towns` of three made sense for a weekend and was wrong for a
 * week: someone with seven days who wanted Devgad, Malvan, Vengurla and
 * Sawantwadi was refused for asking for a perfectly reasonable trip. One town
 * a day is the most a trip can actually use — a base you leave the morning
 * after you arrive is a drive, not a stay — so short trips keep the configured
 * allowance and longer ones gain a town for each day past it:
 *
 *     1–3 days → 3 towns,  4 days → 4,  5 days → 5,  7 days → 7
 *
 * (with `max_towns` = 3). `max_towns` is therefore the FLOOR, not the ceiling,
 * and stays the one knob an admin turns.
 *
 * WHY THIS IS ONE CLASS.
 *
 * The limit is checked by three requests (quote, browse, the stepper's cart
 * save) and drawn by the app. If any of them computed it separately, a
 * traveller could tick a fifth town the next request then refused. Every one
 * of them asks this class, and the app is sent the finished table rather than
 * the rule, so the rule can change without a release.
 */
final class TownLimit
{
    /** The allowance every trip gets, however short. */
    public static function floor(): int
    {
        return max(1, (int) AiConfig::get('max_towns', 3));
    }

    /**
     * The limit for a trip of `$days` days.
     *
     * Anything that is not a positive number of days — absent, null, junk —
     * gets the floor: a request that does not say how long the trip is cannot
     * claim the allowance of a long one. Days are clamped to `max_days`, so an
     * out-of-range day count cannot open the limit wider than the longest trip
     * the planner will build.
     */
    public static function forDays(mixed $days): int
    {
        $days    = is_numeric($days) ? (int) $days : 0;
        $maxDays = max(1, (int) AiConfig::get('max_days', 7));

        return max(self::floor(), min(max($days, 0), $maxDays));
    }

    /**
     * The limit for every trip length the form offers, keyed by days.
     *
     * Served to the app with the form, so the towns step can say "up to 5"
     * the moment the traveller picks five days without knowing the rule.
     *
     * @return array<int, int>
     */
    public static function table(): array
    {
        $table = [];

        foreach (range(1, max(1, (int) AiConfig::get('max_days', 7))) as $days) {
            $table[$days] = self::forDays($days);
        }

        return $table;
    }
}
