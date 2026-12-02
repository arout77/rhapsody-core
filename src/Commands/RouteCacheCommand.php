<?php
namespace Rhapsody\Core\Commands;

use Rhapsody\Core\Routing\Router;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class RouteCacheCommand extends Command
{
    public function __construct(protected string $basePath)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('route:cache')
            ->setDescription('Compile all application routes into a cached file for performance.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln('<comment>Caching routes...</comment>');

        // Start from a clean slate: bootstrap may already have registered
        // routes (live files, or a previous cache), and we must not cache
        // them twice.
        Router::clearRoutes();

        $routeFiles = [
            dirname(__DIR__) . '/routes.php',         // framework routes (login, docs, ...)
            $this->basePath . '/routes/web.php',
            $this->basePath . '/routes/api.php',
        ];

        foreach ($routeFiles as $file) {
            if (file_exists($file)) {
                require $file;
            }
        }

        $entries     = [];
        $uncacheable = [];

        foreach (Router::getRoutes() as $route) {
            if (! $route->isCacheable()) {
                $uncacheable[] = $route->getMethod() . ' ' . $route->getPath();
                continue;
            }
            $entries[] = $route->toCacheArray();
        }

        if ($uncacheable !== []) {
            $output->writeln('<error>Route cache aborted: these routes use closures or object callbacks.</error>');
            foreach ($uncacheable as $label) {
                $output->writeln('  - ' . $label);
            }
            $output->writeln('<comment>Move them into controllers ([Controller::class, \'method\']) and run route:cache again.</comment>');
            return Command::FAILURE;
        }

        $cacheDirectory = $this->basePath . '/storage/cache/routes';
        if (! is_dir($cacheDirectory) && ! mkdir($cacheDirectory, 0755, true) && ! is_dir($cacheDirectory)) {
            $output->writeln('<error>Could not create the route cache directory.</error>');
            return Command::FAILURE;
        }

        $cachePath = $cacheDirectory . '/routes.php';
        $tmpPath   = $cachePath . '.tmp';
        $content   = '<?php return ' . var_export(['version' => 1, 'routes' => $entries], true) . ';' . PHP_EOL;

        if (file_put_contents($tmpPath, $content) === false || ! rename($tmpPath, $cachePath)) {
            @unlink($tmpPath);
            $output->writeln('<error>Failed to write route cache file.</error>');
            return Command::FAILURE;
        }

        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($cachePath, true);
        }

        $output->writeln(sprintf('<info>Routes cached successfully! (%d routes)</info>', count($entries)));
        return Command::SUCCESS;
    }
}
