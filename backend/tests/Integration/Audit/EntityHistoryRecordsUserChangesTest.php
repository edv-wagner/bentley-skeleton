<?php

declare(strict_types=1);

namespace App\Tests\Integration\Audit;

use App\Account\Domain\User;
use App\Shared\Domain\Clock;
use DH\Auditor\Auditor;
use DH\Auditor\Provider\Doctrine\Configuration as DoctrineConfiguration;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * With the entity history switched on, a write to a `User` must succeed and leave a `user_audit` row.
 *
 * The auditor library names the history table by appending the suffix to the entity's table name,
 * and the user table is `"user"` with its quotes (a reserved word), so the insert it built was
 * `INSERT INTO "user"_audit`, a syntax error that failed every write to every account (ADR-0052's
 * open point). The history is off by default, which is why nobody saw it.
 *
 * End to end on purpose: the ignore-list test asks the configuration, and a configuration can be
 * right while the statement it produces is not.
 */
final class EntityHistoryRecordsUserChangesTest extends KernelTestCase
{
    private ?string $previous = null;

    protected function setUp(): void
    {
        $previous = $_ENV['AUDIT_ENTITY_HISTORY'] ?? null;
        $this->previous = \is_string($previous) ? $previous : null;
        $_ENV['AUDIT_ENTITY_HISTORY'] = $_SERVER['AUDIT_ENTITY_HISTORY'] = '1';
        self::bootKernel();
        // Constructing the auditor is what attaches its listeners (see AuditorInitializer).
        self::getContainer()->get(Auditor::class);
    }

    protected function tearDown(): void
    {
        if (null === $this->previous) {
            unset($_ENV['AUDIT_ENTITY_HISTORY'], $_SERVER['AUDIT_ENTITY_HISTORY']);
        } else {
            $_ENV['AUDIT_ENTITY_HISTORY'] = $_SERVER['AUDIT_ENTITY_HISTORY'] = $this->previous;
        }

        parent::tearDown();
    }

    public function testAPasswordChangeSucceedsAndLeavesAHistoryRowWithoutTheHash(): void
    {
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $connection = $container->get(Connection::class);
        $clock = $container->get(Clock::class);

        $user = new User(\sprintf('history-%s@audit.test', bin2hex(random_bytes(6))), 'old-hash-value', $clock->now());
        $em->persist($user);
        $em->flush();

        // A later instant, so the change is not the same second as the insert and the history has
        // a field it is allowed to record next to the hash it must not.
        $user->changePassword('new-hash-value', $clock->now()->modify('+1 hour'));
        $em->flush();

        $rows = $connection->fetchAllAssociative(
            'SELECT type, diffs FROM user_audit WHERE object_id = :id ORDER BY id',
            ['id' => $user->id()->toRfc4122()],
        );

        self::assertNotSame([], $rows, 'The write must leave history behind.');
        self::assertContains('update', array_column($rows, 'type'), json_encode($rows, \JSON_THROW_ON_ERROR));

        foreach ($rows as $row) {
            $diffs = $row['diffs'];
            self::assertIsString($diffs);
            self::assertStringNotContainsString('old-hash-value', $diffs);
            self::assertStringNotContainsString('new-hash-value', $diffs);
            self::assertStringNotContainsString('password_hash', $diffs);
            self::assertStringNotContainsString('passwordHash', $diffs);
        }
    }

    public function testEveryAuditedEntityHasItsHistoryTableAndTheInsertNamesItCorrectly(): void
    {
        $container = self::getContainer();
        $connection = $container->get(Connection::class);
        $provider = $container->get(Auditor::class)->getProvider(DoctrineProvider::class);
        self::assertInstanceOf(DoctrineProvider::class, $provider);
        $configuration = $provider->getConfiguration();
        self::assertInstanceOf(DoctrineConfiguration::class, $configuration);

        /** @var array<class-string, array{audit_table_name: string}> $entities */
        $entities = $configuration->getEntities();
        self::assertNotSame([], $entities);

        foreach ($entities as $class => $options) {
            $table = trim($options['audit_table_name'], '"`');

            $found = $connection->fetchOne('SELECT count(*) FROM information_schema.tables WHERE table_name = :t', ['t' => $table]);

            self::assertEquals(
                1,
                $found,
                \sprintf('%s is audited but its history table "%s" does not exist; add it to a migration.', $class, $table),
            );
        }
    }
}
