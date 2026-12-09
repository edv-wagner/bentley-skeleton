<?php

declare(strict_types=1);

namespace App\Tests\Functional\Platform;

use App\Platform\Application\DisposableDatabaseMarker;
use App\Tests\Functional\Platform\Double\FakeDisposableDatabaseMarker;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The endpoint a test runner asks before it is allowed to destroy anything (ADR-0033).
 *
 * The marker is faked rather than written, because what is under test is the translation from
 * "marked / not marked" into an answer a script can act on — and the interesting half is the
 * negative one: it must not be a 200 that a careless caller reads as consent.
 */
final class CheckDisposableDatabaseControllerTest extends WebTestCase
{
    public function testAMarkedDatabaseAnswers200AndSaysSo(): void
    {
        $client = self::createClient();
        self::getContainer()->set(DisposableDatabaseMarker::class, new FakeDisposableDatabaseMarker(true));

        $client->request('GET', '/health/disposable');

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['disposable' => true], $this->decoded($client));
    }

    public function testAnUnmarkedDatabaseAnswers404(): void
    {
        $client = self::createClient();
        self::getContainer()->set(DisposableDatabaseMarker::class, new FakeDisposableDatabaseMarker(false));

        $client->request('GET', '/health/disposable');

        // 404, so that a caller checking only the status code refuses too — and so that a
        // deployment too old to have this route at all gives the same, safe answer.
        self::assertResponseStatusCodeSame(404);
        self::assertSame(['disposable' => false], $this->decoded($client));
    }

    public function testItIsReachableWithoutCredentials(): void
    {
        // Public on purpose: the caller is a test runner or a deploy script, and a guard that
        // needs a login is a guard that gets skipped. It discloses one boolean.
        $client = self::createClient();
        self::getContainer()->set(DisposableDatabaseMarker::class, new FakeDisposableDatabaseMarker(true));

        $client->request('GET', '/health/disposable');

        self::assertResponseIsSuccessful();
    }

    /** @return array<string, mixed> */
    private function decoded(KernelBrowser $client): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        return $decoded;
    }
}
