# Lint rules

`carve:lint`, `Carve::lint()`, `ValidCarve::lint()` and the Tiptap `lint()` methods run the carve-php rule catalog. Some rules are off unless you turn them on, such as the Djot migration rules and the eight style rules that carve-php 0.2.3 turned off: `block-opener-overindented`, `fence-closer-indented`, `figure-group-single-panel`, `heading-marker-mixed`, `list-item-block-overindented`, `plus-attach`, `slash-emphasis-across-lines` and `table-column-arity`. Any rule can be turned off.

carve-php 0.2.4 adds `markdown-table-separator-row`, which is on by default. It reports the `|---|---|` row of a pasted Markdown table, so `ValidCarve` with `lint()` or `strict()` refuses such text. Set the rule to `'off'` to accept it.

## Configuration

`carve.lint.rules` maps rule ids to `'on'` or `'off'` (`true`, `false` and `RuleState` cases work too). It applies to every lint entry point:

```php
// config/carve.php
'lint' => [
    'rules' => [
        'heading-marker-mixed' => 'on',
        'table-column-arity' => 'on',
        'bare-html-tag' => 'off',
    ],
],
```

The `platform-mention-token` and `platform-issue-reference` rules check GitHub-style mentions and issue references. Turning one of them on selects the GitHub platform for the run; the other stays off unless it is turned on as well.

An unknown rule id or state throws an `InvalidArgumentException` when the Carve manager is built, so a typo does not silently lint with the defaults.

## Per call

Each entry point takes its own map, applied over `carve.lint.rules`:

::: code-group

```php [Service]
use MarkupCarve\LaravelCarve\Facades\Carve;

$findings = Carve::lint($source, rules: ['heading-marker-mixed' => 'on']);
```

```php [Validation]
use MarkupCarve\LaravelCarve\Rules\ValidCarve;

'body' => [ValidCarve::preset('comment')->lint(rules: ['plus-attach' => 'on'])],
```

```php [Tiptap]
$findings = $post->body->lint(['plus-attach' => 'on']);
$findings = app(TiptapConverter::class)->lint($json, rules: ['plus-attach' => 'on']);
```

```sh [Artisan]
# A bare id turns the rule on; id=off turns it off.
php artisan carve:lint resources/docs --rule=heading-marker-mixed --rule=bare-html-tag=off
```

:::

The rule ids and their default states are in the [Carve lint rule catalog](https://github.com/markup-carve/carve/blob/main/spec/0.2/data/lint-rules.json).
