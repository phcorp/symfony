Terminal rendering compatibility
================================

TuiHtml adapts HtmlRenderer display lists and semantic document events to Symfony Tui. HTML parsing, the CSS cascade, layout and form behavior belong to HtmlRenderer. See the [component documentation](https://github.com/symfony/symfony/blob/8.3/src/Symfony/Component/HtmlRenderer/README.md) for the standalone pipeline and the scope of its recorded Chrome comparisons.

Terminal capabilities
---------------------

* Layout uses document coordinates and explicit terminal measurement constraints. The adapter quantizes drawing to character cells. Fractional edges, narrow borders and transformed geometry can differ from a graphical rasterization.
* The terminal chooses the available font. The default text measurer handles terminal grapheme widths; it does not provide proportional font shaping or download web fonts. Native registered Tui content can supply its own measurement and drawing.
* Each cell has a foreground color, background color and a limited set of text attributes. The adapter blends supported paint operations and reduces colors to the configured terminal capabilities. Character-cell gradients, shadows and rounded corners approximate continuous graphical shapes.
* Raster images and supported SVG content use terminal visual approximations. They do not introduce graphical toolkit or window dependencies into HtmlRenderer.
* Tui captures physical keyboard and pointer input and owns its application loop. The adapter translates input into Core document events and synchronizes document focus with the mounted Tui widget.
* `:condensed` and `:regular` select terminal density policies. They are TuiHtml extensions and are not part of the standalone HtmlRenderer stylesheet language.

Reference corpus
----------------

The original HTML fixtures and terminal snapshots remain under `Tests/Fixtures/Compat`. They are regression evidence from the original proposal, not a guarantee that the refactored backend currently reproduces every snapshot. Differences must be investigated against document semantics and actual cell output before an expectation changes.

The matrix in `Resources/compatibility.json` and the generated table below describe the original proposal's feature inventory. They are historical coverage metadata, not the current rendering engine's support declaration. In particular, a historical `supported` entry does not establish Chrome agreement, and an `ignored` entry does not constrain HtmlRenderer's platform-independent behavior. Current capability claims require rendering tests through the standalone pipeline and the terminal adapter.

Historical feature inventory
----------------------------

<!-- Historical summary of Resources/compatibility.json -->

| | supported | partial | ignored |
|---|---|---|---|
| HTML elements | 98 | 44 | 4 |
| HTML global attributes | 16 | 7 | 11 |
| CSS properties | 167 | 260 | 105 |
| CSS values and functions | 48 | 46 | 2 |
| CSS selectors | 67 | 20 | 20 |
| CSS at-rules | 42 | 8 | 7 |
| MathML elements | 0 | 1 | 0 |
