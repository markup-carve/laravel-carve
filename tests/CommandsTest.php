<?php

declare(strict_types=1);

namespace MarkupCarve\LaravelCarve\Tests;

use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\Artisan;
use MarkupCarve\Carve\Option\ImportFormat;
use MarkupCarve\LaravelCarve\Commands\ImportLosses;
use MarkupCarve\LaravelCarve\Service\CarveManager;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Output\StreamOutput;
use Symfony\Component\Process\Process;

class CommandsTest extends TestCase
{
    public function testRenderIncludesInEveryFormatAndWritesOutput(): void
    {
        $dir = sys_get_temp_dir() . '/carve-command-' . bin2hex(random_bytes(6));
        mkdir($dir);
        file_put_contents($dir . '/main.crv', "# Main\n\n{{ child.crv }}");
        file_put_contents($dir . '/child.crv', 'Included *text*');
        config()->set('carve.include_root', $dir);
        try {
            // C2-T-005: only HTML is registered until the writers in issue 5235 arrive.
            foreach (['html'] as $format) {
                self::assertSame(0, Artisan::call('carve:render', ['path' => $dir . '/main.crv', '--format' => $format]));
                self::assertStringContainsString('Included', Artisan::output());
                self::assertStringNotContainsString('{{ child.crv }}', Artisan::output());
            }
            self::assertSame(0, Artisan::call('carve:render', ['path' => $dir . '/main.crv', '--output' => $dir . '/out.html']));
            self::assertStringContainsString('<strong>text</strong>', (string)file_get_contents($dir . '/out.html'));
            self::assertSame(1, Artisan::call('carve:render', ['path' => $dir . '/main.crv', '--format' => 'pdf']));
            self::assertSame(1, Artisan::call('carve:render', ['path' => $dir . '/main.crv', '--output' => $dir . '/missing/out.html']));
        } finally {
            foreach (glob($dir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
    }

    public function testPendingRenderCommandWriters(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'carve-render-');
        self::assertNotFalse($file);
        file_put_contents($file, '*bold*');
        try {
            foreach (['text', 'markdown', 'ansi'] as $format) {
                self::assertSame(0, Artisan::call('carve:render', ['path' => $file, '--format' => $format]));
                self::assertStringContainsString('bold', Artisan::output());
            }
        } finally {
            unlink($file);
        }
    }

    public function testConvertAndLintHaveUsefulExitStatuses(): void
    {
        $dir = sys_get_temp_dir() . '/carve-lint-' . bin2hex(random_bytes(6));
        mkdir($dir);
        file_put_contents($dir . '/source.html', '<p><strong>bold</strong> and <em>italic</em></p>');
        file_put_contents($dir . '/bad.crv', '**bold**');
        try {
            // C2-T-003: HTML is the registered 0.2 importer.
            self::assertSame(0, Artisan::call('carve:convert', ['path' => $dir . '/source.html']));
            self::assertStringContainsString('*bold* and /italic/', Artisan::output());
            self::assertSame(1, Artisan::call('carve:lint', ['paths' => [$dir]]));
            self::assertStringContainsString('bad.crv:1:', Artisan::output());
            self::assertSame(1, Artisan::call('carve:lint', ['paths' => [$dir . '/missing']]));
            self::assertSame(1, Artisan::call('carve:convert', ['path' => $dir . '/missing']));
            self::assertSame(1, Artisan::call('carve:render', ['path' => $dir . '/missing']));
        } finally {
            foreach (glob($dir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
    }

    public function testPendingMarkdownConvertCommand(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'carve-import-');
        self::assertNotFalse($file);
        file_put_contents($file, "# Title\n");
        try {
            self::assertSame(0, Artisan::call('carve:convert', ['path' => $file, '--from' => 'markdown']));
            self::assertStringContainsString('= Title', Artisan::output());
        } finally {
            unlink($file);
        }
    }

    public function testConvertCommandReadsAMarkdownFileAsGitHubFlavored(): void
    {
        $dir = sys_get_temp_dir() . '/carve-import-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $file = $dir . '/table.md';
        file_put_contents($file, "| a | b |\n|---|--:|\n| 1 | 2 |\n");
        try {
            self::assertSame(0, Artisan::call('carve:convert', ['path' => $file]));
            self::assertStringContainsString("|= a |={>} b |\n| 1 | 2 |", Artisan::output());
        } finally {
            unlink($file);
            rmdir($dir);
        }
    }

    /**
     * @return array<string, array{string, string, string, string}>
     */
    public static function lossyInputs(): array
    {
        return [
            'html' => ['a.html', "<p>é</p>\n<p>a</p><script>x()</script>", "é\n\na\n", ":2:9: warning import-element-dropped Raw content dropped with rawHtml off\n"],
            'gfm' => ['a.md', "é\n\n> ```js title=\"x\"\n> a\n> ```\n", "é\n\n> ```js\n> a\n> ```\n", ":3:9: warning import-attribute-dropped Code fence info after the language dropped\n"],
        ];
    }

    #[DataProvider('lossyInputs')]
    public function testConvertPrintsTheLossesOfTheImportAsWarnings(string $name, string $content, string $converted, string $loss): void
    {
        $dir = sys_get_temp_dir() . '/carve-losses-' . bin2hex(random_bytes(6));
        mkdir($dir);
        $path = $dir . '/' . $name;
        file_put_contents($path, $content);
        try {
            self::assertSame([0, $converted, $path . $loss], $this->convert(['path' => $path]));

            self::assertSame(0, Artisan::call('carve:convert', ['path' => $path, '--output' => $dir . '/out.crv']));
            self::assertStringContainsString(rtrim($path . $loss), Artisan::output());
            self::assertSame($converted, file_get_contents($dir . '/out.crv'));
        } finally {
            foreach (glob($dir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
    }

    public function testConvertCountsTheLossesTheImportHeldBack(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'carve-import-');
        self::assertNotFalse($file);
        file_put_contents($file, '<p>a</p>' . str_repeat('<script>x</script>', 103));
        try {
            [$status, , $errors] = $this->convert(['path' => $file, '--from' => 'html']);
            self::assertSame(0, $status);
            self::assertStringEndsWith($file . ": 3 more not shown\n", $errors);
        } finally {
            unlink($file);
        }
    }

    public function testConvertKeepsTheLossesOutOfADocumentWrittenToABuffer(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'carve-import-');
        self::assertNotFalse($file);
        file_put_contents($file, '<p>a</p><script>x()</script>');
        try {
            self::assertSame(0, Artisan::call('carve:convert', ['path' => $file, '--from' => 'html']));
            self::assertSame("a\n", Artisan::output());
        } finally {
            unlink($file);
        }
    }

    public function testConvertPrintsOneLinePerLossForAFileNameWithALineBreak(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('Windows file names have no line breaks.');
        }
        $file = sys_get_temp_dir() . '/carve-' . bin2hex(random_bytes(6)) . "\nb.html";
        file_put_contents($file, '<script>x()</script>');
        try {
            [, , $errors] = $this->convert(['path' => $file]);
            self::assertStringContainsString('\\x0Ab.html:1:1: warning', $errors);
            self::assertSame(1, substr_count($errors, "\n"));
        } finally {
            unlink($file);
        }
    }

    public function testConvertIndexesNoLinesForAnImportWithoutLosses(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'carve-import-');
        self::assertNotFalse($file);
        file_put_contents($file, '<p>a</p>');
        try {
            // The first import loads the classes of the importer.
            Artisan::call('carve:convert', ['path' => $file, '--from' => 'html']);
            file_put_contents($file, str_repeat("\n", 1_000_000) . '<p>a</p>');
            $before = memory_get_usage();
            memory_reset_peak_usage();
            self::assertSame(0, Artisan::call('carve:convert', ['path' => $file, '--from' => 'html']));
            // The line index alone takes 16 MiB.
            self::assertLessThan(14 * 1024 * 1024, memory_get_peak_usage() - $before);
        } finally {
            unlink($file);
        }
    }

    public function testConvertIndexesNoLinesForAPositionedLoss(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'carve-import-');
        self::assertNotFalse($file);
        $loss = '<p>Hi</p><script>x</script>';
        file_put_contents($file, $loss);
        try {
            // The first import loads the classes of the importer.
            $this->convert(['path' => $file, '--from' => 'html']);
            file_put_contents($file, $loss . str_repeat("\n", 1_000_000) . $loss);
            $before = memory_get_usage();
            memory_reset_peak_usage();
            [$status, , $errors] = $this->convert(['path' => $file, '--from' => 'html']);
            // The line index alone takes 16 MiB.
            self::assertLessThan(14 * 1024 * 1024, memory_get_peak_usage() - $before);
            self::assertSame(0, $status);
            self::assertStringContainsString($file . ':1:10: warning', $errors);
            self::assertStringContainsString($file . ':1000001:10: warning', $errors);
        } finally {
            unlink($file);
        }
    }

    public function testConvertPlacesLossesAsTheEngineDoes(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'carve-import-');
        self::assertNotFalse($file);
        $loss = '<script>x</script>';
        file_put_contents($file, "\u{FEFF}<p>é</p>{$loss}{$loss}\r\n\n<p>😀\xFF</p>{$loss}\n{$loss}");
        try {
            [, , $errors] = $this->convert(['path' => $file, '--from' => 'html']);
            preg_match_all('/:(\d+:\d+): warning/', $errors, $matches);
            self::assertSame(['1:9', '1:27', '3:10', '4:1'], $matches[1]);
        } finally {
            unlink($file);
        }
    }

    public function testConvertCopiesNoLongLineToPlaceALoss(): void
    {
        $source = '<p>' . str_repeat('é', 2_000_000) . '</p><script>x</script>';
        $result = app(CarveManager::class)->importResult($source, ImportFormat::Html);
        $output = new BufferedOutput();
        $before = memory_get_usage();
        memory_reset_peak_usage();
        ImportLosses::write($output, $result, 'a.html', $source, true, false);

        self::assertLessThan(1024 * 1024, memory_get_peak_usage() - $before);
        self::assertStringStartsWith('a.html:1:2000008: warning', $output->fetch());
    }

    public function testConvertPlacesLossesUnderEverySubstituteCharacter(): void
    {
        // The long run puts the end of a counted piece inside a character.
        $source = '<p>ab' . str_repeat('😀', 50_000) . "\xFF\xE2\x82</p><script>x</script>";
        $result = app(CarveManager::class)->importResult($source, ImportFormat::Html);
        $previous = mb_substitute_character();
        try {
            foreach ([0x3F, 'none', 'long', 'entity'] as $character) {
                mb_substitute_character($character);
                $output = new BufferedOutput();
                ImportLosses::write($output, $result, 'a.html', $source, true, false);
                self::assertStringStartsWith('a.html:1:50012: warning', $output->fetch());
                self::assertSame($character, mb_substitute_character());
            }
        } finally {
            mb_substitute_character($previous);
        }
    }

    public function testConvertKeepsNoLinesOfManyDroppedConstructs(): void
    {
        $source = '';
        for ($i = 0; $i < 5_000; $i++) {
            $source .= "[r{$i}]: javascript:x\n\n";
        }
        $result = app(CarveManager::class)->importResult($source, ImportFormat::Gfm);
        $stream = tmpfile();
        self::assertNotFalse($stream);
        $before = memory_get_usage();
        memory_reset_peak_usage();
        ImportLosses::write(new StreamOutput($stream), $result, 'a.md', $source, false, false);

        // The lines together take more than 2 MiB.
        self::assertLessThan(1024 * 1024, memory_get_peak_usage() - $before);
        rewind($stream);
        $lines = explode("\n", rtrim((string)stream_get_contents($stream)));
        self::assertCount(5_000, $lines);
        self::assertSame('a.md:9999: warning markdown-definition Denied URL scheme in reference definition', $lines[4_999]);
    }

    public function testLossesReachAnErrorOutputWithALaravelStyle(): void
    {
        $source = '<p>a</p><script>x()</script>';
        $result = app(CarveManager::class)->importResult($source, ImportFormat::Html);
        $errors = new BufferedOutput();
        $output = new ConsoleOutput();
        // An OutputStyle reads an iterable twice, which a generator does not allow.
        $output->setErrorOutput(new OutputStyle(new ArrayInput([]), $errors));
        ImportLosses::write($output, $result, 'a.html', $source, true, true);

        self::assertSame("a.html:1:9: warning import-element-dropped Raw content dropped with rawHtml off\n", str_replace(PHP_EOL, "\n", $errors->fetch()));
    }

    public function testConvertPlacesLossesWithTheMbstringPolyfill(): void
    {
        // PHP drops a disabled function, so symfony/polyfill-mbstring defines it, as it does without the extension.
        $script = <<<'PHP'
            require $argv[1];
            $output = new Symfony\Component\Console\Output\BufferedOutput();
            foreach (["<p>a\xFF</p>", '<p>' . str_repeat('é', 40_000) . "\xFF\xE2\x82</p>"] as $html) {
                $source = $html . '<script>x</script>';
                $import = new MarkupCarve\Carve\Option\PhpImport(MarkupCarve\Carve\Option\ImportFormat::Html);
                $result = MarkupCarve\Carve\Carve::importDocument($source, host: $import);
                MarkupCarve\LaravelCarve\Commands\ImportLosses::write($output, $result, 'a.html', $source, true, false);
            }
            echo (new ReflectionFunction('mb_scrub'))->isInternal() ? 'native ' : 'polyfill ', $output->fetch();
            PHP;
        $command = [
            PHP_BINARY,
            '-d',
            'disable_functions=mb_substitute_character,mb_scrub,mb_convert_encoding',
            '-r',
            $script,
            dirname(__DIR__) . '/vendor/autoload.php',
        ];
        // No shell: escapeshellarg() drops the "é" under LC_CTYPE=C and changes quotes on Windows.
        $process = new Process($command);
        $status = $process->run();

        $printed = $process->getOutput() . $process->getErrorOutput();
        self::assertSame(0, $status, $printed);
        self::assertStringStartsWith('polyfill a.html:1:10: warning', $printed);
        self::assertStringContainsString("\na.html:1:40010: warning", $printed);
    }

    public function testConvertPrintsNoWarningForAnImportWithoutLosses(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'carve-import-');
        self::assertNotFalse($file);
        file_put_contents($file, "# T\n\n[a](b) <b>x</b>\n");
        try {
            self::assertSame([0, "= T\n\n[a](b) *x*\n", ''], $this->convert(['path' => $file, '--from' => 'gfm']));
        } finally {
            unlink($file);
        }
    }

