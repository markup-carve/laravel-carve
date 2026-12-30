# Laravel Carve 0.2 migration

Carve 0.2 uses the published carve-php 0.2 engine. Install with `composer require markup-carve/laravel-carve:^0.2`. The package needs PHP 8.2, DOM, and Laravel 11, 12, or 13.

## Source documents

Run the Carve 0.2 upgrade tool from carve-js main on each existing source document, then run its 0.2 lint and format checks. Review the HTML for every SILENT upgrade row. The [specification upgrade guide](https://github.com/markup-carve/carve/blob/main/spec/0.2/UPGRADING.md) explains changes in block interruption, lists, tables, inline spans, breaks, and raw HTML. This package has no tracked Carve source files.

For a new source, separate a heading after paragraph text with a blank line. Use native header cells in tables and braced alignment. A 0.2 example:

    = Overview

    A *strong* point.

    |= Name |= Value |
    | One | 1 |

## Rendering and profiles

The Laravel facade, Blade component, directives, casts, and static Carve views still call the named converter. The converter now wraps the public Carve static API. Direct callers construct it with an option array:

    $converter = new CarveConverter(options: [
        'profile' => 'article',
        'rawHtml' => false,
        'urlPolicy' => [],
        'mode' => 'static',
    ]);
    $html = $converter->toHtml($source);
    $tree = $converter->parse($source);

The parsed tree is a Carve Node. It is no longer a 0.1 Document. The adapter's options method returns the current Carve option map; setOption changes one option and invalidates its cache. CarveManager::extend passes the Laravel adapter to its callback. Use setOption or registerWriter there.

The config file uses snake case for settings and maps them to the Carve option names:

| Config key | Carve option | Default |
| --- | --- | --- |
| profile | profile | full |
| mode | mode | interactive |
| raw_html | rawHtml | false |
| url_policy | urlPolicy | empty policy |
| smart_typography | smartTypography | true |
| source_lines | sourceLines | false |
| sections | sections | true |
| heading_ids | headingIds | keep-case |
| heading_shift | headingShift | 0 |
| strict_losses | strictLosses | false; `true` throws `CarveRenderError` when a render drops or degrades content |
| symbols | symbols | empty map |
| labels | labels | empty map |
| social | social | unset |
| renderers | renderers | empty map |
| soft_break_mode | softBreak | newline |
| include_resolver | includes.resolver | unset |
| extensions | extensions | empty list |

When `table_of_contents` or `toc_placement` is configured, the adapter registers its standard renderer. A `renderers` entry for the same extension name overrides that default.

The 0.1 safe_mode, preset, on_disallowed, and xhtml keys have no direct 0.2 equivalent. Replace safe_mode with raw_html and url_policy, preset with profile, and review the other old settings against the 0.2 option table. The 0.1 `heading_level_shift` extension is the 0.2 render option `heading_shift` (`headingShift`, 0 to 5): with 1, `=` renders as `<h2>`, ids and links keep their values, and the level options of `table_of_contents`, `heading_permalinks` and `heading_numbers` name the shifted levels. The `heading_levels` extension name is refused. Carve validates option names and values. The default policy keeps raw HTML off and denies unsafe URL schemes. The trusted raw HTML helper enables only rawHtml; it does not loosen the URL policy.

## Includes and diagnostics

Set include_root to an existing absolute directory for file-backed includes. File methods pass FileResolver::forRoot with the file identity to Carve. String methods do not read local files unless the profile sets `include_resolver` to a callable or an invokable service class. It receives the engine include request and returns `['text' => $source, 'id' => $stableId]` or an error. One render reads at most 1,000 includes; further ones stay in the output as written, with a warning. A custom resolver takes priority over include_root for that profile and disables adapter caching because external content can change. The result includes Carve diagnostics in warnings and a dependency report for file-root includes. File-backed dependencies are rechecked before cached output is reused.

CarveManager::lint and the lint command call Carve::lint. Findings are Diagnostic objects with code, message, severity, channel, byte offsets, and file. Use code instead of the old rule property. The validation rule uses Carve profile losses and the 0.2 lint catalog.

## Formatting and import

CarveManager::format and the format command call Carve::format. HTML input import calls Carve::importDocument with from set to html. fromMarkdown calls it with from set to gfm, which is what the 0.1 Markdown importer read, or to markdown (strict CommonMark) when the second argument is `'markdown'`. The convert command reads a `.md` file as gfm; a 0.1 script that passes `--from=markdown` and relies on tables or alerts switches to `--from=gfm`.

## Output writers

The text, Markdown, and ANSI methods and render command formats remain public. They parse a Carve tree and call Carve::writeTo through a profile writer registry. The engine registers html, carve, markdown, plain text and ansi writers.

A host may provide an OutputWriter instance in a profile's writers list or call registerWriter on the adapter. Each writer receives a resolved Carve `Document` and a `?MarkupCarve\Carve\Options` value. The targets markdown, plain and ansi are reserved for the engine's own writers.

The text, Markdown, and ANSI writers follow the profile as the HTML render does: `comment` leaves an include directive as text in every format. They also use the profile's extensions, and the Markdown writer uses its `social` links.

## Extensions

A profile's extensions list accepts Carve ExtensionDefinition or ExtensionProvider objects and the names in the [extension guide](extensions.md#names). Most 0.1 names map to a carve-php 0.2 extension of the same name; options use the 0.2 factory parameters (for example `table_of_contents` takes `css_class`, not `toc_class`, and `heading_permalinks` takes `prepend`, not `position`). The 0.1 extension classes cannot run on a Carve tree and fail explicitly. `mentions` became the core `social` setting, and `frontmatter` and `admonition` are core 0.2 syntax with no registration. Several former extensions are now core Carve 0.2 syntax; review source and settings before removing a registration. Document transform and build-time or inline renderer hooks are still pending the engine's provisional extension API.

## Cache and result data

RenderedCarve still supplies HTML, heading metadata, frontmatter, warnings, dependencies, and source. The metadata of a heading with an id is read from the rendered page, so inline formatting, footnote numbers and section numbers match the page. A heading without an id (`heading_ids: off`) is found by its position on the page. Where the position is not certain, for example inside an extension whose renderer you replaced, it is rendered on its own and its numbers start again at 1. A heading the profile does not allow has no entry. Warning columns count characters, not bytes. Cache entries are separated by option map, id prefix and engine pin; mutating an option or registering a writer disables caching for that adapter. File cache entries are checked against dependency content hashes, including targets named by absolute paths inside the include root.
