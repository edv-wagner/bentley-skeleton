<?php

declare(strict_types=1);

namespace App\Tests\Integration\Account;

use App\Account\Application\RecoveryCodeHasher;
use App\Account\Application\Service\MintRecoveryCodesService;
use App\Account\Application\Service\UseTwoFactorRecoveryService;
use App\Account\Domain\AccountException;
use App\Account\Domain\MfaRecoveryCode;
use App\Account\Domain\RecoveryCodeHashScheme;
use App\Account\Domain\User;
use App\Shared\Domain\Clock;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A recovery code is a ten-digit number, so an unkeyed hash of it is not a secret: whoever reads a
 * database backup can hash all 10^10 candidates and recover every unused code (ADR-0052). The
 * stored value has to depend on a key that a backup does not contain.
 */
#[CoversClass(MintRecoveryCodesService::class)]
final class RecoveryCodesAreStoredKeyedTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private MintRecoveryCodesService $mint;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->em = $container->get(EntityManagerInterface::class);
        $this->mint = $container->get(MintRecoveryCodesService::class);
    }

    public function testNoStoredHashIsThePlainSha256OfACode(): void
    {
        $user = $this->persistedUser();

        $codes = ($this->mint)($user);
        $this->em->flush();

        $stored = $this->em->getConnection()->fetchFirstColumn(
            'SELECT code_hash FROM mfa_recovery_code WHERE user_id = :user',
            ['user' => $user->id()->toRfc4122()],
        );

        self::assertCount(10, $stored);

        foreach ($codes as $code) {
            self::assertNotContains(
                hash('sha256', $code),
                $stored,
                'A backup that holds sha256(code) lets anyone who can read it search the 10^10 code space offline.',
            );
        }
    }

    public function testNewCodesAreStoredUnderTheKeyedScheme(): void
    {
        $user = $this->persistedUser();

        ($this->mint)($user);
        $this->em->flush();

        $schemes = $this->em->getConnection()->fetchFirstColumn(
            'SELECT DISTINCT hash_scheme FROM mfa_recovery_code WHERE user_id = :user',
            ['user' => $user->id()->toRfc4122()],
        );

        self::assertSame(['hmac-sha256'], $schemes);
    }

    /**
     * Compatibility, not a repro: codes minted before ADR-0052 are plain SHA-256 and their
     * plaintext is gone, so they have to keep opening a session, once, until they are replaced.
     */
    public function testALegacySha256CodeStillOpensASessionOnceAndThenIsRefused(): void
    {
        $user = $this->persistedUser();
        $this->em->persist(new MfaRecoveryCode(hash('sha256', '4815162342'), $user, $this->now(), RecoveryCodeHashScheme::Sha256));
        $this->em->flush();

        $session = ($this->recover())($user->id(), '4815162342', '203.0.113.9', 'phpunit');

        self::assertNotSame('', $session->refreshToken);

        $this->expectException(AccountException::class);
        ($this->recover())($user->id(), '4815162342', '203.0.113.9', 'phpunit');
    }

    /**
     * The point of the scheme column: a row that claims to be keyed is only found by the keyed
     * hash. A stored SHA-256 value is public to whoever reads the table, so it must not open a
     * row that is supposed to need the key.
     */
    public function testAKeyedRowIsNotFoundByThePlainSha256OfItsCode(): void
    {
        $user = $this->persistedUser();
        $this->em->persist(new MfaRecoveryCode(hash('sha256', '2718281828'), $user, $this->now(), RecoveryCodeHashScheme::HmacSha256));
        $this->em->flush();

        $this->expectException(AccountException::class);
        ($this->recover())($user->id(), '2718281828', '203.0.113.9', 'phpunit');
    }

    public function testAKeyedCodeOpensASessionOnce(): void
    {
        $user = $this->persistedUser();
        $this->em->persist(new MfaRecoveryCode(
            self::getContainer()->get(RecoveryCodeHasher::class)->keyed('1618033988'),
            $user,
            $this->now(),
            RecoveryCodeHashScheme::HmacSha256,
        ));
        $this->em->flush();

        ($this->recover())($user->id(), '1618-033-988', '203.0.113.9', 'phpunit');

        $this->expectException(AccountException::class);
        ($this->recover())($user->id(), '1618033988', '203.0.113.9', 'phpunit');
    }

    private function recover(): UseTwoFactorRecoveryService
    {
        return self::getContainer()->get(UseTwoFactorRecoveryService::class);
    }

    private function now(): DateTimeImmutable
    {
        return self::getContainer()->get(Clock::class)->now();
    }

    private function persistedUser(): User
    {
        $user = new User('keyed-'.bin2hex(random_bytes(5)), 'not-a-real-hash', $this->now());
        $user->beginTotpEnrollment('ciphertext-not-read-by-this-path');
        $user->confirmTotpEnrollment();
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }
}
