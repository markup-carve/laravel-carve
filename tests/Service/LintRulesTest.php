<?php

declare(strict_types=1);

namespace MarkupCarve\LaravelCarve\Tests\Service;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use MarkupCarve\Carve\Option\RuleState;
use MarkupCarve\LaravelCarve\Facades\Carve;
use MarkupCarve\LaravelCarve\Rules\ValidCarve;
use MarkupCarve\LaravelCarve\Service\CarveManager;
use MarkupCarve\LaravelCarve\Service\LintRules;
use MarkupCarve\LaravelCarve\Tests\TestCase;
use MarkupCarve\LaravelCarve\Tiptap\CarveDocument;
use MarkupCarve\LaravelCarve\Tiptap\TiptapConverter;
use PHPUnit\Framework\Attributes\DataProvider;

class LintRulesTest extends TestCase
{
    /**
     * `heading-marker-mixed` is a style rule: off unless a host turns it on (carve-php 0.2.3).
     *
     * @var string
     */
    private const MIXED = "= A\n\n## B\n";

    public function testStatesAreReadFromStringsBooleansAndEnumCases(): void
    {
        $rules = LintRules::from([
            'heading-marker-mixed' => 'on',
            'plus-attach' => true,
            'bare-html-tag' => 'off',
            'table-column-arity' => false,
            'fence-closer-indented' => RuleState::On,
        ]);

        self::assertSame([
            'heading-marker-mixed' => RuleState::On,
            'plus-attach' => RuleState::On,
            'bare-html-tag' => RuleState::Off,
            'table-column-arity' => RuleState::Off,
            'fence-closer-indented' => RuleState::On,
        ], $rules->byId);
        self::assertSame([], LintRules::from(null)->byId);
        self::assertSame([], LintRules::from([])->byId);
    }

    public function testOverridesTakePrecedence(): void
    {
        $rules = LintRules::from(['heading-marker-mixed' => 'on', 'bare-html-tag' => 'off'])
            ->with(LintRules::from(['heading-marker-mixed' => 'off']));

        self::assertSame(['heading-marker-mixed' => RuleState::Off, 'bare-html-tag' => RuleState::Off], $rules->byId);
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function invalid(): array
    {
        return [
            'unknown rule' => [['heading-mixed' => 'on'], 'Carve lint rule "heading-mixed" is not known.'],
            'list instead of map' => [['heading-marker-mixed'], 'Carve lint rule "0" is not known.'],
            'unknown state' => [['heading-marker-mixed' => 'warn'], 'Carve lint rule "heading-marker-mixed" must be "on" or "off".'],
            'integer state' => [['heading-marker-mixed' => 1], 'Carve lint rule "heading-marker-mixed" must be "on" or "off".'],
            'not a map' => ['heading-marker-mixed', 'Carve lint rules must map rule ids to "on" or "off".'],
        ];
    }

    #[DataProvider('invalid')]
    public function testInvalidSettingsAreRefused(mixed $value, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        LintRules::from($value);
    }

    public function testConfiguredRulesReachEveryLintEntryPoint(): void
    {
        self::assertSame([], $this->codes(Carve::lint(self::MIXED)));
        $json = app(TiptapConverter::class)->fromCarve("= A\n\n=== B\n");
        self::assertSame(['heading-level-skip'], $this->codes(app(TiptapConverter::class)->lint($json)));

        $this->configure(['heading-marker-mixed' => 'on', 'heading-level-skip' => 'off']);

        self::assertSame(['heading-marker-mixed'], $this->codes(Carve::lint(self::MIXED . "\n==== C\n")));
        self::assertSame([], $this->codes(Carve::lint(self::MIXED, null, null, ['heading-marker-mixed' => 'off'])));
        self::assertSame([], $this->codes(Carve::lint(self::MIXED, rules: ['heading-marker-mixed' => 'off'])));
        self::assertSame([], $this->codes(app(TiptapConverter::class)->lint($json)));
        self::assertSame(['heading-level-skip'], $this->codes(app(TiptapConverter::class)->lint($json, rules: ['heading-level-skip' => 'on'])));
        self::assertSame(['heading-level-skip'], $this->codes(CarveDocument::from($json)->lint(['heading-level-skip' => 'on'])));
        self::assertFalse(Validator::make(['body' => self::MIXED], ['body' => [(new ValidCarve())->lint()]])->passes());
    }

    public function testAPlatformRuleTurnedOnSelectsThePlatform(): void
    {
        $source = "Ask @octocat about #123.\n";
        self::assertSame([], $this->codes(Carve::lint($source)));
        self::assertSame(['platform-mention-token'], $this->codes(Carve::lint($source, rules: ['platform-mention-token' => 'on'])));
        self::assertSame(
            ['platform-mention-token', 'platform-issue-reference'],
            $this->codes(Carve::lint($source, rules: ['platform-mention-token' => 'on', 'platform-issue-reference' => 'on'])),
        );
        self::assertSame([], $this->codes(Carve::lint($source, rules: ['platform-mention-token' => 'off'])));
    }

    public function testValidationRuleTakesItsOwnRules(): void
    {
        self::assertTrue(Validator::make(['body' => self::MIXED], ['body' => [(new ValidCarve())->lint()]])->passes());

        $rule = (new ValidCarve())->lint(rules: ['heading-marker-mixed' => 'on']);
        $validator = Validator::make(['body' => self::MIXED], ['body' => [$rule]]);

        self::assertFalse($validator->passes());
        self::assertStringContainsString('mixes the two heading markers', (string)$validator->errors()->first('body'));
    }

    public function testValidationRuleRefusesAnUnknownRuleWhenBuilt(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new ValidCarve())->lint(rules: ['no-such-rule' => 'on']);
    }

