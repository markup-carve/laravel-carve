# Blade usage

The HTML directive and component render with the selected named profile. The raw HTML directive enables rawHtml for trusted source while retaining the url_policy of the default converter. The text directive uses the engine's plain-text writer.

## Several texts on one page

Two texts on one page repeat their ids, for example `fn1` or the ids of equal headings, and a footnote link in the second text then jumps to the first one. Give each text its own id prefix:

    @carve($intro, 'default', 'intro-')
    @carve($body, idPrefix: 'body-')
    @carveRaw($trusted, 'trusted-')
    <x-carve :source="$comment" profile="comment" id-prefix="comment-" />

The prefix goes in front of every id, in-page link and id reference of the rendered HTML, except in raw HTML. It may contain ASCII letters, digits, hyphens, underscores, dots and tildes. There is no default prefix.

An already rendered source, such as an `AsCarve` attribute, is rendered again for a prefix, so `<x-carve>` then needs the `profile` as well.

## Static views

Static Carve views render files without Blade evaluation. Set include_root to an absolute directory to allow file-backed includes. See the [migration guide](migration.md).
