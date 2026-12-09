<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api;

use App\Api\Listener\SecurityHeadersSubscriber;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * HSTS as a deployment rolls it out: a short max-age first, a year once nothing broke, and 0
 * as the way back. The way back is the case that must not be "optimised" into sending nothing
 * — a browser forgets a stored policy only when it is told max-age=0.
 */
final class SecurityHeadersSubscriberTest extends TestCase
{
    public function testTheMaxAgeIsTheConfiguredOne(): void
    {
        self::assertSame('max-age=300; includeSubDomains', $this->hstsHeader(new SecurityHeadersSubscriber(true, 300)));
    }

    public function testZeroIsSentAsTheWayBackRatherThanDropped(): void
    {
        self::assertSame('max-age=0; includeSubDomains', $this->hstsHeader(new SecurityHeadersSubscriber(true, 0)));
    }

    public function testDisabledSendsNoHeaderAtAll(): void
    {
        self::assertNull($this->hstsHeader(new SecurityHeadersSubscriber(false, 300)));
    }

    public function testANegativeMaxAgeIsRefusedAtBoot(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SecurityHeadersSubscriber(true, -1);
    }

    private function hstsHeader(SecurityHeadersSubscriber $subscriber): ?string
    {
        $event = new ResponseEvent(
            self::createStub(HttpKernelInterface::class),
            Request::create('/api/v1/auth/me'),
            HttpKernelInterface::MAIN_REQUEST,
            new Response(),
        );

        $subscriber($event);

        return $event->getResponse()->headers->get('Strict-Transport-Security');
    }
}
