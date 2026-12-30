# Authoring with Carve 0.2

The Laravel facade renders and validates Carve 0.2 source. `Carve::fromHtml()` and `Carve::fromMarkdown()` import through the Carve importer.

`fromMarkdown($source)` reads GitHub Flavored Markdown by default. Tables, task lists, and strikethrough convert; a `> [!TIP]` alert becomes a `::: tip` admonition. `carve:convert` reads a `.md` file the same way, or accepts `--from=gfm` explicitly.

`fromMarkdown($source, 'markdown')` and `--from=markdown` read strict CommonMark, which keeps a GFM table as escaped text. Markdown import needs `league/commonmark` 2.10.10 or newer; if your app does not have it, run `composer require league/commonmark`.

`carve:convert` prints a warning on the error output for each construct that Carve could not keep, such as a dropped `<script>` or the text after the language of a code fence. The exit code stays 0. In code, `Carve::importResult($source, ImportFormat::Html)` returns the engine's `ImportResult` with the converted `source` and its `diagnostics`; `fromHtml()` and `fromMarkdown()` return only the source. `ImportFormat` is `MarkupCarve\Carve\Option\ImportFormat`. `ImportFormat::Djot` needs `php-collective/djot` 0.1.37; carve-php does not support later versions yet.

Use the [migration guide](migration.md) to update existing source and settings. It links the 0.2 upgrade tool and explains SILENT source changes.
