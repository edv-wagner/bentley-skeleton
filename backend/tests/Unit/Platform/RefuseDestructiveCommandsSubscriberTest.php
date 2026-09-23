<?php

declare(strict_types=1);

namespace App\Tests\Unit\Platform;

use App\Platform\Infrastructure\Console\RefuseDestructiveCommandsSubscriber;
use App\Tests\Functional\Platform\Double\FakeDisposableDatabaseMarker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * The guard that arrives in time.
 *
 * Doctrine purges every table BEFORE it calls a fixture class, so a check inside the fixtures
 * runs after the damage. This listener is what stops the command from starting — which makes
 * these assertions the ones standing between a mistyped DATABASE_URL and a wiped database
 * (ADR-0045).
 */
final class RefuseDestructiveCommandsSubscriberTest extends TestCase
{
    #[DataProvider('destructiveCommands')]
    public function testItDisablesADestructiveCommandOnAnUnmarkedDatabase(string $command): void
    {
        $event = $this->eventFor($command);

        (new RefuseDestructiveCommandsSubscriber(new FakeDisposableDatabaseMarker(false)))($event);

        self::assertFalse($event->commandShouldRun(), \sprintf('%s must not run unmarked', $command));
    }

    #[DataProvider('destructiveCommands')]
    public function testItLetsTheSameCommandRunOnAMarkedDatabase(string $command): void
    {
        $event = $this->eventFor($command);

        (new RefuseDestructiveCommandsSubscriber(new FakeDisposableDatabaseMarker(true)))($event);

        self::assertTrue($event->commandShouldRun());
    }

    /** @return iterable<string, array{string}> */
    public static function destructiveCommands(): iterable
    {
        yield 'fixtures purge every table first' => ['doctrine:fixtures:load'];
        yield 'dropping the database' => ['doctrine:database:drop'];
        yield 'dropping every table' => ['doctrine:schema:drop'];
        yield 'rewriting the schema in place' => ['doctrine:schema:update'];
    }

    #[DataProvider('harmlessCommands')]
    public function testItLeavesEverythingElseAlone(string $command): void
    {
        $event = $this->eventFor($command);

        (new RefuseDestructiveCommandsSubscriber(new FakeDisposableDatabaseMarker(false)))($event);

        self::assertTrue($event->commandShouldRun(), \sprintf('%s is not destructive', $command));
    }

    /** @return iterable<string, array{string}> */
    public static function harmlessCommands(): iterable
    {
        // Migrations run against production by design. Guarding them would mean the guard
        // gets switched off, which is worse than not guarding them.
        yield 'migrations' => ['doctrine:migrations:migrate'];
        yield 'creating a database' => ['doctrine:database:create'];
        yield 'clearing the cache' => ['cache:clear'];
        yield 'marking the database' => ['app:database:mark-disposable'];
    }

    private function eventFor(string $name): ConsoleCommandEvent
    {
        return new ConsoleCommandEvent(new Command($name), new ArrayInput([]), new BufferedOutput());
    }
}
