<?php

declare(strict_types=1);

namespace App\Tests\Functional\Account;

use App\Account\Domain\LoginFailureRepository;
use App\Account\Domain\SignInSource;
use App\Account\Domain\User;
use App\Acl\Domain\PermissionCatalog;
use App\Tests\Functional\ApiTestCase;

/**
 * An administrator sees the locks per source address and can lift every lock of an account (ADR-0054).
 *
 * Since ADR-0050 a lock is per account AND source, and the detail screen showed only the
 * account-wide one: an owner who was refused from their own address looked unlocked to the person
 * asked to help. The view names each lock by a short prefix of the stored digest, never by the
 * address, and carries the count and the time the lock runs out.
 */
final class AdminSeesAndClearsSignInLocksTest extends ApiTestCase
{
    private const string ROLE = 'ROLE_TEST_LOCK_EDITOR';
    private const string ATTACKER = '198.51.100.77';
    private const string COLLEAGUE = '203.0.113.31';

    public function testTheDetailListsAnActiveLockOfOneSourceWithoutNamingTheAddress(): void
    {
        $target = $this->createUser('locked-from-one-address');
        $this->lockSource($target, self::ATTACKER, failures: 7, minutes: 8);
        $this->logIn($this->editor());

        $this->json('GET', $this->url($target));

        self::assertResponseIsSuccessful();
        $locks = $this->sourceLocks();
        self::assertCount(1, $locks);
        self::assertSame(['failedCount', 'lockedUntil', 'source'], $this->sortedKeys($locks[0]));
        self::assertSame(substr(SignInSource::fromAddress(self::ATTACKER)->key(), 0, 6), $locks[0]['source'], 'the stored digest, cut short');
        self::assertSame(7, $locks[0]['failedCount']);
        self::assertIsString($locks[0]['lockedUntil']);
        self::assertGreaterThan(time(), strtotime($locks[0]['lockedUntil']));

        $raw = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString(self::ATTACKER, $raw);
        self::assertStringNotContainsString(SignInSource::fromAddress(self::ATTACKER)->key(), $raw, 'only a prefix of the digest leaves the server');
    }

    public function testASourceWhoseLockHasRunOutIsNotListed(): void
    {
        $target = $this->createUser('lock-ran-out');
        $this->lockSource($target, self::ATTACKER, failures: 5, minutes: -5);
        $this->logIn($this->editor());

        $this->json('GET', $this->url($target));

        self::assertResponseIsSuccessful();
        self::assertSame([], $this->sourceLocks());
    }

    public function testLocksOfAnotherAccountAreNotListed(): void
    {
        $target = $this->createUser('target');
        $other = $this->createUser('other');
        $this->lockSource($other, self::ATTACKER, failures: 5, minutes: 5);
        $this->logIn($this->editor());

        $this->json('GET', $this->url($target));

        self::assertSame([], $this->sourceLocks());
    }

    public function testClearingLiftsTheAccountLockAndEverySourceLock(): void
    {
        $target = $this->createUser('to-unlock');
        $this->lockSource($target, self::ATTACKER, failures: 6, minutes: 10);
        $this->lockSource($target, self::COLLEAGUE, failures: 5, minutes: 1);
        $this->em->getConnection()->executeStatement(
            "UPDATE \"user\" SET locked_until = NOW() + INTERVAL '1 hour', failed_login_count = 50, failure_window_count = 50 WHERE id = :id",
            ['id' => $target->id()->toRfc4122()],
        );
        $this->logIn($this->editor());

        $this->json('DELETE', $this->url($target).'/sign-in-locks', [], $this->csrfHeader());

        self::assertResponseStatusCodeSame(204);
        $row = $this->em->getConnection()->fetchAssociative(
            'SELECT locked_until, failed_login_count, failure_window_count FROM "user" WHERE id = :id',
            ['id' => $target->id()->toRfc4122()],
        );
        self::assertSame(['locked_until' => null, 'failed_login_count' => 0, 'failure_window_count' => 0], $row);
        self::assertSame(
            0,
            $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM login_failure WHERE user_id = :id', ['id' => $target->id()->toRfc4122()]),
            'a lock left on any source would keep its owner out from that address',
        );

        $this->json('GET', $this->url($target));
        self::assertSame([], $this->sourceLocks());
    }

