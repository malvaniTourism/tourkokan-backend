<?php

namespace Tests\Unit;

use App\Services\Geo\BoundaryMap;
use PHPUnit\Framework\TestCase;

class BoundaryMapTest extends TestCase
{
    /** A 0.2° square "district" with a 0.1° "taluka" in its south-west corner. */
    private function map(): BoundaryMap
    {
        $square = fn ($x0, $y0, $s) => [[[$x0, $y0], [$x0 + $s, $y0], [$x0 + $s, $y0 + $s], [$x0, $y0 + $s], [$x0, $y0]]];

        return new BoundaryMap(['features' => [
            ['properties' => ['name' => 'District'], 'geometry' => ['type' => 'Polygon', 'coordinates' => $square(73.4, 16.0, 0.2)]],
            ['properties' => ['name' => 'South'], 'geometry' => ['type' => 'MultiPolygon', 'coordinates' => [$square(73.4, 16.0, 0.1)]]],
        ]]);
    }

    public function test_a_point_is_in_the_areas_that_hold_it(): void
    {
        $map = $this->map();

        $this->assertTrue($map->contains('District', 16.05, 73.45));
        $this->assertSame('South', $map->areaAt(16.05, 73.45, ['South']));
        $this->assertNull($map->areaAt(16.15, 73.55, ['South']));
        $this->assertFalse($map->contains('District', 16.05, 73.30));
    }

    public function test_west_of_the_area_is_out_to_sea_and_other_sides_are_not(): void
    {
        $map = $this->map();

        $this->assertTrue($map->westOf('District', 16.1, 73.35));
        $this->assertFalse($map->westOf('District', 16.1, 73.70), 'east of it');
        $this->assertFalse($map->westOf('District', 16.5, 73.35), 'north of it');
    }

    public function test_distance_to_the_edge_is_in_kilometres(): void
    {
        // 0.01° of latitude is about 1.1 km.
        $km = $this->map()->kmToEdge('District', 15.99, 73.5);

        $this->assertEqualsWithDelta(1.1, $km, 0.05);
        $this->assertEqualsWithDelta(111.2, BoundaryMap::km(16.0, 73.5, 17.0, 73.5), 0.5);
    }
}
