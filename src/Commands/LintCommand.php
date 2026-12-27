<?php

declare(strict_types=1);

namespace MarkupCarve\LaravelCarve\Commands;

use Illuminate\Console\Command;
use InvalidArgumentException;
use MarkupCarve\LaravelCarve\Service\CarveManager;
use MarkupCarve\LaravelCarve\Service\LintRules;
use MarkupCarve\LaravelCarve\Service\SourcePositions;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Finder\Finder;

class LintCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'carve:lint
        {paths* : Files or directories (directories are searched for *.crv)}
        {--include-root= : Also lint the files that include directives pull in from below this root}
        {--rule=* : Turn a rule on (heading-marker-mixed) or set its state (plus-attach=off), over carve.lint.rules}';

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

        $rules = $this->rules();
        if ($rules === null) {
            return self::FAILURE;
        }

        foreach ($files as $file) {
            $source = @file_get_contents($file);
            if ($source === false) {
                $missing = true;
                $this->components->error("File [{$file}] is not readable.");

                continue;
            }
            $positions = [];
            $path = $includeRoot === null ? $file : ((string)realpath($file) ?: $file);
            foreach ($carve->lint($source, $includeRoot, $includeRoot === null ? null : $path, $rules) as $warning) {
                $location = $warning->file ?? $path;
                if ($includeRoot !== null && $warning->file !== null) {
                    $location = rtrim($includeRoot, '/') . '/' . $warning->file;
                }
                $positions[$location] ??= new SourcePositions(
                    $this->includedSource($warning->file, $includeRoot) ?? $source,
                );
                ['line' => $line, 'column' => $column] = $positions[$location]->at($warning->range->startOffset ?? 0);
                // A file that is both linted and included by another one would report twice.
                $rows["{$location}:{$line}:{$column}\0{$warning->code->value}\0{$warning->message}"] =
                    [
                        OutputFormatter::escape("{$location}:{$line}:{$column}"),
                        $warning->code->value,
                        OutputFormatter::escape($warning->message),
                    ];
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

    private function includedSource(?string $file, ?string $includeRoot): ?string
    {
        if ($file === null || $includeRoot === null) {
            return null;
        }
        $candidate = realpath($includeRoot . '/' . $file);
        if ($candidate === false || !is_file($candidate) || !str_starts_with($candidate, rtrim($includeRoot, '/') . '/')) {
            return null;
        }
        $source = file_get_contents($candidate);

        return $source === false ? null : $source;
    }

    /**
     * The `--rule` options as a rule map, or null after reporting an unknown rule or state.
     *
     * @return array<string, string>|null
     */
    private function rules(): ?array
    {
        $rules = [];
        foreach ((array)$this->option('rule') as $option) {
            [$id, $state] = array_pad(explode('=', (string)$option, 2), 2, 'on');
            try {
                LintRules::from([$id => $state]);
            } catch (InvalidArgumentException $e) {
                $this->components->error($e->getMessage());

                return null;
            }
            $rules[$id] = $state;
        }

        return $rules;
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
