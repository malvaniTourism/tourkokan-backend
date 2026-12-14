<?php

namespace App\Support;

/**
 * Searching places and routes by name, with what someone typed.
 *
 * The searches accepted letters only (Laravel's `alpha`), so anything with a
 * space — "Sindhudurg Fort", "Sea Trails" — was refused with "The search must
 * only contain letters." (sent with HTTP 200, so the app and website simply
 * showed nothing); and they matched only the start of the whole name, so
 * "fort" never found "Sindhudurg Fort". Text is now taken as typed (the query
 * binds it, so nothing in it needs refusing), with LIKE's wildcards in it made
 * literal, and matched at the start of any word.
 */
final class NameSearch
{
    /** The rule for a request's `search`. */
    public const RULE = 'sometimes|nullable|string|max:255';

    /**
     * What was typed: trimmed (no-break spaces too), runs of spaces made one,
     * and `%`, `_` and `\` escaped so LIKE reads them as themselves. Null when
     * nothing was typed, so a blank search filters nothing.
     */
    public static function term(mixed $raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }

        $text = preg_replace('/[\s\x{00A0}]+/u', ' ', $raw);
        $text = trim((string) $text);

        return $text === '' ? null : addcslashes($text, '\\%_');
    }

    /**
     * Rows where any of `$columns` has a word starting with `$term`: "fort"
     * finds "Sindhudurg Fort", "sea trails" finds "Sindhudurg Sea Trails".
     */
    public static function whereWordStarts($query, array $columns, string $term, ?string $aliasesIn = null)
    {
        return $query->where(function ($q) use ($columns, $term, $aliasesIn) {
            foreach ($columns as $column) {
                $q->orWhere($column, 'like', $term . '%')
                    ->orWhere($column, 'like', '% ' . $term . '%');
            }

            // A place's other names (Google's spelling, an older one), kept
            // as a list in `meta_data.aliases`: matched the same way, at the
            // start of any word of any of them. JSON text is compared in a
            // binary collation, so both sides are lower-cased.
            if ($aliasesIn !== null) {
                $aliases = "LOWER(JSON_UNQUOTE(JSON_EXTRACT({$aliasesIn}, '$.aliases')))";
                $q->orWhereRaw("{$aliases} LIKE LOWER(?)", ['%"' . $term . '%'])
                    ->orWhereRaw("{$aliases} LIKE LOWER(?)", ['% ' . $term . '%']);
            }
        });
    }

    /** Names that start with `$term` before those where a later word does. */
    public static function startsWithFirst($query, string $column, string $term)
    {
        return $query->orderByRaw("CASE WHEN {$column} LIKE ? THEN 0 ELSE 1 END", [$term . '%']);
    }
}
