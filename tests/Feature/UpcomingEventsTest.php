<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\User;
use Tests\ApiTestCase;

/**
 * listEvents with `upcoming`: what the app's Home row and the Events tab's
 * Upcoming filter show. An event counts until its last day, so one that is
 * already under way is still listed.
 */
class UpcomingEventsTest extends ApiTestCase
{
    private function event(string $title, int $startsIn, int $endsIn, array $extra = []): Event
    {
        $e = (new Event)->forceFill(array_merge([
            'user_id' => User::factory()->create()->id,
            'title' => $title, 'slug' => str($title)->slug(), 'description' => "About {$title}.",
            'status' => 'approved',
            'start_date' => now()->addDays($startsIn)->toDateString(),
            'end_date' => now()->addDays($endsIn)->toDateString(),
            'venue_name' => 'Kunkeshwar temple', 'taluka' => 'Devgad',
        ], $extra));
        $e->save();

        return $e;
    }

    private function upcomingIds(): array
    {
        $response = $this->actingAs(User::factory()->create(), 'api')
            ->postJson('/api/v2/listEvents', ['upcoming' => true, 'per_page' => 20, 'page' => 1]);

        return array_column($this->assertApiSuccess($response)->json('data.data'), 'id');
    }

    public function test_events_under_way_are_listed_first_then_those_to_come(): void
    {
        $underWay = $this->event('Kunkeshwar Jatra', -1, 1);
        $today = $this->event('Malvani Food Festival', 0, 0);
        $endsToday = $this->event('Kite Festival', -2, 0);
        $next = $this->event('Masure Jatra', 10, 12);

        $this->assertSame([$endsToday->id, $underWay->id, $today->id, $next->id], $this->upcomingIds());
    }

    public function test_finished_and_unapproved_events_are_left_out(): void
    {
        $live = $this->event('Live Festival', 3, 3);
        $this->event('Ended Yesterday', -3, -1);
        $this->event('Pending Festival', 3, 3, ['status' => 'pending']);
        $this->event('Rejected Festival', 3, 3, ['status' => 'rejected']);

        $this->assertSame([$live->id], $this->upcomingIds());
    }
}
