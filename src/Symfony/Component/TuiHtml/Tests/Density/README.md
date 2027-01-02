Terminal density references
===========================

This matrix is separate from the Core-owned Chrome goldens. It covers CSS terminal profiles of 24 and 80 columns, cell scale factors 1 and 2, and both density settings. The label spacy means `Density::Regular`; the other setting is `Density::Condensed`. Density and `:condensed` belong to TuiHtml, not HtmlRenderer.

The positive geometry gate renders `matrix-rgb.html` through a Core session, DocumentWidget and the actual native Tui lifecycle. It compares complete normalized terminal cells with eight retained native-renderer references. Explicit authored HTML foreground `#e5e5e5` and heading `#00cdcd` isolate geometry from the old widget theme. They do not change Core colors or impose a heading theme on applications. The matrix focuses the name field through the Core session, while Tui owns physical focus on DocumentWidget. It builds no legacy per-element widget facade.

`matrix.html` and `references.json` preserve the original eight default-theme comparisons unchanged. They remain a diagnostic: CSS system foreground and authored heading policy in the minimal adapter can differ from the old native widget theme. No normalization or current-Core output replaces those references. Run the comparison without changing expected cells:

    php Tests/Density/regenerate.php vendor/autoload.php --compare-default

Regeneration needs a Composer autoloader for the pinned retained renderer. When that renderer is no longer installed, use the reviewed retained source checkout and its autoloader; the tests themselves only consume stored references. The tool verifies its recorded renderer source SHA and stops if it changed:

    php Tests/Density/regenerate.php /path/to/retained/bootstrap.php
    php Tests/Density/regenerate.php /path/to/retained/bootstrap.php --controlled-rgb

The source hashes, viewport options, scale and fixed comparison palette are recorded. Foreground `[229,229,229]` and black background are explicit normalization choices, not a claim about arbitrary hardware themes. Tests do not require Chrome and do not claim mobile-device or physical-terminal validation. Preserve rendering failures rather than regenerating them from Core output.
