<?php

declare(strict_types=1);

namespace App\Tests\Unit\Account;

use App\Account\Application\Service\PurgeExpiredLoginFailuresService;
use App\Account\Domain\LoginFailureRepository;
use App\Tests\Unit\Acl\Double\FixedClock;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class PurgeExpiredLoginFailuresServiceTest extends TestCase
{
    public function testItRemovesCountsQuietForADayAndReportsHowMany(): void
    {
        $now = new DateTimeImmutable('2026-06-10T12:00:00+00:00');
        $repository = $this->createMock(LoginFailureRepository::class);
        // The cutoff is a day back, and "now" is what a lock that has not run out is judged by.
        $repository->expects(self::once())
            ->method('deleteQuietSince')
            ->with(new DateTimeImmutable('2026-06-09T12:00:00+00:00'), $now)
            ->willReturn(7);

        self::assertSame(7, (new PurgeExpiredLoginFailuresService($repository, new FixedClock($now)))());
    }

    public function testTheRetentionOutlastsTheLongestLock(): void
    {
        // The lock is capped at an hour (RecordFailedSignInService). A retention that did not
        // outlast it would let a source wait the lock out and start counting from one again.
        self::assertGreaterThan(3600, strtotime('+'.PurgeExpiredLoginFailuresService::RETENTION, 0));
    }
}
