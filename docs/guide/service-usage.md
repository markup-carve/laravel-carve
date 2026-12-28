# Service usage

Inject CarveConverterInterface or CarveManager. The interface renders HTML, parses a Carve Node, and exposes output methods. CarveManager selects named profiles and provides lint, format, HTML import, and file rendering.

    $result = $manager->render($source, 'default');
    $html = $result->html;
    $tree = $manager->parse($source);
    $findings = $manager->lint($source);

The methods that render HTML take an id prefix as their last argument, for pages that show more than one text. The ids of `toc()` carry the same prefix, so an outline built from it links to its own text:

    $result = $manager->render($source, 'default', 'post-12-');
    $result->toc()[0]['id']; // post-12-Overview

See [Several texts on one page](blade-usage.md#several-texts-on-one-page). On a CarveConverter instance, `withIdPrefix('post-12-')` returns a converter with the prefix. A custom CarveConverterInterface implementation that does not extend CarveConverter refuses a prefix.

To customize a profile, call CarveManager::extend with a callback that receives the Laravel CarveConverter adapter. Use setOption or registerWriter on it. The old mutable 0.1 engine converter is no longer exposed. See the [migration guide](migration.md).
