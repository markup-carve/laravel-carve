---
name: carve-development
description: Use Laravel Carve 0.2 in Blade, services, validation, authoring, and file rendering.
---

# Laravel Carve 0.2

This package uses the released carve-php 0.2 engine. Read docs/guide/migration.md before changing source, profiles, or integrations.

Carve 0.2 is not Markdown. Strong uses a single asterisk and emphasis uses a slash. Bare underline, strike, and highlight delimiters are literal; use braced forms. Lists and headings after text generally need blank lines. Tables use native header cells and braced alignment. Run the 0.2 upgrade tool on old source and review each SILENT result.

The facade and Blade integration render HTML with raw HTML disabled by default. The trusted raw HTML helper enables rawHtml only; unsafe URL schemes remain denied. Config uses profile, raw_html, url_policy, mode, extensions, and writers. Never pass 0.1 safe_mode or extension classes into a 0.2 profile.

Use ValidCarve::preset('comment') for short untrusted fields and add lint or maxLength when needed. Carve::lint returns Carve Diagnostic objects with code, message, byte offsets, and file. Carve::parse returns a Carve Node.

The package imports HTML with Carve::fromHtml and Markdown with Carve::fromMarkdown, which reads GitHub Flavored Markdown unless the second argument is 'markdown'. Carve::toText, toMarkdown and toAnsi use the engine's built-in writers and follow the profile. A custom OutputWriter needs its own target; html and carve may be replaced, and markdown, plain and ansi are reserved. Extensions are names, cases of the engine's Name enum, arrays with a type key and options, or Carve definitions and providers.

An AsCarve attribute is a RenderedCarve: print it with {{ $post->body }} and read its markup from $post->body->source. The @carve directive takes Carve source.
