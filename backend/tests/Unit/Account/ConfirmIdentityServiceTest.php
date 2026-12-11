<?php

declare(strict_types=1);

namespace App\Tests\Unit\Account;

use App\Account\Application\PasswordHasher;
use App\Account\Application\Service\ConfirmIdentityService;
use App\Account\Application\Totp;
use App\Account\Domain\AccountException;
use App\Account\Domain\User;
use App\Account\Domain\UserRepository;
use App\Shared\Domain\SecretDecryptionFailed;
use App\Shared\Domain\SecretEncryptor;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

#[CoversClass(ConfirmIdentityService::class)]
final class ConfirmIdentityServiceTest extends TestCase
{
    private const string PASSWORD = 'the-current-password';

    private UserRepository&Stub $users;
    private PasswordHasher&Stub $hasher;
    private Totp&Stub $totp;
    private SecretEncryptor&Stub $encryptor;

    protected function setUp(): void
    {
        $this->users = self::createStub(UserRepository::class);
        $this->hasher = self::createStub(PasswordHasher::class);
        $this->totp = self::createStub(Totp::class);
        $this->encryptor = self::createStub(SecretEncryptor::class);

        $this->hasher->method('verify')->willReturnCallback(
            static fn (string $hash, string $plain): bool => 'hash-of-'.self::PASSWORD === $hash && self::PASSWORD === $plain,
        );
    }

    public function testAnUnknownAccountIsRefused(): void
    {
        $this->users->method('lockById')->willReturn(null);

        $this->expectException(AccountException::class);
        ($this->confirm())($this->id(), self::PASSWORD, null);
    }

    public function testAWrongPasswordIsRefusedWithoutLookingAtTheCode(): void
    {
        $this->users->method('lockById')->willReturn($this->user(withFactor: true));
        $totp = $this->createMock(Totp::class);
        $totp->expects(self::never())->method('verify');

        $this->expectException(AccountException::class);
        ($this->confirm(totp: $totp))($this->id(), 'not-the-password', '123456');
    }

    public function testThePasswordAloneIsEnoughWhenNoFactorIsEnrolled(): void
    {
        $this->users->method('lockById')->willReturn($this->user(withFactor: false));
        $totp = $this->createMock(Totp::class);
        $totp->expects(self::never())->method('verify');

        ($this->confirm(totp: $totp))($this->id(), self::PASSWORD, null);
    }

    public function testAnEnrolledFactorNeedsACode(): void
    {
        $this->users->method('lockById')->willReturn($this->user(withFactor: true));

        $this->expectException(AccountException::class);
        ($this->confirm())($this->id(), self::PASSWORD, null);
    }

    public function testAWrongCodeIsRefused(): void
    {
        $this->users->method('lockById')->willReturn($this->user(withFactor: true));
        $this->encryptor->method('decrypt')->willReturn('SECRET');
        $this->totp->method('verify')->willReturn(null);

        $this->expectException(AccountException::class);
        ($this->confirm())($this->id(), self::PASSWORD, '123456');
    }

    public function testACodeThatWasAlreadyAcceptedIsRefused(): void
    {
        $this->users->method('lockById')->willReturn($this->user(withFactor: true));
        $this->users->method('advanceTotpTimestep')->willReturn(false);
        $this->encryptor->method('decrypt')->willReturn('SECRET');
        $this->totp->method('verify')->willReturn(57_000_000);

        $this->expectException(AccountException::class);
        ($this->confirm())($this->id(), self::PASSWORD, '123456');
    }

    public function testASecretThatWillNotOpenIsRefusedLikeAWrongCode(): void
    {
        $this->users->method('lockById')->willReturn($this->user(withFactor: true));
        $this->encryptor->method('decrypt')->willThrowException(SecretDecryptionFailed::forSecret());

        $this->expectException(AccountException::class);
        ($this->confirm())($this->id(), self::PASSWORD, '123456');
    }

    public function testAFreshCodeIsAcceptedAndItsStepIsSpent(): void
    {
        $user = $this->user(withFactor: true);
        $users = $this->createMock(UserRepository::class);
        $users->method('lockById')->willReturn($user);
        $users->expects(self::once())->method('advanceTotpTimestep')->with($user->id(), 57_000_000)->willReturn(true);
        $this->encryptor->method('decrypt')->willReturn('SECRET');
        $this->totp->method('verify')->willReturnCallback(
            static fn (string $secret, string $code): ?int => 'SECRET' === $secret && '123456' === $code ? 57_000_000 : null,
        );

        ($this->confirm(users: $users))($user->id(), self::PASSWORD, '123456');
    }

    private function confirm(?UserRepository $users = null, ?Totp $totp = null): ConfirmIdentityService
    {
        $em = self::createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn(self::createStub(Connection::class));

        return new ConfirmIdentityService($users ?? $this->users, $this->hasher, $totp ?? $this->totp, $this->encryptor, $em);
    }

    private function user(bool $withFactor): User
    {
        $user = new User('person', 'hash-of-'.self::PASSWORD, new DateTimeImmutable());

        if ($withFactor) {
            $user->beginTotpEnrollment('ciphertext');
            $user->confirmTotpEnrollment();
        }

        return $user;
    }

    private function id(): UuidV7
    {
        return Uuid::v7();
    }
}
