<?php

namespace Tests\Feature;

use App\Models\Site;
use Tests\ApiTestCase;

/**
 * Fixing a site's data by hand in the admin panel: clearing a wrong bus stop
 * type, and a hand-set position replacing a route estimate.
 */
class AdminSiteFixesTest extends ApiTestCase
{
    private function update(array $data)
    {
        return $this->actingAs($this->userWithRole('admin'), 'api')->postJson('/admin/v2/updateSite', $data);
    }

    private function site(array $attrs = []): Site
    {
        return Site::create($attrs + ['name' => 'Devgad', 'status' => true, 'submission_status' => 'approved']);
    }

    public function test_a_town_wrongly_marked_as_a_depot_can_be_cleared(): void
    {
        $site = $this->site(['bus_stop_type' => 'Depo']);

        $this->assertApiSuccess($this->update(['id' => $site->id, 'bus_stop_type' => '']));

        $this->assertNull($site->fresh()->bus_stop_type);
    }

    public function test_only_stop_or_depo_is_accepted(): void
    {
        $site = $this->site(['bus_stop_type' => 'Stop']);

        $this->update(['id' => $site->id, 'bus_stop_type' => 'Station'])->assertJsonPath('success', false);

        $this->assertSame('Stop', $site->fresh()->bus_stop_type);
    }

    public function test_a_position_set_by_hand_is_no_longer_a_route_estimate(): void
    {
        $site = $this->site([
            'name' => 'Pinguli Titha', 'latitude' => 16.025, 'longitude' => 73.6,
            'meta_data' => ['position' => ['source' => 'route_neighbours', 'routes' => 2], 'note' => 'kept'],
        ]);

        $this->assertApiSuccess($this->update(['id' => $site->id, 'latitude' => '16.0301', 'longitude' => '73.6912']));

        $site->refresh();
        $this->assertEqualsWithDelta(16.0301, (float) $site->latitude, 0.0000001);
        $this->assertArrayNotHasKey('position', $site->meta_data);
        $this->assertSame('kept', $site->meta_data['note']);
    }

    public function test_an_edit_that_keeps_the_position_keeps_the_estimate_note(): void
    {
        $site = $this->site([
            'name' => 'Pinguli Titha', 'latitude' => 16.025, 'longitude' => 73.6,
            'meta_data' => ['position' => ['source' => 'route_neighbours', 'routes' => 2]],
        ]);

        $this->assertApiSuccess($this->update(['id' => $site->id, 'pin_code' => '416520']));

        $this->assertSame('route_neighbours', $site->fresh()->meta_data['position']['source']);
    }
}
