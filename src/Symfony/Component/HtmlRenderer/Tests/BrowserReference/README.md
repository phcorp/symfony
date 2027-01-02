Chrome reference fixtures
=========================

The primary comparison is the pinned Bootstrap 6.0.0-alpha.2 static page. The Bootstrap stylesheet and MIT license are test fixtures, not production dependencies. Their source URLs and SHA-256 digests are recorded in `../Fixtures/BrowserReference/profiles.json`. No Bootstrap JavaScript is loaded, so these tests do not claim interactive component support.

The six profiles use CSS viewports of 390×844, 768×1024 and 1440×900 at device pixel ratios 1 and 2. The labels mobile, tablet and desktop describe fixture sizes. They do not emulate a mobile user agent, touch input or a particular physical device. The browser runs with screen media, a light color scheme, reduced motion and hidden scrollbar chrome. Captures verify the actual inner width, inner height, client width, device pixel ratio and screenshot pixel dimensions.

Small UA-default and solid-paint fixtures isolate behavior Bootstrap's reset would hide. Bootstrap explicitly selects Arial while retaining its component font sizes and line heights. The solid-paint fixture also resets typography. The UA-default reference preserves the browser's default font and supplies its measured metrics to the rendering context; a different default font is a device-profile difference, not by itself a CSS layout defect.

Ordinary PHP tests require neither Chrome, installed fonts, GD nor Tui. Their text measurer uses recorded Chrome Canvas measurements, including font style and spacing. An unrecorded measurement fails explicitly. Expected bounds, computed properties, screenshots and pixels come from Chrome. They are never regenerated from Core output. Layout comparisons allow 0.02 CSS pixels for the browser's fractional layout grid. Paint samples remain actual screenshot bytes; each records its device pixel and CSS pixel center, so raster probes sample centers rather than gradient boundaries. A one-byte RGB allowance applies only to fractional-opacity interior probes whose independently rendered Chrome Canvas isolated group exactly reproduces the DOM screenshot. Alpha, opaque paint and clipping remain exact. The nonisolated Canvas control and display-list replay mutant must disagree. Typography and stroke rasterization are not covered by the initial interior-pixel profile.

`SolidPaintSampler` is a test-only closed-set display-list sampler. It checks solid interiors, rectangular clips, rounded clip membership through the shared Core geometry, and isolated opacity groups. A text or stroke intersection raises an error, as does every unsupported operation. A supported line can be skipped only when its expanded stroke envelope is provably disjoint from the sample. This is not a production graphics backend or a full-page pixel comparator.

To regenerate with the installed Chrome binary:

    CHROME_BINARY=/path/to/chrome node Tests/BrowserReference/regenerate.mjs

Run from the component directory. The tool uses Node's built-in modules and Chrome's remote debugging pipe. No browser library is installed. It records the actual browser version and platform fonts. The browser runs in en-US, whose default control labels, such as "Submit", the engine writes: Chrome on macOS takes its language from `AppleLanguages`, which the tool passes, rather than from `--lang`. The formats of date and time inputs come from the region of the system instead, which no argument changes: where it uses a 24-hour clock, time inputs lack the AM/PM field of the engine's English (United States) ones, so geometry scenes leave them out. A single fixture can be refreshed with `--fixture=solid-paint`; changing Chrome versions requires complete regeneration. Review browser-owned fixture changes and the resulting Core failures instead of replacing expected values with current Core output.

The independent named-grid fixture records fixed-pixel geometry for 52 scenes across the same six viewport and DPR combinations. Regenerate it separately with:

    CHROME_BINARY=/path/to/chrome node Tests/BrowserReference/regenerate.mjs --grid-cases=Tests/Layout/ImplicitGridNamesCases.json

This capture uses CSS viewport sizes without mobile user-agent or touch emulation, matching the primary page captures. An explicit viewport meta element preserves document viewport semantics. It asserts the actual viewport and DPR and requires each scene's geometry to agree across all six profiles before writing the fixture. It records no font measurements or screenshots because these cases compare fixed-pixel grid tracks.

Outside-marker boxes have a separate capture:

    CHROME_BINARY=/path/to/chrome node Tests/BrowserReference/regenerate.mjs --marker-cases=Tests/Layout/OutsideFloatMarkerCases.json

These 288 cases cover both directions, narrow/wide or absent floats and four text alignments across the same six viewport/DPR profiles. The comparison checks marker geometry relative to its list item, including text deferred below a wide float and an explicit empty first line. The captured monospace advance supplies the deterministic measurement provider; this does not compare glyph rasterization.

Float wrapping has an independent reference for list padding, hanging indentation and words beside a wide float:

    CHROME_BINARY=/path/to/chrome node Tests/BrowserReference/regenerate.mjs --float-cases=Tests/Layout/FloatWrappingCases.json

