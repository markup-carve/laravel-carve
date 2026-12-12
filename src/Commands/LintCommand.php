<?php

declare(strict_types=1);

namespace MarkupCarve\LaravelCarve\Commands;

use Illuminate\Console\Command;
use MarkupCarve\LaravelCarve\Service\CarveManager;
use Symfony\Component\Finder\Finder;

class LintCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'carve:lint
        {paths* : Files or directories (directories are searched for *.crv)}
        {--include-root= : Also lint the files that include directives pull in from below this root}';

    /**
     * @var string
     */
    protected $description = 'Report Carve constructs that probably do not mean what the author intended';

    public function handle(CarveManager $carve): int
    {
        $rows = [];
        $missing = false;
        $files = $this->files($missing);
        $includeRoot = $this->option('include-root');
        $includeRoot = is_string($includeRoot) && $includeRoot !== '' ? $includeRoot : null;
        if ($includeRoot !== null) {
            $resolved = realpath($includeRoot);
            if ($resolved === false || !is_dir($resolved)) {
                $this->components->error("Include root [{$includeRoot}] is not a directory.");

                return self::FAILURE;
            }
            $includeRoot = $resolved;
        }

        foreach ($files as $file) {
            $source = @file_get_contents($file);
            if ($source === false) {
                $missing = true;
                $this->components->error("File [{$file}] is not readable.");

                continue;
            }
            $path = $includeRoot === null ? $file : ((string)realpath($file) ?: $file);
            foreach ($carve->lint($source, $includeRoot, $includeRoot === null ? null : $path) as $warning) {
                $location = $warning->file ?? $path;
                if ($includeRoot !== null && $warning->file !== null) {
                    $location = $includeRoot . '/' . $warning->file;
                }
                $warningSource = $source;
                if ($includeRoot !== null && $warning->file !== null) {
                    $candidate = realpath($includeRoot . '/' . $warning->file);
                    if (
                        $candidate !== false && is_file($candidate)
                        && str_starts_with($candidate, $includeRoot . '/')
                    ) {
                        $included = file_get_contents($candidate);
                        if ($included !== false) {
                            $warningSource = $included;
                        }
                    }
                }
                $before = substr($warningSource, 0, max(0, $warning->range === null ? 0 : $warning->range->startOffset));
                $line = substr_count($before, "\n") + 1;
                $lastBreak = strrpos($before, "\n");
                $column = strlen($before) - ($lastBreak === false ? -1 : $lastBreak);
                // A file that is both linted and included by another one would report twice.
                $rows["{$location}:{$line}:{$column}\0{$warning->code->value}\0{$warning->message}"] =
                    ["{$location}:{$line}:{$column}", $warning->code->value, $warning->message];
            }
        }

        if ($rows === []) {
            $this->components->info('No Carve problems found.');

            return $missing ? self::FAILURE : self::SUCCESS;
        }

        $rows = array_values($rows);
        $this->table(['Location', 'Rule', 'Message'], $rows);
        $this->components->error(sprintf('%d Carve problem(s) found.', count($rows)));

        return self::FAILURE;
    }

    /**
     * @return list<string>
     */
    private function files(bool &$missing): array
    {
        $files = [];

        foreach ((array)$this->argument('paths') as $path) {
            if (is_dir($path)) {
                foreach (Finder::create()->files()->in($path)->name('*.crv')->sortByName() as $file) {
                    $files[] = $file->getPathname();
                }
            } elseif (is_file($path)) {
                $files[] = $path;
            } else {
                $missing = true;
                $this->components->warn("Skipping [{$path}]: not found.");
            }
        }

        return array_values(array_unique($files));
    }
}
