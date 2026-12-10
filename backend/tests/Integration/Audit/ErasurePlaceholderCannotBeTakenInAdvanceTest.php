<?php

declare(strict_types=1);

namespace App\Tests\Integration\Audit;

use App\Account\Domain\User;
use App\Account\Domain\UserStatus;
use App\Audit\Application\Service\ErasePersonalDataService;
use App\Shared\Domain\Clock;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Erasure replaces the username with a placeholder derived from the account id, and usernames are
 * unique. A placeholder that is an ordinary username can be registered in advance by anyone who
 * can create an account and knows the victim's id, and the victim's erasure then fails on the
 * unique constraint and rolls back: the right to erasure blocked by a stranger.
 */
#[CoversClass(ErasePersonalDataService::class)]
final class ErasurePlaceholderCannotBeTakenInAdvanceTest extends KernelTestCase
{
    public function testAUsernameNamedLikeThePlaceholderDoesNotBlockTheErasure(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $now = $container->get(Clock::class)->now();

        $victim = new User('victim-'.bin2hex(random_bytes(5)), 'not-a-real-hash', $now);
        $squatter = new User('erased-'.$victim->id()->toRfc4122(), 'not-a-real-hash', $now);
        $em->persist($victim);
        $em->persist($squatter);
        $em->flush();
        $em->clear();

        $result = ($container->get(ErasePersonalDataService::class))($victim->id());

        self::assertTrue($result['erased']);
        $em->clear();
        self::assertSame(UserStatus::Anonymised, $em->find(User::class, $victim->id())?->status());
    }
}