The 18 scenes use the same six viewport/DPR profiles, with fixed 20ch or 40ch content boxes. They record native ASCII glyph positions and line breaks with a measured monospace advance. Recorded glyph origins separate native range rectangles from logical 16px line boxes. Marker checks cover the line and height; default bullet horizontal geometry and glyph rasterization are outside this comparison. The reference expresses a one-character device float gap as ordinary `margin-right:1ch` and unitless device heights as explicit CSS pixels. Core receives only standard CSS and has no terminal dependency; terminal tests retain the original source and exercise its device metrics separately. All six profiles must agree before the tool writes the fixture.

Multi-column fragmentation has its own reference:

    CHROME_BINARY=/path/to/chrome node Tests/BrowserReference/regenerate.mjs --column-cases=Tests/Layout/ColumnFragmentationCases.json

The 19 scenes use the same six viewport/DPR profiles, 114 cases in all. They record the border boxes (`getClientRects()`) of every element with an id, relative to the root, in CSS pixels. They cover:

- column heights with `column-fill: auto`;
- balanced heights, including fractional ones;
- margins truncated at unforced breaks and kept at forced breaks;
- spanners inside plain, sliced and formatting-root boxes;
- sliced and cloned box decorations;
- boxes that continue into the next column;
- the visible overflow of a box of no height.

All six profiles must agree before the tool writes the fixture.

Marquee references capture native animation trajectories and element dimensions across the same six viewport/DPR profiles. Regenerate each set independently:

```sh
for fixture in MarqueeCases MarqueeAttributeCases MarqueeVerticalCases MarqueeBlockCases MarqueeLoopCases MarqueeVerticalLoopCases MarqueeZeroCases MarqueeZeroDelayCases MarqueeDimensionCases; do
    CHROME_BINARY=/path/to/chrome node Tests/BrowserReference/regenerate.mjs --marquee-cases="Tests/Layout/$fixture.json"
done
```

The capture freezes Chrome's document animation clock before constructing each scene. It records native keyframes and timing, Canvas font advances, authored text ranges and optional child box witnesses. Finite loops advance through native completion callbacks. Motion samples isolate one native animation and verify that its computed transform owns each sampled position.

Sub-millisecond durations use a recorded sampling duration of at least 1 ms because Chrome can report such an animation as finished at time zero. Core tests use the original duration; these samples compare native keyframe geometry rather than nanosecond scheduling. Native glyph-range origins are recorded separately from logical line-box translations. The tests do not claim glyph-raster or full screenshot equivalence.

The comparison runner accepts the component's normal Composer autoloader:

    php Tests/BrowserReference/compare.php vendor/autoload.php

A failed browser comparison is a gap to investigate. Do not turn it into an expected failure or loosen a fixture to match the implementation.

Current comparison scope
------------------------

The reference page covers static Bootstrap grid, card, form, navigation and table geometry; it is not a claim of complete Bootstrap support. Targeted UA cases remain separate because Reboot would hide body and paragraph defaults. The captured browser-default font is passed through the existing rendering context as a fixture device profile. This does not select Times as a production default or treat every browser's normal line height as a fixed ratio.

The primary comparisons cover six Bootstrap, six solid-paint and six UA-default profiles. Standalone rendering selects document defaults unless an explicit document stylesheet replaces them. The separate canvas references check root/body background propagation. Keep browser-owned expected values when investigating a failure; do not record Core output as the expected result or mark a rendering gap as an expected failure.

To run only the closed-set sampler and recorded-metric contract checks:

    php vendor/bin/phpunit --filter 'SolidPaintSamplerTest|PixelComparisonTest|RecordedTextMeasurerTest' Tests/BrowserReference

The optional browser capture verifies the pinned Bootstrap CSS and license digests before loading a page. It requires a Chrome build supporting the recorded font and CSS features; a different browser version requires a complete reference regeneration and review. The fixture includes no network requests or runtime Bootstrap dependency.

Normal line height is recorded once per complete recorded font signature using an independent off-flow inline-block probe with explicit font properties and `line-height:normal`. The original measured element is untouched and no baseline marker is inserted. The provider returns this as optional `TextMetrics::normalLineHeight` metadata, independently of Canvas ascent/descent and the authored line height. Missing normal measurements fail instead of falling back to a guessed font-size ratio.

Rounded clips require both complete axes; partial-axis combinations are rejected. The sampler reuses `RoundedRectangle::contains()` and tests every applicable corner ellipse. This checks fully covered interior/exterior samples, not antialiased edge coverage. Actual Chrome edge pixels remain in the microprobe receipts; for example, an elliptical boundary pixel is partially blended and requires a raster model before byte agreement can be claimed. The primary Bootstrap rounded swatch now records both its white outer corner and blue interior instead of avoiding the missing rounded-background behavior.

