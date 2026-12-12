<?php

/*
|--------------------------------------------------------------------------
| Share your place — community-added public places
|--------------------------------------------------------------------------
|
| A signed-in traveller standing at a public place (a bus stop, a wadi, a
| viewpoint, a temple) can add it with its name, kind, town, photos and the
| phone's GPS position; others standing there can confirm it. Admins approve,
| and approval pays the reward points. See App\Services\Community.
|
| The point amounts are NOT here: they are the `place_contributed` and
| `place_confirmed` rows in `bonus_types`, which admins can edit as data.
| The radii, caps and auto-approval are env-overridable (COMMUNITY_*), so
| they can be tuned without a code change.
|
*/

return [
    // Two submissions within this many metres with a similar name are the same
    // place. Phone GPS is 5–20 m off, so a 10 m fence would split one bus stop
    // into two.
    'match_radius_m' => (int) env('COMMUNITY_MATCH_RADIUS_M', 25),

    // The "Is it one of these?" list, and how close someone must be to confirm.
    'nearby_radius_m' => (int) env('COMMUNITY_NEARBY_RADIUS_M', 100),

    // At most this many places in that list.
    'nearby_limit' => 10,

    // My contributions lists this many places, newest first. Its points
    // waiting for approval count every place, listed or not.
    'mine_limit' => 200,

    // The worst GPS fix accepted, in metres. Worse than this and the position
    // says nothing about which place the person is standing at.
    'min_accuracy_m' => (int) env('COMMUNITY_MIN_ACCURACY_M', 50),

    // The chosen town must be this close to the point. The same 40 km notion of
    // "inside" the trip planner uses (MapLinkResolver).
    'town_radius_km' => 40,

    // Photos per submission, and per place across everyone's confirmations.
    'max_photos'  => 3,
    'max_gallery' => 10,

    // Per user, per calendar day (app timezone).
    'daily_submissions'   => (int) env('COMMUNITY_DAILY_SUBMISSIONS', 10),
    'daily_confirmations' => (int) env('COMMUNITY_DAILY_CONFIRMATIONS', 20),

    // Approve a PUBLIC place on its own once this many distinct people
    // (the contributor plus confirmers) stand behind it. 0 = never: photos
    // would go live unreviewed, so admins decide by default and see the
    // confidence instead. Private property is never auto-approved.
    'auto_approve_at' => (int) env('COMMUNITY_AUTO_APPROVE_AT', 0),

    // `similar_text` percentage at or above which two normalised names match.
    'name_similarity' => 70,

    // The kinds a traveller may add: every child of these parents, plus these
    // codes. Businesses (food, stays, shops, services, tours) go through the
    // vendor form instead.
    'allowed_parents' => ['kokan_view', 'tourist_interest', 'transportation', 'sport_activity', 'emergency', 'education'],
    'allowed_codes'   => ['village', 'area'],

    // `bonus_types.code` of each reward, by the contributor's role.
    'bonus' => [
        'added'     => 'place_contributed',
        'confirmed' => 'place_confirmed',
    ],
];
