<?php

declare(strict_types=1);

namespace App\Shared\Domain;

/**
 * What somebody typed into a search box, as a case-insensitive "contains" LIKE pattern.
 *
 * `%` and `_` are wildcards to SQL but ordinary characters to the person searching: a term
 * "50%" or "a_7" has to find exactly that, not almost every row. So both are escaped, and so is
 * the escape character itself, before the term is wrapped in the `%…%` that makes it a substring
 * match. The backslash is PostgreSQL's default LIKE escape, so the query needs no ESCAPE clause.
 *
 * Whitespace around the term is dropped first. A value copied out of an email or a PDF often
 * brings a trailing space, newline or non-breaking space with it, and a substring search that
 * keeps it finds nothing. A term that is only whitespace becomes `%%`, which matches every row,
 * the same as no search at all.
 *
 * Shared rather than one context's own because every list with a search box needs the same rule
 * (`docs/cookbook/add-endpoint.md`), and INV-02 would otherwise force each context to copy it.
 */
final readonly class SearchTerm
{
    public static function containsPattern(string $term): string
    {
        $trimmed = preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $term) ?? $term;

        return '%'.addcslashes(mb_strtolower($trimmed), '\\%_').'%';
    }
}