    public function testClearingTouchesOnlyThatAccount(): void
    {
        $target = $this->createUser('target');
        $other = $this->createUser('other');
        $this->lockSource($other, self::ATTACKER, failures: 5, minutes: 5);
        $this->logIn($this->editor());

        $this->json('DELETE', $this->url($target).'/sign-in-locks', [], $this->csrfHeader());

        self::assertResponseStatusCodeSame(204);
        self::assertSame(
            1,
            $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM login_failure WHERE user_id = :id', ['id' => $other->id()->toRfc4122()]),
        );
    }

    public function testClearingIsRecordedWithTheAdministratorAsActor(): void
    {
        $target = $this->createUser('recorded');
        $this->lockSource($target, self::ATTACKER, failures: 5, minutes: 5);
        $admin = $this->editor();
        $this->logIn($admin);

        $this->json('DELETE', $this->url($target).'/sign-in-locks', [], $this->csrfHeader());

        $row = $this->em->getConnection()->fetchAssociative(
            "SELECT actor_id, payload->>'subjectId' AS subject FROM security_event WHERE type = 'sign_in_locks_cleared'",
        );
        self::assertSame([$admin->id()->toRfc4122(), $target->id()->toRfc4122()], \is_array($row) ? array_values($row) : null);
    }

    public function testClearingRejectsAnAnonymousCaller(): void
    {
        $this->json('DELETE', $this->url($this->createUser('target')).'/sign-in-locks');

        self::assertResponseStatusCodeSame(401);
    }

    public function testClearingRejectsACallerWithoutUserUpdate(): void
    {
        $target = $this->createUser('target');
        $this->lockSource($target, self::ATTACKER, failures: 5, minutes: 5);
        $this->logIn($this->createUser('bystander'));

        $this->json('DELETE', $this->url($target).'/sign-in-locks', [], $this->csrfHeader());

        self::assertResponseStatusCodeSame(403);
        self::assertSame(
            1,
            $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM login_failure WHERE user_id = :id', ['id' => $target->id()->toRfc4122()]),
        );
    }

    private function lockSource(User $user, string $address, int $failures, int $minutes): void
    {
        $failuresOf = self::getContainer()->get(LoginFailureRepository::class);
        $source = SignInSource::fromAddress($address);

        for ($count = 0; $count < $failures; ++$count) {
            $failuresOf->recordFailure($user->id(), $source, $this->clock->now());
        }

        $failuresOf->lockUntil($user->id(), $source, $this->clock->now()->modify(\sprintf('%+d minutes', $minutes)));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sourceLocks(): array
    {
        $security = $this->responseJson()['security'] ?? null;
        self::assertIsArray($security);
        self::assertArrayHasKey('sourceLocks', $security);
        $locks = $security['sourceLocks'];
        self::assertIsArray($locks);

        $rows = [];
        foreach ($locks as $lock) {
            self::assertIsArray($lock);
            /** @var array<string, mixed> $lock */
            $rows[] = $lock;
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return list<string>
     */
    private function sortedKeys(array $row): array
    {
        $keys = array_map(strval(...), array_keys($row));
        sort($keys);

        return $keys;
    }

    private function url(User $user): string
    {
        return '/api/v1/admin/users/'.$user->id()->toRfc4122();
    }

    private function editor(): User
    {
        $caller = $this->createUser('lock-editor');
        $this->assignRole($caller, self::ROLE);
        $this->grantRolePermission(self::ROLE, PermissionCatalog::USER_READ);
        $this->grantRolePermission(self::ROLE, PermissionCatalog::USER_UPDATE);

        return $caller;
    }
}
