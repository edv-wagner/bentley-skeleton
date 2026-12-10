<?php

declare(strict_types=1);

namespace App\Tests\Integration\Audit;

use App\Audit\Infrastructure\Auditor\AuditorFactory;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * The entity history is read by more people than the user table is, so a secret that is copied
 * into it is the same secret in a second, less guarded place.
 *
 * The ignore list used to name database columns (`password_hash`) while the auditor compares
 * Doctrine field names (`passwordHash`), so it matched nothing, and it did not name the TOTP
 * secret fields at all: a password change would write both hashes, old and new, into
 * `user_audit`.
 *
 * The test asks the configured auditor, for every audited entity and every mapped field, whether
 * it would record the field, so a new secret-bearing field on an audited entity that nobody added
 * to the list fails here too. (An end-to-end test of `user_audit` is not possible today: with the
 * history switched on, the library writes to `"user"_audit` and every User write fails. That is
 * ADR-0052's open point, and the reason the history stays off.)
 */
#[CoversClass(AuditorFactory::class)]
final class EntityHistoryDoesNotCopySecretsTest extends KernelTestCase
{
    /** Field names that carry a credential, a token or a ciphertext of one. */
    private const string SECRET_FIELD = '/hash|secret/i';

    public function testNoCredentialFieldOfAnAuditedEntityIsRecorded(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);

        /** @var list<class-string> $audited */
        $audited = $container->getParameter('app.audited_entities');

        $auditor = (new AuditorFactory($audited, $em, new EventDispatcher(), true))->create();
        $provider = $auditor->getProvider(DoctrineProvider::class);
        self::assertInstanceOf(DoctrineProvider::class, $provider);

        $recorded = [];
        $secretFieldsSeen = 0;

        foreach ($audited as $class) {
            foreach ($em->getClassMetadata($class)->getFieldNames() as $field) {
                if (1 !== preg_match(self::SECRET_FIELD, $field)) {
                    continue;
                }

                ++$secretFieldsSeen;

                if ($provider->isAuditedField($class, $field)) {
                    $recorded[] = $class.'::'.$field;
                }
            }
        }

        self::assertGreaterThan(0, $secretFieldsSeen, 'No secret-looking field was found, so this test proves nothing.');
        self::assertSame([], $recorded, 'These fields would be copied into the entity history.');
    }
}
