# Laravel Carve 0.2

Laravel integration for Carve 0.2 and the published carve-php 0.2.0 engine.

## Install

Run `composer require markup-carve/laravel-carve:^0.2`. PHP 8.2, the DOM extension, and Laravel 12 or 13 are required.

## Use

The facade and Blade integration render Carve 0.2 source as HTML. Raw HTML is disabled by default. Named profiles, file-backed includes, validation, formatting, lint, HTML import, casts (Carve source and Tiptap JSON columns), and caching remain available.

The text, Markdown, and ANSI output methods use the writers the engine registers. `Carve::fromMarkdown()` imports GitHub Flavored Markdown, as in 0.1: tables, task lists, strikethrough and GitHub alerts (as admonitions) convert. `carve:convert` reads a `.md` file the same way. Pass `'markdown'` as the second argument (or `--from=markdown`) for strict CommonMark, which keeps a GFM table as escaped text. Markdown import needs `league/commonmark` 2.10.10 or newer; if your app does not have it, run `composer require league/commonmark`.

See the [0.2 migration guide](docs/guide/migration.md) for every changed call and setting, and the [documentation index](docs/README.md).
