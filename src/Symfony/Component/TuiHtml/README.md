TuiHtml Component
=================

TuiHtml adapts the [HtmlRenderer component](https://github.com/symfony/symfony/blob/8.3/src/Symfony/Component/HtmlRenderer/README.md) to Symfony Tui. HtmlRenderer processes the document, computes CSS and layout, generates drawing operations and owns HTML interaction. TuiHtml measures terminal text, paints those operations into cells and connects document events to Tui's existing runtime.

The component targets Symfony 8.3 and requires PHP 8.4.1 or later. HtmlRenderer can be installed and used without TuiHtml or Tui.

**This Component is experimental**.
[Experimental features](https://symfony.com/doc/current/contributing/code/experimental.html)
are not covered by Symfony's
[Backward Compatibility Promise](https://symfony.com/doc/current/contributing/code/bc.html).

TuiHtml paints the [display list](https://github.com/symfony/symfony/blob/8.3/src/Symfony/Component/HtmlRenderer/README.md#display-list) of HtmlRenderer through its public API, but draws SVG images, presents form controls and runs selectors with internal classes of HtmlRenderer: `Tests/PackageBoundaryTest.php` lists them, and `composer.json` restricts HtmlRenderer to the minor version of TuiHtml.

Installation
------------

```bash
composer require symfony/tui-html
```

Rendering a document
--------------------

```php
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;

$view = new HtmlBuilder()->build(<<<'HTML'
    <!doctype html>
    <style>
        main { display: flex; gap: 2ch }
        section { border: 1px solid; padding: 1ch }
    </style>
    <main>
        <section><h1>Settings</h1><p>Configure the application.</p></section>
        <form action="/settings" method="post">
            <label for="name">Name</label>
            <input id="name" name="name" value="Ada">
            <button type="submit">Save</button>
        </form>
    HTML);

$tui = new Tui();
$view->mount($tui);
$tui->run();
```

As in a browser, markup without `<!doctype html>` lays out in quirks mode; HtmlRenderer applies only two narrow quirks there (see its README), so starting the markup with a doctype gives standards layout.

A view owns one native `Dom\HTMLDocument`, one HtmlRenderer session and one Tui document widget. Mounting adds that widget to Tui; it keeps the application's existing renderer and event loop. `mount()` also accepts an existing Tui widget container as its second argument. `unmount()` removes the document widget. A top-level document with a nonempty native `document.title` sets the terminal title through Tui and restores the previous title on unmount. Embedded documents keep the application title.

A full-screen `mount($tui)` replaces the previous full-screen HTML view and releases its native widget attachment. It preserves unrelated native application widgets. Pass an explicit native widget container to compose multiple document views in the same application. Views can be unmounted and mounted again, including after the application clears its native host. Embedded HTML documents use native `iframe`/`srcdoc` semantics; a DOM element is not a widget mount container.

`getById()`, `querySelector()` and `querySelectorAll()` return native DOM elements; like the DOM, `getById()` and `querySelector()` return null when nothing matches. The document session provides semantic values, focus, selection, scrolling and document events:

```php
$session = $view->getSession();
$input = $view->getById('name');
$session->setValue($input, 'Grace');
$session->focus($input);

$view->getById('name')->setAttribute('placeholder', 'Your name');
$session->invalidate();
```

Invalidating an attached session requests a Tui render. Native DOM changes are discovered by the engine when it renders; explicitly invalidate the session after application code edits the document so that Tui schedules that frame. CSS changes keep the identity of untouched DOM nodes.

Forms and input
---------------

TuiHtml translates keyboard, paste, pointer and wheel input into HtmlRenderer events. The session owns HTML focus order, editable values, form validation, submission, scrolling and interactive CSS states. `HtmlView` queries read the source native document immediately, including before the first frame; they do not discover or construct a widget mirror. Tui still owns physical input, application focus and frame scheduling. HTML `command`, `beforetoggle` and `toggle` notifications use session `DocumentEvent` listeners. Cancel an opening or a built-in command with `preventDefault()`; stopping propagation only stops semantic ancestor listeners. Text editing emits document `input` events; it no longer emits a per-widget Tui `ChangeEvent` for every keystroke. Range dragging likewise emits document `input` events for changed values and one `change` on release only when the committed value differs from its starting value. Clicking a disabled range can clear document focus while Tui focus remains on the document widget. Details summaries follow CSS wrapping instead of the former widget ellipsis; the default disclosure indicator is `▾`.

Read rendered CSS through `$view->getSession()->render()->getComputedStyle($element)`. Font weights are resolved values such as `'700'`; source attributes and style content retain the authored spelling. Native `classList` changes mutate the document, while hover and focus state stay in the session. Container queries use actual layout geometry.

Document controls expose grapheme positions through `RenderSession::getTextSelection()`. The former standalone widget cursor getter reported byte offsets; the logical source values remain unchanged.

HTML input placeholder text strips carriage returns and line feeds when painted, while textarea hints keep their line breaks. The original placeholder attribute and authored CSS `attr()` values remain intact. Remove the `placeholder` attribute to clear the hint; an empty attribute still matches `:placeholder-shown` while the input has no value. This differs from the former standalone widget setter, which replaced line endings with spaces and treated an empty setter value as clearing its placeholder state.

Textarea wrapping follows HTML `wrap` and authored CSS `white-space`. Horizontal caret scrolling preserves terminal wide-character clipping: a glyph cut by the left edge leaves a blank cell instead of painting half a character.

After the viewport, text metrics, density or caller rendering context changes, TuiHtml requests focused-caret visibility from HtmlRenderer. Core performs the scrolling and coordinate conversion. Unchanged frames and foreground-only updates preserve manual control scrolling.

Selection styling targets `option:checked`. The former widget `::selected` part is not an HTML pseudo-element. Equivalent media values keep the mounted document widget revision and cached session frame; changed rows pass through Tui's existing frame differ.

The terminal user-agent stylesheet supplies a single-select arrow and reserved unchecked space, and `[x]`/`[ ]` markers for multiple selections. Bold active rows distinguish keyboard navigation from checked state without color. Group labels are bold. Author `option::checkmark` content or `none`, and authored typography, override these defaults. Closed select labels and standalone HtmlRenderer's glyph-free defaults are unchanged.

Mounting leaves focus to explicit navigation or the document's initial autofocus. Tab navigates HTML controls; Tui's configured focus navigation bindings also work within the document and transfer focus to surrounding native widgets at its boundary. Access keys stay within the active HTML document. When a native widget has focus, an eligible mounted document can claim a matching access key. Repeated access keys select the first eligible element; the adapter does not log duplicate declarations. Applications retain their view references; there is no separate mounted-view registry. Unmounting removes only that document widget from its native parent.

Link activation uses native DOM elements: `$view->getSession()->activate($link)` follows the source anchor even after its painted position changes. Fragment links update the document target; external links dispatch the session's `link` document event with `data['href']`. Removed or inert elements cannot activate. The terminal retains one native focus target for the document while HtmlRenderer tracks the focused element. A pointer click outside a popover dismisses it; programmatic activation does not simulate pointer capture. Hosts choose terminal link handling or explicit semantic pointer dispatch; queries alone do not activate a link. `DocumentWidget::handlePointerAt($row, $column, true)` accepts widget-local cells and dispatches document input. The component does not open URLs.

Each source anchor is one document focus stop, including anchors containing several blocks. Tab and F6 traverse those anchors rather than paragraph widget groups; Tui still handles leaving and reentering the document. Reentry restores the remembered native element. Default terminal link focus displays its caret without forcing reverse video over authored colors. An authored `a:focus { filter: invert(1) }` rule provides the inverse-cell effect when wanted. To intercept either internal or external activation, register a session `click` listener on the anchor or its ancestor and call `preventDefault()`. `stopPropagation()` only stops ancestor listeners. The separate `link` event remains the notification for external destinations.

An inert HTML ancestor blocks pointer interaction and document focus throughout its subtree. CSS `interactivity: inert` also blocks descendants whose computed value is `auto`, matching Chrome. This differs from the former terminal widget cascade, where an explicit child `auto` restored interaction. Remove inertness from the ancestor to restore interaction.

Buttons and single-line text inputs use CSS intrinsic or preferred sizes rather than filling the former widget container. Use `width: 100%` when a control should fill its containing block. Hit targets are the source control or summary elements; the surrounding details element does not replace them.

A summary description is ordinary HTML content. A block child with `white-space: nowrap; overflow: hidden; text-overflow: ellipsis` provides the former one-row description presentation. Mutate the native summary, invalidate its session and request a Tui render to update layout and pointer rows. The former widget `setDescription()` method is not part of the document API.

A submitted HTML form dispatches a Tui event on the document widget:

```php
use Symfony\Component\TuiHtml\Event\FormSubmitEvent;

$view->getRoot()->on(FormSubmitEvent::class, static function (FormSubmitEvent $event): void {
    $values = $event->getValues();
    // Handle the values in the application.
});
```

The component does not send an HTTP request. Applications handle the submitted values, action and method. `FormSubmitEvent` preserves the PHP value mapping: repeated ordinary names keep their last value, and a trailing `[]` collects a list under the stripped name. Its submitter is the native DOM submit button. Core document events retain the original HTML names and repeated values. Form methods follow HTML attribute rules: surrounding whitespace in `method=" POST "` makes the value invalid and selects `get`. For standalone interaction and document-event examples, see [HtmlRenderer](https://github.com/symfony/symfony/blob/8.3/src/Symfony/Component/HtmlRenderer/README.md).

Terminal density
----------------

```php
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

$view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity(Density::Condensed));
```

The density belongs to the `MediaContext` of the widget, with the other preferences media queries test; the size of the viewport comes from the widget.

`Density::Regular` provides the spacious terminal presentation. `Density::Condensed` removes the usual room between document blocks. There is no separate `Spacy` density.

Documents can override density for a subtree with `data-density="condensed"` or `data-density="regular"`. The `:condensed` and `:regular` states belong to TuiHtml; HtmlRenderer does not implement terminal density. Author rules can use those states to adjust terminal presentation.

Native Tui widgets
------------------

An application can supply an existing native Tui widget for a document element:

```php
use Symfony\Component\Tui\Widget\TextWidget;

$view = new HtmlBuilder()->build('<div id="native"></div>');
$view->getNativeContentRegistry()->register($view->getById('native'), new TextWidget('Native content'));
$view->mount($tui);
```

The registry supplies that widget as replaced content to HtmlRenderer. TuiHtml adapts its intrinsic size, cell output, styling, focus and lifecycle. Native widgets retain Tui's own rendering and input machinery. Registration currently accepts leaf widgets; a native widget cannot already be attached elsewhere. Ordinary HTML controls use the engine's document state directly.

Inline controls participate in CSS whitespace and baseline layout. A preserved space around a button occupies one character advance; TuiHtml does not add the former widget tree's extra gaps. Textareas use their declared row count and the inline baseline. The terminal UA makes their border zero by default; authors can add a border explicitly.

Native leaf output supports SGR styling, OSC 8 links and Tui's structured caret and scaled-text markers. TuiHtml converts these into drawing data before composition. Concealed text exports whitespace with its paint attributes, without the concealed characters or escape sequences. When clipping cuts a wide glyph, its visible cell background and decorations remain; the glyph itself is not partially drawn. Raw Kitty, iTerm2 and Sixel image protocols and application commands cannot be embedded in a portable display list. Supply images as portable drawing content or mount such widgets directly in Tui.

Checkbox chrome adapts to document viewports narrower than three character cells: the terminal UA uses the compact `☑`/`☐` glyphs instead of `[x]`/`[ ]`. Author CSS still wins. An independently narrow element in a wider viewport retains normal CSS clipping; this is viewport adaptation, not per-element responsive control rendering. Control chrome is generated CSS content, so authors replace or remove its pseudo-elements explicitly rather than using the retired imperative widget appearance methods.

`<tui-loader>` and `<tui-markdown>` bind native leaf widgets automatically. A `stopped` loader starts inactive. Markdown uses the optional CommonMark and Highlight packages; with either package absent, it displays sanitized literal text. These terminal elements use block layout at the available width by default, and author CSS can override their size. Explicit registry registrations take priority. Removing their source from the composed document detaches their native widgets, including loader timers.

Twig and Twig Components
------------------------

Twig is optional and evaluates templates before document rendering:

```php
use Symfony\Component\TuiHtml\Twig\TuiRenderer;

$templates = new TuiRenderer($twig, new HtmlBuilder());
$view = $templates->render('settings.html.twig', ['name' => 'Ada']);
$view->mount($tui);
```

`renderBlock($template, $block, $parameters)` renders a single Twig block. Configure Symfony UX TwigComponent in the application's Twig environment to use component tags, props, attributes and blocks. These produce ordinary HTML before the builder receives the result; neither HtmlRenderer nor TuiHtml requires FrameworkBundle.

`Twig\TuiExtension` provides the optional Twig `condensed` test. Its density comes from an explicit `data-density` attribute or the configured terminal density.

Assets and typography
---------------------

HtmlRenderer owns resource loading, relative stylesheet URLs and optional AssetMapper integration:

```php
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Resource\AssetMapperResourceLoader;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

$assets = new AssetMapperResourceLoader($assetMapper);
$context = new RenderingContext(640, 384, null, new ResourceLoader($assets->load(...)));
$builder = new HtmlBuilder($context);
```

The application's Twig `asset()` function can produce AssetMapper's public digested paths. The loader supplies compiled CSS and image bytes; TuiHtml contains no separate CSS parser or asset-URL rewriter. `FilesystemResourceLoader` can instead restrict local resources to application-selected directories.

Automatic hyphenation is optional. Supply an implementation of HtmlRenderer's `HyphenatorInterface` through the rendering context. `Symfony\Component\HtmlRenderer\Hyphenation\HeiglHyphenator` uses the optional `org_heigl/hyphenator` dictionaries. Soft hyphens work without a dictionary. Normal CSS wrapping leaves an overlong unbreakable suffix intact, which a terminal viewport may clip. An overlong `word-break: keep-all` word likewise stays on one CSS line, unlike the former widget renderer. Author `overflow-wrap: anywhere` or `break-word` to retain emergency hard wrapping; discretionary soft-hyphen breaks still take precedence.

HtmlRenderer draws text emphasis; the terminal adapter supplies glyph measurements and converts the resulting text operations to cells. Wide and combining characters retain their source ranges, and bidi reordering remains available with Intl. Marks follow the glyph cells rather than inserted tracking gaps. Loaded images do not draw their text alternative; a broken image alternative can receive emphasis marks. The fallback does not add the former widget label brackets. Ruby emphasis stays outside its annotation, which can require an additional terminal row.

Native DOM `textContent` exposes literal document text, including ruby annotation text, without synthetic parentheses or decoration markers. Rendering keeps those document nodes and their text unchanged.

Registered native FIGlet fonts can be selected with `font-family`. Measurement and painting use the host Tui's `FontRegistry`; custom registrations should be supplied to that host. After replacing a registered font, request a render to update its metrics.

The terminal adapter uses the font's declared height and baseline for `line-height: normal`. A five-row font reserves five rows even when the word's last row is blank. An explicit CSS line-height keeps its specified line box and can allow ink to overflow. Native FIGlet coverage, positive cell tracking and optional text-sizing capabilities are terminal approximations; no smushing or general font shaping engine is added.

OSC 66 text sizing requires its terminal protocol writer. Select the writer before starting Tui and enable the capability only for a terminal that supports it:

```php
use Symfony\Component\TuiHtml\Render\ScreenWriter;
use Symfony\Component\TuiHtml\Style\MediaContext;

$tui->setFrameWriter(new ScreenWriter($tui->getTerminal()));
$view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withTextSizing(true));
$view->mount($tui);
```

The writer keeps the selected renderer and its focus policy. It redraws scaled glyphs when a covered row changes. With Tui's own frame writer, documents use single-cell text and disable this capability; they do not emit private text-sizing markers. Frame writer selection follows Tui's lifecycle and happens before its first start.

Positive terminal letter spacing goes between the letters of a line, from the text of one inline element to the next, by the spacing of the letter before the gap; it retains the provider's existing no-trailing-gap policy at the end of a line and before an atomic inline. Atomic images no longer participate through a reserved text marker; their position can differ from the former widget output and from graphical CSS typography. Their encoded resource and complete painted cells remain intact.

Each document widget owns its terminal measurement provider. A caller-supplied provider's dimensions and options are preserved without binding another widget's font registry into that caller object.

An explicit `MediaContext` cell size rebinds the widget's owned text measurements and the builder's default layout measurements. Viewport geometry, pixel density, painting, pointer conversion and wheel distances use that same active size. Clearing the reported size restores the constructor provider's dimensions. Caller-supplied layout metrics remain caller-owned. The builder retains terminal layout measurements before the first native frame, including direct session rendering.

HtmlRenderer evaluates media conditions once per rule before selecting document elements. Growing and shrinking terminal viewports re-evaluate the current conditions; character units and CSS pixels use the active terminal measurement policy. These checks cover both densities and explicit cell sizes without classifying a terminal density from its pixel dimensions.

The application captures physical mouse input through Tui and forwards widget-local cells with `DocumentWidget::handlePointerGesture()` and `handleWheelAt()`. The document handles semantic pointer and wheel behavior; Tui remains responsible for input capture and its application loop.

A document taller than its widget scrolls its viewport, as a browser page does: `handleWheelAt()` and the paging keys move it once the ports they reach first cannot, fixed elements stay in place, and the terminal layout metrics give it a one-column scrollbar at the right edge, or the left one when the root is right-to-left, which `html { scrollbar-width: none }` removes. A scrollbar thumb, the page's or an element's, can be dragged with the pointer until it is released, and a press on the track pages toward it.

Terminal capabilities
---------------------

`MediaContext` is immutable. Configure optional preferences with its `with...()` methods, which preserve the other settings without changing the original context. `MediaContext::fromEnvironment()` reads the process environment; passing an array uses only that array and treats missing entries as unset.

Layout retains fractional coordinates in HtmlRenderer. The terminal policy constrains measurements to available cells and quantizes drawing operations at the device boundary. TuiHtml explicitly enables unitless cell-valued CSS lengths; standalone HtmlRenderer uses standard dimensional length grammar by default. Wide characters, combining characters and grapheme clusters use Tui's Unicode handling.

Centered boxes use the terminal remainder-allocation policy. A seven-column wrapper centered in twenty columns leaves 6.5 columns of space on each side. With a one-column leading margin inside it, text starts at 7.5 columns in standalone geometry and column eight in the terminal. The earlier widget layout floored the leading auto-margin remainder and placed that text at column seven.

Multi-column track widths round down to whole terminal cells, avoiding expansion of a fractional track past its allocation. Other box widths retain their existing rounding policy. This preserves the terminal column positions without changing HtmlRenderer's fractional column geometry; any unused remainder stays at the end of the terminal row.

Range controls use CSS-generated thumbs and border tracks. Their terminal stylesheet rounds thumb positions to whole cells and reserves a stable value-label width. Pointer input samples cell origins; the last distinct track cell selects the maximum through the engine's layout measurement contract. Graphical providers retain fractional track geometry and continuous input coordinates.

Forced-color focus is indicated by underlining closed controls.

Inline `code`, `kbd` and `samp` use the standard CSS `invert(1)` filter as a terminal font cue. An author `filter:none` removes it, and code within `pre` stays plain by default. Author colors follow the ordinary cascade and do not implicitly disable the filter.

Box shadows paint around the used CSS box and leave the text's available width unchanged. This changes wrapping for documents that relied on the former widget renderer reserving shadow space.

Margins collapse before terminal painting. The host background excludes a collapsed margin. When `clear` names the other float side, a leading margin on a Flexbox, Grid or table block can move the block host and a preceding float together, as in Chrome.

Terminal output has cell granularity and limited typography. Rounded edges, shadows, gradients, images and transforms use character or cell-color approximations. SVG and raster image painting use optional GD support. Readable SVG labels are drawn as terminal characters when their size and paint allow it; clipped, covered or heavily scaled text remains rasterized. Color output adapts to the configured terminal capability; standard CSS color names retain their CSS meaning. Built-in Tailwind palette aliases are not a CSS stylesheet: compile and load a stylesheet for utility classes, or supply explicit application palette aliases.

Translucent text mixes against the already painted cell background, using the existing integer-percent alpha approximation. Translucent solid rectangles and gradient cells also tint existing foreground and underline colors; later text keeps its own foreground. Wide and combining glyphs remain indivisible, and a scaled text payload is tinted when its center is covered. Partial coverage therefore changes the whole owned ink or leaves it unchanged. This does not provide graphical subpixel compositing. This ink adaptation applies to rectangle and gradient operations; it does not imply equivalent compositing for every image or background group.

Desktop, mobile, PDF and image backends are not implemented by this component. They can use HtmlRenderer's viewport and measurement contracts and consume its backend-independent display list without loading TuiHtml.

Preserved tabs are laid out by HtmlRenderer. The terminal layout metrics quantize authored `tab-size` stops to cells and limit the interval to 64 cells; the CSS initial value remains eight spaces. This device policy does not cap graphical providers or expand the editable source into padding spaces.

CSS boxes may have zero used width; terminal adaptation does not impose a generic one-cell widget minimum. Valid infinite layout lengths reach the existing terminal range constraint, which bounds them to 10,000 cells.

The terminal user-agent stylesheet maps `<tui-text truncate>` to ordinary block CSS with preserved nonwrapping text, hidden overflow and an end ellipsis. The marker is the CSS U+2026 character; the retired widget's three-dot truncation is not retained. Source elements remain ordinary DOM content rather than opaque native widgets. Terminal text-shadow source masks use the same rectangular cell-envelope approximation as text masks; blur remains a terminal approximation.

Mounted documents forward live-region changes as typed `LiveRegionChangedEvent` events through Tui. The event target is the document widget; `getElement()` identifies the native source, including sources in currently embedded documents. Initial rendering is silent, and detaching the document removes its subscriptions.

Authored checkmarks belong to `option::checkmark`, including popup and listbox rows. Unselected marks retain hidden space so labels align. Preserved native option descendants keep their CSS styles; source-parsed nested markup remains subject to PHP's native parser behavior. The former synthetic `select::checkmark` selector is not recreated. Closed fields use plain selected labels; rich native descendants keep their styles in popup and listbox rows. Authored checkmark content supplies its own spacing.

### Measurement lifetime

The document widget qualifies its owned terminal text provider and the immutable terminal layout metrics for the engine's measurement-lifetime optimization. Registry changes affecting used or previously unresolved font families, Bidi availability, viewport, density and text-sizing changes rebind the rendering context before drawing. Caller-supplied layout metrics remain mutable unless the caller explicitly sets `RenderingContext::stableMeasurements`. This does not retain or bypass native content callbacks.

### Masked icons

Single URL alpha masks use the Core paint group and the existing terminal image sampler. Missing or unreadable masks leave no block of background color and do not remove the allocated box. The adapter keeps the former thin-stroke policy: mask RGB is ignored and alpha coverage is sampled into two pixels per cell. Strokes and uniformly translucent images may become opaque when made smaller. Whole text glyphs, including wide and combining glyphs, remain indivisible. This is a terminal approximation, not graphical mask raster parity.

Mask sources use the existing SVG rasterizer and image-cache byte, pixel and cell budgets. Active temporary masks, drop shadows, nested color filters and coverage-only opacity groups share a limit of 65,536 cells and 64 nested groups; color-filter-only rendering keeps its existing policy. A small mask or drop shadow in a viewport exceeding this temporary cell limit is currently rejected because the cell buffer allocates the full viewport. Unavailable, empty and forced-color masks skip their balanced paint group without allocating a temporary surface. Unsupported Core mask features retain the documented unmasked fallback.

F6 and Tab use the Core document focus order, including CSS `reading-flow` and `reading-order`. Both regular and condensed density follow the same logical ordering. Native terminal widgets continue to use Tui's focus cycle.

A visible document in Tui's focus cycle can receive an unmodified Escape when no native widget has focus, including for a dialog opened through its native `open` attribute. The adapter delegates dismissal to HtmlRenderer without taking focus from another widget. The existing input override can consume the event before document handling. Use session `show()` and `showModal()` to preserve dialog opening order; previously unseen native attribute mutations in one unobserved batch use document order.

The terminal adapter can round an eligible fixed width and its horizontal margins as one cell envelope while keeping the independently constrained width. It caps each margin by its independently rounded size and preserves the existing physical left-side rounding priority. This restores the retained fixed-width examples in regular and condensed density; it is not a general policy for percentage sizing, flex growth, vertical margins, borders, or padding.

Transparent borders on `inline-block` elements keep their CSS box space, including vertical rows required by cell quantization. This intentionally changes the former omission of transparent top and bottom border room. Forced-colors mode can make these borders visible, as in the Chrome reference.

Outline offsets resolve to a single CSS distance and are quantized on each physical axis. This intentionally changes the former reuse of a column count as a row count on cells with unequal width and height.

An automatic caret shape follows Tui's native cursor default. Automatic caret color follows the text color; a transparent caret color hides the editing caret. Explicit shapes and manual blink control remain available.

Implicit text, SVG `currentColor` and automatic caret colors share the native terminal foreground. The built-in profile uses `#e5e5e5` for both light and dark media preferences; changing the media preference alone does not replace the terminal palette. A host can supply a `canvastext` alias such as `light-dark(#000000,#ffffff)` in the rendering context for a scheme-responsive profile. Explicit native and authored colors keep their existing precedence. A control border declared without a color uses the resolved `currentColor`, including the built-in foreground or an explicit caller profile; it no longer acquires an independent pure-white native-widget default. A later border shorthand also resets an earlier `border-color` to `currentColor`, including important declarations and cascade layers. The former widget-style projection retained the earlier explicit color; terminal painting now uses the same computed border color as standalone rendering.

Native Tui styles and theme rules apply to the single document widget. HTML descendants use CSS. Changing a native style programmatically follows Tui's existing render-request lifecycle; replacing a rendering context refreshes its caller color profile.

CSS inheritance uses that explicit document/device foreground. The former per-widget implicit ANSI default foreground is not a computed CSS color.

Absolute and fixed insets use the terminal measurement policy on each axis. Positive half-cell insets round to the next cell; for example, a half-row top inset occupies one row. The former translation layer floored some fractional vertical insets to zero. HtmlRenderer keeps the fractional CSS geometry when used without this terminal measurement policy.

Raster image masks retain the terminal rasterizer's binary visibility decision for each half-cell. They do not reproduce continuous fractional mask alpha. Whole glyphs remain subject to the existing visibility policy. HtmlRenderer display lists retain the original mask image and alpha-mode descriptor for backends with continuous compositing.

The built-in terminal user-agent profile opts the root document into the effective color-scheme preference, including an explicit caller media override. A supplied user-agent stylesheet replaces that profile unchanged and controls its own opt-in. An authored `color-scheme: normal` uses the light branch. Document metadata and author styles retain their cascade precedence. Theme changes update the retained document without rewriting its source DOM.

TuiHtml supplies terminal aliases for palette indices `0`–`255`, `default` and `bright-*` names through the rendering context. Standard CSS names retain their CSS RGB values before capability adaptation. Standalone HtmlRenderer gives numeric color tokens no default palette interpretation; applications can supply an explicit `colors` map.

The former `rounded` border-style shorthand is not CSS syntax. Use a valid border style and `border-radius` for rounded terminal corners.

Natural and filled painting at the same document viewport reuse the session's current result and display list. A changed document viewport recomputes viewport-dependent CSS and layout, including `vh` lengths. The session does not retain parallel result snapshots for several viewports.

Drop shadows follow the painted cell envelope, including source alpha, overlapping opacity groups and preceding filter functions. Blur uses a bounded box-filter approximation. Text and scaled-text source masks cover terminal cell envelopes rather than shaped glyph outlines. Coverage alpha is tracked separately from the existing terminal RGB blending policy; this is not a full RGBA compositor.

The default terminal profile retains its `calc(20ch + 3ch)` fixed input preference while `field-sizing: content` follows edited text. Custom user-agent styles keep the Core preference and caller-supplied layout metrics. The fixed preference no longer appears as a definite CSS `width` in computed styles or replacement-provider callbacks; authored width declarations still take precedence.

Modal dialogs use the terminal Canvas background by default, so their blank cells cover underlying ink even when the backdrop is absent. Author backgrounds, including `none` and `transparent`, override that default. Foreground inheritance remains the terminal profile policy; this does not reproduce every browser user agent dialog color rule.

An explicit HTML text-input `size` reserves the requested characters plus one terminal cursor cell. Inputs without a valid hint keep the existing default width; author widths and content sizing retain precedence. This is a terminal intrinsic-size policy, not a synthetic CSS width declaration. Textarea `cols`, `rows`, and the former widget autogrow policy are unchanged by this input-only support.

Textareas follow Core sizing: absent `rows` means two fixed lines. This intentionally replaces the former terminal widget default that grew to all its text. Use author `field-sizing:content` for automatic height, and author borders for horizontal rules; the adapter adds neither automatic growth nor implicit widget rules.

An RTL marker consisting of one punctuation or symbol grapheme followed by horizontal whitespace keeps its gap when software bidirectional rendering is unavailable and the terminal does not reorder text itself. This bounded marker formatting also applies after an explicit `Bidi::setEnabled(false)`, preserving the legacy marker fallback policy. Ordinary RTL text and numeric or multi-grapheme marker labels retain their existing behavior. Native-reordering terminals keep logical marker text. The existing Tui `Bidi::terminalReorders()` predicate is exposed as an internal capability query so the adapter can distinguish that device behavior from unavailable or disabled software Bidi without duplicating environment detection.

The native document adapter can use the engine's prepared matching stage after its measurement environment settles. Font-registry preparation or device changes can postpone admission; the first qualified animation tick captures matching and later matching ticks reuse it. Computed styles, native-content callbacks, measurements, layout and terminal painting remain fresh. This does not restore the removed stylesheet-provider facade or promise equivalent first-tick optimization timing.

Terminal buttons preserve their intrinsic width in flex containers so terminal label markers remain readable. Multiword labels wrap in normal flow. Labels use CSS wrapping or clipping rather than widget-level three-dot truncation. Native source text remains unchanged, and terminal painting strips complete ANSI sequences instead of normalizing the DOM text. Author `flex-shrink`, `white-space` and width declarations override these defaults. Styled inline runs contribute their combined minimum width in HtmlRenderer; the adapter does not calculate CSS intrinsic sizes.

Anchored popups use the engine’s vertical document overflow bounds for alignment. A popup may extend below the visible terminal viewport in a scrollable document, as in Chrome; its complete content remains in the display list. Constrain and scroll oversized popup content with CSS when every item must stay reachable within the terminal viewport.

In forced-color mode, `forced-color-adjust: none` keeps ordinary terminal color and image adaptation, including inherited child ink. Other operations retain the existing monochrome policy. The terminal palette capability still applies. This does not provide complete browser forced-color theme equivalence.

Generated scroll controls preserve the current application and document focus. Ordinary pointer clicks retain their existing focus behavior.

Non-image `shape-outside` uses Core line-band geometry. The terminal adapter rounds the consumed shape distance outward to whole columns, then applies its existing float gap; circles therefore remain round in physical coordinates rather than treating a row as a square column. Float painting and neighboring-float placement keep the complete box. Positive polygon and ellipse margins use the same Core geometry. Raster image exclusions use the separate device policy described below.

Validation
----------

Whole-page visual references use the pinned Bootstrap 6 alpha fixture: HtmlRenderer checks mobile, tablet and desktop viewports at device pixel ratios 1 and 2; TuiHtml checks 48-, 96- and 180-column terminals in both densities. Separate tests retain controlled RGB, typography, input, focus, forms, scrolling, images, resource loading and optimization guarantees.

The original 634 fixture variants still render through the public document pipeline with their original dimensions, options and optional-extension requirements. Resource witnesses check loaded bytes and positive paint results. Historical feature metadata and all 873 original fixture and reference files remain intact. The archived ANSI page references are not regenerated or used as the new visual acceptance oracle; the corpus smoke checks do not establish full visual equivalence for every historical feature.

Image exclusion shapes preserve the terminal policy of stretching into the used content box, sampling one horizontal sample and two vertical samples per cell before applying the alpha threshold, and growing margins by whole columns and rows. Sampling extents remain bounded to 1,000 columns and 1,000 rows. Forced colors select rectangular exclusion without loading a shape-only image. These are explicit device policies; generic Core keeps its measured browser sizing and forced-color behavior. Shape edges quantize separately from the existing float gap. GD is optional, and its seven-bit alpha conversion limits precision at some eight-bit threshold boundaries. Image-profile work exhaustion uses the documented rectangular resource fallback; it is not an unlimited profile cache.

CSS minimum height takes precedence over a smaller maximum height. This differs from the former widget `withRows()` sequence, which clipped to the maximum before padding to the minimum. Native widget row constraints remain Tui behavior; authored HTML sizing belongs to HtmlRenderer.

Returning focus to a document restores its remembered target only while the engine considers that target eligible in the current layout. The same check applies inside embedded iframe documents. A hidden remembered target falls back to document focus navigation. An ordinary pointer press outside a nonmodal document viewport clears document focus; the mounted DocumentWidget can still retain the native Tui focus.

When text or an atomic inline box cannot fit beside a shaped float, the terminal adapter retries in physical cell-height steps, preserving the existing whole-row shape profile. This uses the supplied terminal cell metrics in both density profiles. Core's default retry grid remains 1 CSS pixel; bounded-search exhaustion retains the existing rectangular float placement.

Image-map coordinates use the image border box independently of object-fit. The terminal carries their validated links separately from painted pixels, including mapped blank cells, while preserving ancestor clipping and the existing whole-glyph policy. Metadata does not create paint alpha or shadow source ink. Physical pointer input uses the Core hit witness; the existing paint-based OSC8 policy can differ for transparent or pointer-events:none overlays. Raster mask visibility and nontranslation raster transforms retain their documented terminal capability limits.

The terminal length policy reserves a nonnegative, cell-aligned starting gutter for text indentation. This preserves the existing terminal behavior for a negative indent without enough leading padding: continuation lines move right rather than painting the first line outside the device origin. Generic Core layout keeps the CSS overflow instead. The adapter does not parse indentation or break lines.

`HtmlView::getHrefAt($row, $column)` reads the OSC8 hyperlink painted at a global terminal cell in the last valid native render. It does not render, dispatch events, focus or hover the document. It returns null before a valid render, outside the native clipped rectangle or cached cell, and after invalidation until a new valid render. The cache is the native renderer's last valid render, which may have a different size after an explicit off-frame rendering call; it is not a separate committed-screen snapshot.

This is a terminal paint query, not a semantic pointer-target query. A visible link under an inert or pointer-events:none block, or under a transparent overlay, may still have a painted OSC8 target; Core hit testing and Session input retain ownership of semantic interaction. A hidden unpainted link has no target. The method does not restore per-DOM widgets or click outcome APIs.

Table track sizing keeps fractional CSS contributions until the terminal distributes cells. It uses the established largest-fraction remainder allocation. This can change the former leftmost-remainder result: a spanning minimum that produced columns `[2, 3, 6]` now produces `[2, 2, 7]`, preserving the total and preferred caps. The underlying fractional widths match the measured Chrome table. Border junctions join visible cell arms; the former unconditional string-row overlay is no longer a rendering primitive.

`HtmlView::getCursorAt($row, $column)` returns a safe terminal pointer keyword without rendering, dispatching input, focusing or hovering. A painted OSC8 link has `pointer` priority. Otherwise it uses the existing native clipped rectangle and chrome offset, and a weak reference to the last result painted by the document. Native borders, padding, blank cells and blocked semantic hits use `default` while that result is available. If another explicit Session render replaces the result and no other owner retains it, a non-link query returns null until an actual native redraw captures a result again; a still-painted OSC8 link continues to return `pointer` independently. Merely requesting a frame may reuse the native cache.

The `auto` fallback is the retained terminal policy: a Core text-control fact gives `text`, other content gives `default`. Read-only controls remain text controls, and date/file/color inputs retain the terminal text hint; these are not claims about every platform's browser or OS cursor. CSS keyword lists use their final safe keyword and unknown values become `default`. Core hit witnesses expose only an optional positive text-control fact, using live source typing like their existing inert/image-map checks; no immutable DOM snapshot or generic used-cursor engine is introduced. Click outcomes remain outside these query APIs.

`HtmlView::getElementAt($row, $column)` returns the native source element at a global terminal cell in the last valid document render. It applies native clipping and chrome offsets, and delegates semantic hit testing to HtmlRenderer. Inline anchors retain their own source identity. Transparent content can still be a target; inert and `pointer-events: none` content follow the engine's hit policy. The method does not render, dispatch input or move focus.

It returns null before mounting or painting, after native cache invalidation, outside the document viewport, on native chrome, or when the weak painted result has expired. A custom renderer exposes native geometry through `RendererInterface::getWidgetRect()` and `RendererInterface::resolveStyle()`. Image-map cells reuse the adapter's existing center sampling.

Native DOM methods can inspect the hit element and its source ancestors without another adapter API. For example, a title within the same source tree is:

```php
$title = $view->getElementAt($row, $column)?->closest('[title]')?->getAttribute('title');
```

An empty own title overrides an ancestor title. Native `closest()` follows the source tree and does not cross a shadow-root boundary.

Source nodes remain live PHP DOM objects. Cached geometry does not establish current attributes or ownership after unobserved mutations. Call the session's `invalidate()` after direct document changes so the host schedules an actual document render. A direct session render can release the weak result used by the terminal query; an actual native document redraw recaptures it. Merely requesting a frame can reuse the widget cache. Active shadow source nodes can be disconnected from the native document tree, so `isConnected` alone does not establish composition membership.

Native DOM text mutations follow CSS whitespace rules. Literal newlines collapse under `white-space: normal`; use `pre-line`, `pre-wrap` or authored `<br>` elements to retain line breaks. Update an authored summary through its native `<summary>` node and invalidate the session after document mutations.

Sticky elements preserve CSS background transparency. Underlying text can remain visible in cells beyond a transparent sticky header's letters. Give the header an opaque background to cover that text. This intentionally replaces the former widget renderer's implicit erasure of the underlying row and matches the Chrome reference.

Details summaries use the CSS `disclosure-closed` and `disclosure-open` markers (`▸` and `▾`) inside the summary. Wrapped continuation lines start at the content edge; an authored `list-style-position: outside` keeps the terminal marker gutter on subsequent lines. These replace the former widget symbols (`▶` and `▼`). The fallback label remains `Details`; an authored `<summary>` can customize its marker, while the generated fallback keeps user-agent marker defaults.

Terminal table spacing defaults to `1ch 0` both with and without document spacing. Authors can override `border-spacing` or `--tui-cell-spacing`. Fractional column widths use the shared largest-remainder allocation; equal ties can put an extra cell in an earlier column, so the retained colspan example has two blanks before its final cell rather than the former one. The current table geometry counts internal spacing only; CSS outer-edge border spacing remains a known limitation.

Range presses follow the browser default action even over a generated value label or padding: pressing there focuses the control and updates its value, and dragging continues the same gesture. The former per-widget focus-only value-label press is not retained.

Flex alignment keeps fractional overflow before terminal painting. A centered image can begin between cell rows; the adapter samples its visible half-cells from that exact origin instead of shifting the image to a whole row. Cell-aligned images with whole-cell dimensions expand only the visible clipped window unless a terminal SVG label overlay is needed. Fractional extents and label overlays retain their existing paint paths; raster resampling limits are unchanged. Positive Flexbox spaces use the device allocation contract, preserving total space and assigning cell remainders consistently.

An auto-sized flex item stretches to its row's cross size, subject to its borders, padding and min/max sizes. This can use fewer rows than the former widget's natural content height. Authored `align-self: flex-start` keeps natural height when that is the intended layout; visible content can still overflow its box.

Flex item minimums and unbreakable content follow CSS overflow behavior rather than fitting every item inside the terminal row. A zero minimum can allow a neighboring unbreakable item to consume the available space. Native document bounds describe border boxes; margins remain separate spacing. Terminal allocation uses the explicit cell-distribution policy: half-cell shares can move one cell between items compared with the former widget layout. Content-sized flex rows retain a definite non-shrinking basis before applying minimum and maximum constraints.

`overflow: visible` also keeps text visible in boxes whose cell-sized borders leave no content width. That ink can cover the right border. Automatic flex minimums retain content and border cells, which can make a row wider than its declared width. A flex basis alone does not impose the same automatic minimum cap as a declared width.

Legacy terminal key packets have no release information and remain immediate combined gestures; they do not invent a timed keyboard `:active` pulse. Negotiated Kitty keyboard events carry actual down/repeat/up phases, so Space remains active until release and activates then. Enter has no active pulse, and keyboard activation does not mark ancestors active. This replaces the previous per-widget 0.15-second Enter/Space pulse; ordinary key actions remain immediate on legacy terminals.

Positioned content with `overflow: visible` can paint beyond its height regardless of whether that height uses percentages, `em`, `lh` or a maximum length. `overflow: hidden` or `overflow: clip` supplies explicit clipping; the adapter does not infer clipping from the length unit.

Truecolor output retains resolved CSS color precision, including named colors. Indexed terminals receive the nearest supported palette color; their ANSI spelling and RGB approximation can differ from truecolor output. Background paint ends at its box even when its text visibly overflows.

Hiding an ordered-list item through CSS now renumbers the remaining displayed items as Chrome does. For example, hiding the first item of a default three-item list displays 1 and 2 rather than the former 2 and 3. The historical corpus files remain unchanged.

Native leaf rendering keeps document viewport metrics separate from the allocated content size. The containing CSS box owns stretched backgrounds and hit geometry. Prepared native content retains up to eight weak references to immutable parsed drawing results, so a still-live allocation can be reused without retaining its widget or unused drawing data. Every reuse checks the widget lifetime and render revision; text, native style and prepared media changes require fresh content.

File inputs retain terminal path completion, including `accept` filtering and multiple-path fields. Tab accepts the prepared suggestion. TuiHtml performs filesystem lookup and supplies plain suggestions to the document session. Focusing the native source input through `$view->getSession()->focus($input)` synchronizes focus with the mounted document widget; edited paths remain document state rather than source `value` attributes.

Video posters and object/embed images use HtmlRenderer image operations and the existing terminal painter. The terminal user-agent stylesheet places embedded media on separate rows; authored display rules can override that policy. An unavailable video without substantive fallback content uses its normalized semantic text alternative as a caption. A loaded poster suppresses that caption. Image loading and fallback-content semantics remain in HtmlRenderer.

Centering preserves fractional CSS geometry. A dialog measured as 11 cells wide in a 20-cell viewport has a 4.5-cell layout inset; painting quantizes its edges to terminal cells.

Marquee motion and its loop state belong to HtmlRenderer. The mounted document uses Tui's existing ticker; explicit reduced-motion preferences stop automatic scheduling. Motion uses CSS pixels and all four physical directions. This changes the former terminal approximations: the default amount remains six pixels instead of a minimum one-cell step, `up` and `down` move vertically, sub-60-ms delays use Chrome's 85-ms default unless `truespeed` is present, and completed finite scrolling leaves its text outside the viewport. Block content keeps its normal boxes and participates in motion.

Text origins absorb machine-precision noise at whole-cell boundaries. Ordinary fractional origins retain their existing floor policy, and the display list keeps its original floating-point coordinates.

Opaque display-list paint replaces covered terminal glyphs with blank cells carrying the overlay background. The source text and display-list operations retain their identity and contents.

Float wrapping applies containing-block padding and indentation to the available float band. List padding does not add a second float inset. Words use the remaining width beside a float before wrapping below it, and outside markers follow the first usable text line. The terminal float gap remains a device policy; justification distributes spaces as whole terminal cells.

Floated raster images cover cells only where the terminal rasterizer paints visible pixels. Its existing seven-bit alpha threshold treats alpha values above 63 as transparent. The display list keeps the original image bytes and alpha; graphical backends can blend them. A transparent float containing an image does not become opaque across its whole box. An explicit background paints that box, and fully opaque images still cover underlying borders within their image rectangle. This differs from the former widget compositor, which treated floated images and their containing floats as opaque boxes.

Rendered fieldset legends follow Chrome alignment: auto margins, physical text alignment and the HTML `align` hint position the legend; `justify-self` does not. Fractional centered bounds remain in the display list. Terminal cell clipping can omit a partially covered blank padding cell beside the text. Condensed fieldsets remove their default padding; an authored border declaration still overrides the condensed user-agent border policy.

Ordinary inline content can paint over a float when it overflows into the float area. Its terminal glyph and hyperlink own the covered cell; a visible float beside wrapped linked text remains unlinked. The display list retains both drawing operations in CSS paint order. This replaces the former compositor's blanket float-over-text layering. Terminal glyph replacement applies to whole cells; a graphical backend can paint these text operations with its own font rasterizer.


Initial capitals use HtmlRenderer's font fitting and exclusion geometry. The terminal measurement provider chooses the existing mini, small, standard or big FIGlet font for the requested physical capital height, while explicit registered font families retain priority. It reports the actual raster ink and the font baseline without stretching a bitmap font. Ordinary terminal glyphs remain on the first cell row of an authored line-height; their input hit boxes follow that row rather than the following blank spacing.

Initial-letter boxes use visible ink width instead of the FIGlet advance's leading blank columns. Ruby annotations affect the first line's capital alignment. This intentionally replaces the former manual four-row drop-cap overlay: the retained ruby example now places its complete four-row R below the annotation row, and its tighter exclusion leaves both annotations on that first text line. The document, links, font registry and event loop remain shared with the normal rendering pipeline.

Missing FIGlet graphemes fall back to their original terminal cells instead of disappearing. Opening punctuation sits at the capital line; other missing graphemes use the font baseline. A combining sequence falls back as one grapheme, and wide characters keep their cell width. This preserves combining marks that the former base-only bitmap rendering discarded, so a missing composed glyph can have a narrower advance than its supported base character. Supported glyph runs still use the native FIGlet renderer, including its spacing, caret advances and rendering-work limit. A missing bitmap glyph is not stretched into a large graphical character.

Percentage margins use the containing block's inline size in CSS pixels on both axes. In the default 8×16 cell profile, a 40-column viewport is 320px wide: a 5% vertical margin is 16px, or one row. The former widget renderer treated that share as two rows. Border-box widths and terminal cell conversion remain separately observable through document geometry; this does not change standalone percentage resolution.

Raster images and border-image sources use HtmlRenderer's sampling and orientation metadata for aligned, clipped and fractional placement. The adapter preserves sharp pixels for `pixelated` and `crisp-edges`; terminal cells still limit the available image resolution.

The legacy `summary::-webkit-details-marker` selector does not hide the marker in the Chrome reference or in this renderer. Use `summary { list-style: none }` to hide it. Authored `summary::marker` content still distinguishes open and closed details.

Generated scroll markers use the document LinkText color by default. The marker group color does not replace that user-agent rule; author colors, `inherit`, `unset` and animations retain their cascade priority. This replaces the former widget group-color fallback. The Chrome color fixture covers mobile, tablet and desktop viewports at DPR 1 and 2; terminal tests cover regular and condensed density at both cell sizes.

Scroll and view timelines use retained document geometry without scheduling clock frames. Fractional opacity follows the native CSS value rather than the former widget rounding (`0.4` and `0.6` in the reference case). A zero-height scrollport keeps the first filled keyframe instead of the former missing-geometry fallback. For nonempty scrollports, the terminal profile retains its one-cell minimum when view-timeline insets consume the available extent; this can remain active where graphical metrics produce an inactive timeline.

Flex shrink distributes fractional shares through the device measurement contract. Equal terminal remainders favor the earlier child: three four-character children in a twelve-cell row with two one-cell gaps receive widths `[4, 3, 3]`, rather than the former `[3, 3, 4]`. Wrapped rows, row gaps and oversized-child placement retain their previous results. Standalone layout keeps the fractional widths; Chrome references cover mobile, tablet and desktop viewports at both pixel densities.

Sized failed images retain their authored allocation in quirks-mode documents, including empty alternatives. The adapter paints borders and clips alternative text within that allocation instead of collapsing an empty image or expanding a nonempty alternative into the former bracketed label. Spaces before and after the image remain separate. Standards-mode nonempty alternatives use the HtmlRenderer fallback described in its documentation.

Flex rows retain CSS minimums and zero shrink instead of the former widget emergency fitting that discarded them. Use `min-width:0;overflow-wrap:anywhere` when text should shrink and break within its allocation. Shrink factors below a total of one do not consume the entire deficit: two twenty-character items with factors `0.4` and `0.2` and zero minimums occupy `[16, 18]` cells in a thirty-cell row, rather than the former `[13, 17]`. Ordinary weighted shrink remains available with explicit zero minimums.

Oversized unbreakable inline lines stay at their directional start edge. A five-cell terminal displays `abcde` from LTR `abcdefghij` and `fghij` from the same RTL source, independently of the requested text alignment. Cell measurement and clipping remain terminal policies; the underlying alignment matches Chrome.

Decorated inline text retains cloned borders on each line or sliced borders at its ends. Terminal viewport clipping also applies when padding is wider than a row. Resolved glyph direction comes from Tui’s paragraph bidi analysis and reaches HtmlRenderer as measurement data; it is separate from semantic source direction and caret affinity. This preserves paired punctuation across supported decorated RTL lines. Complex decorated formatting remains subject to HtmlRenderer’s documented limits.

Resources
---------

 * [Contributing](https://symfony.com/doc/current/contributing/index.html)
 * [Report issues](https://github.com/symfony/symfony/issues) and
   [send Pull Requests](https://github.com/symfony/symfony/pulls)
   in the [main Symfony repository](https://github.com/symfony/symfony)
