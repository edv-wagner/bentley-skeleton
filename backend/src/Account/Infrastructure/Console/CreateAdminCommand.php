<?php

declare(strict_types=1);

namespace App\Account\Infrastructure\Console;

use App\Account\Application\Service\BootstrapAdministratorService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The way into a freshly deployed production instance.
 *
 * Run once by `bin/install prod --admin <name>`; harmless afterwards, because the service
 * refuses as soon as any account holds ROLE_SUPER_ADMIN. That is what lets the installer call
 * it on every deploy without a conditional.
 *
 * The temporary password is printed exactly once and never stored in the clear. If it is
 * lost before it is used, the remedy is to delete the account in the database and run this
 * again — there is deliberately no "show me the password" anywhere.
 */
#[AsCommand(
    name: 'app:account:create-admin',
    description: 'Create the first administrator account, if the installation has none',
)]
final class CreateAdminCommand extends Command
{
    public function __construct(private readonly BootstrapAdministratorService $bootstrap)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption(
            'username',
            null,
            InputOption::VALUE_REQUIRED,
            'The username for the administrator account',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $username = $input->getOption('username');

        if (!\is_string($username) || '' === trim($username)) {
            $io->error('--username is required.');

            return Command::INVALID;
        }

        $created = ($this->bootstrap)(trim($username));

        if (null === $created) {
            $io->note('An administrator already exists — nothing to do.');

            return Command::SUCCESS;
        }

        $io->success(\sprintf('Created the administrator "%s".', $created->username));
        $io->writeln(' Temporary password: <options=bold>'.$created->temporaryPassword.'</>');
        $io->warning('Shown once. Sign in with it and change it immediately.');

        return Command::SUCCESS;
    }
}