    /**
     * @param array<string, string> $arguments
     *
     * @return array{int, string, string} The exit code, the standard output and the error output.
     */
    private function convert(array $arguments): array
    {
        $stream = fopen('php://memory', 'w+b');
        self::assertNotFalse($stream);
        $errors = new BufferedOutput();
        $output = new class ($stream) extends ConsoleOutput {
            /**
             * @var resource
             */
            private $stream;

            /**
             * @param resource $stream
             */
            public function __construct($stream)
            {
                parent::__construct();
                $this->stream = $stream;
            }

            protected function doWrite(string $message, bool $newline): void
            {
                fwrite($this->stream, $message . ($newline ? "\n" : ''));
            }
        };
        $output->setErrorOutput($errors);
        $status = Artisan::call('carve:convert', $arguments, $output);
        rewind($stream);

        return [$status, (string)stream_get_contents($stream), str_replace(PHP_EOL, "\n", $errors->fetch())];
    }

    public function testConvertCommandImportsGitHubFlavoredMarkdown(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'carve-import-');
        self::assertNotFalse($file);
        file_put_contents($file, "> [!NOTE]\n> Read this.\n");
        try {
            self::assertSame(0, Artisan::call('carve:convert', ['path' => $file, '--from' => 'gfm']));
            self::assertStringContainsString("::: note\nRead this.\n:::", Artisan::output());
        } finally {
            unlink($file);
        }
    }

    public function testLintChecksIncludedFilesBelowAnIncludeRoot(): void
    {
        $dir = sys_get_temp_dir() . '/carve-lint-include-' . bin2hex(random_bytes(6));
        mkdir($dir);
        file_put_contents($dir . '/main.crv', "# Main\n\n{{ child.crv }}\n");
        file_put_contents($dir . '/child.crv', "**bold**\n");
        try {
            // C2-N-085: lint reports a missing resolver for an unresolved include.
            self::assertSame(1, Artisan::call('carve:lint', ['paths' => [$dir . '/main.crv']]));
            self::assertStringContainsString('include-no-resolver', Artisan::output());
            self::assertSame(1, Artisan::call('carve:lint', ['paths' => [$dir . '/main.crv'], '--include-root' => $dir]));
            self::assertStringContainsString('child.crv:1:', Artisan::output());
            self::assertSame(1, Artisan::call('carve:lint', ['paths' => [$dir . '/main.crv'], '--include-root' => $dir . '/missing']));
            self::assertStringContainsString('is not a directory', Artisan::output());
            self::assertSame(1, Artisan::call('carve:lint', ['paths' => [$dir], '--include-root' => $dir]));
            self::assertStringContainsString('1 Carve problem(s) found.', Artisan::output());
        } finally {
            foreach (glob($dir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
    }

    public function testFormatPrintsChecksAndWritesWithAlignedTables(): void
    {
        $dir = sys_get_temp_dir() . '/carve-fmt-' . bin2hex(random_bytes(6));
        mkdir($dir);
        $table = "|= a |= bb |\n| ccc | d |\n";
        $aligned = "|= a  |= bb |\n| ccc | d   |\n";
        file_put_contents($dir . '/table.crv', $table);
        try {
            self::assertSame(0, Artisan::call('carve:fmt', ['paths' => [$dir . '/table.crv']]));
            self::assertSame($table, Artisan::output());
            self::assertSame(0, Artisan::call('carve:fmt', ['paths' => [$dir], '--check' => true]));
            self::assertSame(1, Artisan::call('carve:fmt', ['paths' => [$dir], '--check' => true, '--align-tables' => true]));
            self::assertStringContainsString('table.crv is not formatted', Artisan::output());
            self::assertSame($table, file_get_contents($dir . '/table.crv'));
            self::assertSame(0, Artisan::call('carve:fmt', ['paths' => [$dir], '--write' => true, '--align-tables' => true]));
            self::assertSame($aligned, file_get_contents($dir . '/table.crv'));
            self::assertSame(0, Artisan::call('carve:fmt', ['paths' => [$dir], '--check' => true, '--align-tables' => true]));
            self::assertSame(1, Artisan::call('carve:fmt', ['paths' => [$dir], '--check' => true, '--write' => true]));
            self::assertSame(1, Artisan::call('carve:fmt', ['paths' => [$dir . '/missing']]));
        } finally {
            foreach (glob($dir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
    }
}