    public function testLintCommandTakesRuleOptions(): void
    {
        $dir = sys_get_temp_dir() . '/carve-lint-rules-' . bin2hex(random_bytes(6));
        mkdir($dir);
        file_put_contents($dir . '/doc.crv', self::MIXED);
        try {
            self::assertSame(0, Artisan::call('carve:lint', ['paths' => [$dir]]));
            self::assertSame(1, Artisan::call('carve:lint', ['paths' => [$dir], '--rule' => ['heading-marker-mixed']]));
            self::assertStringContainsString('heading-marker-mixed', Artisan::output());

            $this->configure(['heading-marker-mixed' => 'on']);
            self::assertSame(1, Artisan::call('carve:lint', ['paths' => [$dir]]));
            self::assertSame(0, Artisan::call('carve:lint', ['paths' => [$dir], '--rule' => ['heading-marker-mixed=off']]));

            self::assertSame(1, Artisan::call('carve:lint', ['paths' => [$dir], '--rule' => ['heading-marker-mixed=warn']]));
            self::assertStringContainsString('must be "on" or "off"', Artisan::output());
            $repeated = ['heading-marker-mixed=warn', 'heading-marker-mixed=off'];
            self::assertSame(1, Artisan::call('carve:lint', ['paths' => [$dir], '--rule' => $repeated]));
            self::assertStringContainsString('must be "on" or "off"', Artisan::output());
            self::assertSame(1, Artisan::call('carve:lint', ['paths' => [$dir], '--rule' => ['no-such-rule']]));
            self::assertStringContainsString('"no-such-rule" is not known', Artisan::output());
        } finally {
            foreach (glob($dir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
    }

    public function testAnInvalidConfigurationFailsWhenTheManagerIsBuilt(): void
    {
        $this->configure(['heading-marker-mixed' => 'yes']);

        $this->expectException(InvalidArgumentException::class);
        app(CarveManager::class);
    }

    /**
     * @param array<string, string> $rules
     */
    private function configure(array $rules): void
    {
        config()->set('carve.lint.rules', $rules);
        app()->forgetInstance(CarveManager::class);
        app()->forgetInstance(TiptapConverter::class);
        Carve::clearResolvedInstances();
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $findings
     *
     * @return array<string>
     */
    private function codes(array $findings): array
    {
        return array_map(static fn ($finding): string => $finding->code->value, $findings);
    }
}
