<?php
namespace Rhapsody\Core\Commands;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class RouteClearCommand extends Command
{
    public function __construct(protected string $basePath)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('route:clear')->setDescription('Remove the route cache file.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // Resolve against the application root. This used to use
        // dirname(__DIR__, 2), which inside vendor/ points at the package
        // itself, so the real cache file was never removed.
        $cachePath = $this->basePath . '/storage/cache/routes/routes.php';

        if (file_exists($cachePath)) {
            unlink($cachePath);
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($cachePath, true);
            }
            $output->writeln('<info>Route cache cleared!</info>');
        } else {
            $output->writeln('<comment>Route cache was already empty.</comment>');
        }

        return Command::SUCCESS;
    }
}
