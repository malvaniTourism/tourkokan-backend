<?php

namespace App\Services\Geo;

use App\Services\Community\PlaceNameMatcher;

/**
 * Which of Google's answers is our site, and whether to take it without a
 * person looking.
 *
 * A candidate is taken ("auto") only when all of these hold:
 *  - its name is our name, or one of them (sameName: a temple and the bus
 *    stand in front of it are never the same place, and "(Vengurla)" in
 *    our name never makes Vengurla town the answer);
 *  - it is inside our site's taluka, by the real boundary — or, for a site
 *    whose taluka we do not know (most MSRTC stops), inside the district —
 *    with a little slack along the line itself (BORDER_KM), and a little off
 *    the coast for beaches and jetties (SHORE_KM);
 *  - it is the right sort of place: a village is a village or locality on
 *    Google (even where buses stop), an MSRTC stop is a bus stop or
 *    station (and only in a known taluka: a stop searched across the whole
 *    district always waits for a person), and any other place ("Kolamb Beach") is not answered by the
 *    village it is in ("Kolamb") — a gram panchayat office alone may be.
 * Anything else that Google found is "review", with the reasons. "none"
 * when Google found nothing in the district.
 */
class SiteGoogleMatcher
{
    public const DISTRICT = 'Sindhudurg district';

    private const BORDER_KM = 1.5;

    private const SHORE_KM = 0.4;

    private const OFFICE_WORDS = [
        'grampanchayat', 'grampanchayt', 'gram', 'panchayat', 'gpo', 'office', 'karyalay', 'karyalaya',
        'ग्रामपंचायत', 'ग्राम', 'पंचायत', 'कार्यालय',
    ];

    private const OFFICE_TYPES = [
        'local_government_office', 'government_office', 'city_hall', 'courthouse', 'post_office',
    ];

    /** How alike two names' letters must be, when not the same words. */
    private const NAME_PERCENT = 85;

    private const LOCALITY_TYPES = [
        'locality', 'sublocality', 'sublocality_level_1', 'sublocality_level_2',
        'neighborhood', 'political', 'administrative_area_level_3',
        'administrative_area_level_4', 'postal_town',
    ];

    private const STOP_TYPES = ['bus_station', 'bus_stop', 'transit_station', 'transit_depot'];

    public function __construct(
        private readonly BoundaryMap $map,
        private readonly PlaceNameMatcher $names,
    ) {
    }

    /**
     * @param array{name: string, mr_name?: ?string, taluka?: ?string, village?: bool, stop?: bool, office?: bool} $site
     * @param array<int, array{place_id: string, name: string, lat: float, lng: float, types: string[], address?: string}> $candidates
     * @return array{decision: string, reasons: string[], candidate: ?array, taluka: ?string}
     */
    public function decide(array $site, array $candidates): array
    {
        $best   = null;
        $reasons = [];

        foreach ($candidates as $candidate) {
            $check = $this->check($site, $candidate);

            if ($check['reasons'] === []) {
                return ['decision' => 'auto', 'reasons' => [], 'candidate' => $candidate, 'taluka' => $check['taluka']];
            }

            // The first candidate that is at least in the district and named
            // like ours is the one to show; failing that, the first at all.
            if ($best === null || ($check['in_district'] && $check['named'] && ! ($best['in_district'] && $best['named']))) {
                $best = $check + ['candidate' => $candidate];
            }
        }

        if ($best === null || ! $best['in_district']) {
            return [
                'decision'  => 'none',
                'reasons'   => $best ? ['outside_district'] : ['not_found'],
                'candidate' => $best['candidate'] ?? null,
                'taluka'    => null,
            ];
        }

        return [
            'decision'  => 'review',
            'reasons'   => $best['reasons'],
            'candidate' => $best['candidate'],
            'taluka'    => $best['taluka'],
        ];
    }

    /** The text to search Google for. */
    public function query(array $site): string
    {
        $name  = trim($site['name']);
        $parts = [$name];

        if (! empty($site['stop']) && $this->names->kind($name) !== 'bus') {
            $parts = ["{$name} bus stop"];
        }

        if (! empty($site['village_name']) && stripos($name, $site['village_name']) === false) {
            $parts[] = $site['village_name'];
        }

        if (! empty($site['taluka']) && strcasecmp($site['taluka'], $name) !== 0) {
            $parts[] = $site['taluka'] . ' taluka';
        }

        $parts[] = 'Sindhudurg, Maharashtra';

        return implode(', ', $parts);
    }

