<?php

namespace App\Services\Trip;

/**
 * Google's encoded polyline format — the one the Routes API answers in and
 * the app already decodes — so a line the server draws itself (the dashed
 * crossing to an island fort) travels the same way as a road.
 *
 * Five decimal places: about a metre, which is all a map line needs.
 */
class Polyline
{
    /** @param array<int,array{lat:float,lng:float}> $points */
    public static function encode(array $points): string
    {
        $out  = '';
        $last = ['lat' => 0, 'lng' => 0];

        foreach ($points as $point) {
            foreach (['lat', 'lng'] as $axis) {
                $value        = (int) round(((float) $point[$axis]) * 1e5);
                $delta        = $value - $last[$axis];
                $last[$axis]  = $value;
                $delta        = $delta < 0 ? ~($delta << 1) : $delta << 1;

                while ($delta >= 0x20) {
                    $out   .= chr((0x20 | ($delta & 0x1f)) + 63);
                    $delta >>= 5;
                }
                $out .= chr($delta + 63);
            }
        }

        return $out;
    }

    /** @return array<int,array{lat:float,lng:float}> */
    public static function decode(string $encoded): array
    {
        $points = [];
        $index  = 0;
        $length = strlen($encoded);
        $at     = ['lat' => 0, 'lng' => 0];

        while ($index < $length) {
            foreach (['lat', 'lng'] as $axis) {
                $shift  = 0;
                $result = 0;
                do {
                    if ($index >= $length) {
                        return $points;
                    }
                    $byte    = ord($encoded[$index++]) - 63;
                    $result |= ($byte & 0x1f) << $shift;
                    $shift  += 5;
                } while ($byte >= 0x20);

                $at[$axis] += ($result & 1) ? ~($result >> 1) : ($result >> 1);
            }
            $points[] = ['lat' => $at['lat'] / 1e5, 'lng' => $at['lng'] / 1e5];
        }

        return $points;
    }
}