The default and fallback font measurements are imported from the same-profile actual UA capture, with `metricSources` recording their provenance. No width or line-height is inferred. The ordinary suite includes all primary profiles, provider contracts and canvas regressions; each runs without a graphical environment.


Initial-letter metrics and input targets can be regenerated with `node regenerate.mjs --initial-letter-cases=../Layout/InitialLetterNativeCases.json`. The file contains 28 scenes across mobile, tablet and desktop viewports at pixel ratios 1 and 2. Cap boxes use native layout snapshots; ASCII body origins use native text ranges with their 1/64 CSS-pixel precision. RTL terminal punctuation has an independent, off-flow native shaping probe. Logical glyph boxes, borders and neighboring linked/float hit targets have separate assertions. These are geometry, painting-operation and input comparisons, not graphical glyph raster comparisons. The deterministic measurement fixture reproduces the captured font metrics; it is not a general font implementation.

Media query references can be regenerated from this directory with `node regenerate.mjs --media-cases=../Css/MediaViewportNativeCases.json`. They capture both `matchMedia()` and computed stylesheet results for ten original query sources at 27 screen and print profiles, including mobile, tablet and desktop dimensions at pixel ratios 1 and 2. The captured initial font supplies the `ch` basis. Boundary profiles distinguish strict and inclusive comparisons around 640 and 643 CSS pixels. Separate checks require each rule condition to be evaluated once per stylesheet pass for both one and 1,000 elements.

Built-in command cancellation can be regenerated with `node regenerate.mjs --command-cases=../Fixtures/PopoverCommandNativeCases.json`. The 18 references use the original popover test document at all six mobile, tablet and desktop profiles. They compare command source and target, cancellation and modal state. Native event phase metadata remains recorded for inspection; HtmlRenderer retains its normalized semantic event model rather than implementing all browser DOM event phases.

Input selections for text, search, telephone, URL and password controls are recorded at all six viewport and device-pixel-ratio profiles. Parsed values start at selection zero; assigning a live value moves the selection to its end. Regenerate them with `node Tests/BrowserReference/regenerate.mjs --input-selection-cases=Tests/Fixtures/InitialInputSelectionNativeCases.json`.

Caret context captures compare unchanged editing state while the CSS viewport shrinks and expands at all six reference profiles. Chrome keeps the existing internal control scroll offset; caret visibility can be requested separately by the rendering host. Regenerate them with `node Tests/BrowserReference/regenerate.mjs --caret-context-cases=Tests/Fixtures/ContextCaretNativeCases.json`.

Border shorthand and cascade references can be regenerated from this directory with `node regenerate.mjs --border-cases=../Fixtures/BorderCascadeNativeCases.json`. They record computed border components, margins, flex growth and box height for five original sources and an initial-flex-growth control at all six mobile, tablet and desktop profiles. The comparisons distinguish computed CSS values from used geometry and from the removed terminal widget-style projection. Terminal checks separately cover current-color painting and source mutations at both densities and cell sizes.

Unavailable list-image references can be regenerated with `node regenerate.mjs --marker-cases=../Layout/ListStyleImageFallbackCases.json`. At all six viewport profiles, the failed data image and `list-style-image:none` have identical native marker, item and text rectangles. Core tests compare their deterministic drawing operations; mounted terminal tests retain the square marker, source identity, one failed resource read and explicit marker-content precedence at both densities and cell sizes.

Paint containment references can be regenerated with `node regenerate.mjs --paint-containment-cases=../Fixtures/PaintContainmentNativeCases.json`. Seven declarations, including an uppercase keyword, at all six viewport profiles record fractional border-box geometry, native screenshot pixels and `elementFromPoint()` at inside, horizontal-overflow and vertical-overflow probes. `layout` and `none` remain visible controls. Existing full-page goldens keep their original browser version; this independent fixture records its own Chrome build.

Rich select markup references can be regenerated with `node regenerate.mjs --select-markup-cases=../Fixtures/SelectMarkupNativeCases.json`. The three original source documents run at all six viewport profiles. References include native rich option contents, raw script/style/text values and declarative shadow composition. Separate minimum-runtime checks cover node identity, mutations, template-wrapper release, reserved names, foreign namespaces and parser-state byte limits.

Overflow text alignment references can be regenerated from this directory with `node regenerate.mjs --inline-alignment-cases=../Fixtures/InlineOverflowAlignmentNativeCases.json`. Twelve scenes cover start, end, left, right, center and justify in both directions at all six viewport and pixel-ratio profiles. An oversized unbreakable line stays at its directional start edge, independently of its requested alignment. The native monospace advance calibrates the deterministic provider; glyph rasterization is not compared.

Decorated inline references use:

```sh
node src/Symfony/Component/HtmlRenderer/Tests/BrowserReference/regenerate.mjs --inline-decoration-cases=src/Symfony/Component/HtmlRenderer/Tests/Fixtures/InlineDecorationFragmentNativeCases.json
```

The 46 scenes cover slice and clone wrapping, cascade and grammar, whitespace, fractional widths, nested text, RTL context and zero line height. Each is recorded at the mobile, tablet and desktop viewports with device pixel ratios one and two. The font calibration records normal metrics and a measured line baseline; tests compare the decorated boxes in both axes without imposing browser rounding on the core. Additional owner checks retain source identity, clipping coverage and hit targets. A cropped punctuation screenshot distinguishes LTR and RTL drawing independently of ambiguous bidi caret affinity. These orientation controls do not establish full font rasterization equivalence or complete inline typography support.

Element geometry references for layout fixes found by comparing with Chrome use one scene list:

    node Tests/BrowserReference/regenerate.mjs --geometry-cases=Tests/Layout/ChromeGeometryCases.json

Each scene is recorded at the six viewport profiles. With `--scene=<name>`, once per scene, only the named scenes are recorded again, by the Chrome that recorded the others, whose cases are kept. The text measurements are kept once for all cases, in `metrics` and `runs`, as a text measured in several cases has the same measurement in each: a case replays the runs, and the em boxes of the fonts, when it has the `runs` and `emBoxes` flags, which tell that it recorded them. The capture keeps the `getClientRects()` of every element with an id, relative to `#root`, the browser default font, and text measurements in the computed font of every element: the widths of its words and word runs, and of those of each text node, laid out as one run (Canvas `measureText` shapes word by word and drops the kerning across spaces that Chrome's lines have); the advance of each word run of a text node between the graphemes around it in its inline formatting context, the middle of three adjacent spans of one run; the same advances of the texts without right-to-left letters of a right-to-left element, under the left-to-right font, as such a text is shaped in a left-to-right run; and the normal line height and x-height probes. Probes are laid out in a shadow tree, out of reach of the scene's style sheets. `ChromeGeometryReferenceTest` replays them through `RecordedTextMeasurer`, as a `RunContextTextMeasurerInterface`. A scene whose markup has a `data-glyph-advances` attribute also records the unshaped advances of the glyphs of "x" and "0" in every font, which `RecordedTextMeasurer` replays as a `GlyphAdvanceTextMeasurerInterface`: Chrome's average character of a text field, the width that each column adds to a textarea in a font whose first family names none (Chrome distrusts the average of some families), and the `ch` unit. A scene whose markup has a `data-x-height` attribute records the x-height of every font from a box 1000ex tall instead of the probe of `vertical-align: middle`, which gives it rounded to layout units: the `ex` unit is the x-height itself. A scene whose markup has a `data-cap-height` attribute records the cap height of every font, from a box 1000cap tall, which `RecordedTextMeasurer` replays for the `cap` unit. A scene whose markup has a `data-em-box` attribute records, for every text, the em box of the fonts it is drawn with, which ruby stacks its runs by, to the pixel as Chrome uses it: Chrome tells it by stacking a 16px Hiragino Sans annotation, whose em box holds its ascent and descent, over and under the text as a ruby base (the recording needs that font), which `RecordedTextMeasurer` replays as an `EmBoxTextMeasurerInterface`. The texts of `::before` and `::after` are the strings of their `content`, since no DOM interface gives generated text: a scene with `"generated": true` takes the texts of its `::before`, `::after` and `::marker` boxes, counters and quotes included, from the layout tree of a DOM snapshot instead, and records the marker texts in their fonts and in the line of an inside marker. A checked checkbox or radio button records the width of its mark, ✓ or ●, in its font: Chrome paints the mark, while the engine lays it out as a glyph in the box, and their boxes are those of unchecked ones in both. Scenes use line heights that leave an even leading, since Chrome floors the half-leading above the text to a whole pixel, a device rounding that the recorded measurer does not supply.

Transition and animation references use:

    node Tests/BrowserReference/regenerate.mjs --animation-cases=Tests/Animation/ChromeAnimationCases.json

Each scene is a style sheet, a document, the elements and properties to sample, events (a class, style or attribute change at a time) and sample times in milliseconds. Chrome plays it with its document timeline frozen (`Animation.setPlaybackRate` 0): time advances by adding the elapsed time to the current time of every animation that is not paused, so that no frame or clock jitter is recorded. The computed values are recorded at every sample, and the six viewport profiles must agree. `ChromeAnimationReferenceTest` replays the scenes through `RenderSession::advance()` and compares values by what they mean, as Chrome serializes them its own way: transforms by their matrices, colors by their channels, a length Chrome resolved by its evaluation, other values number by number.
