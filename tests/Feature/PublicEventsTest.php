<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\User;
use Tests\ApiTestCase;

/**
 * The events list the website builds its event pages from. Anyone can read
 * it, so it carries approved, current events only, and no organiser contacts.
 */
class PublicEventsTest extends ApiTestCase
{
    private function event(string $title, array $extra = []): Event
    {
        $e = (new Event)->forceFill(array_merge([
            'user_id' => User::factory()->create()->id,
            'title' => $title, 'slug' => str($title)->slug(), 'description' => "About {$title}.",
            'status' => 'approved', 'start_date' => now()->addDays(10)->toDateString(),
            'end_date' => now()->addDays(11)->toDateString(), 'start_time' => '18:00:00',
            'venue_name' => 'Kunkeshwar temple', 'taluka' => 'Devgad',
            'organizer_name' => 'Temple trust', 'organizer_phone' => '9876543210',
            'organizer_email' => 'trust@example.com', 'admin_notes' => 'internal',
        ], $extra));
        $e->save();

        return $e;
    }

    public function test_anyone_can_read_current_approved_events_without_contacts(): void
    {
        $jatra = $this->event('Kunkeshwar Jatra');

        $response = $this->assertApiSuccess($this->getJson('/api/v2/publicEvents'));
        $row = collect($response->json('data.data'))->firstWhere('id', $jatra->id);

        $this->assertSame('Kunkeshwar Jatra', $row['title']);
        $this->assertSame('kunkeshwar-jatra', $row['slug']);
        $this->assertSame('18:00', $row['start_time']);
        $this->assertSame('Temple trust', $row['organizer']);
        $json = $response->getContent();
        $this->assertStringNotContainsString('9876543210', $json);
        $this->assertStringNotContainsString('trust@example.com', $json);
        $this->assertStringNotContainsString('internal', $json);
    }

    public function test_pending_rejected_and_long_finished_events_are_left_out(): void
    {
        $live = $this->event('Live Festival');
        $this->event('Pending Festival', ['status' => 'pending']);
        $this->event('Rejected Festival', ['status' => 'rejected']);
        $this->event('Old Festival', ['start_date' => now()->subDays(100)->toDateString(), 'end_date' => now()->subDays(99)->toDateString()]);
        $recent = $this->event('Recent Festival', ['start_date' => now()->subDays(20)->toDateString(), 'end_date' => now()->subDays(19)->toDateString()]);

        $ids = array_column($this->assertApiSuccess($this->getJson('/api/v2/publicEvents'))->json('data.data'), 'id');

        $this->assertEqualsCanonicalizing([$live->id, $recent->id], $ids);
    }
}
