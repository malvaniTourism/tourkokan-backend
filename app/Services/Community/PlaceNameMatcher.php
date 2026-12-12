<?php

namespace App\Services\Community;

/**
 * Do two names mean the same place?
 *
 * Used only together with distance and kind — two places of a compatible kind
 * a few metres apart (CommunityPlaces) — so it can afford to be generous.
 * People type the same bus stop as "Raut Wadi bus stop", "Rautwadi Stop" and
 * "Shri Raut Wadi Thamba"; the honorifics and the generic words carry nothing,
 * so both names lose them before comparing.
 *
 * But not so generous that two places side by side become one:
 *  - a name that says what kind of place it is ("… Temple", "… Bus Stand",
 *    "… Beach") and another that says a different kind are two places,
 *    whatever else they share: Kunkeshwar Temple and Kunkeshwar Bus Stand;
 *  - one name inside the other counts only as whole words: "Ram Mandir" is
 *    not inside "Rameshwar Temple".
 *
 * Similar when the normalised names are equal (spaces aside), when one is
 * whole words of the other, or when their similarity is at least
 * `community.name_similarity` percent. The percentage is PHP's `similar_text`,
 * counted in characters rather than bytes: on Devanagari, where every
 * character shares its lead bytes, the byte count calls unrelated names
 * similar. For Latin names the two agree exactly.
 */
class PlaceNameMatcher
{
    /**
     * Whole words dropped before comparing, Latin and Devanagari.
     */
    private const GENERIC = [
        'shri', 'shree', 'sri', 'dev', 'devi', 'temple', 'mandir', 'bus', 'stop', 'stand',
        'thamba', 'wadi', 'vadi', 'the', 'of',
        'श्री', 'देव', 'देवी', 'मंदिर', 'मन्दिर', 'बस', 'स्टॉप', 'स्टँड', 'स्टैंड', 'थांबा', 'वाडी',
    ];

    /**
     * Words that say what kind of place a name is, by kind. A name's kind is
     * its LAST such word: "Raut Wadi Bus Stop" is a bus stop in Raut Wadi, and
     * "Sawantwadi Lake" a lake, not a wadi.
     */
    private const KINDS = [
        'temple'    => ['temple', 'mandir', 'devasthan', 'मंदिर', 'मन्दिर', 'देवस्थान'],
        'bus'       => ['bus', 'stop', 'stand', 'thamba', 'depot', 'बस', 'स्टॉप', 'स्टँड', 'स्टैंड', 'थांबा', 'डेपो', 'आगार'],
        'wadi'      => ['wadi', 'vadi', 'वाडी'],
        'beach'     => ['beach', 'kinara', 'किनारा', 'समुद्रकिनारा'],
        'fort'      => ['fort', 'killa', 'किल्ला'],
        'waterfall' => ['waterfall', 'falls', 'dhabdhaba', 'धबधबा'],
        'lake'      => ['lake', 'talav', 'talao', 'तलाव'],
        'dam'       => ['dam', 'धरण'],
        'river'     => ['river', 'nadi', 'नदी'],
        'cave'      => ['cave', 'caves', 'leni', 'लेणी', 'गुहा'],
        'garden'    => ['garden', 'park', 'udyan', 'बाग', 'उद्यान'],
        'jetty'     => ['jetty', 'bandar', 'port', 'जेट्टी', 'बंदर'],
        'bridge'    => ['bridge', 'पूल'],
        'station'   => ['railway', 'station', 'रेल्वे', 'स्टेशन'],
        'school'    => ['school', 'shala', 'vidyalaya', 'शाळा', 'विद्यालय'],
        'college'   => ['college', 'mahavidyalaya', 'महाविद्यालय'],
        'hospital'  => ['hospital', 'clinic', 'dawakhana', 'रुग्णालय', 'दवाखाना'],
        'police'    => ['police', 'chowki', 'पोलीस'],
    ];

    /**
     * A hamlet's name is written joined as often as not ("Rautwadi" / "Raut
     * Wadi"), so the suffix is split off before comparing.
     */
    private const JOINED_SUFFIXES = ['wadi', 'vadi', 'वाडी'];

    /**
     * Shortest normalised name that may match by containment. Anything shorter
     * ("ra") is inside far too many names to mean anything.
     */
    private const MIN_CONTAINED = 3;

    /** @var array<string,string>|null kind word => kind */
    private static ?array $kindOfWord = null;

    /**
     * Any of the first names similar to any of the second — a place's English
     * and Marathi names against the other place's.
     *
     * @param  array<int,?string>  $names
     * @param  array<int,?string>  $others
     */
    public function anySimilar(array $names, array $others): bool
    {
        foreach (array_filter($names, fn ($n) => is_string($n) && trim($n) !== '') as $name) {
            foreach (array_filter($others, fn ($n) => is_string($n) && trim($n) !== '') as $other) {
                if ($this->similar($name, $other)) {
                    return true;
                }
            }
        }

        return false;
    }

