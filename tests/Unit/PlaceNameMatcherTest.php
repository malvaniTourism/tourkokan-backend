<?php

namespace Tests\Unit;

use App\Services\Community\PlaceNameMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * "Same place" is distance, kind AND a similar name. The distance is a few
 * metres, so the name test can be generous — but not so generous that two
 * different places side by side (a temple and its bus stop) become one.
 */
class PlaceNameMatcherTest extends TestCase
{
    private PlaceNameMatcher $names;

    protected function setUp(): void
    {
        parent::setUp();
        $this->names = new PlaceNameMatcher();
    }

    public static function normalised(): array
    {
        return [
            'honorific and generic word'   => ['Shri Rameshwar Temple', 'rameshwar'],
            'punctuation and case'         => ['Raut-Wadi Bus Stop!', 'raut'],
            'spaces collapse'              => ["  Chivla \t  Beach ", 'chivla beach'],
            'only whole words go'          => ['Devgad Fort', 'devgad fort'],
            'marathi honorifics'           => ['श्री देव रामेश्वर मंदिर', 'रामेश्वर'],
            'marathi vowel signs are kept' => ['कुडाळ बस स्टँड', 'कुडाळ'],
            'a joined hamlet splits off'   => ['Rautwadi Stop', 'raut'],
            'and in marathi'               => ['राऊतवाडी थांबा', 'राऊत'],
        ];
    }

    #[DataProvider('normalised')]
    public function test_names_are_normalised_before_comparing(string $typed, string $expected): void
    {
        $this->assertSame($expected, $this->names->normalise($typed));
    }

    public static function samePlace(): array
    {
        return [
            'joined and split wadi'        => ['Raut Wadi bus stop', 'Rautwadi Stop'],
            'temple and mandir'            => ['Rameshwar Temple', 'Shri Rameshwar Mandir'],
            'one letter off'               => ['Chivla Beach', 'Chivala Beach'],
            'one inside the other'         => ['Sindhudurg Fort', 'Sindhudurg'],
            'two generic-only names'       => ['Bus Stop', 'Bus Stand'],
            'marathi with honorific'       => ['रामेश्वर मंदिर', 'श्री रामेश्वर'],
            'case only'                    => ['TARKARLI BEACH', 'tarkarli beach'],
            'joined and split in marathi'  => ['राऊतवाडी', 'राऊत वाडी'],
            'two words for a temple'       => ['Kunkeshwar Mandir', 'Shri Kunkeshwar Devasthan'],
            'two words for a bus stop'     => ['Malvan ST Stand', 'Malvan Bus Depot'],
        ];
    }

    #[DataProvider('samePlace')]
    public function test_the_same_place_typed_differently_is_similar(string $a, string $b): void
    {
        $this->assertTrue($this->names->similar($a, $b), "\"{$a}\" and \"{$b}\" should be the same place");
        $this->assertTrue($this->names->similar($b, $a), 'similarity must not depend on the order');
    }

    public static function differentPlaces(): array
    {
        return [
            'unrelated'                       => ['Malvan Jetty', 'Rock Garden'],
            'a temple and its bus stop'       => ['Rameshwar Temple', 'Bus Stop'],
            'too short to be contained'       => ['Ra', 'Rameshwar'],
            'two beaches'                     => ['Tarkarli Beach', 'Devbag Beach'],
            // Byte-wise similar_text scores these high: every Devanagari
            // character shares its lead bytes.
            'unrelated marathi of one length' => ['कुडाळ', 'मालवण'],
            // Side by side, and named after the same thing: the kind word
            // tells them apart, though the generic ones are dropped.
            'a temple and the stop named after it' => ['Rameshwar Temple', 'Rameshwar Bus Stop'],
            'a temple and its bus stand'      => ['Kunkeshwar Temple', 'Kunkeshwar Bus Stand'],
            'a beach and its bus stop'        => ['Tarkarli Beach', 'Tarkarli Bus Stop'],
            'a temple and a hamlet'           => ['Hanuman Mandir', 'Hanuman Wadi'],
            'a marathi temple and bus stand'  => ['कुणकेश्वर मंदिर', 'कुणकेश्वर बस स्टँड'],
            'the kind is the last kind word'  => ['Sawantwadi Lake', 'Sawantwadi Temple'],
            // Containment is of whole words, not any three letters.
            'part of a word is not inside'    => ['Ram Mandir', 'Rameshwar Temple'],
        ];
    }

    #[DataProvider('differentPlaces')]
    public function test_different_places_are_not_similar(string $a, string $b): void
    {
        $this->assertFalse($this->names->similar($a, $b), "\"{$a}\" and \"{$b}\" are different places");
        $this->assertFalse($this->names->similar($b, $a), 'difference must not depend on the order');
    }

    public static function kinds(): array
    {
        return [
            'a bus stop in a wadi'     => ['Raut Wadi Bus Stop', 'bus'],
            'a wadi'                   => ['Rautwadi', 'wadi'],
            'a lake in a town'         => ['Sawantwadi Lake', 'lake'],
            'marathi temple'           => ['श्री देव रामेश्वर मंदिर', 'temple'],
            'a name that does not say' => ['Sindhudurg', null],
        ];
    }

    #[DataProvider('kinds')]
    public function test_a_name_says_its_kind_by_its_last_kind_word(string $name, ?string $kind): void
    {
        $this->assertSame($kind, $this->names->kind($name));
    }

    public function test_marathi_is_compared_in_characters_not_bytes(): void
    {
        similar_text('कुडाळ', 'मालवण', $bytes);

        $this->assertGreaterThan(
            $this->names->percent('कुडाळ', 'मालवण'),
            $bytes,
            'the byte-wise score is the inflated one this class exists to avoid'
        );
        $this->assertLessThan(70, $this->names->percent('कुडाळ', 'मालवण'));
    }

    public static function latinPairs(): array
    {
        return [
            ['chivla beach', 'chivala beach'],
            ['tarkarli', 'devbag'],
            ['sindhudurg fort', 'fort sindhudurg'],
            ['abc', ''],
        ];
    }

    #[DataProvider('latinPairs')]
    public function test_for_latin_names_the_percentage_is_exactly_similar_text(string $a, string $b): void
    {
        similar_text($a, $b, $expected);

        $this->assertEqualsWithDelta($expected, $this->names->percent($a, $b), 0.0001);
    }

    public function test_either_name_of_a_place_can_match_either_name_of_the_other(): void
    {
        // Typed in English with a Marathi name; listed under a different
        // English name but the same Marathi one.
        $this->assertTrue($this->names->anySimilar(
            ['Rameshwar Mandir', 'रामेश्वर मंदिर'],
            ['Kunkeshwar', 'रामेश्वर']
        ));

        $this->assertFalse($this->names->anySimilar(['Fort', null], [null, '', '   ']));
    }

    public function test_the_threshold_comes_from_config(): void
    {
        $this->assertTrue($this->names->similar('Chivla Beach', 'Chivala Beach'));

        config(['community.name_similarity' => 99]);

        $this->assertFalse($this->names->similar('Chivla Beach', 'Chivala Beach'));
    }
}