    /**
     * @return array{reasons: string[], taluka: ?string, in_district: bool, named: bool}
     */
    private function check(array $site, array $candidate): array
    {
        $reasons = [];
        $lat     = $candidate['lat'];
        $lng     = $candidate['lng'];
        $talukas = array_values(array_filter($this->map->names(), fn ($n) => $n !== self::DISTRICT));

        $inDistrict = $this->map->contains(self::DISTRICT, $lat, $lng)
            || ($this->map->kmToEdge(self::DISTRICT, $lat, $lng) ?? INF) <= self::SHORE_KM;
        $found = $this->map->areaAt($lat, $lng, $talukas);

        if (! $inDistrict) {
            $reasons[] = 'outside_district';
        } elseif (! empty($site['taluka']) && $found !== $site['taluka']) {
            $edge = $this->map->kmToEdge($site['taluka'], $lat, $lng) ?? INF;
            if ($edge > self::BORDER_KM) {
                $reasons[] = 'other_taluka';
            }
        }

        // A bus stop's name is a few words that recur all over the district
        // ("Vetal", "Ganesh Mandir"), and most stops' taluka is unknown, so
        // for a stop only the very same name will do.
        $strict = ! empty($site['stop']) && empty($site['village']);
        $named  = $this->sameName([$site['name'], $site['mr_name'] ?? null], $candidate['name'], $talukas, $strict);
        if (! $named) {
            $reasons[] = 'name_differs';
        }

        $types      = $candidate['types'] ?? [];
        $isLocality = (bool) array_intersect($types, self::LOCALITY_TYPES);

        if (! empty($site['village'])) {
            // A village is judged as a village, even when buses stop there.
            if (! $isLocality) {
                $reasons[] = 'not_a_village';
            }
        } elseif (! empty($site['stop'])) {
            if (! array_intersect($types, self::STOP_TYPES)) {
                $reasons[] = 'not_a_bus_stop';
            }
            // A stop whose taluka we do not know is searched across the whole
            // district, and its name is seldom only one place's: "Rameshwar
            // Stop" on the Sawantwadi–Vengurla buses was put at Devgad's
            // Rameshwar, and Dhuriwada, Korjai and Kumbhar as far out. Even
            // the very same name waits for a person.
            if (empty($site['taluka'])) {
                $reasons[] = 'stop_without_taluka';
            }
        } elseif (! empty($site['office'])) {
            // A gram panchayat office is a government office, or failing
            // that its village's own point — not the bazaar or the mosque
            // that shares the village's name.
            if (! $isLocality && ! array_intersect($types, self::OFFICE_TYPES)) {
                $reasons[] = 'not_an_office';
            }
        } elseif ($isLocality) {
            // "Kolamb Beach" answered by the village of Kolamb. A gram
            // panchayat office is the one place a village's own point fits.
            $reasons[] = 'village_not_place';
        }

        return ['reasons' => $reasons, 'taluka' => $found, 'in_district' => $inDistrict, 'named' => $named];
    }

