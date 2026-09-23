<?php

declare(strict_types=1);

namespace App\Platform\Infrastructure\Console;

use App\Platform\Application\Service\MarkDatabaseDisposableService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Declare that the data in this database may be destroyed (ADR-0045).
 *
 * The one place the mark is written, and it is a command rather than an automatic step on
 * purpose: somebody has to say it about a specific database, and that sentence is what the
 * guards afterwards rely on.
 */
#[AsCommand(
    name: 'app:database:mark-disposable',
    description: 'Declare that this database holds throwaway data that fixtures and e2e tests may destroy',
)]
final class MarkDatabaseDisposableCommand extends Command
{
    public function __construct(private readonly MarkDatabaseDisposableService $mark)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption(
            'note',
            null,
            InputOption::VALUE_REQUIRED,
            'Who marked it and why — read by whoever finds this row later',
            'Local development stack',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $note = $input->getOption('note');

        ($this->mark)(\is_string($note) ? $note : 'Local development stack');

        $io->success('This database is marked as disposable. Fixtures, db-reset and the e2e suite will run against it.');
        $io->warning('Never run this against a database whose contents matter.');

        return Command::SUCCESS;
    }
}
