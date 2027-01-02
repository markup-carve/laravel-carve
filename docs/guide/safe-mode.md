# Raw HTML and URL policy

Carve disables raw HTML by default. Set raw_html only for trusted content. The trusted raw HTML helper enables rawHtml for one call and keeps the url_policy of the default converter. Unsafe URL schemes stay denied. Set url_policy explicitly if the application needs a stricter scheme allowlist.

The old safe_mode key is replaced by raw_html plus url_policy. See the [migration guide](migration.md#rendering-and-profiles).
