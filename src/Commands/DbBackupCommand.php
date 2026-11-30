<?php

declare (strict_types = 1);

/**
 * Command: db:backup
 * Purpose: Full SQL backup of the current database into storage/backups/ (PDO only, no mysqldump needed). Each table's
 *   row count is verified; the command fails loudly if the file is not complete.
 * Usage: php rhapsody db:backup [--label=before-upgrade] [--dir=path]
 */

namespace Rhapsody\Core\Commands;

use Rhapsody\Core\Services\DatabaseBackup;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class DbBackupCommand extends Command
{
    public function __construct(
        private readonly DatabaseBackup $backup,
        private readonly string $basePath,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('db:backup')
            ->setDescription('Writes a verified SQL backup of the whole database to storage/backups')
            ->addOption('label', null, InputOption::VALUE_REQUIRED, 'Word added to the file name', 'manual')
            ->addOption('dir', null, InputOption::VALUE_REQUIRED, 'Backup folder (default: storage/backups)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        ini_set('memory_limit', '1G');
        set_time_limit(0);

        $dirOption = $input->getOption('dir');
        $dir       = is_string($dirOption) && $dirOption !== ''
            ? $dirOption
            : $this->basePath . '/storage/backups';
        $labelOption = $input->getOption('label');
        $label       = is_string($labelOption) ? $labelOption : 'manual';

        try {
            $r = $this->backup->run($dir, $label);
        } catch (\Throwable $e) {
            $output->writeln('<error>Backup FAILED: ' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        }

        $output->writeln(sprintf(
            '<info>Backup OK</info>  %d tables, %s rows, %.1f MB',
            $r['tables'],
            number_format($r['rows']),
            $r['bytes'] / 1048576
        ));
        $output->writeln('  ' . $r['path']);
        $output->writeln("  Restore: mysql -u root -p {$r['database']} < \"{$r['path']}\"");

        return Command::SUCCESS;
    }
}
