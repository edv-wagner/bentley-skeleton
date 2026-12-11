<?php

declare(strict_types=1);

namespace App\Tests\Unit\Audit;

use App\Audit\Infrastructure\Auditor\QuotedAuditTableName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QuotedAuditTableNameTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function names(): iterable
    {
        yield 'a reserved word, quoted' => ['"user"_audit', '"user_audit"'];
        yield 'with a schema' => ['public."user"_audit', 'public."user_audit"'];
        yield 'with a prefix inside a schema' => ['app."user"_hist', 'app."user_hist"'];
        yield 'backticks' => ['`order`_audit', '`order_audit`'];
        yield 'an ordinary name is left alone' => ['user_role_audit', 'user_role_audit'];
        yield 'an ordinary name with a schema is left alone' => ['public.user_role_audit', 'public.user_role_audit'];
        yield 'an already whole name is left alone' => ['"user_audit"', '"user_audit"'];
    }

    #[DataProvider('names')]
    public function testItQuotesTheAuditTableAsAWhole(string $given, string $expected): void
    {
        self::assertSame($expected, QuotedAuditTableName::quoteAsAWhole($given));
    }
}
