<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared;

use App\Shared\Domain\SearchTerm;
use PHPUnit\Framework\TestCase;

/**
 * A search term is what the operator typed, not a LIKE pattern they wrote.
 */
final class SearchTermTest extends TestCase
{
    public function testItWrapsTheLowercasedTermAsASubstringMatch(): void
    {
        self::assertSame('%admin.team%', SearchTerm::containsPattern('Admin.Team'));
    }

    public function testLikeWildcardsAndTheEscapeCharacterAreLiteral(): void
    {
        self::assertSame('%50\%%', SearchTerm::containsPattern('50%'));
        self::assertSame('%a\_7%', SearchTerm::containsPattern('A_7'));
        self::assertSame('%c:\\\\temp%', SearchTerm::containsPattern('C:\temp'));
    }

    public function testUmlautsAreLowercasedToo(): void
    {
        self::assertSame('%müller%', SearchTerm::containsPattern('MÜLLER'));
    }

    /**
     * A value pasted from an email or a PDF brings whitespace along, and a substring
     * search that keeps it finds nothing.
     */
    public function testWhitespaceAroundThePastedTermIsDropped(): void
    {
        self::assertSame('%l-2026-01%', SearchTerm::containsPattern("L-2026-01 \n"));
        self::assertSame('%l-2026-01%', SearchTerm::containsPattern("\t\u{00A0}L-2026-01\u{00A0}"));
        self::assertSame('%login failed%', SearchTerm::containsPattern('  Login Failed  '));
    }

    public function testATermOfOnlyWhitespaceMatchesEverything(): void
    {
        self::assertSame('%%', SearchTerm::containsPattern(" \t\n"));
    }
}