    public function similar(string $a, string $b): bool
    {
        $kindA = $this->kind($a);
        $kindB = $this->kind($b);

        // A temple and the bus stand in front of it are two places, however
        // alike the rest of their names.
        if ($kindA !== null && $kindB !== null && $kindA !== $kindB) {
            return false;
        }

        $x = $this->normalise($a);
        $y = $this->normalise($b);

        // A name that was nothing but generic words ("Bus Stop") still has to
        // be compared as typed: dropping every word would leave an empty
        // string, which is "contained" in every other name.
        if ($x === '' || $y === '') {
            $x = $this->normalise($a, false);
            $y = $this->normalise($b, false);
        }

        if ($x === '' || $y === '') {
            return false;
        }

        // Joined and split spellings ("Kolamb Bridge" / "Kolambbridge").
        if ($x === $y || str_replace(' ', '', $x) === str_replace(' ', '', $y)) {
            return true;
        }

        $shorter = mb_strlen($x) <= mb_strlen($y) ? $x : $y;
        $longer  = $shorter === $x ? $y : $x;

        // One name is whole words of the other ("Sindhudurg" / "Sindhudurg
        // Fort"). Never part of a word, or "Ram" would be inside "Rameshwar".
        if (mb_strlen($shorter) >= self::MIN_CONTAINED && str_contains(" {$longer} ", " {$shorter} ")) {
            return true;
        }

        return $this->percent($x, $y) >= (float) config('community.name_similarity', 70);
    }

    /**
     * Lower-case, punctuation out, a joined hamlet suffix split off, generic
     * words out, spaces collapsed.
     */
    public function normalise(string $name, bool $dropGeneric = true): string
    {
        $words = $this->words($name);

        if ($dropGeneric) {
            $words = array_values(array_diff($words, self::GENERIC));
        }

        return implode(' ', $words);
    }

    /**
     * What kind of place the name says it is — the kind of its last kind
     * word — or null when it does not say.
     */
    public function kind(string $name): ?string
    {
        self::$kindOfWord ??= array_merge(...array_map(
            fn (string $kind, array $words) => array_fill_keys($words, $kind),
            array_keys(self::KINDS),
            self::KINDS
        ));

        $kind = null;

        foreach ($this->words($name) as $word) {
            $kind = self::$kindOfWord[$word] ?? $kind;
        }

        return $kind;
    }

    /**
     * `similar_text`'s percentage, counted in characters.
     */
    public function percent(string $a, string $b): float
    {
        $x = mb_str_split($a);
        $y = mb_str_split($b);

        $total = count($x) + count($y);

        return $total === 0 ? 0.0 : $this->common($x, $y) * 2 * 100 / $total;
    }

    /**
     * The name's words: lower-case, punctuation out, "rautwadi" as "raut wadi".
     *
     * @return array<int,string>
     */
    private function words(string $name): array
    {
        $name = mb_strtolower($name);

        // Keep letters, their combining marks (the Devanagari vowel signs are
        // marks, and removing them would change the word) and digits.
        $name = preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', $name) ?? '';

        $words = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_merge(...array_map(fn (string $word) => $this->unjoin($word), $words));
    }

    /** @return array<int,string> the word, or its stem and the hamlet suffix it was joined to */
    private function unjoin(string $word): array
    {
        foreach (self::JOINED_SUFFIXES as $suffix) {
            $stem = mb_strlen($word) - mb_strlen($suffix);

            if ($stem >= 2 && mb_substr($word, $stem) === $suffix) {
                return [mb_substr($word, 0, $stem), $suffix];
            }
        }

        return [$word];
    }

    /**
     * The same recursion as PHP's similar_text: the longest common run, plus
     * whatever is common to the left of it and to the right of it.
     *
     * @param  array<int,string>  $a
     * @param  array<int,string>  $b
     */
    private function common(array $a, array $b): int
    {
        $max  = 0;
        $posA = 0;
        $posB = 0;
        $lenA = count($a);
        $lenB = count($b);

        for ($i = 0; $i < $lenA; $i++) {
            for ($j = 0; $j < $lenB; $j++) {
                $k = 0;
                while ($i + $k < $lenA && $j + $k < $lenB && $a[$i + $k] === $b[$j + $k]) {
                    $k++;
                }
                if ($k > $max) {
                    $max  = $k;
                    $posA = $i;
                    $posB = $j;
                }
            }
        }

        if ($max === 0) {
            return 0;
        }

        return $max
            + $this->common(array_slice($a, 0, $posA), array_slice($b, 0, $posB))
            + $this->common(array_slice($a, $posA + $max), array_slice($b, $posB + $max));
    }
}
