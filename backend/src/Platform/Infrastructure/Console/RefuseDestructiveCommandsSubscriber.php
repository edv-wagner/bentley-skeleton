<?php

declare(strict_types=1);

namespace App\Platform\Infrastructure\Console;

use App\Platform\Application\DisposableDatabaseMarker;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Stops the commands that destroy data before they start, unless the database says they may
 * (ADR-0045).
 *
 * **Why this is a listener and not a check inside the fixtures.** `doctrine:fixtures:load`
 * purges every table *before* it calls `AppFixtures::load()` — `ORMExecutor` purges, then
 * loads. A guard inside the fixture class therefore runs when the data is already gone. The
 * only place early enough is before the command executes at all, which is what
 * `ConsoleEvents::COMMAND` is.
 *
 * It applies in every environment, including production, and that is the point: the case this
 * exists for is a development container whose `DATABASE_URL` points somewhere it should not,
 * where `APP_ENV` is `dev` and everything except the database itself says "go ahead".
 *
 * Dropping a real database stays possible — with `psql`, deliberately, by somebody who means
 * it. What is no longer possible is doing it as a side effect of a test run.
 */
#[AsEventListener(event: ConsoleEvents::COMMAND)]
final readonly class RefuseDestructiveCommandsSubscriber
{
    /**
     * Commands that destroy data, and what each of them destroys.
     *
     * Migrations are deliberately absent: they run against production by design, they are the
     * one destructive-looking thing that is a normal deployment step, and guarding them would
     * mean the guard gets switched off.
     *
     * @var array<string, string>
     */
    private const array DESTRUCTIVE = [
        'doctrine:fixtures:load' => 'purges every table, then writes demo accounts with a published password',
        'doctrine:database:drop' => 'deletes the database',
        'doctrine:schema:drop' => 'deletes every table',
        'doctrine:schema:update' => 'rewrites the schema in place, dropping whatever the mapping no longer names',
    ];

    public function __construct(
        private DisposableDatabaseMarker $marker,
    ) {
    }

    public function __invoke(ConsoleCommandEvent $event): void
    {
        $name = $event->getCommand()?->getName();

        if (null === $name || !isset(self::DESTRUCTIVE[$name]) || $this->marker->isMarked()) {
            return;
        }

        $io = new SymfonyStyle($event->getInput(), $event->getOutput());

        $io->error(\sprintf('Refusing to run %s: this database is not marked as disposable.', $name));
        $io->text([
            \sprintf('That command %s.', self::DESTRUCTIVE[$name]),
            '',
            'The mark lives in the database, not in the environment, so that a container',
            'pointed at the wrong DATABASE_URL is refused exactly like production would be.',
            '',
            'If this database really is a throwaway one:',
            '    make db-mark-disposable',
            '',
            'If it is not, check DATABASE_URL before doing anything else.',
        ]);

        // Disabling is what stops it: the command never executes, and the console exits
        // non-zero, so a Makefile target or a CI job stops here rather than carrying on.
        $event->disableCommand();
    }
}