    /**
     * Whether Google's name is one of ours. Stricter than PlaceNameMatcher
     * alone, which shared places can afford to be generous with: "Palas" is
     * not "Palayewadi Bus Stop", however alike the letters.
     *
     *  - What our names say about where the place is, "(Vengurla)" or
     *    ", Sawantwadi", is left out: Google may name the place without it,
     *    and a taluka's own name must never answer for a place in it.
     *  - Kinds must agree (a temple is not a bus stand).
     *  - Then: the same name, spaces aside; every word of ours in Google's,
     *    in any order ("Narendra Dongar Hanuman Temple" / "Lord Hanuman
     *    Temple, Narendra Dongar") — but not the other way; or at least
     *    NAME_PERCENT alike and starting with the same letter.
     *
     * @param array<int, ?string> $ours
     * @param string[] $talukas
     */
    private function sameName(array $ours, string $theirs, array $talukas, bool $strict = false): bool
    {
        $key        = fn (string $n) => str_replace(' ', '', $this->names->normalise($n, false));
        $talukaKeys = array_map($key, $talukas);
        // Only brackets come off Google's name: after its comma comes more
        // of the name ("Lord Hanuman Temple, Narendra Dongar"), not a place.
        $theirsBare = $this->bare($theirs, false);

        foreach (array_filter($ours, fn ($n) => is_string($n) && trim($n) !== '') as $name) {
            $bare = $this->bare($name);

            if (in_array($key($theirsBare), $talukaKeys, true) && ! in_array($key($bare), $talukaKeys, true)) {
                continue;
            }

            $kindA = $this->names->kind($bare);
            $kindB = $this->names->kind($theirsBare);
            if ($kindA !== null && $kindB !== null && $kindA !== $kindB) {
                continue;
            }

            $x = $this->plain($bare);
            $y = $this->plain($theirsBare);
            if ($x === '' || $y === '') {
                continue;
            }

            // Budruk and Khurd ("Bk.", "Kh.") are two villages of one name.
            if ($this->part($x) !== null && $this->part($y) !== null && $this->part($x) !== $this->part($y)) {
                continue;
            }

            if (str_replace(' ', '', $x) === str_replace(' ', '', $y)) {
                return true;
            }

            if ($strict) {
                continue;
            }

            // Google may say more than we do ("Lord Hanuman Temple, Narendra
            // Dongar" for "Narendra Dongar Hanuman Temple"), never less:
            // "Pinguli" is not the stop "Modka Wad Pinguli", only the village
            // it is in.
            $ourWords = array_unique(explode(' ', $x));
            if (mb_strlen(implode('', $ourWords)) >= 4 && ! array_diff($ourWords, explode(' ', $y))) {
                return true;
            }

            // Spellings of one name ("Mangeli" / "Mangali", "Devbag" /
            // "Devbagh") start alike; "Herle" and "Sherle" are two villages.
            if (mb_substr($x, 0, 1) === mb_substr($y, 0, 1)
                && $this->names->percent($x, $y) >= self::NAME_PERCENT) {
                return true;
            }
        }

        return false;
    }

    /**
     * A key under which two of our names are the same place's: "Kolgaon"
     * and "Kolgaon Grampanchayat", "Vetal" and "Vetal Stop".
     */
    public function nameKey(string $name): string
    {
        return str_replace(' ', '', $this->plain($this->bare($name)));
    }

    /**
     * A name's words for comparing: PlaceNameMatcher's normal form, without
     * the words that say a place is an office ("Dhalavali Grampanchayat" is
     * Dhalavali's gram panchayat, as Google's "Grampanchayat Dhalavali" or
     * the village's own point is).
     */
    private function plain(string $name): string
    {
        $text  = $this->names->normalise($name) ?: $this->names->normalise($name, false);
        $words = array_diff(explode(' ', $text), self::OFFICE_WORDS);
        $text  = $words ? implode(' ', $words) : $text;

        // W and V are one letter in Marathi, written either way in English:
        // "Wayangani" / "Vayangani", "Waghotan" / "Vaghotan".
        return str_replace('w', 'v', $text);
    }

    /** "bk" for Budruk, "kh" for Khurd, or null. */
    private function part(string $plain): ?string
    {
        foreach (explode(' ', $plain) as $word) {
            if (in_array($word, ['bk', 'budruk', 'bu'], true)) {
                return 'bk';
            }
            if (in_array($word, ['kh', 'khurd'], true)) {
                return 'kh';
            }
        }

        return null;
    }

    /** A name without what it says about where it is: "(Vengurla)", ", Sawantwadi". */
    private function bare(string $name, bool $afterComma = true): string
    {
        $name = trim((string) preg_replace('/\s*\([^)]*\)\s*/u', ' ', $name));
        if ($afterComma && str_contains($name, ',')) {
            $head = trim(substr($name, 0, (int) strrpos($name, ',')));
            if ($head !== '') {
                $name = $head;
            }
        }

        return trim((string) preg_replace('/\s+/u', ' ', $name));
    }
}
