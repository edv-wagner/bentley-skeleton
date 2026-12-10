<?php

declare(strict_types=1);

namespace App\Tests\Functional\Account;

use App\Account\Domain\User;
use App\Acl\Domain\PermissionCatalog;
use App\Tests\Functional\ApiTestCase;

/**
 * The `all_sessions_revoked` row an administrator's action leaves names the administrator as
 * the actor and the account as the subject.
 *
 * It used to name the account as the actor, with the request context of the administrator who
 * pressed the button: the administrator's address and user agent filed under the account, and
 * handed back to its owner by the personal-data export, which returns every row they "acted" in.
 */
final class AdminSessionRevocationIsAttributedToTheAdministratorTest extends ApiTestCase
{
    public function testSessionRevocationNamesTheAdministratorAsActor(): void
    {
        $this->assertAttributed('sessions/revoke', 'POST', []);
    }

    public function testPasswordResetNamesTheAdministratorAsActor(): void
    {
        $this->assertAttributed('password', 'POST', []);
    }

    public function testMfaResetNamesTheAdministratorAsActor(): void
    {
        $this->assertAttributed('mfa/reset', 'POST', []);
    }

    public function testSuspensionNamesTheAdministratorAsActor(): void
    {
        $this->assertAttributed('status', 'PATCH', ['status' => 'suspended']);
    }

    public function testTheOwnersExportDoesNotCarryTheAdministratorsAddress(): void
    {
        $target = $this->createUser('exported');
        $admin = $this->createDelegate('revoker', PermissionCatalog::USER_UPDATE);

        $this->logIn($admin);
        $this->json('POST', $this->url($target, 'sessions/revoke'), [], $this->csrfHeader() + ['REMOTE_ADDR' => '198.51.100.23']);
        self::assertResponseIsSuccessful();

        // The revocation refuses tokens issued up to the end of the second it happens in
        // (ADR-0048), so the owner signs in again in the next one, as a person would.
        sleep(1);

        $this->logOut();
        $this->logIn($target);
        $this->json('POST', '/api/v1/me/export', [], $this->csrfHeader());
        self::assertResponseIsSuccessful();

        self::assertStringNotContainsString(
            '198.51.100.23',
            (string) $this->client->getResponse()->getContent(),
            'an administrator\'s address must not appear in the account owner\'s own data',
        );
    }

    /**
     * @param array<string, mixed> $body
     */
    private function assertAttributed(string $action, string $method, array $body): void
    {
        $target = $this->createUser('target');
        $admin = $this->createDelegate('revoker', PermissionCatalog::USER_UPDATE);

        $this->logIn($admin);
        $this->json($method, $this->url($target, $action), $body, $this->csrfHeader());
        self::assertResponseIsSuccessful();

        $actors = $this->em->getConnection()->fetchFirstColumn(
            "SELECT actor_id FROM security_event WHERE type = 'all_sessions_revoked' AND payload->>'subjectId' = :subject",
            ['subject' => $target->id()->toRfc4122()],
        );

        self::assertNotSame([], $actors, 'the revocation must be audited with the account as its subject');
        self::assertSame(
            array_fill(0, \count($actors), $admin->id()->toRfc4122()),
            $actors,
            'every revocation row an administrator causes names the administrator as actor',
        );
    }

    private function url(User $target, string $action): string
    {
        return \sprintf('/api/v1/admin/users/%s/%s', $target->id()->toRfc4122(), $action);
    }
}
