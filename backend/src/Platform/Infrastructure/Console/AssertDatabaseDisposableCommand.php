<?php

declare(strict_types=1);

namespace App\Platform\Infrastructure\Console;

use App\Platform\Application\Service\CheckDisposableDatabaseService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Exit 0 only if this database may be destroyed (ADR-0033).
 *
 * The gate every destructive target in the Makefile passes through before it drops, purges or
 * reseeds anything. A command rather than a check inside each target, so that "am I allowed to
 * wipe this?" is asked the same way everywhere and answered by the database itself.
 */
#[AsCommand(
    name: 'app:database:assert-disposable',
    description: 'Fail unless this database is marked as disposable',
)]
final class AssertDatabaseDisposableCommand extends Command
{
    public function __construct(private readonly CheckDisposableDatabaseService $check)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (($this->check)()['disposable']) {
            return Command::SUCCESS;
        }

        $io->error('This database is NOT marked as disposable — refusing to destroy data.');
        $io->text([
            'Every destructive step (fixtures, db-reset, the e2e suite) requires the mark, and',
            'the mark lives in the database rather than in the environment: a development',
            'container pointed at a production DATABASE_URL would otherwise look disposable.',
            '',
            'If this really is a throwaway database:',
            '    make db-mark-disposable',
            '',
            'If it is not, check DATABASE_URL before doing anything else.',
        ]);

        return Command::FAILURE;
    }
}
