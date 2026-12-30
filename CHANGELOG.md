# Changelog

## 0.2.5 - 2026-12-30

### Breaking

- Require carve-php 0.2.4 (#105):
  - A render reads at most 1,000 includes; further ones stay in the output as written. Split larger documents.
  - Lint reports the separator row of a pasted Markdown table (`markdown-table-separator-row`), so `ValidCarve` with `lint()` or `strict()` can refuse text it accepted before. The rule can be turned off in `carve.lint.rules`.

### Fixes

- List a heading inside a `details`, `spoiler` or `tabs` container once in `toc()`. Headings that share an id keep their own HTML when an app renderer reorders them (#103, #106).
- Read `toc()` entries from the rendered page, so footnote numbers, section numbers, cross-references and ids match it, also with heading ids off, beside raw HTML and inside footnotes. A heading the profile does not allow has no entry. Inside an extension whose renderer the app replaced, note numbers can still start again at 1 when heading ids are off (#97, #101, #104).
- Throw `CarveRenderError` for every render loss under `strict_losses`. Some renders returned an empty page instead (#97).
- Text, Markdown and ANSI exports follow the profile and the exporters of its extensions. The `comment` profile no longer expands includes in an export, and Markdown exports write `social` links (#97).
- Refuse the first cycle of a file that includes itself, which was printed twice, and ask an include resolver once per request in a render (#97).
- Reading an `AsCarve` attribute always uses the profile of the attribute, also after an object was assigned to it. Serializing a Tiptap column keeps empty JSON objects (#97).
- `carve:fmt`, `carve:convert` and `carve:render` keep text such as `<info>` in their output (#97).
- `carve:convert` prints a warning on the error output for content that Carve could not keep, such as a dropped `<script>`. The exit code stays 0, and `Carve::importResult()` returns the same diagnostics (#105).
- Keep the indentation of the first line in an `<x-carve>` slot (#97).
- Count warning columns in characters instead of bytes, place warnings of an included text in that text, and report the number of suppressed warnings (#97).
- Accept cases of the `Name` enum in the `extensions` setting (#97).

### Improvements

- Add an id prefix per render call, for pages that show several texts: the last argument of `@carve`, `@carveRaw`, the facade and the `Str` macros, and `id-prefix` on `<x-carve>`. Footnote and heading ids then stay unique (#101).
- Accept `table_chart` in the `extensions` setting. It draws a chart from a table with a `chart` attribute and comes with carve-php 0.2.4 (#105).

## 0.2.4 - 2026-12-19

### Improvements

- Require carve-php 0.2.3, which reads the Tiptap JSON that carve-grammars 0.2.9 saves (text in a `value` attribute, `carveMedia` figure lines) as well as the older shape. The Tiptap guide explains both shapes and `migrateProseMirrorJson` (#94).
- Add the `carve.lint.rules` setting to turn lint rules on or off for `carve:lint`, `Carve::lint()`, `ValidCarve` and the Tiptap `lint()` methods, with per-call maps and `carve:lint --rule`. carve-php 0.2.3 turns eight style rules off by default; this setting turns them back on (#95).

## 0.2.3 - 2026-12-12

### Improvements

- Reuse heading render options across table of contents entries, reducing the cost of rendering documents with many headings without changing their HTML or outline (#92).

## 0.2.2 - 2026-12-12

### Fixes

- Update the integration for the typed carve-php 0.2.1 API, including immutable trees and typed options (#88, #89, #90).

### Improvements

- Require carve-php 0.2.1 for rendering, conversion, formatting, and diagnostics.
- Put the 0.2 documentation at the docs root and retain the 0.1 guide under its versioned path (#74).
- Link the online documentation and live demo from the README, and add project status badges (#85, #86, #87).
- Cancel superseded pull request CI runs when a newer commit is pushed.

## 0.2.1 - 2026-12-04

First published 0.2 release. 0.2.0 was withdrawn: Packagist had that version number from an old tag.

### Breaking

- Port Laravel rendering, parsing, includes, lint, HTML import, formatting, validation, and result metadata to the Carve 0.2 engine (carve-php 0.2.0). Engine imports are `MarkupCarve\Carve\Carve`; 0.1 code paths are gone (#54, #55).
- Replace 0.1 safe mode and preset settings with Carve 0.2 raw HTML, URL policy, and profile options (#54).
- Accept Carve 0.2 extension definitions and providers. Former 0.1 extensions that carve-php 0.2 does not ship fail explicitly (#54).
- Replace the `heading_levels` extension with the `heading_shift` profile setting; the old name fails with a pointer to the setting (#66).
- Code blocks use a plain-text fallback when no 0.2 grammar is configured.
- Remove the 0.1 `ExtensionFactory::TYPE_*` constants; pass a carve-php `Name` case or its string value instead. `TYPE_AUTOLINK` is `Name::Autolink`, `TYPE_CITATIONS` is `Name::Citations`, `TYPE_CODE_CALLOUTS` is `Name::CodeCallouts`, `TYPE_CODE_GROUP` is `Name::CodeGroup`, `TYPE_COLOR_SWATCH` is `Name::ColorSwatch`, `TYPE_DEFAULT_ATTRIBUTES` is `Name::DefaultAttributes`, `TYPE_DETAILS` is `Name::Details`, `TYPE_EXTERNAL_LINKS` is `Name::ExternalLinks`, `TYPE_FENCED_RENDER` is `Name::FencedRender`, `TYPE_GLOSSARY` is `Name::Glossary`, `TYPE_HEADING_NUMBERS` is `Name::HeadingNumbers`, `TYPE_HEADING_PERMALINKS` is `Name::HeadingPermalinks`, `TYPE_HEADING_REFERENCE` is `Name::HeadingReference`, `TYPE_IMG_FENCE` is `Name::ImgFence`, `TYPE_INDEX` is `Name::Index`, `TYPE_INLINE_FOOTNOTES` is `Name::InlineFootnotes`, `TYPE_LIST_TABLE` is `Name::ListTable`, `TYPE_MATH_BLOCK` is `Name::MathBlock`, `TYPE_MERMAID` is `Name::Mermaid`, `TYPE_PLANTUML` is `Name::Plantuml`, `TYPE_SEMANTIC_SPAN` is `Name::SemanticSpan`, `TYPE_SMART_QUOTES` is `Name::SmartQuotes`, `TYPE_SPOILER` is `Name::Spoiler`, `TYPE_TAB_NORMALIZE` is `Name::TabNormalize`, `TYPE_TABLE_OF_CONTENTS` is `Name::TableOfContents`, `TYPE_TABS` is `Name::Tabs`, `TYPE_TOC_PLACEMENT` is `Name::TocPlacement` and `TYPE_WIKILINKS` is `Name::Wikilinks`. `TYPE_HEADING_LEVEL_SHIFT` is the `heading_shift` render option, `TYPE_MENTIONS` is the `social` setting, `TYPE_ADMONITION` and `TYPE_FRONTMATTER` are core 0.2 syntax, and `TYPE_ASCII_HEADING_IDS`, `TYPE_LOWERCASE_HEADING_IDS` and `TYPE_PLUS_BULLET` have no 0.2 name. (#77)
- PlantUML fence definitions are named `carve.plantuml.plantuml` and `carve.plantuml.puml` instead of `laravel.plantuml.*`; the HTML is unchanged (#77).

### Fixes

- `RenderedCarve::toc()` reports the shifted heading levels when a profile sets `heading_shift` (#66).
- A profile with a custom include resolver skips the adapter cache, so changed external content is not served stale (#62).

### Improvements

- Add the `AsCarveDocument` cast and `TiptapConverter` service for Tiptap (ProseMirror) JSON columns, with the `carve.tiptap.on_loss`, `carve.tiptap.mapping`, and `carve.tiptap.converter` config keys (#70).
- Profiles name the carve-php 0.2 extensions again (`details`, `code_group`, `mermaid`, `table_of_contents`, `wikilinks`, and more), with array options bound to the factory parameters; `ExtensionFactory::types()` lists them (#59).
- Restore the `soft_break_mode` and `include_resolver` profile options and more `external_links` and `tabs` options (#62).
- `fromMarkdown()` and `.md` conversion read GitHub Flavored Markdown by default; `markdown` stays available for strict CommonMark, and `carve:convert` accepts `--from=gfm` (#61, #63).
- Text, Markdown, and ANSI output use the engine's built-in writers (#57, #61).
- `ExtensionFactory::create()` accepts carve-php `MarkupCarve\Carve\Extension\Name` cases, alone or as the `type` of an array config. This adds the `tab_normalize`, `inline_footnotes` and `index` names (#77).
- A configured table of contents renders through carve-php's standard renderer; a renderer the host registers for the same name wins (#76).
- Restore the 0.2 documentation home and build versioned 0.1 and 0.2 guides (#68, #71).

## 0.1.10 - 2026-11-12

### Changed

- Require carve-php `^0.1.17`, up from `^0.1.14` (#50).
- `Carve::format()` and `carve:fmt` write `|=` header cells instead of a
  `|---|` separator row, braced alignment (`|={>}`) instead of `|=>`, and `***`
  for every thematic break (#50).
- `Carve::lint()`, `carve:lint` and `ValidCarve::lint()` report
  `deprecated-cell-alignment` and `thematic-break-spelling`, and honor
  `%% carve-lint-disable-next-line` and the other suppression comments (#50).
- `Carve::fromMarkdown()` turns GitHub alert blockquotes into admonitions (#50).

### Breaking

- The lint rule alias `a11y/heading-jump` is gone; use `heading-level-skip`.
- `Carve::fromHtml()` and `carve:convert` no longer read `data-djot-*`
  attributes (markup-carve/carve#5735).

## 0.1.9 - 2026-10-23

### Added

- `carve:lint --include-root=<dir>` and `Carve::lint($source, $includeRoot,
  $sourcePath)` also lint included files, through carve-php's `IncludeLinter`
  (#43).
- `Carve::format($source, $alignTables)` and `carve:fmt` (`--write`, `--check`,
  `--align-tables`) format Carve source as carve-php's `carve fmt` does (#44).

### Changed

- Require carve-php `^0.1.14`, up from `^0.1.11` (#41, #42).

### Fixed

- `Carve::lint()`, `carve:lint` and `ValidCarve::lint()` now run carve-php's
  `DocumentLinter`, so they report the rules 0.1.13 and 0.1.14 added:
  `delimited-table-*` findings (#41), `list-marker-below-content-column`,
  `description-separator-below-content-column`, `consumed-key-near-miss` and
  `unclosed-code-fence` (#42).

## 0.1.8 - 2026-10-08
### Added

- A Laravel Boost guideline and a `carve-development` skill under
  `resources/boost/`, shipped with the package.

### Changed

- Require carve-php `^0.1.11`, up from `^0.1.9`. The linters below do not exist
  in 0.1.9 or 0.1.10, so the old floor no longer resolves.

### Fixed

- `Carve::lint()`, `carve:lint` and `(new ValidCarve())->lint()` report the
  rules carve-php added after 0.1.9. The linter list was written against the
  seven linters that release shipped and did not grow with the engine, so
  `unresolved-reference-link`, `broken-fragment-link`, `broken-crossref`,
  `duplicate-heading-id`, `unresolved-footnote`, `unattached-block-attribute`
  and the other rules of `ReferenceLinter`, `SourceLinter`,
  `ReferencesPlacementLinter` and `DefinitionTermFoldLinter` were never
  reported. Documents that passed `ValidCarve::lint()` before may now fail it.

## 0.1.7 - 2026-10-04

### Added

- Structured `RenderedCarve` values with HTML, headings, frontmatter and file
  include reports; an `AsCarve` Eloquent cast that stores source.
- A Blade component, static `.crv` views, Markdown/HTML imports, lint helpers,
  string macros and Artisan render, convert and lint commands.
- Strict safe mode, content presets, configurable default converter, lazy
  resolution and programmatic customization.
- Preset, lint and character-limit validation with the existing constructor
  and custom-message API preserved.
- Cache TTL, prefix and callback-version settings; custom extension classes
  and instances with constructor options.

### Fixed

- Separate cached output for extensions with different options and engine
  versions. Mutable engine access disables caching to prevent stale results.
- Keep file diagnostics and dependency invalidation in structured results;
  expand contained includes for every Artisan output format.

### Changed

- Reject unknown extension names and options in converter configuration.
  Standalone `ExtensionFactory::create()` still returns null for unknown names.
- Extension option types must match their constructors; numeric strings are
  no longer coerced. Previous cache keys expire under their existing policy
  and are not reused after upgrading.
- Require Laravel console/database components and Symfony Finder for commands
  and casts.

### Credits

- Adapt Laravel integrations from Jefferson Gonçalves's MIT-licensed package.
  Retain its notice in `LICENSE`.

## 0.1.6 - 2026-09-20

### Added

- Add opt-in file-backed include rendering: an absolute `include_root` plus
  `Carve::toHtmlFile()` and `Carve::toHtmlFileWithReport()`. Blade directives and
  the string methods still never read files. A cached file render is served only
  while every recorded dependency still hashes the same, and logged warnings omit
  resolver details (#25)

### Changed

- Require carve-php `^0.1.9`, the first tag carrying the include pass the file
  API runs on (#25)

## 0.1.5 - 2026-08-18

### Security

- Require carve-php `^0.1.5`, which probes **every** candidate in a list-valued
  URL attribute instead of trusting the value's leading scheme.
  `srcset="safe.png 1x, javascript:alert(1) 2x"` passed the probe on its second
  entry. Upgrade if you render untrusted Carve or import untrusted HTML.

### Changed

- Carve-php 0.1.5 changes rendered output: a list-table header cell now carries
  `scope`, and the Markdown target escapes `<` only where it would open markup
  and leaves a bare ampersand alone. Assertions on that markup may need updating.

### Added

- Add per-converter symbol replacements (`symbols`) and source-line attributes (`source_lines`)

### Fixed

- Fix the render cache serving one converter's HTML to another: the cache key now identifies the converter's settings, not just the source

## 0.1.4 - 2026-08-10

### Changed

- Require carve-php `^0.1.4`, the current security and parser/writer
  convergence release
- Replace the floating code-sniffer development dependency with the tagged
  `^0.6.0` series
- Move CI, documentation, and drift workflows to the current GitHub Actions
  runtime

## 0.1.3 - 2026-07-27

### Changed

- Require carve-php `^0.1.3` (cross-engine convergence: strict column-0,
  unresolved footnote-ref, tight-item trailing text, list looseness)

### Added

- `plantuml` extension shorthand on `ExtensionFactory`
- `TYPE_*` constants and a `types()` method on `ExtensionFactory`
- `img_fence` extension shorthand for the carve-php `ImgFenceExtension`
  (sanitized SVG `img`/`image` fence)

## 0.1.2 - 2026-07-10

- `toMarkdown()` and `toAnsi()` on the converter, manager and facade
- Documented the `mode` config key (static graceful degradation) and the
  full extension list; corrected the mentions extension option names

## 0.1.1 - 2026-07-09

- Fix code-sniffer dev dependency name; CI matrix on Laravel 12 and 13

## 0.1.0 - 2026-07-09

Initial release.

- Blade directives: `@carve`, `@carveRaw`, `@carveText`
- `Carve` facade and `CarveManager` with named converter profiles
- Config-driven profiles: safe mode, render mode (`interactive`/`static`
  graceful degradation), soft-break mode, XHTML output, extensions
- Extension factory covering the carve-php extension set (admonitions,
  citations, code callouts, code groups, details, fenced render/mermaid,
  glossary, heading numbers, index, list tables, math, mentions, spoiler,
  table of contents, tabs, wikilinks, and more)
- `ValidCarve` validation rule
- Content-hash-keyed render caching via any Laravel cache store
