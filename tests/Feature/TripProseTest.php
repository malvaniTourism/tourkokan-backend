<?php

namespace Tests\Feature;

use App\Models\Site;
use App\Services\Trip\ItineraryAssembler;
use Tests\ApiTestCase;

/**
 * The model is given every place with a site_id and sometimes writes one into
 * its prose ("Stop site_id -1 is your homestay"). The plan a traveller reads
 * must name places, never number them.
 */
class TripProseTest extends ApiTestCase
{
    public function test_ids_in_the_plan_text_become_names_or_go(): void
    {
        $fort = (new Site)->forceFill([
            'name' => 'Sindhudurg Fort', 'mr_name' => 'Sindhudurg Fort', 'description' => 'A Kokan place used for testing purposes.',
            'status' => true, 'submission_status' => 'approved', 'latitude' => 16.04, 'longitude' => 73.46,
        ]);
        $fort->save();

        $pin = new Site(['name' => 'Aaji\'s house', 'latitude' => 16.05, 'longitude' => 73.47]);
        $pin->id = -1;
        $pin->syncOriginal();
        $pin->setRelation('categories', collect());

        $clean = [[
            'day' => 1,
            'theme' => 'Forts and site_id -1',
            'stops' => [
                ['site_id' => $fort->id, 'arrive' => '09:00', 'depart' => '11:00', 'note' => "Take the boat to Sindhudurg Fort (site_id {$fort->id}).", 'stay' => false],
                ['site_id' => -1, 'arrive' => '12:00', 'depart' => '13:00', 'note' => 'Stop site_id -1 is your lunch break.', 'stay' => false],
            ],
        ]];

        $plan = app(ItineraryAssembler::class)->rehydrate([
            'trip' => ['title' => 'Malvan', 'summary' => 'A day by the sea, ending at site_id: 999.'],
            'warnings' => ['site_id 5 has no opening hours.'],
        ], $clean, collect([$pin]), []);

        $this->assertSame('Forts and Aaji\'s house', $plan['days'][0]['theme']);
        $this->assertSame('Take the boat to Sindhudurg Fort.', $plan['days'][0]['stops'][0]['note']);
        $this->assertSame('Aaji\'s house is your lunch break.', $plan['days'][0]['stops'][1]['note']);
        $this->assertSame('A day by the sea, ending at.', $plan['trip']['summary']);
        $this->assertSame('Malvan', $plan['trip']['title']);
        $this->assertSame(['has no opening hours.'], $plan['warnings']);
    }

    public function test_text_without_ids_is_left_alone(): void
    {
        $plan = app(ItineraryAssembler::class)->rehydrate(
            ['trip' => ['title' => 'Malvan  coast', 'summary' => 'Two  spaces stay , as written.']],
            [],
            null,
            []
        );

        $this->assertSame('Malvan  coast', $plan['trip']['title']);
        $this->assertSame('Two  spaces stay , as written.', $plan['trip']['summary']);
    }
}
