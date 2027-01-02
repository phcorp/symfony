# Pinned Bootstrap terminal references

These six references exercise the minimal `HtmlRenderer` → `DocumentWidget` → native Tui path with Bootstrap **6.0.0-alpha.2**. They reuse the HTML, official CSS and MIT license in the installed HtmlRenderer package's `Tests/Fixtures/BrowserReference` directory. No Bootstrap CSS is copied here. Missing pinned resources fail the test.

| Terminal profile | Columns × rows | CSS viewport with 8 × 16 cells |
|---|---:|---:|
| narrow | 48 × 53 | 384 × 848 |
| tablet | 96 × 64 | 768 × 1024 |
| wide | 180 × 57 | 1440 × 912 |

Every profile runs with both `Density::Regular` and `Density::Condensed`, light color scheme, explicit true-color media, no forced colors, reduced motion, no focus and no text-sizing protocol. The provider is `TerminalTextMeasurer(8, 16)`. The source document and input element retain their identities and the source markup is unchanged. Validation also passes with `NO_COLOR=1`; the explicit media profile keeps these references deterministic.

The fixture has no `:condensed` rule, so its two density results are intentionally identical. The test verifies that both actual density values reach the document media context. The existing eight controlled-RGB density references remain separate, including their 2× cell profiles. The older default-theme references remain diagnostic and are not overwritten.

## Review and independent witnesses

The shared Core Chrome references record this exact template at 390 × 844, 768 × 1024 and 1440 × 900 CSS pixels, at DPR 1 and 2. The tablet viewport matches exactly; narrow and wide terminal viewports are cell-quantized. Terminal glyph metrics do not reproduce Arial pixel geometry.

The pinned template's `row`/`col-*` classes **remain stacked at every recorded Chrome width** with this Bootstrap release. These references therefore cover the actual page's width adaptation and wrapping, not a two-column breakpoint transition. Core media/grid tests retain that independent coverage. No Bootstrap JavaScript or interactive behavior is claimed.

The tests check independently of the stored frames:

* The authored 16px body inset and resulting container width.
* Equal-width stacked columns, with the form below the card and the table below the button.
* The literal navigation, card, form value and table text.
* The swatch's authored `#2040c0` interior RGB and the white viewport background.
* Source hashes, native element identity, provider, viewport and both density values.

All six physical text-row outputs and bounds were inspected before recording. At 768px, Chrome's column begins at x=28 and is 712px wide; the terminal column begins at x=32 and is 704px wide. The 12px gutter becomes two 8px cells. A 1px border occupies a terminal cell, and 24px line boxes and the swatch's 24px height round to two 16px rows. The swatch is therefore 40 × 32 terminal document units, compared with Chrome's 40 × 24. Rounded borders use terminal glyph/cell approximations. These are explicit terminal policies, not pixel-equivalence tolerances.

Bootstrap's button is light gray in this pinned release; it is not assumed to be blue. The terminal UA adds the input prompt and button brackets. That presentation is recorded without changing the author's colors or the shared source.

## Stored format and scope

Each JSON file stores source hashes, human-readable physical text rows, and lossless runs of normalized terminal cells. A row's runs are `[startColumn, count, [glyph, foregroundRGB, backgroundRGB, attributes]]`. Adjacent identical cells are combined; colored blank cells remain significant. Normalization reuses `TerminalCellSnapshot` unchanged.

The oracle concerns glyphs, RGB colors and decorations. It is not a hyperlink-protocol, editing-cursor, input-event, resource-budget, performance or full-browser conformance oracle; those tests remain independently owned. The original 873 compatibility fixtures and their historical ANSI snapshots are unchanged. No old comparison cases are retired by this addition.

A source or rendering change requires inspection of the physical rows, geometry and independent color/structure witnesses before any reference update. There is no `TUI_UPDATE_COMPAT` or automatic rewrite path here. A current-output capture by itself is not approval of a new expected frame.
