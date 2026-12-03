<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Layout;

use Symfony\Component\HtmlRenderer\Content\ReplacedContentInterface;
use Symfony\Component\HtmlRenderer\Css\ColorScheme;
use Symfony\Component\HtmlRenderer\Css\ColorValue;
use Symfony\Component\HtmlRenderer\Css\FloatShapeParser;
use Symfony\Component\HtmlRenderer\Css\GradientParser;
use Symfony\Component\HtmlRenderer\Css\ImageSource;
use Symfony\Component\HtmlRenderer\Css\Length;
use Symfony\Component\HtmlRenderer\Css\PropertySyntax;
use Symfony\Component\HtmlRenderer\Css\RectClipParser;
use Symfony\Component\HtmlRenderer\Css\Selector;
use Symfony\Component\HtmlRenderer\Css\TextIndent;
use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Exception\LengthException;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Html\BoxBuilder;
use Symfony\Component\HtmlRenderer\Html\LanguageDirection;
use Symfony\Component\HtmlRenderer\Hyphenation\HyphenatorInterface;
use Symfony\Component\HtmlRenderer\Hyphenation\LanguageHyphenator;
use Symfony\Component\HtmlRenderer\Paint\BorderImageSource;
use Symfony\Component\HtmlRenderer\Paint\GradientGeometry;
use Symfony\Component\HtmlRenderer\Paint\MaskGeometry;
use Symfony\Component\HtmlRenderer\Paint\OutlineGeometry;
use Symfony\Component\HtmlRenderer\Paint\Transform;
use Symfony\Component\HtmlRenderer\Resource\ImageResource;
use Symfony\Component\HtmlRenderer\Text\CaretGeometry;
use Symfony\Component\HtmlRenderer\Text\Hyphenation;
use Symfony\Component\HtmlRenderer\Text\LineBreaks;
use Symfony\Component\HtmlRenderer\Text\TextRun;
use Symfony\Component\HtmlRenderer\Text\TextSelection;
use Symfony\Component\HtmlRenderer\Vector\SvgDocument;

/**
 * @internal
 */
final class LayoutEngine
{
    /** @var array{key: string, epoch: self, fragment: Fragment, bars: array<array-key, array{bool, bool}>}|null */
    private ?array $retainedFlow = null;
    /** @var array<string, array{?string, ?string}|array{?string, ?string, ?string, ?string, string}> */
    private array $flowOffsets = [];

    private const MAX_FLOW_NODES = 20000;
    private const MAX_FLOW_BYTES = 16777216;

    private const MAX_COLLAPSED_POSITIONS = 5000;
    private const TEXT_STYLE_PROPERTIES = [
        'forced-color-adjust' => true,
        'text-shadow' => true,
        'color' => true,
        'font-family' => true,
        'font-size' => true,
        'font-weight' => true,
        'font-style' => true,
        'font-variant-caps' => true,
        'font-variant-numeric' => true,
        'font-variant-position' => true,
        'letter-spacing' => true,
        'word-spacing' => true,
        'line-height' => true,
        'white-space' => true,
        'text-align' => true,
        'text-align-last' => true,
        'text-justify' => true,
        'word-break' => true,
        'overflow-wrap' => true,
        'hyphens' => true,
        'hyphenate-character' => true,
        'hyphenate-limit-chars' => true,
        'text-emphasis-style' => true,
        'text-emphasis-color' => true,
        'text-emphasis-position' => true,
        'text-decoration' => true,
        'text-decoration-line' => true,
        'text-decoration-style' => true,
        'text-decoration-color' => true,
        'text-decoration-thickness' => true,
        '-webkit-text-fill-color' => true,
        'direction' => true,
        'visibility' => true,
        'pointer-events' => true,
        'caret-color' => true,
        'caret-shape' => true,
        'caret-animation' => true,
        'color-scheme' => true,
        '-renderer-suggestion-value' => true,
    ];

    private const FONT_INPUTS = ['font-family', 'font-size', 'font-weight', 'font-style', 'font-variant-caps', 'font-variant-numeric', 'font-variant-position', 'line-height', 'letter-spacing', 'word-spacing', 'direction'];
    private const FONT_KEYS = ['font-family' => true, 'font-size' => true, 'font-weight' => true, 'font-style' => true, 'font-variant-caps' => true, 'font-variant-numeric' => true, 'font-variant-position' => true, 'line-height' => true, 'letter-spacing' => true, 'word-spacing' => true, 'direction' => true];

    private const GEOMETRY_INPUTS = [
        'margin' => ['margin' => true, 'margin-top' => true, 'margin-right' => true, 'margin-bottom' => true, 'margin-left' => true],
        'padding' => ['padding' => true, 'padding-top' => true, 'padding-right' => true, 'padding-bottom' => true, 'padding-left' => true],
        'scroll-margin' => ['scroll-margin' => true, 'scroll-margin-top' => true, 'scroll-margin-right' => true, 'scroll-margin-bottom' => true, 'scroll-margin-left' => true],
        'scroll-padding' => ['scroll-padding' => true, 'scroll-padding-top' => true, 'scroll-padding-right' => true, 'scroll-padding-bottom' => true, 'scroll-padding-left' => true],
        'borders' => ['border-width' => true, 'border-style' => true, 'border-top-width' => true, 'border-top-style' => true, 'border-right-width' => true, 'border-right-style' => true, 'border-bottom-width' => true, 'border-bottom-style' => true, 'border-left-width' => true, 'border-left-style' => true, '-renderer-inline-decoration' => true],
    ];

    private \SplObjectStorage $tableStructures;
    private \SplObjectStorage $collapsedTables;
    private \SplObjectStorage $collapsedWidths;
    private array $hyphenators = [];
    private array $lengthCache = [];
    /** @var array<string, array{float, float, float, float}>|null */
    private ?array $geometryCache = [];
    private int $geometryCacheBytes = 0;
    private int $geometryCacheMisses = 0;
    /** @var array<string, FontStyle> */
    private array $fonts = [];
    /** @var array{array, array, FontStyle}|null */
    private ?array $lastFont = null;
    /** @var \WeakMap<FontStyle, int|string> */
    private \WeakMap $fontKeys;
    /** @var array<string, int> */
    private array $fontKeyIds = [];
    private array $textMeasurements = [];
    private \WeakMap $markerGutters;
    private \SplObjectStorage $markerNodes;
    private \WeakMap $scrollKeys;
    private \WeakMap $boxOrigins;
    private \WeakMap $paintOrdinals;
    private array $scrollbars = [];
    private array $requiredBars = [];
    /** @var array<int, true> The scroll containers already given their vertical scrollbar early in this layout */
    private array $scrollbarGuesses = [];
    /** Whether the pass may stop early: only while the flow of the pass is placed */
    private bool $guessing = false;
    private bool $hasPickers = false;
    private bool $hasAnchors = false;
    private int $remainingJustificationFragments = 100000;
    private int $remainingInlineFragments = 100000;
    private float $remainingImageShapeWork = 16777216.0;
    private int $remainingShapeFitWork = 16777216;
    private Box $rootBox;
    private FontStyle $rootFont;
    /** @var \WeakMap<Box, TextRun>|null */
    private ?\WeakMap $sourceRuns = null;
    /** @var \WeakMap<Box, array{font: FontStyle, ink: Rect, advance: float, ascent: float, logicalHeight: float}>|null */
    private ?\WeakMap $initialLetters = null;
    private \WeakMap $marginCache;
    /** @var \WeakMap<Fragment, list<array{side: string, bounds: Rect, initial-letter?: true, shape?: FloatShapeGeometry, shape-gap?: float, shape-quantize?: \Closure(float): float}>> Newly generated exclusions in the containing formatting context. */
    private \WeakMap $escapingFloats;
    /** @var \WeakMap<Fragment, MarginStrut> Used non-through margin boundaries, consumed by the containing flow. */
    private \WeakMap $clearanceMargins;
    /** @var \WeakMap<Box, array{height?: float, padding?: array{float, float, float, float}, usedHeight?: float, style?: array<string, string>, horizontal?: float, vertical?: float, minimumOuterWidth?: float, minimumOuterHeight?: float, minimumContentWidth?: float, preferredContentWidth?: float}> */
    private \WeakMap $fieldsetBoxes;
    /** @var \WeakMap<Box, list<Box>>|null */
    private ?\WeakMap $plaintextParagraphs = null;
    private float $viewportWidth = 0.0;
    private float $viewportHeight = 0.0;
    private \SplObjectStorage $positionedBoxes;
    private \WeakMap $anchorSources;
    /** @var \WeakMap<Box, array{0: list<Box>|null, 1?: list<Box>}>|null */
    private ?\WeakMap $preservedParts = null;
    /** @var \WeakMap<Box, bool>|null */
    private ?\WeakMap $uniformNowrap = null;
    private \SplObjectStorage $subgridTracks;

    /** @var \SplObjectStorage<\Dom\Element, list<\Dom\Element>>|null */
    private ?\SplObjectStorage $readingFlows = null;

    /** @var \WeakMap<Box, Fragment>|null */
    private ?\WeakMap $inlineContinuations = null;
    /** The last placements of unchanged blocks and their inputs, kept from one layout to the next */
    private ?\WeakMap $placementReuse = null;
    private ?PlacementReuse $placements = null;
    /** The totals of the shared subtrees of unchanged placements: nodes, text bytes, flow bytes, serialization work and style pool entries */
    private ?\WeakMap $sharedSubtrees = null;
    /** @var \WeakMap<Box, bool> Whether the placement of a box of this layout can be reused */
    private \WeakMap $reusableBoxes;
    /** @var \WeakMap<Box, bool> */
    private \WeakMap $placeableShapes;
    /** @var \WeakMap<Fragment, true> The fragments of reused or reusable placements of this layout */
    private \WeakMap $placementRoots;
    /** @var \WeakMap<Box, float>|null */
    private ?\WeakMap $inlineAdvances = null;
    /** @var \WeakMap<Box, array{float, float, bool}>|null */
    private ?\WeakMap $inlineIndents = null;
    /** @var \WeakMap<Fragment, string>|null */
    private ?\WeakMap $inlineLineKeys = null;
    private bool $collectInlineLines = false;
    private int $inlineLineId = 0;
    /** Whether the next box placed in block flow has a containing block of an automatic height */
    private bool $indefiniteHeight = false;
    private bool $inFlow = false;

    public function __construct(private readonly TextMeasurerInterface $textMeasurer, private readonly ?LayoutMetricsInterface $layoutMetrics = null, private readonly array $colors = [], private readonly string $preferredColorScheme = 'light', private readonly ?HyphenatorInterface $hyphenator = null, private readonly ?\Closure $colorLookup = null, private readonly ?\Symfony\Component\HtmlRenderer\Resource\ResourceCollection $resources = null, private readonly bool $retainFlow = false, private readonly bool $allowUnitlessLengths = false, private readonly float $resolution = 1.0, private readonly bool $forcedColors = false)
    {
        $this->fontKeys = new \WeakMap();
        $this->placeableShapes = new \WeakMap();
    }

    public function layout(Box $box, float $width, float $height): Fragment
    {
        if (!is_finite($width) || !is_finite($height) || $width < 0 || $height < 0) {
            throw new InvalidArgumentException('The viewport must have finite non-negative dimensions.');
        }

        $this->inlineContinuations = $this->inlineAdvances = $this->inlineIndents = $this->inlineLineKeys = null;
        $this->collectInlineLines = false;
        $this->inlineLineId = 0;
        $this->uniformNowrap = null;
        $this->readingFlows = null;
        $witness = $this->retainFlow ? $this->flowWitness($box, $width, $height) : null;
        $previous = $this->retainedFlow;
        $this->retainedFlow = null;
        if (null !== $witness && null !== $previous && $previous['key'] === $witness['key']) {
            $used = clone $previous['epoch'];
            $used->flowOffsets = $witness['offsets'];
            // Placement roots hold no scroll container, so their positions do not depend on the scroll offsets
            $used->placements = $this->placements;
            $root = $used->position($previous['fragment'], new Rect(0.0, 0.0, $width, $height));
            if ($used->requiredBars === $previous['bars']) {
                $this->retainedFlow = $previous;
                $this->readingFlows = $used->readingFlows;

                return $root;
            }
        }

        unset($previous, $used, $root);

        $this->hyphenators = [];
        $this->lengthCache = [];
        $this->geometryCache = [];
        $this->geometryCacheBytes = 0;
        $this->geometryCacheMisses = 0;
        $this->fonts = [];
        $this->lastFont = null;
        $this->plaintextParagraphs = null;
        $this->preservedParts = null;
        $this->fontKeys = new \WeakMap();
        $this->fontKeyIds = [];
        $this->textMeasurements = [];
        $this->hasPickers = false;
        $this->hasAnchors = false;
        $this->remainingJustificationFragments = 100000;
        $this->remainingInlineFragments = 100000;
        $this->remainingImageShapeWork = 16777216.0;
        $this->remainingShapeFitWork = 16777216;
        $this->rootBox = $box;
        $this->sourceRuns = null;
        $this->initialLetters = null;
        $this->marginCache = new \WeakMap();
        $this->escapingFloats = new \WeakMap();
        $this->clearanceMargins = new \WeakMap();
        $this->fieldsetBoxes = new \WeakMap();
        $this->viewportWidth = $width;
        $this->viewportHeight = $height;
        $this->rootFont = new FontStyle();
        $this->rootFont = $this->font($box->style, []);
        $this->placementReuse = null;
        if (null !== $this->placements) {
            $scope = [$width, $height, get_object_vars($this->rootFont)];
            if ($scope !== $this->placements->scope) {
                $this->placements->placements = new \WeakMap();
                $this->placements->positions = new \WeakMap();
                $this->placements->overflows = new \WeakMap();
                $this->placements->margins = new \WeakMap();
                $this->placements->scope = $scope;
            }
            $this->placementReuse = $this->placements->placements;
            // The collapsed margins of a box depend on its subtree, its width and its font, so kept boxes keep them
            $this->marginCache = $this->placements->margins;
        }
        $this->reusableBoxes = new \WeakMap();
        $this->placementRoots = new \WeakMap();
        $this->lengthCache = [];
        $this->geometryCache = [];
        $this->geometryCacheBytes = 0;
        $this->geometryCacheMisses = 0;
        $this->fonts = [];
        $this->lastFont = null;
        $this->plaintextParagraphs = null;
        $this->preservedParts = null;
        $this->fontKeys = new \WeakMap();
        $this->fontKeyIds = [];

        $this->positionedBoxes = new \SplObjectStorage();
        $this->scrollKeys = new \WeakMap();
        $this->boxOrigins = new \WeakMap();
        $this->preparePaintOrder($box);
        $this->scrollbars = $this->requiredBars = [];
        $this->markerGutters = new \WeakMap();
        $this->markerNodes = new \SplObjectStorage();
        if (null !== $this->layoutMetrics) {
            $this->prepareMarkerGutters($box);
        }

        if (null !== $this->layoutMetrics) {
            $this->scanScrollbars($box, []);
        }
        $state = new ScrollbarState();
        $this->scrollbarGuesses = [];
        while (true) {
            $this->fieldsetBoxes = new \WeakMap();
            $this->positionedBoxes = new \SplObjectStorage();
            $this->anchorSources = new \WeakMap();
            $this->subgridTracks = new \SplObjectStorage();
            $this->tableStructures = new \SplObjectStorage();
            $this->collapsedTables = new \SplObjectStorage();
            $this->collapsedWidths = new \SplObjectStorage();
            $this->requiredBars = [];
            foreach ($this->scrollbars as $key => $policy) {
                $this->requiredBars[$key] = ['scroll' === $policy['overflow-x'] && $policy['horizontal'] > 0, 'scroll' === $policy['overflow-y'] && $policy['vertical'] > 0];
            }
            $this->guessing = true;
            try {
                $flow = $this->place($box, 0.0, 0.0, $width, $height, []);
            } catch (ScrollbarGuess $guess) {
                // The pass needs the scrollbar: the next one has it, and the settled state still decides whether it stays
                $this->scrollbars[$guess->key]['y'] = true;
                continue;
            } finally {
                $this->guessing = false;
            }
            // Each container stops at most one pass, so only the passes placed whole count
            $state->begin(\count($this->scrollbars));
            $retainable = null !== $witness && 0 === \count($this->positionedBoxes) && 0 === \count($this->fieldsetBoxes) && 0 === \count($this->subgridTracks) && 0 === \count($this->tableStructures) && !$this->hasPickers && !$this->hasAnchors;
            $epoch = $retainable && $this->flowSize($flow) ? clone $this : null;
            $root = $this->position($flow, new Rect(0.0, 0.0, $width, $height));
            if ($state->settle($this->scrollbars, $this->requiredBars)) {
                if ($retainable && null === $epoch && null !== $this->placements) {
                    // A flow too large to retain keeps no placements either
                    $this->placements->placements = new \WeakMap();
                    $this->placements->positions = new \WeakMap();
                    $this->placements->overflows = new \WeakMap();
                }
                if (null !== $epoch) {
                    $this->retainedFlow = ['key' => $witness['key'], 'epoch' => $epoch, 'fragment' => $flow, 'bars' => $this->requiredBars];
                }

                return $this->hasPickers || $this->hasAnchors ? $this->anchorLayers($root) : $root;
            }
            unset($flow, $epoch, $root);
        }
    }

    /**
     * @return \SplObjectStorage<\Dom\Element, list<\Dom\Element>>|null
     *
     * @internal Logical item ranks are captured before relative offsets, scrolling and transforms
     */
    public function getReadingFlows(): ?\SplObjectStorage
    {
        return $this->readingFlows;
    }

    public function hasRetainedFlow(): bool
    {
        return null !== $this->retainedFlow;
    }

    /**
     * Reuses the placements of unchanged blocks kept by $placements, and keeps the new ones there.
     *
     * The text measurements must stay the same while $placements is used.
     *
     * @internal
     */
    public function reusePlacements(?PlacementReuse $placements): void
    {
        $this->placements = $placements;
    }

    public function __clone()
    {
        $this->retainedFlow = null;
        $this->guessing = false;
        $this->placementReuse = null;
        $this->placements = null;
        $this->inlineContinuations = $this->inlineAdvances = $this->inlineIndents = $this->inlineLineKeys = null;
        $this->collectInlineLines = false;
        $this->inlineLineId = 0;
        $this->fontKeys = clone $this->fontKeys;
        $this->markerGutters = clone $this->markerGutters;
        $this->markerNodes = clone $this->markerNodes;
        $this->scrollKeys = clone $this->scrollKeys;
        $this->boxOrigins = clone $this->boxOrigins;
        $this->paintOrdinals = clone $this->paintOrdinals;
        $this->marginCache = clone $this->marginCache;
        $this->escapingFloats = clone $this->escapingFloats;
        $this->clearanceMargins = clone $this->clearanceMargins;
        $this->fieldsetBoxes = clone $this->fieldsetBoxes;
        $this->positionedBoxes = clone $this->positionedBoxes;
        $this->anchorSources = clone $this->anchorSources;
        $this->subgridTracks = clone $this->subgridTracks;
        $this->tableStructures = clone $this->tableStructures;
        $this->collapsedTables = clone $this->collapsedTables;
        $this->collapsedWidths = clone $this->collapsedWidths;
        $this->sourceRuns = null;
        if (null !== $this->initialLetters) {
            $this->initialLetters = clone $this->initialLetters;
        }
        $this->plaintextParagraphs = null;
        $this->preservedParts = null;
    }

    /**
     * Resolves a document canvas using the root box as its positioning area.
     *
     * @param array<string, string> $style Computed styles of the background source element
     *
     * @internal
     */
    public function canvasBackground(Fragment $root, \Dom\Element $source, array $style): Fragment
    {
        $background = array_filter($style, static fn (string $property): bool => str_starts_with($property, 'background') || \in_array($property, ['color', 'color-scheme', 'image-rendering', 'image-orientation', 'forced-color-adjust'], true), \ARRAY_FILTER_USE_KEY);
        $used = array_replace($root->style, $background);
        if (isset($root->style['forced-color-adjust']) && !isset($background['forced-color-adjust'])) {
            $used['forced-color-adjust'] = 'auto';
        }
        foreach (array_keys($used) as $property) {
            if (str_starts_with($property, 'background') && !\array_key_exists($property, $background)) {
                unset($used[$property]);
            }
        }
        $canvas = new Fragment($source, $root->bounds, $used, null, [], null, null, [], null, null, null, null, null, null, null, null, null, null, null, null, null, $root->paintOrder);

        return new Fragment($source, $root->bounds, $used, null, [], null, null, $this->backgrounds($used, $root->bounds, $this->font($style, []), $canvas), null, null, null, null, null, null, null, null, null, null, null, null, null, $root->paintOrder);
    }

    /** @param list<array{side: string, bounds: Rect, initial-letter?: true, shape?: FloatShapeGeometry, shape-gap?: float, shape-quantize?: \Closure(float): float}> $floats */
    private function place(Box $box, float $x, float $y, float $availableWidth, float $availableHeight, array $inherited, ?float $forcedWidth = null, array $floats = [], ?float $forcedHeight = null, ?float $containingWidth = null, float $inlineAdvance = 0.0, ?float $edgePercentageBase = null): Fragment
    {
        // State hints describe their own element, so children do not inherit them
        foreach (BoxBuilder::STATE_HINTS as $hint) {
            if (isset($inherited[$hint])) {
                $inherited = array_diff_key($inherited, array_flip(BoxBuilder::STATE_HINTS));
                break;
            }
        }
        if (null === $this->placementReuse || $floats || null !== $forcedWidth || null !== $forcedHeight || 0.0 !== $inlineAdvance || $this->collectInlineLines || 'block' !== $box->display || null !== $box->pseudoElement || !$box->node instanceof \Dom\Element || $box === $this->rootBox || isset($this->inlineContinuations[$box]) || isset($this->fieldsetBoxes[$box]) || isset($this->boxOrigins[$box])) {
            return $this->placeBox($box, $x, $y, $availableWidth, $availableHeight, $inherited, $forcedWidth, $floats, $forcedHeight, $containingWidth, $inlineAdvance, $edgePercentageBase);
        }
        $parameters = [$x, $y, $availableWidth, $availableHeight, $inherited, $containingWidth, $edgePercentageBase, $this->indefiniteHeight, $this->inFlow, $this->paintOrdinals[$box] ?? null];
        $placements = $this->placementReuse[$box->node] ?? [];
        // Placements are not moved: geometry computed at another position can differ in its last bits
        foreach ($placements as [$previous, $previousParameters, $previousFragment]) {
            if ($previousParameters === $parameters && $this->samePlacement($previous, $box)) {
                $this->indefiniteHeight = $this->inFlow = false;
                $this->placementRoots[$previousFragment] = true;

                return $previousFragment;
            }
        }
        $effects = $this->placementEffects();
        $fragment = $this->placeBox($box, $x, $y, $availableWidth, $availableHeight, $inherited, $forcedWidth, $floats, $forcedHeight, $containingWidth, $inlineAdvance, $edgePercentageBase);
        if ($effects === $this->placementEffects() && $this->reusablePlacement($box)) {
            // Scrollbars lay a scroll container out once more with less room: keep the other placement of the same content
            $other = array_find($placements, fn (array $placement): bool => $this->samePlacement($placement[0], $box));
            $this->placementReuse[$box->node] = null === $other ? [[$box, $parameters, $fragment]] : [[$box, $parameters, $fragment], $other];
            $this->placementRoots[$fragment] = true;
        } else {
            unset($this->placementReuse[$box->node]);
        }

        return $fragment;
    }

    /** @param list<array{side: string, bounds: Rect, initial-letter?: true, shape?: FloatShapeGeometry, shape-gap?: float, shape-quantize?: \Closure(float): float}> $floats */
    private function placeBox(Box $box, float $x, float $y, float $availableWidth, float $availableHeight, array $inherited, ?float $forcedWidth = null, array $floats = [], ?float $forcedHeight = null, ?float $containingWidth = null, float $inlineAdvance = 0.0, ?float $edgePercentageBase = null): Fragment
    {
        $indefiniteHeight = $this->indefiniteHeight;
        $inFlow = $this->inFlow;
        $this->indefiniteHeight = $this->inFlow = false;
        if (isset($this->inlineContinuations[$box])) {
            $fragment = $this->inlineContinuations[$box];

            return $this->translate($fragment, $x - $fragment->bounds->x, $y - $fragment->bounds->y);
        }
        $inlineRunContext = null;
        $inlineRunContextChecked = false;
        $usedClearanceMargin = null;
        $firstMarginSeparated = false;
        $fieldsetMetrics = $this->fieldsetBoxes[$box] ?? [];
        $forcedHeight ??= $fieldsetMetrics['height'] ?? null;
        $style = array_replace(array_intersect_key($inherited, array_flip(['forced-color-adjust', 'caret-color', 'caret-shape', 'caret-animation', 'text-shadow', 'color', 'font-family', 'font-size', 'font-weight', 'font-style', 'font-variant-caps', 'font-variant-numeric', 'font-variant-position', 'letter-spacing', 'word-spacing', 'line-height', 'white-space', 'visibility', 'text-emphasis-style', 'text-emphasis-color', 'text-emphasis-position', 'text-decoration', 'text-decoration-line', 'text-decoration-style', 'text-decoration-color', 'text-decoration-thickness', '-webkit-text-fill-color', 'text-align', 'text-align-last', 'text-justify', 'word-break', 'overflow-wrap', 'hyphens', 'hyphenate-character', 'hyphenate-limit-chars', 'direction', '-renderer-line-context'])), $box->style);
        $style['display'] = $box->display;
        if ($inFlow && 'inline' === $box->display && null === $box->replacedContent && null === $box->image && '1' !== ($style['-renderer-atomic-inline'] ?? null) && 'none' === ($style['float'] ?? 'none') && !\in_array($style['position'] ?? 'static', ['absolute', 'fixed'], true)) {
            // Sizes do not apply to a box of inline text, even an empty one
            $style['width'] = $style['height'] = 'auto';
        }
        unset($style['-renderer-inline-decoration']);
        if ($this->inlineDecoration($box, $style, $inherited)) {
            $style['-renderer-inline-decoration'] = '1';
        }
        $style = $this->tableOverflow($box, $style);
        unset($style['-renderer-scrollbar-key']);
        $scrollbarKey = $this->scrollbarKey($box, $style);
        if (null !== $scrollbarKey) {
            $style['-renderer-scrollbar-key'] = (string) $scrollbarKey;
        }
        if (isset($style['-renderer-first-line-root'])) {
            $style['-renderer-line-context'] = '0';
        }
        $this->hasAnchors = $this->hasAnchors || null !== $box->anchor;
        $font = $this->font($style, $inherited);
        $lengthWidth = $containingWidth ?? $availableWidth;
        $style['font-size'] = $font->size.'px';
        $style['line-height'] = $font->lineHeight.'px';
        $style['font-style'] = $font->style;
        foreach (['letter-spacing' => $font->letterSpacing, 'word-spacing' => $font->wordSpacing] as $property => $spacing) {
            if (isset($style[$property]) || 0.0 !== $spacing) {
                $style[$property] = $spacing.'px';
            }
        }
        if (!\in_array($style['text-decoration-thickness'] ?? 'auto', ['auto', 'from-font'], true)) {
            $thickness = $this->length($style['text-decoration-thickness'], $font->size, $font, 'text-decoration-thickness', true, false);
            $style['text-decoration-thickness'] = null === $thickness ? 'auto' : max(0.0, $thickness).'px';
        }
        if ($this->isFieldset($box)) {
            return $this->fieldset($box, $style, $x, $y, $availableWidth, $availableHeight, $inherited, $forcedWidth, $forcedHeight, $lengthWidth, $font);
        }
        if (null === $box->replacedContent && \in_array($box->display, ['table', 'inline-table'], true) && array_any($box->children, fn (Box $child): bool => $this->isCaption($child))) {
            return $this->captionedTable($box, $style, $x, $y, $availableWidth, $availableHeight, $inherited, $forcedWidth, $forcedHeight, $lengthWidth);
        }
        $origin = $this->boxOrigins[$box] ?? $box;
        if (\in_array($box->display, ['table', 'inline-table'], true) && 'collapse' === ($style['border-collapse'] ?? 'separate')) {
            $this->collapsedTable($box, $style, $lengthWidth, $font);
        }
        if (isset($this->collapsedWidths[$origin])) {
            $style['-renderer-collapsed-border'] = '1';
        }
        $marginInfo = $this->collapsedMargins($box, $edgePercentageBase ?? $lengthWidth, $font, 0, \in_array($inherited['display'] ?? '', ['flex', 'inline-flex', 'grid', 'inline-grid'], true), $forcedWidth);
        $margin = $marginInfo['margin'];
        $padding = $this->padding($box, $style, $edgePercentageBase ?? $lengthWidth, $font);
        $borders = $this->collapsedWidths[$origin] ?? $this->borders($style, $lengthWidth, $font);
        $style = self::borderWidthKeywords($style);
        foreach (['top', 'right', 'bottom', 'left'] as $index => $edge) {
            $style['border-'.$edge.'-width'] = 0.0 === $borders[$index] ? '0px' : \sprintf('%.17Hpx', $borders[$index]);
            $style['padding-'.$edge] = 0.0 === $padding[$index] ? '0px' : \sprintf('%.17Hpx', $padding[$index]);
        }
        $x += $margin[3];
        $y += $margin[0];
        $boxHorizontal = $padding[1] + $padding[3] + $borders[1] + $borders[3];
        $boxVertical = $padding[0] + $padding[2] + $borders[0] + $borders[2];
        $reserved = $this->scrollbarInsets($scrollbarKey);
        $horizontal = $boxHorizontal + $reserved[1] + $reserved[3];
        $vertical = $boxVertical + $reserved[0] + $reserved[2];
        $paragraphMeasurement = !$box->children && (null !== $box->text || $box->node instanceof \Dom\Text) ? [] : null;
        $naturalWidth = null;
        if (null !== $box->replacedContent && 'auto' === strtolower(trim($style['width'] ?? 'auto')) && null === $forcedWidth) {
            $naturalWidth = null !== $box->replacedContent->getIntrinsicSize()->aspectRatio ? $this->imageIntrinsicWidth($box, $font, $box->replacedContent, $availableWidth, $availableHeight) : $box->replacedContent->getIntrinsicSize()->preferredWidth;
        } elseif (null !== $box->image && 'auto' === strtolower(trim($style['width'] ?? 'auto')) && null === $forcedWidth) {
            $naturalWidth = $this->imageIntrinsicWidth($box, $font, $box->image, $availableWidth, $availableHeight) + ('border-box' === ($style['box-sizing'] ?? '') ? $boxHorizontal : 0.0);
        } elseif (\in_array($box->display, ['inline', 'inline-block', 'inline-flex', 'inline-grid', 'inline-table', 'ruby', 'ruby-pair'], true) && 'auto' === strtolower(trim($style['width'] ?? 'auto')) && null === $forcedWidth) {
            $inlineBase = $box->children && isset($style['-renderer-inline-decoration']) ? $lengthWidth : null;
            // A plain inline box can break anywhere it needs, so its minimum width is not measured
            $breaksAnywhere = 'inline' === $box->display && '1' !== ($style['-renderer-atomic-inline'] ?? null) && !\in_array($style['white-space'] ?? 'normal', ['pre', 'nowrap'], true);
            $minimumWidth = $breaksAnywhere ? 0.0 : $this->minimumWidth($box, $font, $paragraphMeasurement, $inlineAdvance, $inlineBase);
            // Without a first measurement, a text measurer that changes the text it measures gets the new text measured again
            $source = $breaksAnywhere && ($box->node instanceof \Dom\Element || null === $box->text && $box->node instanceof \Dom\Text) ? $box->node : null;
            $measured = $source?->textContent;
            $intrinsicWidth = $this->intrinsicWidth($box, $font, $paragraphMeasurement, $inlineAdvance, $inlineBase);
            if (null !== $source && $measured !== $source->textContent) {
                $intrinsicWidth = $this->intrinsicWidth($box, $font, $paragraphMeasurement, $inlineAdvance, $inlineBase);
            }
            $availableWidth = max($minimumWidth + $horizontal + $margin[1] + $margin[3], min($availableWidth, $intrinsicWidth + $horizontal + $margin[1] + $margin[3]));
        }
        $intrinsic = null === $forcedWidth ? $this->intrinsicKeywordWidth($box, $font, $style['width'] ?? 'auto', max(0.0, $availableWidth - $margin[1] - $margin[3] - $horizontal), $lengthWidth, $horizontal) : null;
        if (null !== $intrinsic) {
            $intrinsic = $this->layoutMetrics?->constrainLength($intrinsic + $horizontal, 'width', false) ?? $intrinsic + $horizontal;
        }
        $specified = $forcedWidth ?? $naturalWidth ?? $intrinsic ?? $this->length($style['width'] ?? 'auto', $lengthWidth, $font, 'width');
        $naturalReplacedWidth = null !== $box->replacedContent && null !== $naturalWidth;
        $includesChrome = null !== $forcedWidth || null !== $intrinsic || 'border-box' === ($style['box-sizing'] ?? '') && !$naturalReplacedWidth;
        $width = null === $specified ? max(0.0, $availableWidth - $margin[1] - $margin[3]) : max(0.0, $specified + ($includesChrome ? 0.0 : $boxHorizontal));
        $width = $this->constrain($width, $fieldsetMetrics['style'] ?? $style, 'width', $lengthWidth, $font, $fieldsetMetrics['horizontal'] ?? $boxHorizontal);
        $width = max($width, $fieldsetMetrics['minimumOuterWidth'] ?? 0.0);
        if ($this->layoutMetrics instanceof MarginBoxMetricsInterface && null === $forcedWidth && null === $box->topLayer && \in_array($box->display, ['block', 'flow-root', 'list-item', 'flex', 'grid'], true) && 'none' === ($style['float'] ?? 'none') && !\in_array($style['position'] ?? 'static', ['absolute', 'fixed'], true) && !\in_array($inherited['display'] ?? '', ['flex', 'inline-flex', 'grid', 'inline-grid'], true)) {
            $left = $margin[3];
            $margin = $this->marginBox($style, $lengthWidth, $font, $width, $horizontal, $margin);
            $x += $margin[3] - $left;
        }
        if ((isset($style['margin']) || isset($style['margin-left']) || isset($style['margin-right']) || 'rtl' === ($inherited['direction'] ?? 'ltr')) && null === $box->topLayer && \in_array($box->display, ['block', 'flow-root', 'list-item', 'flex', 'grid'], true) && 'none' === ($style['float'] ?? 'none') && !\in_array($style['position'] ?? 'static', ['absolute', 'fixed'], true) && !\in_array($inherited['display'] ?? '', ['flex', 'inline-flex', 'grid', 'inline-grid'], true)) {
            $x += $this->autoMarginOffset($style, $margin, $availableWidth - $width, $inherited['direction'] ?? 'ltr');
        }
        $gutterWidth = $reserved[1] + $reserved[3];
        if ($gutterWidth > max(0.0, $width - $boxHorizontal)) {
            $ratio = max(0.0, $width - $boxHorizontal) / $gutterWidth;
            $reserved[1] *= $ratio;
            $reserved[3] *= $ratio;
            $horizontal = $boxHorizontal + $reserved[1] + $reserved[3];
        }
        $innerWidth = max(0.0, $width - $horizontal);
        $innerX = $x + $padding[3] + $borders[3] + $reserved[3];
        $innerY = $y + $padding[0] + $borders[0] + $reserved[0];
        $indent = isset($style['text-indent']) ? $this->textIndent($box, $style, $innerWidth, $font, $padding) : null;
        $indent = $this->inlineIndents[$box] ?? $indent;
        if (\in_array($box->display, ['inline', 'ruby'], true)) {
            $edge = 'rtl' === ($style['direction'] ?? 'ltr') ? 1 : 3;
            $inlineAdvance += $padding[$edge] + $borders[$edge] + $reserved[$edge];
        }
        // A percentage of a containing block of an automatic height behaves as auto, like CSS 2 in standards mode
        if ($indefiniteHeight && null === $forcedHeight && str_contains($style['height'] ?? '', '%') && !\in_array($style['position'] ?? 'static', ['absolute', 'fixed'], true)) {
            $style['height'] = 'auto';
        }
        $heightBasis = $forcedHeight ?? $this->length($style['height'] ?? 'auto', $availableHeight, $font, 'height', true);
        $usedContentHeight = null === $heightBasis ? null : max(0.0, $heightBasis - (null !== $forcedHeight || 'border-box' === ($style['box-sizing'] ?? '') ? $boxVertical : 0.0) - $reserved[0] - $reserved[2]);
        $ratioHeight = null;
        if (isset($style['aspect-ratio']) && null === $heightBasis && !$fieldsetMetrics && 'none' === ($style['float'] ?? 'none') && !\in_array($style['position'] ?? 'static', ['absolute', 'fixed'], true) && !isset($style['column-count']) && !isset($style['column-width']) && null === $box->image && null === $box->replacedContent && \in_array($box->display, ['block', 'flow-root', 'list-item'], true) && !\in_array($inherited['display'] ?? '', ['flex', 'inline-flex', 'grid', 'inline-grid'], true) && 'horizontal-tb' === ($style['writing-mode'] ?? 'horizontal-tb') && !isset($style['contain']) && !isset($style['content-visibility']) && null !== $ratio = $this->imageRatio($box)) {
            $ratioHeight = 'border-box' === ($style['box-sizing'] ?? '') ? $width / $ratio : $innerWidth / $ratio + $vertical;
            $ratioHeight = $this->constrain($ratioHeight, $style, 'height', $availableHeight, $font, $boxVertical);
            $usedContentHeight = max(0.0, $ratioHeight - $vertical);
        }
        $childAvailableHeight = $usedContentHeight ?? $availableHeight;
        $children = [];
        $contentHeight = 0.0;
        $contentLayout = null;
        $surfaceBackground = null;
        $replacementIndex = null;
        $ratioContent = null !== $box->replacedContent?->getIntrinsicSize()->aspectRatio;
        if (null !== $box->image || $ratioContent) {
            $style['-renderer-replaced'] = '1';
        }
        if (null !== $box->replacedContent) {
            $specifiedContentHeight = $forcedHeight ?? $this->length($style['height'] ?? 'auto', $availableHeight, $font, 'height', true);
            $contentRoom = null === $specifiedContentHeight ? max(0.0, $availableHeight - $vertical) : max(0.0, $specifiedContentHeight - (null !== $forcedHeight || 'border-box' === ($style['box-sizing'] ?? '') ? $boxVertical : 0.0) - $reserved[0] - $reserved[2]);
            if (!$ratioContent && null === $specifiedContentHeight) {
                $contentRoom = max($contentRoom, $box->replacedContent->getIntrinsicSize()->height);
            }
            if (null !== $maximumHeight = $this->length($style['max-height'] ?? 'none', $availableHeight, $font, 'max-height', true)) {
                $contentRoom = min($contentRoom, max(0.0, $maximumHeight - ('border-box' === ($style['box-sizing'] ?? '') ? $boxVertical : 0.0) - $reserved[0] - $reserved[2]));
            }
            if ($ratioContent) {
                if (null === $specifiedContentHeight) {
                    $ratio = $this->imageRatio($box);
                    $intrinsic = $box->replacedContent->getIntrinsicSize();
                    $roundoff = 4 * \PHP_FLOAT_EPSILON * max(1.0, abs($innerWidth), abs($intrinsic->preferredWidth));
                    if (null === $ratio && 'auto' === strtolower(trim($style['width'] ?? 'auto')) && abs($innerWidth - $intrinsic->preferredWidth) <= $roundoff) {
                        $contentRoom = $intrinsic->height;
                    } else {
                        $contentRoom = null !== $ratio && 'border-box' === ($style['box-sizing'] ?? '') ? max(0.0, ($innerWidth + $boxHorizontal) / $ratio - $boxVertical) : $innerWidth / ($ratio ?? $intrinsic->aspectRatio);
                    }
                    $contentRoom = $this->layoutMetrics?->constrainLength($contentRoom, 'height', true) ?? $contentRoom;
                }
                $contentHeight = $contentRoom;
                $replacementIndex = \count($children);
                $children[] = new Fragment($box->node, new Rect($innerX, $innerY, $innerWidth, $contentHeight));
            } else {
                $contentLayout = $box->replacedContent->layout($innerWidth, $contentRoom);
                $surfaceBackground = $contentLayout->background;
                if (null !== $surfaceBackground) {
                    $contentLayout = new \Symfony\Component\HtmlRenderer\Content\ContentLayout($contentLayout->height, $contentLayout->displayList, $contentLayout->clipToBounds);
                }
                $contentHeight = $contentLayout->height;
                $children[] = new Fragment($box->node, new Rect($innerX, $innerY, $innerWidth, $contentHeight), array_intersect_key($style, array_flip(['forced-color-adjust', 'color', 'visibility', 'pointer-events'])), null, [], null, null, [], null, null, null, null, null, null, $contentLayout);
            }
        }
        if (null !== $box->image) {
            $imageHeight = $this->length($style['height'] ?? 'auto', $availableHeight, $font, 'height', true);
            $ratio = $this->imageRatio($box);
            $borderBox = 'border-box' === ($style['box-sizing'] ?? '');
            $contentHeight = null !== $imageHeight ? max(0.0, $imageHeight - ($borderBox ? $boxVertical : 0.0)) : (null !== $ratio && $borderBox ? max(0.0, ($innerWidth + $boxHorizontal) / $ratio - $boxVertical) : $innerWidth / ($ratio ?? $box->image->width / $box->image->height));
            if (null === $imageHeight) {
                $contentHeight = $this->layoutMetrics?->constrainLength($contentHeight, 'height', true) ?? $contentHeight;
            }
            $replacementIndex = \count($children);
            $children[] = new Fragment($box->node, new Rect($innerX, $innerY, $innerWidth, max(0.0, $contentHeight)), array_intersect_key($style, array_flip(['forced-color-adjust', 'color', 'image-rendering'])), null, [], $box->image);
        }
        $text = $box->text ?? ($box->node instanceof \Dom\Text ? $box->node->textContent : null);
        if (null !== $text && null !== $initialGlyph = $this->initialLetters[$box] ?? null) {
            $usedFont = $initialGlyph['font'];
            $ink = $initialGlyph['ink'];
            $lineStyle = array_intersect_key($style, self::TEXT_STYLE_PROPERTIES);
            $lineStyle['font-family'] = $usedFont->family;
            $lineStyle['font-size'] = \sprintf('%.17Hpx', $usedFont->size);
            $lineStyle['line-height'] = \sprintf('%.17Hpx', $usedFont->lineHeight);
            $lineStyle['font-weight'] = (string) $usedFont->weight;
            $lineStyle['font-style'] = $usedFont->style;
            $lineStyle['direction'] = $usedFont->direction;
            $lineStyle['letter-spacing'] = \sprintf('%.17Hpx', $usedFont->letterSpacing);
            $lineStyle['word-spacing'] = \sprintf('%.17Hpx', $usedFont->wordSpacing);
            $lineStyle['font-variant-caps'] = $usedFont->variantCaps;
            $lineStyle['font-variant-numeric'] = $usedFont->variantNumeric;
            $lineStyle['font-variant-position'] = $usedFont->variantPosition;
            $lineStyle['-renderer-baseline'] = (string) $initialGlyph['ascent'];
            $lineStyle['-renderer-text-paint-offset'] = \sprintf('%.17H', $initialGlyph['ascent'] + $ink->y);
            $lineStyle['-renderer-text-paint-height'] = \sprintf('%.17H', $ink->height);
            $lineStyle['-renderer-text-advance'] = \sprintf('%.17H', $initialGlyph['advance']);
            $run = $this->sourceRuns[$box] ?? new TextRun(0, preg_match_all('/\\X/u', $text) ?: 0, $box->selection);
            $children[] = new Fragment($box->node, new Rect($innerX - $ink->x, $innerY - $ink->y - $initialGlyph['ascent'], $ink->width, $initialGlyph['logicalHeight']), $lineStyle, $text, [], null, null, [], $run, $box->pseudoElement);
            $contentHeight = $ink->height;
        } elseif (null !== $text) {
            $textFont = isset($style['-renderer-paragraph-direction']) && !isset($style['-renderer-paragraph-isolate']) ? self::paragraphFont($font, $style['-renderer-paragraph-direction']) : $font;
            $paragraphDirections = 'plaintext' === ($style['unicode-bidi'] ?? 'normal') ? [] : null;
            $text = self::preparedWhitespace($text, $box->style);
            $emphasisMark = isset($style['text-emphasis-style']) ? \Symfony\Component\HtmlRenderer\Css\TextEmphasis::mark($style['text-emphasis-style']) : null;
            [$emphasisHeight, $emphasisExtra, $emphasisLeading] = null === $emphasisMark ? [0.0, 0.0, 0.0] : $this->emphasisGeometry($font, $emphasisMark);
            $lineExtent = $font->lineHeight + $emphasisExtra;
            $lineWidth = static fn (int $index): float => FlowGeometry::interval($floats, $innerX, $innerY + $index * $lineExtent, $innerWidth, $lineExtent, true)[1];
            $prepared = $this->hyphenate(self::preparedWhitespace($text, $style), $box, $style);
            if ('1' === ($style['-renderer-collapse-leading-space'] ?? null)) {
                $prepared = ltrim($prepared, 'pre-line' === ($style['white-space'] ?? 'normal') ? " \t\r\f" : " \t\r\n\f");
            }
            $tabs = \in_array($style['white-space'] ?? 'normal', ['pre', 'pre-wrap', 'break-spaces'], true) && str_contains($prepared, "\t") ? $this->tabSize($style, $font) : null;
            $shadowRun = isset($style['text-shadow']) && 'none' !== strtolower(trim($style['text-shadow']));
            $hasRun = isset($this->sourceRuns[$box]) || null !== $tabs || $shadowRun || null !== $box->selection || null === $box->pseudoElement && $box->node instanceof \Dom\Element && ('textarea' === $box->node->localName || 'input' === $box->node->localName && !\in_array(strtolower($box->node->getAttribute('type') ?? 'text'), ['checkbox', 'radio', 'range', 'color', 'file', 'hidden', 'button', 'submit', 'reset', 'image'], true));
            $sourceLines = $hasRun && ($prepared !== $text || str_contains($text, "\u{00AD}")) ? [] : null;
            $lineIndents = null;
            $lines = $this->lines($prepared, $innerWidth, $textFont, $style['white-space'] ?? 'normal', $lineWidth, $style['word-break'] ?? 'normal', $this->hyphenCharacter($style), $sourceLines, \in_array($style['overflow-wrap'] ?? '', ['anywhere', 'break-word'], true), $paragraphMeasurement, $tabs, $inlineAdvance, $paragraphDirections, $indent, $lineIndents);
            $sourceGraphemes = null;
            $mappedCursor = 0;
            $sourceByte = $sourceOffset = 0;
            foreach ($lines as $lineIndex => $line) {
                $lineFont = isset($paragraphDirections[$lineIndex]) ? self::paragraphFont($textFont, $paragraphDirections[$lineIndex][0]) : $textFont;
                if (isset($style['-renderer-line-context']) && ('1' === $style['-renderer-line-context'] || $lineIndex > 0)) {
                    $style['-renderer-line-crossed'] = '1';
                }
                $run = null;
                if ($hasRun) {
                    if (null !== $sourceLines) {
                        if (null === $sourceGraphemes) {
                            preg_match_all('/\X/u', $text, $sourceMatches);
                            $sourceGraphemes = $sourceMatches[0];
                        }
                        $run = TextRun::fromPreparedLine($sourceGraphemes, $sourceLines[$lineIndex], $line, $mappedCursor, $box->selection, $lineIndex > 0);
                    } else {
                        if ($lineIndex > 0 && isset($text[$sourceByte]) && \in_array($text[$sourceByte], ["\r", "\n"], true)) {
                            $sourceByte += "\r\n" === substr($text, $sourceByte, 2) ? 2 : 1;
                            ++$sourceOffset;
                        }
                        $found = '' === $line ? $sourceByte : strpos($text, $line, $sourceByte);
                        $found = false === $found ? $sourceByte : $found;
                        $start = $sourceOffset + (preg_match_all('/\X/u', substr($text, $sourceByte, $found - $sourceByte)) ?: 0);
                        $end = $start + (preg_match_all('/\X/u', $line) ?: 0);
                        $run = new TextRun($start, $end, $box->selection);
                        $sourceOffset = $end;
                        $sourceByte = $found + \strlen($line);
                    }
                }
                if (null !== $run && isset($this->sourceRuns[$box])) {
                    $sourceRun = $this->sourceRuns[$box];
                    $offsets = null !== $run->sourceOffsets ? array_map($sourceRun->toSource(...), $run->sourceOffsets) : (null === $sourceRun->sourceOffsets ? null : \array_slice($sourceRun->sourceOffsets, $run->start, $run->end - $run->start + 1));
                    $run = new TextRun($sourceRun->toSource($run->start), $sourceRun->toSource($run->end), $run->selection, $offsets, $run->caretPositions);
                }
                $tabLine = null !== $tabs && str_contains($line, "\t") ? $this->tabLine($line, $lineFont, $tabs, 0 === $lineIndex ? $inlineAdvance : 0.0) : null;
                $metrics = $tabLine['metrics'] ?? $this->measureText($line, $lineFont);
                if ($shadowRun && null !== $run && null !== $metrics->caretPositions) {
                    $run = new TextRun($run->start, $run->end, $run->selection, $run->sourceOffsets, $metrics->caretPositions);
                }

                $lineStyle = array_intersect_key($style, self::TEXT_STYLE_PROPERTIES);
                if (null !== $paragraphDirections || isset($style['-renderer-paragraph-direction'])) {
                    $lineStyle['direction'] = $lineFont->direction;
                    $lineStyle['-renderer-paragraph-direction'] = $lineFont->direction;
                }
                if (isset($style['-renderer-first-line-origin']) && 0 === (int) ($style['-renderer-line-context'] ?? 0) && 0 === $lineIndex) {
                    foreach (['color', '-webkit-text-fill-color', 'text-decoration-line', 'text-decoration-style', 'text-decoration-color', 'text-decoration-thickness'] as $property) {
                        if (isset($style['-renderer-first-line-'.$property])) {
                            $value = $style['-renderer-first-line-'.$property];
                            if ('text-decoration-line' === $property) {
                                $decorations = array_unique(array_filter(explode(' ', ($lineStyle[$property] ?? 'none').' '.$value), static fn (string $line): bool => 'none' !== $line && '' !== $line));
                                $value = implode(' ', $decorations) ?: 'none';
                            }
                            $lineStyle[$property] = $value;
                        }
                    }
                }
                $lineStyle['-renderer-baseline'] = \sprintf('%.17H', self::textBaseline($lineFont, $metrics));
                $hitTop = self::textBaseline($lineFont, $metrics) - $metrics->ascent;
                $lineStyle['-renderer-text-hit-top'] = \sprintf('%.17H', $this->textHitTop($hitTop, $lineFont));
                $lineStyle['-renderer-text-hit-height'] = \sprintf('%.17H', $metrics->ascent + $metrics->descent);
                $lineStyle['-renderer-text-hit-box-height'] = \sprintf('%.17H', min($lineFont->lineHeight, $metrics->normalLineHeight ?? $lineFont->lineHeight));
                [$lineX, $lineRoom] = FlowGeometry::interval($floats, $innerX, $innerY + $contentHeight, $innerWidth, $lineFont->lineHeight, true);
                if (null !== $lineIndents) {
                    [$lineX, $lineRoom] = self::indentInterval($lineX, $lineRoom, $lineIndents[$lineIndex], $lineFont->direction);
                }
                $alignment = $style['text-align'] ?? 'start';
                if ($lineIndex === \count($lines) - 1 || ($paragraphDirections[$lineIndex][1] ?? false)) {
                    $alignment = $style['text-align-last'] ?? ('justify' === $alignment ? 'start' : $alignment);
                }
                $mode = $style['text-justify'] ?? 'auto';
                if ('justify' === $alignment && 'none' === $mode) {
                    $alignment = 'start';
                }
                $lineX += InlineAlignment::offset($lineRoom, $metrics->width, $alignment, $lineFont->direction);
                $interCharacter = 'inter-character' === $mode || 'auto' === $mode && !str_contains(trim($line), ' ') && LineBreaks::isIdeographic($line);
                $words = [];
                if ('justify' === $alignment && 'none' !== $mode) {
                    if ($interCharacter) {
                        $words = $this->emergencyPieces($line, $lineFont);
                    } else {
                        $words = preg_split('/ +/', trim($line), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
                        if (null !== $allowed = $this->atomicBreaks($line, $lineFont)) {
                            $parts = preg_split('/( +)/u', $line, -1, \PREG_SPLIT_DELIM_CAPTURE | \PREG_SPLIT_NO_EMPTY) ?: [];
                            $words = array_values(array_filter(LineBreaks::atomicTokens($parts, $allowed), static fn (string $part): bool => '' !== trim($part, ' ')));
                        }
                    }
                }
                $lineStart = \count($children);
                if (null !== $tabLine) {
                    array_push($children, ...$this->tabFragments($tabLine, $box, $lineX, $innerY + $contentHeight, $lineStyle, $lineFont, $run));
                } elseif (\count($words) > 1 && $lineRoom > $metrics->width) {
                    $widths = array_map(fn (string $word): float => $this->measureText($word, $lineFont)->width, $words);
                    $gap = ($lineRoom - array_sum($widths)) / (\count($words) - 1);
                    $gaps = $this->distribute(array_fill(0, \count($words) - 1, $gap), false);
                    $wordByte = 0;
                    foreach ($words as $index => $word) {
                        $wordRun = null;
                        if (null !== $run) {
                            $wordByte = strpos($line, $word, $wordByte);
                            $wordStart = preg_match_all('/\X/u', substr($line, 0, $wordByte)) ?: 0;
                            $wordRun = $run->slice($wordStart, preg_match_all('/\X/u', $word) ?: 0);
                            $wordByte += \strlen($word);
                        }
                        $children[] = new Fragment($box->node, new Rect($lineX, $innerY + $contentHeight, $widths[$index], $lineFont->lineHeight), $lineStyle, $word, [], null, null, [], $wordRun, $box->pseudoElement);
                        $lineX += $widths[$index] + ($gaps[$index] ?? 0.0);
                    }
                } else {
                    $children[] = new Fragment($box->node, new Rect($lineX, $innerY + $contentHeight, $metrics->width, $lineFont->lineHeight), $lineStyle, $line, [], null, null, [], $run, $box->pseudoElement);
                }
                if (null !== $emphasisMark && $emphasisHeight > 0) {
                    $parts = array_splice($children, $lineStart);
                    array_push($children, ...$this->emphasizeLine($parts, $lineFont, $style, $emphasisMark, $emphasisHeight, $emphasisExtra, $emphasisLeading));
                }
                $contentHeight += $lineFont->lineHeight + $emphasisExtra;
            }
        }
        if (null !== $box->selection) {
            $children = $this->caretAffinity($children);
        }
        if (isset($style['-renderer-line-context']) && isset($lines) && \count($lines) > 1) {
            $style['-renderer-line-context'] = '1';
            $style['-renderer-line-crossed'] = '1';
        }
        unset($paragraphMeasurement);
        $visible = null !== $box->replacedContent ? [] : array_values(array_filter('plaintext' === ($style['unicode-bidi'] ?? 'normal') ? $this->plaintextChildren($box) : $box->children, static fn (Box $child): bool => 'none' !== $child->display));
        $readingFlow = $style['reading-flow'] ?? 'normal';
        if ('source-order' === $readingFlow && (!\in_array($box->display, ['inline', 'ruby'], true) || \in_array($inherited['display'] ?? '', ['flex', 'inline-flex', 'grid', 'inline-grid'], true))) {
            $this->recordReadingFlow($box, $visible);
        }
        $positioned = array_values(array_filter($visible, static fn (Box $child): bool => null !== $child->topLayer || \in_array($child->style['position'] ?? 'static', ['absolute', 'fixed'], true)));
        $boxes = array_values(array_filter($visible, static fn (Box $child): bool => null === $child->topLayer && !\in_array($child->style['position'] ?? 'static', ['absolute', 'fixed'], true)));
        $sourcePositions = false;
        if ($positioned && null !== $specified && null === $intrinsic && \in_array($box->display, ['block', 'flow-root'], true) && null === $box->topLayer && 'fixed' !== ($style['position'] ?? 'static') && !$fieldsetMetrics && !isset($style['column-count']) && !isset($style['column-width']) && 'horizontal-tb' === ($style['writing-mode'] ?? 'horizontal-tb') && 'ltr' === ($style['direction'] ?? 'ltr') && 'normal' === ($style['unicode-bidi'] ?? 'normal') && \in_array($style['text-align'] ?? 'start', ['start', 'left'], true) && \in_array($style['text-align-last'] ?? 'auto', ['auto', 'start', 'left'], true) && \in_array($style['text-indent'] ?? '0', ['0', '0px'], true) && $font->lineHeight > 0 && !array_any($floats, static fn (array $float): bool => isset($float['shape']))) {
            $allowUnitless = $this->allowUnitlessLengths;
            $plainWidth = static fn (string $value): bool => !str_contains($value, '(') && is_finite((float) $value) && (float) $value >= 0 && (PropertySyntax::matches('<length-percentage>', $value) || $allowUnitless && is_numeric($value));
            $transformed = static fn (array $values): bool => array_any(['transform', 'translate', 'rotate', 'scale'], static fn (string $property): bool => 'none' !== ($values[$property] ?? 'none'));
            $sourcePositions = $plainWidth($style['width'] ?? 'auto') && !$transformed($style);
            foreach ($visible as $child) {
                if (!$sourcePositions || $transformed($child->style) || null !== $child->topLayer) {
                    $sourcePositions = false;
                    break;
                }
                if ('absolute' === ($child->style['position'] ?? 'static')) {
                    if (!\in_array($child->display, ['inline', 'block'], true) || '1' === ($child->style['-renderer-atomic-inline'] ?? null) || null !== $child->pseudoElement || null !== $child->image || null !== $child->replacedContent || null !== $child->selection || null !== $child->anchor || $child->anchorReferences || $child->positionTries || 'ltr' !== ($child->style['direction'] ?? 'ltr') || 'normal' !== ($child->style['unicode-bidi'] ?? 'normal') || !$plainWidth($child->style['width'] ?? 'auto')) {
                        $sourcePositions = false;
                        break;
                    }
                } elseif (!\in_array($child->style['float'] ?? 'none', ['left', 'right'], true) || 'static' !== ($child->style['position'] ?? 'static') || 'none' !== ($child->style['shape-outside'] ?? 'none') || 'none' !== ($child->style['clear'] ?? 'none')) {
                    $sourcePositions = false;
                    break;
                }
            }
            if ($sourcePositions) {
                $boxes = $visible;
            }
        }
        if (!\in_array($box->display, ['inline', 'ruby'], true)) {
            $boxes = InlineFormatting::collapseWhitespace($boxes, $this->copiedBox(...), $style['white-space'] ?? 'normal');
        }
        $gap = max(0.0, $this->length($style['gap'] ?? '0', $innerWidth, $font) ?? 0.0);
        if (null !== $contentLayout) {
            // The atomic content leaf participates in ordinary overflow and painting.
        } elseif ('ruby-pair' === $box->display) {
            [$children, $rubyWidth, $contentHeight, $baseline] = $this->rubyPair($boxes, $innerX, $innerY, $style);
            $width = $rubyWidth + $horizontal;
            $style['-renderer-ruby-baseline'] = (string) ($baseline + $padding[0] + $borders[0]);
        } elseif (\in_array($box->display, ['block', 'flow-root', 'list-item'], true) && null !== $columns = $this->columnSpecification($style, $innerWidth, $font)) {
            [$columnChildren, $contentHeight] = $this->columns($boxes, $innerX, $innerY, $innerWidth, $availableHeight, $style, $font, $vertical, $columns, $reserved[0] + $reserved[2]);
            array_push($children, ...$columnChildren);
        } elseif (\in_array($box->display, ['table', 'inline-table'], true)) {
            [$tableChildren, $contentHeight, $tableWidth] = $this->table($box, $innerX, $innerY, $innerWidth, $availableHeight, $style, $font);
            array_push($children, ...$tableChildren);
            $width = 'auto' === ($style['width'] ?? 'auto') && null === $forcedWidth ? $tableWidth + $horizontal : max($width, $tableWidth + $horizontal);
        } elseif (\in_array($box->display, ['flex', 'inline-flex'], true)) {
            [$flexChildren, $contentHeight] = $this->flex($box, $boxes, $innerX, $innerY, $innerWidth, $childAvailableHeight, $style, $font, $vertical, $reserved[0] + $reserved[2], $usedContentHeight, $positioned);
            array_push($children, ...$flexChildren);
        } elseif (\in_array($box->display, ['grid', 'inline-grid'], true)) {
            $autoGridWidth = \in_array($style['writing-mode'] ?? 'horizontal-tb', ['vertical-rl', 'vertical-lr'], true) && null === $forcedWidth && 'auto' === strtolower(trim($style['width'] ?? 'auto')) && 0.0 === $horizontal
                && 'ltr' === ($inherited['direction'] ?? 'ltr') && 'none' === ($style['float'] ?? 'none') && !\in_array($style['position'] ?? 'static', ['absolute', 'fixed'], true) && null === $box->topLayer
                && !array_any(['min-width', 'max-width'], static fn (string $property): bool => !\in_array(strtolower(trim($style[$property] ?? 'auto')), ['auto', 'none'], true))
                && !array_any(['margin', 'margin-left', 'margin-right'], static fn (string $property): bool => str_contains(strtolower($style[$property] ?? ''), 'auto'));
            [$gridChildren, $contentHeight, $gridWidth] = $this->grid($box, $boxes, $innerX, $innerY, $innerWidth, $childAvailableHeight, $style, $font, $vertical, $reserved[0] + $reserved[2], $usedContentHeight, $positioned, $autoGridWidth);
            array_push($children, ...$gridChildren);
            if (null !== $gridWidth) {
                $width = $gridWidth + $horizontal;
                $innerWidth = $gridWidth;
            }
        } else {
            $boxes = null === $indent ? $this->preservedChildren($boxes) : $this->indentBoxes($boxes);
            $indentFirst = true;
            $indentForced = false;
            $inlineX = 0.0;
            $lineHeight = 0.0;
            $flowLineWidth = $innerWidth;
            $activeFloats = $floats;
            $ownFloatBottom = $innerY;
            $lastFloatTop = $innerY;
            $inlineGroup = [];
            $initialIndices = [];
            $inlineStart = $innerX;
            $inlineOffsets = [];
            $inlineMargins = [];
            $floatLineShift = 0.0;
            $floatLineMetrics = null;
            $floatLineFont = $floatLineStrut = null;
            $markerHeight = 0.0;
            $markerIndex = $markerContentIndex = null;
            $inlineParts = new \SplObjectStorage();
            if (null !== $indent) {
                foreach ($boxes as $part) {
                    if (\in_array($part->display, ['inline', 'ruby'], true)) {
                        $inlineParts[$part] = true;
                    }
                }
            }
            $pendingMargin = null;
            $marginBase = 0.0;
            $bottomMarginSeparated = false;
            $lastMarginCollapsed = false;
            $usedClearance = false;
            $staticIndex = 0;
            $staticPoint = null;
            // Without its scrollbar, a scroll container whose children reach past its height lays them out again with it, so the pass stops there
            $guessHeight = $guessKey = null;
            // A forced height, a minimum height or a flexible one may end up taller than the children, so it is left to the settled state
            if ($this->guessing && null !== $scrollbarKey && null !== $usedContentHeight && null === $forcedHeight && !isset($this->scrollbarGuesses[$scrollbarKey])
                && \in_array($style['min-height'] ?? 'auto', ['auto', '0', '0px'], true) && 0.0 === (float) ($style['flex-grow'] ?? 0)) {
                $policy = $this->scrollbars[$scrollbarKey];
                if (!$policy['y'] && !$policy['lock-y'] && 'auto' === $policy['overflow-y'] && $policy['vertical'] > 0) {
                    // The end padding extends the scrollable overflow past the end of the flow, which a later negative margin may still pull back up,
                    // so a child overflows for certain only once it passes the padding too
                    $guessHeight = $usedContentHeight;
                    $guessKey = $scrollbarKey;
                    // Children holding text are at least as tall as their own line height, so enough of them overflow before any is placed:
                    // a sum short of the padding was taken over the whole flow, which then ends past the content height
                    if (($this->textHeight($boxes, $style, $guessHeight + $padding[2]) ?? 0.0) > $guessHeight) {
                        $this->scrollbarGuesses[$guessKey] = true;

                        throw new ScrollbarGuess($guessKey);
                    }
                }
            }
            for ($childIndex = 0; $childIndex < \count($boxes); ++$childIndex) {
                // Only a child placed past the height makes the overflow certain, so that the pass without the scrollbar could not settle
                if (null !== $guessKey && $contentHeight > $guessHeight && [] !== $children && ($last = $children[array_key_last($children)])->bounds->y + $last->bounds->height - $innerY > $guessHeight + $padding[2]) {
                    $this->scrollbarGuesses[$guessKey] = true;

                    throw new ScrollbarGuess($guessKey);
                }
                $child = $boxes[$childIndex];
                if ($sourcePositions && 'absolute' === ($child->style['position'] ?? 'static')) {
                    if ($lastFloatTop > $innerY + $contentHeight) {
                        $point = new Rect($innerX, $innerY, 0.0, 0.0);
                    } else {
                        if ('inline' === $child->display) {
                            if (null === $staticPoint) {
                                $left = $activeFloats ? FlowGeometry::interval($activeFloats, $innerX, $innerY + $contentHeight, $innerWidth, $font->lineHeight)[0] : $innerX;
                                $staticPoint = is_finite($left) ? new Rect($left, $innerY + $contentHeight, 0.0, 0.0) : new Rect($innerX, $innerY, 0.0, 0.0);
                            }
                            $point = $staticPoint;
                        } else {
                            $point = new Rect($innerX, $innerY + $contentHeight, 0.0, 0.0);
                        }
                    }
                    $positioned[$staticIndex++] = [$child, $point];
                    continue;
                }
                $staticPoint = null;
                if (str_contains($box->display, 'list-item') && 'marker' === $child->pseudoElement && 'inside' !== ($child->style['list-style-position'] ?? $style['list-style-position'] ?? 'outside')) {
                    $markerWidth = $this->intrinsicWidth($child, $this->font($child->style, $style));
                    $markerX = 'rtl' === ($style['direction'] ?? 'ltr') ? $innerX + $innerWidth : $innerX - $markerWidth;
                    $marker = $this->place($child, $markerX, $innerY, $markerWidth, $availableHeight, $style, $markerWidth);
                    $markerIndex = \count($children);
                    $children[] = $marker;
                    $markerHeight = max($markerHeight, $marker->bounds->height);
                    continue;
                }
                if ('line-break' === $child->display) {
                    if (null !== $markerIndex && null === $markerContentIndex) {
                        $markerContentIndex = -1;
                    }
                    $bottomMarginSeparated = $lastMarginCollapsed = false;
                    $style['-renderer-line-crossed'] = '1';
                    $this->alignLine($children, $inlineGroup, $flowLineWidth, $style, $lineHeight, $innerY + $contentHeight, true, true, $inlineOffsets, $floatLineShift, $inlineMargins, true, null, $initialIndices, $inlineRunContext);
                    $contentHeight += max($font->lineHeight, $lineHeight);
                    $contentHeight = FlowGeometry::clear($activeFloats, $innerY + $contentHeight, $child->style['clear'] ?? 'none') - $innerY;
                    $pendingMargin = null;
                    $marginBase = $contentHeight;
                    $inlineX = $lineHeight = 0.0;
                    $indentFirst = false;
                    $indentForced = true;
                    if (isset($style['-renderer-line-context'])) {
                        $style['-renderer-line-context'] = '1';
                    }
                    continue;
                }
                $clear = FlowGeometry::clear($activeFloats, $innerY + $contentHeight, 'none' === ($child->style['float'] ?? 'none') && \in_array($child->display, ['inline', 'inline-block', 'inline-flex', 'inline-grid', 'inline-table', 'ruby'], true) ? 'none' : ($child->style['clear'] ?? 'none'));
                $blockClearance = (\in_array($child->display, ['block', 'flow-root', 'list-item'], true) || 'none' !== ($child->style['clear'] ?? 'none') && \in_array($child->display, ['flex', 'grid', 'table'], true)) && 'none' === ($child->style['float'] ?? 'none');
                $hasClearance = !$blockClearance && $clear > $innerY + $contentHeight;
                if ($hasClearance) {
                    $hadLine = [] !== $inlineGroup;
                    $this->alignLine($children, $inlineGroup, $flowLineWidth, $style, $lineHeight, $innerY + $contentHeight, true, false, $inlineOffsets, $floatLineShift, $inlineMargins, false, null, $initialIndices, $inlineRunContext);
                    $contentHeight = $clear - $innerY;
                    $pendingMargin = null;
                    $marginBase = $contentHeight;
                    $inlineX = $lineHeight = 0.0;
                    if ($hadLine && isset($style['-renderer-line-context'])) {
                        $style['-renderer-line-context'] = '1';
                    }
                }
                $initial = 'first-letter' === $child->pseudoElement ? $this->initialLetterBox($child, $font, $style) : null;
                if (null !== $initial) {
                    $child = $initial['box'];
                }
                $float = $initial['side'] ?? $child->style['float'] ?? 'none';
                if (\in_array($float, ['left', 'right'], true)) {
                    $floatStyle = $child->style;
                    $floatFont = $this->font($floatStyle, $style);
                    $floatPadding = $this->padding($child, $floatStyle, $innerWidth, $floatFont);
                    $floatBorders = $this->borders($floatStyle, $innerWidth, $floatFont);
                    $floatWidth = null !== $initial ? $initial['width'] + $floatPadding[1] + $floatPadding[3] + $floatBorders[1] + $floatBorders[3] : (!isset($floatStyle['width']) ? min($innerWidth, $this->intrinsicWidth($child, $floatFont) + $floatPadding[1] + $floatPadding[3] + $floatBorders[1] + $floatBorders[3]) : null);
                    $floatBox = $this->copiedBox($child, new Box($child->node, $child->display, $floatStyle, $child->children, $child->text, $child->image, $child->selection, $child->pseudoElement, $child->topLayer, $child->borderImage, $child->anchor, $child->replacedContent, $child->anchorReferences, $child->positionTries, $child->tableSpans));
                    $fragment = $this->place($floatBox, 0.0, 0.0, $innerWidth, $availableHeight, $style, $floatWidth, [], null !== $initial ? $initial['height'] + $floatPadding[0] + $floatPadding[2] + $floatBorders[0] + $floatBorders[2] : null);
                    $margin = $this->edges($child->style, 'margin', $innerWidth, $this->font($floatStyle, $style));
                    $outerWidth = max(0.0, $fragment->bounds->width + $margin[1] + $margin[3]);
                    $top = max($innerY + $contentHeight, $lastFloatTop);
                    $gap = $this->floatGap($floatBox, $floatFont);
                    if ($inlineGroup && $outerWidth + $gap + $innerX + $inlineX - $inlineStart > $flowLineWidth) {
                        $top = max($top, $innerY + $contentHeight + $lineHeight);
                    }
                    while (true) {
                        [$left, $room] = FlowGeometry::interval($activeFloats, $innerX, $top, $innerWidth, max($font->lineHeight, $fragment->bounds->height));
                        $next = FlowGeometry::nextEnd($activeFloats, $top);
                        if ($outerWidth <= $room || null === $next) {
                            break;
                        }
                        $top = $next;
                    }
                    $left = 'left' === $float ? $left : $left + $room - $outerWidth;
                    $fragment = $this->translate($fragment, $left, $top + (null !== $initial ? $initial['offset'] - $floatPadding[0] - $floatBorders[0] : 0.0));
                    $children[] = $fragment;
                    if (null !== $initial && $initial['align']) {
                        $initialIndices[] = array_key_last($children);
                    }
                    $outer = new Rect($left, $top, $outerWidth, max(0.0, $fragment->bounds->height + (null !== $initial ? $fragment->bounds->y - $top : $margin[0]) + $margin[2], $initial['exclusion'] ?? 0.0));
                    $exclusion = $gap > 0 ? new Rect($outer->x - ('right' === $float ? $gap : 0.0), $outer->y, $outer->width + $gap, $outer->height) : $outer;
                    $entry = ['side' => $float, 'bounds' => $exclusion];
                    if (null !== $initial) {
                        $entry['initial-letter'] = true;
                    }
                    if (null !== $shape = $this->floatShape($floatStyle, $floatFont, $fragment, $outer, $margin, $floatBorders, $floatPadding, $innerWidth, null !== $floatBox->image)) {
                        $entry['shape'] = $shape;
                        $entry['shape-gap'] = $gap;
                        $metrics = $this->layoutMetrics;
                        $entry['shape-quantize'] = static fn (float $distance): float => $metrics?->constrainLength($distance, 'shape-exclusion-width', false, $floatFont) ?? $distance;
                    }
                    $activeFloats[] = $entry;
                    if ($inlineGroup) {
                        [$left, $flowLineWidth] = FlowGeometry::interval($activeFloats, $innerX, $innerY + $contentHeight, $innerWidth, max($font->lineHeight, $lineHeight), true);
                        $dx = $left - $inlineStart;
                        $floatLineShift += $dx;
                        $inlineX += $dx;
                        $inlineStart = $left;
                    }
                    $lastFloatTop = $top;
                    $ownFloatBottom = max($ownFloatBottom, $outer->y + $outer->height);
                    if (null !== $initial) {
                        $contentHeight += $initial['raise'];
                        $lineHeight = max($lineHeight, $font->lineHeight);
                    }
                    continue;
                }
                $inline = \in_array($child->display, ['inline', 'inline-block', 'inline-flex', 'inline-grid', 'inline-table', 'ruby', 'ruby-pair'], true);
                $atomic = self::atomicInline($child);
                $inlineFont = $this->font($child->style, $style);
                $inlineMargin = $inline ? $this->edges($child->style, 'margin', $innerWidth, $inlineFont) : [0.0, 0.0, 0.0, 0.0];
                $preservedInline = \in_array($child->style['white-space'] ?? $style['white-space'] ?? 'normal', ['pre', 'pre-wrap', 'break-spaces'], true) && \in_array($child->display, ['inline', 'ruby'], true) && null === $child->image && null === $child->replacedContent;
                $childAdvance = $preservedInline ? $inlineAdvance + $inlineX : 0.0;
                $intrinsic = $inline ? $this->inlineOuterWidth($child, $innerWidth, $inlineFont, $childAdvance) : 0.0;
                $lineStart = 0.0;
                $lineEnd = $innerWidth;
                $handlesFloatLine = $inline && $activeFloats && ($inlineGroup || $intrinsic <= $innerWidth || \in_array($child->style['overflow-wrap'] ?? '', ['anywhere', 'break-word'], true) || $this->minimumWidth($child, $inlineFont) > $innerWidth);
                if ($handlesFloatLine) {
                    while (true) {
                        [$left, $flowLineWidth] = FlowGeometry::interval($activeFloats, $innerX, $innerY + $contentHeight, $innerWidth, max($font->lineHeight, $inlineFont->lineHeight, $inlineGroup && null !== $floatLineMetrics ? $this->lineBoxHeight($floatLineMetrics) : 0.0), true);
                        $lineStart = $left - $innerX;
                        $lineEnd = $lineStart + $flowLineWidth;
                        $next = $flowLineWidth > 0 ? null : FlowGeometry::nextFit($activeFloats, $innerX, $innerY + $contentHeight, $innerWidth, max($font->lineHeight, $inlineFont->lineHeight), $atomic ? $intrinsic : \PHP_FLOAT_MIN, $this->remainingShapeFitWork, $this->layoutMetrics, $inlineFont);
                        if ($inlineGroup || $flowLineWidth > 0 || null === $next) {
                            break;
                        }
                        $contentHeight = $next - $innerY;
                    }
                    if (!$inlineGroup) {
                        $inlineX = $lineStart;
                    }
                } elseif ($inline) {
                    $flowLineWidth = $innerWidth;
                }
                if ($inline && !$activeFloats && null === $indent && null !== $continuations = $this->decoratedInlineParts($child, $innerWidth, max(0.0, $lineEnd - $inlineX), $style)) {
                    $style['-renderer-inline-run-context'] = '1';
                    if (!$inlineRunContextChecked && 'rtl' === ($style['direction'] ?? 'ltr') && $this->textMeasurer instanceof \Symfony\Component\HtmlRenderer\Font\TextRunMeasurerInterface) {
                        $inlineRunContext = $this->inlineParagraphSource($box, $style, $font, true);
                        $inlineRunContextChecked = true;
                    }
                    array_splice($boxes, $childIndex, 1, $continuations);
                    $child = $boxes[$childIndex];
                    $inline = 'line-break' !== $child->display;
                    $atomic = self::atomicInline($child);
                    $intrinsic = $inline ? $this->inlineOuterWidth($child, $innerWidth, $inlineFont) : 0.0;
                }
                if ($inline && null !== $indent) {
                    $lineIndent = $indent[$indentFirst || $indent[2] && $indentForced ? 0 : 1];
                    [$start, $flowLineWidth] = self::indentInterval($lineStart, $lineEnd - $lineStart, $lineIndent, $style['direction'] ?? 'ltr');
                    $lineStart = $start;
                    $lineEnd = $start + $flowLineWidth;
                    if (!$inlineGroup) {
                        $inlineX = $lineStart;
                    }
                }
                if ($inline && (null !== $indent && $intrinsic > $lineEnd - $lineStart || \in_array($child->style['overflow-wrap'] ?? '', ['anywhere', 'break-word'], true) && $intrinsic > $lineEnd - $lineStart || $handlesFloatLine && $intrinsic <= $innerWidth && $intrinsic > $lineEnd - $inlineX || ($inlineX > $lineStart || '1' === ($child->style['-renderer-highlight'] ?? null)) && $intrinsic > $lineEnd - $inlineX || isset($boxes[$childIndex + 1]) && InlineFormatting::joins($child, $boxes[$childIndex + 1]) && $intrinsic + $this->inlineOuterWidth($boxes[$childIndex + 1], $innerWidth, $this->font($boxes[$childIndex + 1]->style, $style)) > $lineEnd - $inlineX) && null !== $parts = InlineFormatting::split($child, false, $this->remainingInlineFragments)) {
                    if (\count($parts) > 1) {
                        foreach ($parts as $part) {
                            $inlineParts[$part] = true;
                        }
                        array_splice($boxes, $childIndex, 1, $parts);
                        $child = $boxes[$childIndex];
                        $intrinsic = $this->inlineOuterWidth($child, $innerWidth, $inlineFont);
                    }
                }
                $fragmentedInline = isset($inlineParts[$child]);
                if ($fragmentedInline) {
                    $trimmed = $this->trimBoundary($child, true, $style['white-space'] ?? 'normal');
                    $trimmedWidth = $this->inlineOuterWidth($trimmed, $innerWidth, $inlineFont);
                    if ($intrinsic > $lineEnd - $inlineX && $trimmedWidth <= $lineEnd - $inlineX) {
                        $child = $trimmed;
                        $intrinsic = $trimmedWidth;
                    }
                }
                $joinedPrevious = $childIndex > 0 && InlineFormatting::joins($boxes[$childIndex - 1], $child);
                $runWidth = $intrinsic;
                $runEnd = $childIndex + 1;
                if ($inline && !$joinedPrevious) {
                    for ($nextIndex = $childIndex + 1; isset($boxes[$nextIndex]) && InlineFormatting::joins($boxes[$nextIndex - 1], $boxes[$nextIndex]); ++$nextIndex) {
                        $nextBox = $boxes[$nextIndex];
                        if (!$activeFloats && null === $indent && null !== $continuations = $this->decoratedInlineParts($nextBox, $innerWidth, max(0.0, $lineEnd - $inlineX - $runWidth), $style)) {
                            $style['-renderer-inline-run-context'] = '1';
                            if (!$inlineRunContextChecked && 'rtl' === ($style['direction'] ?? 'ltr') && $this->textMeasurer instanceof \Symfony\Component\HtmlRenderer\Font\TextRunMeasurerInterface) {
                                $inlineRunContext = $this->inlineParagraphSource($box, $style, $font, true);
                                $inlineRunContextChecked = true;
                            }
                            array_splice($boxes, $nextIndex, 1, $continuations);
                            $nextBox = $boxes[$nextIndex];
                        }
                        if (null !== $nextParts = InlineFormatting::split($nextBox, false, $this->remainingInlineFragments)) {
                            if (\count($nextParts) > 1) {
                                array_splice($boxes, $nextIndex, 1, $nextParts);
                                foreach ($nextParts as $part) {
                                    $inlineParts[$part] = true;
                                }
                                $nextBox = $boxes[$nextIndex];
                            }
                        }
                        $runEnd = $nextIndex + 1;
                        $runWidth += $this->inlineOuterWidth($this->trimBoundary($nextBox, true, $style['white-space'] ?? 'normal'), $innerWidth, $this->font($nextBox->style, $style));
                    }
                }
                if ($handlesFloatLine && !$inlineGroup && !\in_array($child->style['white-space'] ?? $style['white-space'] ?? 'normal', ['pre', 'nowrap'], true) && !\in_array($child->style['overflow-wrap'] ?? '', ['anywhere', 'break-word'], true) && $runWidth > $flowLineWidth) {
                    while (null !== $next = FlowGeometry::nextFit($activeFloats, $innerX, $innerY + $contentHeight, $innerWidth, max($font->lineHeight, $inlineFont->lineHeight), $runWidth, $this->remainingShapeFitWork, $this->layoutMetrics, $inlineFont)) {
                        $contentHeight = $next - $innerY;
                        [$left, $flowLineWidth] = FlowGeometry::interval($activeFloats, $innerX, $next, $innerWidth, max($font->lineHeight, $inlineFont->lineHeight), true);
                        $lineStart = $left - $innerX;
                        $lineEnd = $lineStart + $flowLineWidth;
                        $inlineX = $lineStart;
                        if ($runWidth <= $flowLineWidth) {
                            break;
                        }
                    }
                }
                // Collapsible spaces after only the edges of empty inline boxes still start the line, as in Chrome
                $atLineStart = array_all($inlineGroup, static fn (int $index): bool => self::contentless($children[$index])) && ($contentHeight > 0 || $box === $this->rootBox || !\in_array($box->display, ['inline', 'ruby'], true));
                if ($inline && ($atLineStart || $inlineGroup && 'nowrap' !== ($child->style['white-space'] ?? $style['white-space'] ?? 'normal') && !$joinedPrevious && $runWidth > $lineEnd - $inlineX) && InlineFormatting::collapsibleWhitespace($child, $style['white-space'] ?? 'normal')) {
                    continue;
                }
                $wrapInline = !\in_array(\in_array($child->display, ['inline', 'ruby'], true) && '1' !== ($child->style['-renderer-atomic-inline'] ?? null) ? ($child->style['white-space'] ?? $style['white-space'] ?? 'normal') : ($style['white-space'] ?? 'normal'), ['pre', 'nowrap'], true);
                if ($inlineGroup && (!$inline || $wrapInline && !$joinedPrevious && $runWidth > $lineEnd - $inlineX)) {
                    $atLineStart = true;
                    $this->alignLine($children, $inlineGroup, $flowLineWidth, $style, $lineHeight, $innerY + $contentHeight, true, !$inline, $inlineOffsets, $floatLineShift, $inlineMargins, false, null, $initialIndices, $inlineRunContext);
                    $contentHeight += $lineHeight;
                    $inlineX = $lineHeight = 0.0;
                    $indentFirst = false;
                    $indentForced = false;
                    $lineStart = 0.0;
                    $lineEnd = $flowLineWidth = $innerWidth;
                    if ($handlesFloatLine) {
                        [$left, $flowLineWidth] = FlowGeometry::interval($activeFloats, $innerX, $innerY + $contentHeight, $innerWidth, max($font->lineHeight, $inlineFont->lineHeight, $inlineGroup && null !== $floatLineMetrics ? $this->lineBoxHeight($floatLineMetrics) : 0.0), true);
                        $lineStart = $left - $innerX;
                        $lineEnd = $lineStart + $flowLineWidth;
                        $inlineX = $lineStart;
                    }
                    if ($inline && null !== $indent) {
                        [$lineStart, $flowLineWidth] = self::indentInterval($lineStart, $lineEnd - $lineStart, $indent[1], $style['direction'] ?? 'ltr');
                        $lineEnd = $lineStart + $flowLineWidth;
                        $inlineX = $lineStart;
                    }
                    if (isset($style['-renderer-line-context'])) {
                        $style['-renderer-line-context'] = '1';
                    }
                }
                if (!$inlineGroup && ($fragmentedInline || $inline && $atLineStart && InlineFormatting::hasCollapsibleLeadingSpace($child, $style['white-space'] ?? 'normal'))) {
                    $child = $this->trimBoundary($child, false, $style['white-space'] ?? 'normal');
                }
                if ($inline && !$joinedPrevious && \in_array($child->style['overflow-wrap'] ?? '', ['anywhere', 'break-word'], true) && $runWidth > $lineEnd - $lineStart) {
                    $emergencyParts = [];
                    for ($index = $childIndex; $index < $runEnd; ++$index) {
                        array_push($emergencyParts, ...(InlineFormatting::split($boxes[$index], true, $this->remainingInlineFragments) ?? [$boxes[$index]]));
                    }
                    if (\count($emergencyParts) > $runEnd - $childIndex) {
                        foreach ($emergencyParts as $part) {
                            $inlineParts[$part] = true;
                        }
                        array_splice($boxes, $childIndex, $runEnd - $childIndex, $emergencyParts);
                        $child = $boxes[$childIndex];
                        $inlineFont = $this->font($child->style, $style);
                        $intrinsic = $runWidth = $this->inlineOuterWidth($child, $innerWidth, $inlineFont);
                        $fragmentedInline = true;
                    }
                }
                $childX = $innerX + $inlineX;
                $childY = $innerY + $contentHeight;
                $blockMargin = null;
                if (!$inline && \in_array($child->display, ['block', 'flow-root', 'list-item', 'flex', 'grid', 'table'], true)) {
                    $blockMargin = $this->collapsedMargins($child, $innerWidth, $this->font($child->style, $style));
                    if (null === $pendingMargin) {
                        $marginBase = $contentHeight;
                    }
                    if (!$firstMarginSeparated && \in_array($child, $marginInfo['first'], true)) {
                        $pendingMargin = null;
                        $marginBase = $contentHeight = 0.0;
                        $childY = $innerY - $blockMargin['top']->value();
                    } elseif (null !== $pendingMargin) {
                        $merged = $pendingMargin->merge($blockMargin['top']);
                        $childY = $innerY + $marginBase + $merged->value() - $blockMargin['top']->value();
                    }
                } else {
                    $pendingMargin = null;
                }
                if ($blockClearance) {
                    $hypothetical = \in_array($child, $marginInfo['clearance-first'], true) ? $innerY : $childY + $blockMargin['top']->value();
                    $clearSide = $child->style['clear'] ?? 'none';
                    $clear = FlowGeometry::clear($activeFloats, $hypothetical, $clearSide);
                    $zeroClearance = 'none' !== $clearSide && $clear === $hypothetical && array_any($activeFloats, static fn (array $float): bool => ('both' === $clearSide || $float['side'] === $clearSide) && $float['bounds']->y + $float['bounds']->height === $hypothetical);
                    if ($clear > $hypothetical || $zeroClearance) {
                        $hasClearance = true;
                        $usedClearance = true;
                        if (\in_array($child, $marginInfo['first'], true) || \in_array($child, $marginInfo['clearance-first'], true)) {
                            $firstMarginSeparated = true;
                        }
                        $childY = $clear - $blockMargin['top']->value();
                        $pendingMargin = null;
                        $marginBase = $contentHeight = $clear - $innerY;
                    }
                }
                $childWidth = max(0.0, $lineEnd - $inlineX);
                $childFloats = $handlesFloatLine ? [] : $activeFloats;
                if ($this->floatFormattingRoot($child, $child->style, $this->font($child->style, $style), $innerWidth)) {
                    $least = $this->length($child->style['width'] ?? 'auto', $childWidth, $this->font($child->style, $style));
                    $marginOffset = null !== $blockMargin ? $blockMargin['top']->value() : 0.0;
                    while (true) {
                        $borderY = $childY + $marginOffset;
                        [$left, $room] = FlowGeometry::interval($activeFloats, $childX, $borderY, $childWidth, $font->lineHeight);
                        $next = FlowGeometry::nextEnd($activeFloats, $borderY);
                        if (null === $least || $least <= $room || null === $next) {
                            break;
                        }
                        $childY = $next - $marginOffset;
                    }
                    $childX = $left;
                    $childWidth = $room;
                    $childFloats = [];
                }
                $childAdvance = $preservedInline ? $inlineAdvance + $inlineX : 0.0;
                $this->indefiniteHeight = null === $usedContentHeight;
                $this->inFlow = true;
                $fragment = $this->place($child, $childX, $childY, $childWidth, $childAvailableHeight, $style, null, $childFloats, null, isset($style['-renderer-inline-decoration']) ? $lengthWidth : $innerWidth, $childAdvance);
                if (isset($this->clearanceMargins[$fragment])) {
                    if (null !== $blockMargin) {
                        if ($blockMargin['through'] && \in_array($child, $marginInfo['first'], true)) {
                            $firstMarginSeparated = true;
                        }
                        $usedClearance = true;
                        $blockMargin['through'] = false;
                        $blockMargin['bottom'] = $blockMargin['clearance-bottom'] = $this->clearanceMargins[$fragment];
                    }
                    unset($this->clearanceMargins[$fragment]);
                }
                if (!$inline && isset($this->escapingFloats[$fragment])) {
                    foreach ($this->escapingFloats[$fragment] as $descendantFloat) {
                        $activeFloats[] = $descendantFloat;
                        $ownFloatBottom = max($ownFloatBottom, $descendantFloat['bounds']->y + $descendantFloat['bounds']->height);
                        $lastFloatTop = max($lastFloatTop, $descendantFloat['bounds']->y);
                    }
                    unset($this->escapingFloats[$fragment]);
                }
                $prospectiveLine = null;
                $verticalMargins = $atomic && 'ruby-pair' !== $child->display ? [$inlineMargin[0], $inlineMargin[2]] : [0.0, 0.0];
                if ($inline && $activeFloats && ($atomic || $handlesFloatLine && !\in_array($child->style['white-space'] ?? $style['white-space'] ?? 'normal', ['pre', 'nowrap'], true))) {
                    $floatLineFont ??= $this->font($style, []);
                    $floatLineStrut ??= $this->lineStrut($floatLineFont);
                    $baseMetrics = [$floatLineStrut[0], $floatLineStrut[1], 0.0];
                    $previousLine = $inlineGroup ? $floatLineMetrics : $baseMetrics;
                    if (null === $previousLine) {
                        // Floats can enter an already started line. Accumulate its earlier runs once.
                        $previousLine = $baseMetrics;
                        foreach ($inlineGroup as $index) {
                            $previousLine = self::extendLineMetrics($previousLine, $this->inlineVerticalMetrics($children[$index], $floatLineFont, $floatLineStrut[2], $style, $inlineMargins[$index] ?? [0.0, 0.0]));
                        }
                    }
                    $item = $this->inlineVerticalMetrics($fragment, $floatLineFont, $floatLineStrut[2], $style, $verticalMargins);
                    $prospectiveLine = self::extendLineMetrics($previousLine, $item);
                    $outerWidth = $fragment->bounds->width + $inlineMargin[1] + $inlineMargin[3];
                    $outerHeight = max($this->lineBoxHeight($prospectiveLine), $atomic ? $fragment->bounds->height + $inlineMargin[0] + $inlineMargin[2] : 0.0);
                    $normalLeft = $inlineGroup ? $inlineStart : $childX;
                    $normalRight = max($innerX + $inlineX, $childX + $outerWidth);
                    [$left, $room] = FlowGeometry::interval($activeFloats, $innerX, $innerY + $contentHeight, $innerWidth, $outerHeight, true);
                    if (null !== $indent) {
                        [$left, $room] = self::indentInterval($left, $room, $indent[$indentFirst || $indent[2] && $indentForced ? 0 : 1], $style['direction'] ?? 'ltr');
                    }
                    if ($normalLeft < $left || $normalRight > $left + $room) {
                        if ($normalRight - $normalLeft <= $room) {
                            // Keep a fitting line together. Older runs receive this origin change only at finalization.
                            $dx = $left - $normalLeft;
                            $floatLineShift += $dx;
                            $inlineX += $dx;
                            $childX += $dx;
                            $fragment = $this->translate($fragment, $dx, 0.0);
                            $inlineStart = $left;
                        } else {
                            if ($inlineGroup) {
                                $this->alignLine($children, $inlineGroup, $flowLineWidth, $style, $lineHeight, $innerY + $contentHeight, true, false, $inlineOffsets, $floatLineShift, $inlineMargins, false, null, $initialIndices, $inlineRunContext);
                                $contentHeight += $lineHeight;
                                $lineHeight = 0.0;
                                $indentFirst = $indentForced = false;
                            }
                            $prospectiveLine = self::extendLineMetrics($baseMetrics, $item);
                            $outerHeight = max($this->lineBoxHeight($prospectiveLine), $atomic ? $fragment->bounds->height + $inlineMargin[0] + $inlineMargin[2] : 0.0);
                            $top = $innerY + $contentHeight;
                            while (true) {
                                [$left, $room] = FlowGeometry::interval($activeFloats, $innerX, $top, $innerWidth, $outerHeight, true);
                                if (null !== $indent) {
                                    [$left, $room] = self::indentInterval($left, $room, $indent[$indentFirst || $indent[2] && $indentForced ? 0 : 1], $style['direction'] ?? 'ltr');
                                }
                                $next = $outerWidth <= $room ? null : FlowGeometry::nextFit($activeFloats, $innerX, $top, $innerWidth, $outerHeight, $outerWidth, $this->remainingShapeFitWork, $this->layoutMetrics, $floatLineFont);
                                if ($outerWidth <= $room || null === $next) {
                                    break;
                                }
                                $top = $next;
                            }
                            $fragment = $this->translate($fragment, $left - $childX, $top - $childY);
                            $childX = $left;
                            $childY = $top;
                            $contentHeight = $top - $innerY;
                            $inlineX = $left - $innerX;
                        }
                        $flowLineWidth = $room;
                        $lineEnd = $left - $innerX + $room;
                    }
                }
                if ($inline) {
                    $bottomMarginSeparated = $lastMarginCollapsed = false;
                    if (!$inlineGroup) {
                        $inlineStart = $childX;
                    }
                    if ($activeFloats) {
                        $inlineOffsets[\count($children)] = $floatLineShift;
                        $floatLineMetrics = $prospectiveLine;
                    }
                    if ('1' === ($fragment->style['-renderer-line-crossed'] ?? null)) {
                        $style['-renderer-line-context'] = '1';
                        $style['-renderer-line-crossed'] = '1';
                    }
                    if ([0.0, 0.0] !== $verticalMargins) {
                        $inlineMargins[\count($children)] = $verticalMargins;
                    }
                    $inlineGroup[] = \count($children);
                }
                if (null !== $markerIndex && null === $markerContentIndex) {
                    $markerContentIndex = \count($children);
                }
                $children[] = $fragment;
                $bottom = $fragment->bounds->y + $fragment->bounds->height - $innerY;
                if ('relative' === ($child->style['position'] ?? 'static')) {
                    $childFont = $this->font($child->style, $style);
                    $relativeY = $this->length($child->style['top'] ?? 'auto', $availableHeight, $childFont, 'top', true) ?? -($this->length($child->style['bottom'] ?? '0', $availableHeight, $childFont, 'bottom', true) ?? 0.0);
                    $bottom -= $relativeY;
                }
                if ($inline) {
                    $inlineX += $fragment->bounds->width + $inlineMargin[1] + $inlineMargin[3];
                    $lineHeight = max($lineHeight, $bottom - $contentHeight);
                    if ($wrapInline && $inlineX >= $lineEnd && 'line-break' !== ($boxes[$childIndex + 1]->display ?? null) && (!isset($boxes[$childIndex + 1]) || !InlineFormatting::joins($child, $boxes[$childIndex + 1]))) {
                        $this->alignLine($children, $inlineGroup, $flowLineWidth, $style, $lineHeight, $innerY + $contentHeight, isset($boxes[$childIndex + 1]) || !\in_array($box->display, ['inline', 'ruby'], true) || $box === $this->rootBox, false, $inlineOffsets, $floatLineShift, $inlineMargins, false, !isset($boxes[$childIndex + 1]) && !$activeFloats && 0.0 === $contentHeight ? $box : null, $initialIndices, $inlineRunContext);
                        $contentHeight += $lineHeight;
                        $inlineX = $lineHeight = 0.0;
                        $indentFirst = false;
                        $indentForced = false;
                        if (isset($style['-renderer-line-context'])) {
                            $style['-renderer-line-context'] = '1';
                        }
                    }
                } else {
                    if ($fragment->bounds->height > 0.0) {
                        $indentFirst = false;
                        $indentForced = false;
                    }
                    $childFont = $this->font($child->style, $style);
                    $childMargin = $blockMargin['margin'] ?? $this->edges($child->style, 'margin', $innerWidth, $childFont);
                    if (null !== $blockMargin) {
                        if ($hasClearance) {
                            $bottomMarginSeparated = true;
                        } elseif (!$blockMargin['through']) {
                            $bottomMarginSeparated = false;
                        }
                        $lastMarginCollapsed = \in_array($child, $marginInfo['last'], true);
                        if ($blockMargin['through'] && !$hasClearance) {
                            $pendingMargin = null === $pendingMargin ? $blockMargin['top'] : $pendingMargin->merge($blockMargin['top']);
                        } else {
                            $marginBase = $bottom;
                            $pendingMargin = $hasClearance ? $blockMargin['clearance-bottom'] : $blockMargin['bottom'];
                        }
                        if (!$firstMarginSeparated && !$hasClearance && \in_array($child, $marginInfo['first'], true) && $blockMargin['through']) {
                            $pendingMargin = null;
                            $contentHeight = 0.0;
                        } else {
                            $contentHeight = $marginBase + ($lastMarginCollapsed ? 0.0 : $pendingMargin->value());
                        }
                    } else {
                        $bottomMarginSeparated = $lastMarginCollapsed = false;
                        $pendingMargin = null;
                        $contentHeight = $bottom + $childMargin[2];
                    }
                }
            }
            if ($bottomMarginSeparated && $lastMarginCollapsed && null !== $pendingMargin) {
                $contentHeight += $pendingMargin->value();
            }
            if ($usedClearance && !$this->marginFormattingRoot($box, $style, $font, $lengthWidth)) {
                $usedClearanceMargin = MarginStrut::from($this->edges($box->style, 'margin', $lengthWidth, $font)[2]);
                if ($lastMarginCollapsed && !$bottomMarginSeparated && null !== $pendingMargin) {
                    $usedClearanceMargin = $usedClearanceMargin->merge($pendingMargin);
                }
            }
            // Inline descendants defer their final whitespace boundary to the containing line.
            $this->alignLine($children, $inlineGroup, $flowLineWidth, $style, $lineHeight, $innerY + $contentHeight, !\in_array($box->display, ['inline', 'ruby'], true) || $box === $this->rootBox, true, $inlineOffsets, $floatLineShift, $inlineMargins, false, !$activeFloats && 0.0 === $contentHeight ? $box : null, $initialIndices, $inlineRunContext);
            if (null !== $markerIndex && null !== $markerContentIndex && $markerContentIndex >= 0 && $children[$markerContentIndex]->node instanceof \Dom\Text && 'normal' === ($children[$markerContentIndex]->style['white-space'] ?? 'normal')) {
                // Blocked float bands create empty placeholders before the first usable text line.
                foreach ($children[$markerContentIndex]->children as $line) {
                    if (null === $line->text || '' === $line->text) {
                        continue;
                    }
                    $marker = $children[$markerIndex];
                    [$markerLeft, $markerRoom] = FlowGeometry::interval($activeFloats, $innerX, $line->bounds->y, $innerWidth, $line->bounds->height, true);
                    $markerX = 'rtl' === ($style['direction'] ?? 'ltr') ? $markerLeft + $markerRoom : $markerLeft - $marker->bounds->width;
                    $markerY = $line->bounds->y + ((float) ($line->style['-renderer-baseline'] ?? $line->bounds->height) - $this->inlineBaselineOffset($marker));
                    $dx = $markerX - $marker->bounds->x;
                    $dy = $markerY - $marker->bounds->y;
                    if (0.0 !== $dx || 0.0 !== $dy) {
                        $children[$markerIndex] = $this->translate($marker, $dx, $dy);
                    }
                    break;
                }
            }
            $children = $this->contextualInlineDirection($box, $children, $style, $font);
            $contentHeight = max($markerHeight, $contentHeight + $lineHeight);
            if ($this->floatFormattingRoot($box, $style, $font, $lengthWidth)) {
                $contentHeight = max($contentHeight, $ownFloatBottom - $innerY);
            }
        }
        if ($marginInfo['through'] && !$firstMarginSeparated) {
            $contentHeight = 0.0;
        }
        if ($inFlow && 'inline' === $box->display && !$children && null === $box->text && null === $box->image && null === $box->replacedContent && '1' !== ($style['-renderer-atomic-inline'] ?? null) && 'none' === ($style['float'] ?? 'none') && !\in_array($style['position'] ?? 'static', ['absolute', 'fixed'], true)) {
            // Like Chrome, an empty inline box is as tall as the glyphs of its font, and only its line height counts in its line
            $metrics = $this->measureText('', $font);
            $contentHeight = $metrics->ascent + $metrics->descent;
            $baseline = $padding[0] + $borders[0] + $metrics->ascent;
            $style['-renderer-baseline'] = \sprintf('%.17H', $baseline);
            $style['-renderer-decoration-before'] = \sprintf('%.17H', $baseline - self::textBaseline($font, $metrics));
            $style['-renderer-decoration-after'] = \sprintf('%.17H', $contentHeight + $vertical - $baseline - $font->lineHeight + self::textBaseline($font, $metrics));
        }
        unset($style['-renderer-intrinsic-height']);
        if ('allow-keywords' === ($style['interpolate-size'] ?? '') && ($padding[2] + $borders[2] > 0.0 || $this->marginFormattingRoot($box, $style, $font, $lengthWidth))) {
            $style['-renderer-intrinsic-height'] = \sprintf('%.17H', $contentHeight);
        }
        $specifiedHeight = $forcedHeight ?? $this->length($style['height'] ?? 'auto', $availableHeight, $font, 'height', true);
        if (null === $specifiedHeight && null !== $containedHeight = $this->containedSize($style, true, $availableHeight, $font)) {
            $contentHeight = $containedHeight;
        } elseif (null === $specifiedHeight && null === $ratioHeight && null === $box->pseudoElement && $box->node instanceof \Dom\Element && 'http://www.w3.org/1999/xhtml' === $box->node->namespaceURI && 'input' === $box->node->localName && 'range' === strtolower($box->node->getAttribute('type') ?? 'text') && 'horizontal-tb' === ($style['writing-mode'] ?? 'horizontal-tb')) {
            $contentHeight = max($contentHeight, $this->length('16px', $availableHeight, $font, 'height', true) ?? 0.0);
        }
        $height = null === $specifiedHeight ? $contentHeight + $vertical : max(0.0, $specifiedHeight + (null !== $forcedHeight || 'border-box' === ($style['box-sizing'] ?? '') ? 0.0 : $boxVertical));
        if (null !== $ratioHeight) {
            $height = 'auto' === strtolower(trim($style['min-height'] ?? 'auto')) && !\in_array($style['overflow-y'] ?? $style['overflow'] ?? 'visible', ['hidden', 'auto', 'scroll'], true) ? max($height, $ratioHeight) : $ratioHeight;
        }
        $height = $this->constrain($height, $this->fieldsetBoxes[$box]['style'] ?? $style, 'height', $availableHeight, $font, $fieldsetMetrics['vertical'] ?? $boxVertical);
        $height = max($height, $fieldsetMetrics['minimumOuterHeight'] ?? 0.0);
        $height = $fieldsetMetrics['usedHeight'] ?? $height;
        if (null === $contentLayout && \in_array($box->display, ['table', 'inline-table'], true)) {
            $height = max($height, $contentHeight + $vertical);
        }

        if (null !== $replacementIndex) {
            $target = new Rect($innerX, $innerY, $innerWidth, max(0.0, $height - $vertical));
            $intrinsic = $box->replacedContent?->getIntrinsicSize();
            $naturalWidth = null !== $intrinsic ? $intrinsic->preferredWidth : ($this->length($box->image->width.'px', $availableWidth, $font, 'width') ?? 0.0);
            $naturalHeight = null !== $intrinsic ? $intrinsic->height : ($this->length($box->image->height.'px', $availableHeight, $font, 'height', true) ?? 0.0);
            $ratio = null !== $intrinsic ? $intrinsic->aspectRatio : $box->image->width / $box->image->height;
            $fit = $style['object-fit'] ?? 'fill';
            $quantize = null !== $this->layoutMetrics ? fn (array $size): array => [$this->layoutMetrics->constrainLength($size[0], 'image-object-size', false), $this->layoutMetrics->constrainLength($size[1], 'image-object-size', true)] : null;
            [$drawWidth, $drawHeight] = ObjectGeometry::size($target->width, $target->height, $ratio, $fit, $naturalWidth, $naturalHeight, $quantize);
            $positionLength = fn (string $value, bool $axis): ?float => str_contains($value, '%') ? null : $this->length($value, $axis ? $target->height : $target->width, $font, 'object-position', $axis);
            $position = GradientParser::position(\Symfony\Component\HtmlRenderer\Css\ValueTokenizer::split($style['object-position'] ?? '50% 50%'), $positionLength) ?? [['percent' => 50.0, 'offset' => 0.0, 'fromEnd' => false], ['percent' => 50.0, 'offset' => 0.0, 'fromEnd' => false]];
            $drawX = \Symfony\Component\HtmlRenderer\Paint\BackgroundGeometry::axis($target->x, $target->width, $drawWidth, $position[0], 'no-repeat')['start'];
            $drawY = \Symfony\Component\HtmlRenderer\Paint\BackgroundGeometry::axis($target->y, $target->height, $drawHeight, $position[1], 'no-repeat')['start'];
            $drawX = $target->x + ($this->layoutMetrics?->constrainLength($drawX - $target->x, 'object-position', false) ?? $drawX - $target->x);
            $drawY = $target->y + ($this->layoutMetrics?->constrainLength($drawY - $target->y, 'object-position', true) ?? $drawY - $target->y);
            if (null !== $box->replacedContent) {
                $contentLayout = $drawWidth > 0 && $drawHeight > 0 ? $box->replacedContent->layout($drawWidth, $drawHeight) : new \Symfony\Component\HtmlRenderer\Content\ContentLayout(0.0, new \Symfony\Component\HtmlRenderer\Paint\DisplayList());
                $surfaceBackground = $contentLayout->background;
                if (null !== $surfaceBackground) {
                    $contentLayout = new \Symfony\Component\HtmlRenderer\Content\ContentLayout($contentLayout->height, $contentLayout->displayList, $contentLayout->clipToBounds);
                }
                $drawHeight = $contentLayout->height;
            }
            $draw = new Fragment($box->node, new Rect($drawX, $drawY, $drawWidth, $drawHeight), array_intersect_key($style, array_flip(['forced-color-adjust', 'color', 'visibility', 'pointer-events', 'image-rendering', 'image-orientation'])), null, [], $box->image, null, [], null, null, null, null, null, null, $contentLayout);
            $children[$replacementIndex] = 'fill' === $fit && $drawX === $target->x && $drawY === $target->y && $drawWidth === $target->width && $drawHeight === $target->height ? $draw : new Fragment(null, $target, ['overflow' => 'clip'], null, [$draw]);
        }

        foreach ($positioned as $child) {
            if (\is_array($child)) {
                [$child, $point] = $child;
            } else {
                $point = new Rect($innerX, $innerY, 0.0, 0.0);
            }
            $placeholder = new Fragment($child->node, $point, $child->style, null, [], null, null, [], null, $child->pseudoElement, $child->topLayer);
            $this->positionedBoxes[$placeholder] = [$child, $style, \in_array($box->display, ['flex', 'inline-flex'], true) ? [$innerWidth, max(0.0, $height - $vertical)] : null];
            $children[] = $placeholder;
        }
        if ('relative' === ($style['position'] ?? 'static')) {
            $dx = $this->length($style['left'] ?? 'auto', $availableWidth, $font, 'left') ?? -($this->length($style['right'] ?? '0', $availableWidth, $font, 'right') ?? 0.0);
            $dy = $this->length($style['top'] ?? 'auto', $availableHeight, $font, 'top', true) ?? -($this->length($style['bottom'] ?? '0', $availableHeight, $font, 'bottom', true) ?? 0.0);
            $x += $dx;
            $y += $dy;
            $style['-renderer-relative-y'] = (string) $dy;
            $children = array_map(fn (Fragment $fragment): Fragment => $this->translate($fragment, $dx, $dy), $children);
        }

        if ($box->node instanceof \Dom\Element && 'marquee' === $box->node->localName && 'http://www.w3.org/1999/xhtml' === $box->node->namespaceURI && null === $box->pseudoElement && $children) {
            $verticalMotion = \in_array(strtolower($box->node->getAttribute('direction') ?? ''), ['up', 'down'], true);
            $origin = $y + $borders[0] + $padding[0];
            $extent = $verticalMotion ? max(0.0, ...array_map(static fn (Fragment $child): float => $child->bounds->y + $child->bounds->height - $origin, $children)) : $this->intrinsicWidth($box, $font);
            [$offset, $running] = \Symfony\Component\HtmlRenderer\Html\Marquee::motion($box->node, $verticalMotion ? max(0.0, $height - $vertical) : $innerWidth, $extent, (float) ($style['--html-marquee-time'] ?? 0));
            $style['-renderer-marquee-running'] = $running ? '1' : '0';
            if (0.0 !== $offset) {
                $children = array_map(fn (Fragment $child): Fragment => $this->translate($child, $verticalMotion ? 0.0 : $offset, $verticalMotion ? $offset : 0.0), $children);
            }
        }

        $scroll = null;
        if (null !== $scrollbarKey || \in_array($style['overflow-x'] ?? $style['overflow'] ?? 'visible', ['auto', 'scroll', 'hidden'], true) || \in_array($style['overflow-y'] ?? $style['overflow'] ?? 'visible', ['auto', 'scroll', 'hidden'], true)) {
            $policy = null === $scrollbarKey ? ['x' => false, 'y' => false, 'lock-x' => false, 'lock-y' => false] : $this->scrollbars[$scrollbarKey];
            $reserved[2] = min($reserved[2], max(0.0, $height - $boxVertical));
            $paddingBox = new Rect($x + $borders[3], $y + $borders[0], max(0.0, $width - $borders[1] - $borders[3]), max(0.0, $height - $borders[0] - $borders[2]));
            $port = $this->scrollPort($paddingBox, $reserved);
            $content = new Rect($port->x, $port->y, $port->width, max($port->height, $padding[0] + $contentHeight + $padding[2]));
            $scroll = new ScrollGeometry($port, $content, 0.0, 0.0, true, true, $reserved, $policy['x'], $policy['y'], $policy['lock-x'] || $policy['lock-y']);
        }

        $fragment = new Fragment($box->node, new Rect($x, $y, $width, $height), $style, null, $children, null, null, [], null, $box->pseudoElement, $box->topLayer, $scroll, null === $box->borderImage ? null : new BorderImageSource($box->borderImage), $box->anchor, null, $surfaceBackground, null, null, null, null, null, $this->paintOrdinals[$this->boxOrigins[$box] ?? $box] ?? null);
        if (null !== $usedClearanceMargin) {
            $this->clearanceMargins[$fragment] = $usedClearanceMargin;
        }
        if ($box !== $this->rootBox && isset($activeFloats) && \count($activeFloats) > \count($floats) && \in_array($box->display, ['block', 'list-item'], true) && !$this->floatFormattingRoot($box, $style, $font, $innerWidth)) {
            $this->escapingFloats[$fragment] = array_values(array_filter(\array_slice($activeFloats, \count($floats)), static fn (array $entry): bool => !isset($entry['initial-letter'])));
        }

        return $fragment;
    }

    private function isFieldset(Box $box): bool
    {
        return !isset($this->fieldsetBoxes[$box]) && null === $box->pseudoElement && null === $box->replacedContent && $box->node instanceof \Dom\Element && 'fieldset' === $box->node->localName && \in_array($box->display, ['block', 'flow-root', 'inline-block', 'flex', 'inline-flex', 'grid', 'inline-grid'], true);
    }

    /** @return array<string, string> */
    private function fieldsetContentStyle(Box $box): array
    {
        $innerStyle = \Symfony\Component\HtmlRenderer\Css\StyleResolver::inheritedValues($box->style);
        foreach ($box->style as $property => $value) {
            if (\in_array($property, ['align-content', 'align-items', 'justify-content', 'justify-items', 'border-radius', 'column-count', 'column-fill', 'column-gap', 'column-rule', 'column-width', 'flex-direction', 'flex-wrap', 'gap', 'row-gap', 'overflow', 'overflow-x', 'overflow-y', 'text-overflow', 'unicode-bidi', 'scrollbar-width', 'scrollbar-gutter'], true) || str_starts_with($property, 'padding-') || 'padding' === $property || str_starts_with($property, 'grid-auto-') || str_starts_with($property, 'grid-template-') || \in_array($property, ['grid-column-gap', 'grid-row-gap'], true) || str_starts_with($property, 'column-rule-') || str_starts_with($property, 'border-') && str_ends_with($property, '-radius') || str_starts_with($property, 'scroll-') && !str_starts_with($property, 'scroll-margin')) {
                $innerStyle[$property] = $value;
            }
        }
        $innerStyle = array_replace($innerStyle, ['margin' => '0', 'border-width' => '0', 'width' => 'auto', 'position' => 'static', 'box-sizing' => 'border-box']);

        return $innerStyle;
    }

    private function fieldsetIntrinsic(Box $box, FontStyle $font, bool $minimum, ?float $paddingBase = null): float
    {
        $children = $box->children;
        $legend = null;
        foreach ($children as $index => $child) {
            if (null === $child->pseudoElement && $child->node instanceof \Dom\Element && 'legend' === $child->node->localName && !\in_array($child->display, ['none', 'contents'], true) && 'none' === ($child->style['float'] ?? 'none') && !\in_array($child->style['position'] ?? 'static', ['absolute', 'fixed'], true)) {
                $legend = $child;
                unset($children[$index]);
                break;
            }
        }
        $base = $this->intrinsicContentBase($box, $font);
        $padding = $this->padding($box, $box->style, $paddingBase ?? $base ?? 0.0, $font);
        $horizontal = $padding[1] + $padding[3];
        $inner = new Box($box->node, 'block' === $box->display ? 'flow-root' : $box->display, $this->fieldsetContentStyle($box), array_values($children));
        $this->fieldsetBoxes[$inner] = ['padding' => $padding];
        $width = $this->intrinsicChildContribution($inner, $font, $base, $minimum);
        if (null !== $legend) {
            $legendFont = $this->font($legend->style, $box->style);
            $width = max($width, $this->intrinsicChildContribution($legend, $legendFont, $base, $minimum) + $horizontal);
        }

        return max(0.0, $width - $horizontal);
    }

    private function fieldset(Box $box, array $style, float $x, float $y, float $availableWidth, float $availableHeight, array $inherited, ?float $forcedWidth, ?float $forcedHeight, float $lengthWidth, FontStyle $font): Fragment
    {
        $legendIndex = null;
        foreach ($box->children as $index => $child) {
            if (null === $child->pseudoElement && $child->node instanceof \Dom\Element && 'legend' === $child->node->localName && !\in_array($child->display, ['none', 'contents'], true) && 'none' === ($child->style['float'] ?? 'none') && !\in_array($child->style['position'] ?? 'static', ['absolute', 'fixed'], true)) {
                $legendIndex = $index;
                break;
            }
        }
        $borders = $this->borders($style, $lengthWidth, $font);
        $padding = $this->padding($box, $style, $lengthWidth, $font);
        $margin = $this->collapsedMargins($box, $lengthWidth, $font)['margin'];
        $legend = null;
        $extra = 0.0;
        if (null !== $legendIndex) {
            $source = $box->children[$legendIndex];
            $legendBox = $this->copiedBox($source, new Box($source->node, 'inline-block', $source->style, $source->children, $source->text, $source->image, $source->selection, $source->pseudoElement, $source->topLayer, $source->borderImage, $source->anchor, $source->replacedContent, $source->anchorReferences, $source->positionTries, $source->tableSpans));
            $room = max(0.0, ($forcedWidth ?? $this->length($style['width'] ?? 'auto', $lengthWidth, $font, 'width') ?? $availableWidth) - $borders[1] - $borders[3] - $padding[1] - $padding[3]);
            $legendFont = $this->font($source->style, $style);
            $legendMargin = $this->collapsedMargins($source, $room, $legendFont)['margin'];
            $legend = $this->place($legendBox, $x + $margin[3] + $borders[3] + $padding[3], $y + $margin[0] - $legendMargin[0], $room, $availableHeight, $style);
            $legend = $this->translate($legend, 0.0, max(0.0, ($borders[0] - $legend->bounds->height) / 2));
            $extra = max(0.0, $legend->bounds->height + $legendMargin[2] - $borders[0]);
        }
        $innerStyle = $this->fieldsetContentStyle($box);
        $specifiedHeight = $forcedHeight ?? $this->length($style['height'] ?? 'auto', $availableHeight, $font, 'height', true);
        $outerHeight = null;
        if (null !== $specifiedHeight) {
            $vertical = $padding[0] + $padding[2] + $borders[0] + $borders[2];
            $outerHeight = max(0.0, $specifiedHeight + (null !== $forcedHeight || 'border-box' === ($style['box-sizing'] ?? '') ? 0.0 : $vertical));
            $outerHeight = $this->constrain($outerHeight, $style, 'height', $availableHeight, $font, $vertical);
            $innerHeight = max(0.0, $outerHeight - $borders[0] - $borders[2] - $extra);
        }
        $content = $box->children;
        if (null !== $legendIndex) {
            unset($content[$legendIndex]);
        }
        $inner = new Box($box->node, 'block' === $box->display ? 'flow-root' : $box->display, $innerStyle, array_values($content));
        $this->fieldsetBoxes[$inner] = ['padding' => $padding] + (isset($innerHeight) ? ['height' => $innerHeight] : []);
        $outerDisplay = str_starts_with($box->display, 'inline') ? 'inline-block' : 'block';
        $outerStyle = array_replace($box->style, ['display' => $outerDisplay, 'padding-top' => '0', 'padding-right' => '0', 'padding-bottom' => '0', 'padding-left' => '0', 'overflow' => 'visible', 'overflow-x' => 'visible', 'overflow-y' => 'visible']);
        $outer = $this->copiedBox($box, new Box($box->node, $outerDisplay, $outerStyle, [$inner], null, null, null, $box->pseudoElement, $box->topLayer, $box->borderImage, $box->anchor, null, $box->anchorReferences, $box->positionTries, $box->tableSpans));
        $horizontal = $padding[1] + $padding[3] + $borders[1] + $borders[3];
        $vertical = $padding[0] + $padding[2] + $borders[0] + $borders[2];
        $minimum = $this->fieldsetIntrinsic($box, $font, true, $lengthWidth);
        $preferred = $this->fieldsetIntrinsic($box, $font, false, $lengthWidth);
        $this->fieldsetBoxes[$outer] = ['padding' => [$extra, 0.0, 0.0, 0.0], 'style' => $box->style, 'horizontal' => $horizontal, 'vertical' => $vertical, 'minimumOuterWidth' => $horizontal + ('min-content' === ($box->style['min-width'] ?? $box->style['min-inline-size'] ?? '') ? $minimum : 0.0), 'minimumOuterHeight' => $vertical + $extra, 'minimumContentWidth' => $minimum + $padding[1] + $padding[3], 'preferredContentWidth' => $preferred + $padding[1] + $padding[3]];
        $specifiedWidth = $forcedWidth ?? $this->length($box->style['width'] ?? 'auto', $lengthWidth, $font, 'width');
        $outerWidth = null === $specifiedWidth ? null : max(0.0, $specifiedWidth + (null !== $forcedWidth || 'border-box' === ($box->style['box-sizing'] ?? '') ? 0.0 : $horizontal));
        $fragment = $this->place($outer, $x, $y, $availableWidth, $availableHeight, $inherited, $outerWidth, [], $outerHeight, $lengthWidth);
        $allocatedHeight = max(0.0, $fragment->bounds->height - $borders[0] - $borders[2] - $extra);
        if (null === $specifiedHeight && $allocatedHeight !== $fragment->children[0]->bounds->height) {
            // A used min/max height limits the viewport without making an auto content height a definite percentage basis.
            $this->fieldsetBoxes[$inner] = ['padding' => $padding, 'usedHeight' => $allocatedHeight];
            $fragment = $this->place($outer, $x, $y, $availableWidth, $availableHeight, $inherited, $outerWidth, [], null, $lengthWidth);
        }
        $children = $fragment->children;
        if (null !== $legend) {
            $room = max(0.0, $fragment->bounds->width - $borders[1] - $borders[3] - $padding[1] - $padding[3]);
            $free = $room - $legend->bounds->width - $legendMargin[1] - $legendMargin[3];
            $offset = 'rtl' === ($style['direction'] ?? 'ltr') ? $free : 0.0;
            if ($free >= 0.0) {
                $autoLeft = 'auto' === ($source->style['margin-left'] ?? $source->style['margin'] ?? '0');
                $autoRight = 'auto' === ($source->style['margin-right'] ?? $source->style['margin'] ?? '0');
                $offset = match (true) {
                    $autoLeft && $autoRight => $free / 2,
                    $autoLeft => $free,
                    $autoRight => 0.0,
                    'center' === ($legend->style['text-align'] ?? '') => $free / 2,
                    'right' === ($legend->style['text-align'] ?? '') => $free,
                    'left' === ($legend->style['text-align'] ?? '') => 0.0,
                    default => $offset,
                };
            }
            $legend = $this->translate($legend, $fragment->bounds->x + $borders[3] + $padding[3] + $legendMargin[3] + $offset - $legend->bounds->x, 0.0);
            array_unshift($children, $legend);
        }

        return new Fragment($fragment->node, $fragment->bounds, array_replace($fragment->style, ['display' => $box->display, 'padding-top' => $padding[0].'px', 'padding-right' => $padding[1].'px', 'padding-bottom' => $padding[2].'px', 'padding-left' => $padding[3].'px']), $fragment->text, $children, $fragment->image, $fragment->transform, $fragment->backgrounds, $fragment->run, $fragment->pseudoElement, $fragment->topLayer, $fragment->scroll, $fragment->borderImage, $fragment->anchor, $fragment->content, $fragment->surfaceBackground, $fragment->outline, $fragment->shadows, null === $legend ? null : new \Symfony\Component\HtmlRenderer\Paint\FieldsetGeometry(max(0.0, ($legend->bounds->height - $borders[0]) / 2), $legend->bounds->x - $fragment->bounds->x, $legend->bounds->width), $fragment->clip, $fragment->mask, $fragment->paintOrder);
    }

    private function colorAlias(string $value, string $scheme): array|false|null
    {
        if (null !== $this->colorLookup && \is_array($color = ($this->colorLookup)($value, $scheme))) {
            return $color;
        }
        if (!isset($this->colors[$value]) || \is_array(ColorValue::parse($value, $scheme))) {
            return null;
        }

        return ColorValue::parse($this->colors[$value], $scheme, null === $this->colorLookup ? null : fn (string $name) => ($this->colorLookup)($name, $scheme));
    }

    private function backgrounds(array $style, Rect $bounds, FontStyle $font, ?Fragment $fragment = null, ?ImageResource $providedImage = null, string $purpose = 'background'): array
    {
        if (isset($style['background'])) {
            $style += \Symfony\Component\HtmlRenderer\Css\BackgroundParser::components($style['background']);
        }
        $source = $style['background-image'] ?? 'none';
        if ('none' === strtolower(trim($source))) {
            return [];
        }
        $scheme = ColorScheme::used($style['color-scheme'] ?? 'normal', $this->preferredColorScheme);
        $alias = fn (string $value) => $this->colorAlias($value, $scheme);
        $current = ColorValue::parse($style['color'] ?? 'black', $scheme, $alias);
        $current = \is_array($current) ? $current : [[0.0, 0.0, 0.0], 1.0];
        $color = static fn (string $value) => ColorValue::parse($value, $scheme, static fn (string $name) => 'currentcolor' === $name ? $current : $alias($name));
        $length = fn (string $value, bool $vertical): ?float => str_contains($value, '%') ? null : $this->length($value, $vertical ? $bounds->height : $bounds->width, $font, $purpose.'-image', $vertical, false);
        $linear = fn (string $value, bool $vertical): ?array => Length::linear(fn (float $base): ?float => $this->length($value, $base, $font, $purpose.'-image', $vertical, false));
        $out = [];
        $layers = \array_slice(Selector::splitTopLevel($source), 0, 32);
        foreach ($layers as $layerIndex => $layer) {
            $selected = ImageSource::imageSet($layer, $this->resolution);
            $imageSource = $selected[0] ?? $layer;
            $layoutLength = fn (string $value, bool $vertical): ?float => str_contains($value, '%') ? null : $this->length($value, $vertical ? $bounds->height : $bounds->width, $font, $purpose.'-layout', $vertical);
            $part = static fn (string $property, string $fallback) => \Symfony\Component\HtmlRenderer\Css\BackgroundParser::part($property, $style[$property] ?? $fallback, $layoutLength, $layerIndex);
            $origin = match ($part('background-origin', 'padding-box')) {
                'content-box' => $fragment?->getContentBox() ?? $bounds,
                'border-box' => $bounds,
                default => $fragment?->getPaddingBox() ?? $bounds,
            };
            $originX = $origin->x - $bounds->x;
            $originY = $origin->y - $bounds->y;
            $size = $part('background-size', 'auto') ?? [null, null];
            $position = $part('background-position', '0% 0%') ?? [['percent' => 0.0, 'offset' => 0.0, 'fromEnd' => false], ['percent' => 0.0, 'offset' => 0.0, 'fromEnd' => false]];
            $repeat = $part('background-repeat', 'repeat') ?? ['repeat', 'repeat'];
            foreach (['x', 'y'] as $axis => $name) {
                $position[$axis] = $part('background-position-'.$name, '') ?? $position[$axis];
                $repeat[$axis] = $part('background-repeat-'.$name, '') ?? $repeat[$axis];
            }
            $dimension = static fn (?array $value, float $area): ?float => null === $value ? null : max(0.0, $area * $value['percent'] / 100 + $value['offset']);
            if (null !== $url = ImageSource::url($imageSource)) {
                if (null === $image = $providedImage ?? $this->resources?->image($url, 'none' !== strtolower(trim($style['image-orientation'] ?? 'from-image')))) {
                    continue;
                }
                $resolution = 'image/svg+xml' === $image->mimeType ? 1.0 : ($selected[1] ?? 1.0);
                $naturalWidth = $image->width / $resolution;
                $naturalHeight = $image->height / $resolution;
                $naturalWidth = $this->layoutMetrics?->constrainLength($naturalWidth, $purpose.'-intrinsic-width', false) ?? $naturalWidth;
                $naturalHeight = $naturalWidth * $image->height / $image->width;
                $naturalHeight = $this->layoutMetrics?->constrainLength($naturalHeight, $purpose.'-intrinsic-height', true) ?? $naturalHeight;
                [$width, $height] = \Symfony\Component\HtmlRenderer\Paint\BackgroundGeometry::imageSize($naturalWidth, $naturalHeight, $origin->width, $origin->height, $dimension($size[0], $origin->width), $dimension($size[1], $origin->height), $size[2] ?? null, $image->height / $image->width);
                $width = $this->layoutMetrics?->constrainLength($width, $purpose.'-size', false) ?? $width;
                $height = $this->layoutMetrics?->constrainLength($height, $purpose.'-size', true) ?? $height;
                if ($width <= 0 || $height <= 0) {
                    continue;
                }
                $axes = $this->backgroundAxes($originX, $originY, $origin->width, $origin->height, $width, $height, $position, $repeat);
                $out[] = ['kind' => 'image', 'image' => $image, 'pattern' => $axes, 'clip' => $part('background-clip', 'border-box') ?? 'border-box', 'layer-index' => $layerIndex];
                continue;
            }
            foreach (\Symfony\Component\HtmlRenderer\Css\ValueTokenizer::split($imageSource) as $token) {
                if (null !== $gradient = GradientParser::parse($token, $length, $color, $linear)) {
                    $width = $dimension($size[0], $origin->width) ?? $origin->width;
                    $height = $dimension($size[1], $origin->height) ?? $origin->height;
                    if (isset($size[2])) {
                        [$width, $height] = [$origin->width, $origin->height];
                    }
                    $width = $this->layoutMetrics?->constrainLength($width, $purpose.'-size', false) ?? $width;
                    $height = $this->layoutMetrics?->constrainLength($height, $purpose.'-size', true) ?? $height;
                    $axes = $this->backgroundAxes($originX, $originY, $origin->width, $origin->height, $width, $height, $position, $repeat);
                    if ($width > 0 && $height > 0 && null !== $model = GradientGeometry::resolveModel($gradient, $axes['x']['size'], $axes['y']['size'], $color)) {
                        if (\count($layers) > 1) {
                            $model['layer-index'] = $layerIndex;
                        }
                        $out[] = ['kind' => 'gradient', 'gradient' => $model, 'pattern' => $axes, 'clip' => $part('background-clip', 'border-box') ?? 'border-box', 'layer-index' => $layerIndex];
                    }
                    break;
                }
            }
        }

        return $out;
    }

    private function mask(Fragment $fragment, FontStyle $font): ?MaskGeometry
    {
        $style = $fragment->style;
        $source = $style['mask-image'] ?? 'none';
        if ('none' === strtolower(trim($source)) || 1 !== \count(Selector::splitTopLevel($source))
            || !\in_array(strtolower(trim($style['mask-mode'] ?? 'match-source')), ['alpha', 'match-source'], true)
            || 'add' !== strtolower(trim($style['mask-composite'] ?? 'add'))
            || !\in_array(strtolower(trim($style['mask-origin'] ?? 'border-box')), ['border-box', 'padding-box', 'content-box'], true)
            || !\in_array(strtolower(trim($style['mask-clip'] ?? 'border-box')), ['border-box', 'padding-box', 'content-box'], true)
            || null === $url = ImageSource::url($source)
        ) {
            return null;
        }
        if (null !== parse_url($url, \PHP_URL_FRAGMENT)) {
            return null;
        }
        $bounds = $fragment->bounds;
        $clip = match (strtolower(trim($style['mask-clip'] ?? 'border-box'))) {
            'padding-box' => $fragment->getPaddingBox(),
            'content-box' => $fragment->getContentBox(),
            default => $bounds,
        };
        $clip = new Rect($clip->x - $bounds->x, $clip->y - $bounds->y, $clip->width, $clip->height);
        $empty = $this->backgroundAxes(0.0, 0.0, $bounds->width, $bounds->height, 0.0, 0.0, [['percent' => 0.0, 'offset' => 0.0, 'fromEnd' => false], ['percent' => 0.0, 'offset' => 0.0, 'fromEnd' => false]], ['no-repeat', 'no-repeat']);
        $image = $this->resources?->image($url);
        if (null === $image) {
            return new MaskGeometry(null, $clip, $empty);
        }
        $used = ['background-image' => $source, 'background-origin' => 'border-box', 'background-clip' => 'border-box'];
        foreach (['position', 'position-x', 'position-y', 'size', 'repeat', 'origin', 'clip'] as $property) {
            if (isset($style['mask-'.$property])) {
                $used['background-'.$property] = $style['mask-'.$property];
            }
        }
        if ('image/svg+xml' === $image->mimeType && \in_array(strtolower(trim($used['background-size'] ?? 'auto')), ['auto', 'auto auto'], true)
            && null !== $svg = SvgDocument::parse($image->data)
        ) {
            $width = trim($svg->getAttribute('width') ?? '');
            $height = trim($svg->getAttribute('height') ?? '');
            $natural = static fn (string $value): bool => '' !== $value && 'auto' !== strtolower($value) && !str_contains($value, '%');
            if (!$natural($width) && !$natural($height) && null !== $svg->getAttribute('viewBox')) {
                $used['background-size'] = 'contain';
            }
        }
        $layers = $this->backgrounds($used, $bounds, $font, $fragment, $image, 'mask');

        return new MaskGeometry($image, $clip, $layers[0]['pattern'] ?? $empty);
    }

    private function backgroundAxes(float $x, float $y, float $areaWidth, float $areaHeight, float $width, float $height, array $position, array $repeat): array
    {
        $axes = [
            'x' => \Symfony\Component\HtmlRenderer\Paint\BackgroundGeometry::axis($x, $areaWidth, $width, $position[0], $repeat[0]),
            'y' => \Symfony\Component\HtmlRenderer\Paint\BackgroundGeometry::axis($y, $areaHeight, $height, $position[1], $repeat[1]),
        ];
        foreach (['x' => $x, 'y' => $y] as $name => $start) {
            $offset = $axes[$name]['start'] - $start;
            $axes[$name]['start'] = $start + ($this->layoutMetrics?->constrainLength($offset, 'background-position', 'y' === $name) ?? $offset);
        }

        return $axes;
    }

    private function rubyPair(array $boxes, float $x, float $y, array $style): array
    {
        $runs = [];
        foreach ($boxes as $box) {
            $font = $this->font($box->style, $style);
            $width = $this->inlineOuterWidth($box, $this->viewportWidth, $font);
            $runs[] = $this->place($box, 0.0, 0.0, $width, $this->viewportHeight, $style, $width);
        }
        if (!$runs) {
            return [[], 0.0, 0.0, 0.0];
        }
        $base = $runs[0];
        $annotation = $runs[1] ?? null;
        $under = 'under' === ($style['ruby-position'] ?? 'over');
        $emphasisExtent = 0.0;
        if (null !== $annotation) {
            [$base, $emphasisExtent] = $this->rubyEmphasis($base, $under, ($under ? 1 : -1) * $annotation->bounds->height);
        }
        $geometry = RubyGeometry::place($base->bounds->width, $annotation?->bounds->width ?? 0.0, $base->bounds->height, $annotation?->bounds->height ?? 0.0, 'under' === ($style['ruby-position'] ?? 'over'), 'start' === ($style['ruby-align'] ?? 'space-around'));
        $children = [$this->translate($base, $x + $geometry['base'][0], $y + $geometry['base'][1])];
        if (null !== $annotation) {
            $children[] = $this->translate($annotation, $x + $geometry['annotation'][0], $y + $geometry['annotation'][1] + ($under ? -$emphasisExtent : $emphasisExtent));
        }

        return [$children, $geometry['width'], $geometry['height'], $geometry['base'][1] + $base->bounds->y + $this->inlineBaselineOffset($base)];
    }

    private function inlineBaselineOffset(Fragment $fragment): float
    {
        if ('1' === ($fragment->style['-renderer-replaced'] ?? null)) {
            return $fragment->bounds->height;
        }
        if (isset($fragment->style['-renderer-ruby-baseline'])) {
            return (float) $fragment->style['-renderer-ruby-baseline'];
        }
        if (null !== $fragment->text) {
            return (float) ($fragment->style['-renderer-baseline'] ?? $fragment->bounds->height);
        }
        if (!$fragment->children && isset($fragment->style['-renderer-baseline'])) {
            return (float) $fragment->style['-renderer-baseline'];
        }
        // Like Chrome, a single-line text field keeps the baseline of its text although it clips its overflow
        $textField = null === $fragment->pseudoElement && $fragment->node instanceof \Dom\Element && 'input' === $fragment->node->localName && 'http://www.w3.org/1999/xhtml' === $fragment->node->namespaceURI && \Symfony\Component\HtmlRenderer\Form\ControlState::isTextControl($fragment->node, strtolower($fragment->node->getAttribute('type') ?? 'text'));
        if ($textField || \in_array($fragment->style['overflow-y'] ?? $fragment->style['overflow'] ?? 'visible', ['visible', 'clip'], true)) {
            for ($index = \count($fragment->children) - 1; $index >= 0; --$index) {
                $child = $fragment->children[$index];
                if (null === $child->topLayer && !\in_array($child->style['position'] ?? 'static', ['absolute', 'fixed'], true)) {
                    return ($child->bounds->y - $fragment->bounds->y) + $this->inlineBaselineOffset($child) - (float) ($child->style['-renderer-relative-y'] ?? 0);
                }
            }
        }

        return $fragment->bounds->height;
    }

    /** @return array{Fragment, bool} The formatted fragment and whether its collapsible tail is empty. */
    private function trimLineEnd(Fragment $fragment): array
    {
        $style = $fragment->style;
        if ('inline' !== ($style['display'] ?? 'inline') || !\in_array($style['white-space'] ?? 'normal', ['normal', 'nowrap', 'pre-line'], true) || null !== $fragment->image || null !== $fragment->content || null !== $fragment->run || null !== $fragment->topLayer || (float) ($style['padding-right'] ?? 0) > 0 || (float) ($style['border-right-width'] ?? 0) > 0) {
            return [$fragment, false];
        }
        $text = $fragment->text;
        $children = $fragment->children;
        $width = $fragment->bounds->width;
        if (null !== $text) {
            $trimmed = rtrim($text, ' ');
            if ($trimmed === $text) {
                return [$fragment, '' === $text];
            }
            $text = $trimmed;
            $width = $this->measureText($text, $this->font($style, []))->width;
            $empty = '' === $text;
        } else {
            $empty = true;
            $changed = false;
            for ($index = \count($children) - 1; $index >= 0; --$index) {
                $child = $children[$index];
                if (null !== $child->topLayer || \in_array($child->style['position'] ?? 'static', ['absolute', 'fixed'], true) || 'none' !== ($child->style['float'] ?? 'none')) {
                    continue;
                }
                [$children[$index], $empty] = $this->trimLineEnd($child);
                $changed = $changed || $children[$index] !== $child;
                if (!$empty) {
                    break;
                }
            }
            if (!$changed) {
                return [$fragment, $empty && 0.0 === $width];
            }
            if ('auto' === ($style['width'] ?? 'auto') && \in_array($style['min-width'] ?? 'auto', ['auto', '0', '0px'], true)) {
                $right = $fragment->bounds->x;
                foreach ($children as $child) {
                    if ($child->bounds->width > 0 && null === $child->topLayer && !\in_array($child->style['position'] ?? 'static', ['absolute', 'fixed'], true) && 'none' === ($child->style['float'] ?? 'none')) {
                        $right = max($right, $child->bounds->x + $child->bounds->width);
                    }
                }
                $width = max(0.0, $right - $fragment->bounds->x);
            }
        }
        $bounds = new Rect($fragment->bounds->x, $fragment->bounds->y, $width, $fragment->bounds->height);

        return [new Fragment($fragment->node, $bounds, $style, $text, $children, $fragment->image, $fragment->transform, $fragment->backgrounds, $fragment->run, $fragment->pseudoElement, $fragment->topLayer, $fragment->scroll, $fragment->borderImage, $fragment->anchor, $fragment->content, $fragment->surfaceBackground, $fragment->outline, $fragment->shadows, $fragment->fieldset, $fragment->clip, $fragment->mask, $fragment->paintOrder), $empty && 0.0 === $width];
    }

    private static function textBaseline(FontStyle $font, TextMetrics $metrics): float
    {
        if (null !== $metrics->lineBaseline) {
            return $metrics->lineBaseline;
        }
        // Preserve the old subtraction order when the provider omits preferred normal metrics.
        $leading = null === $metrics->normalLineHeight ? $font->lineHeight - $metrics->ascent - $metrics->descent : $font->lineHeight - $metrics->normalLineHeight;

        return $leading / 2 + $metrics->ascent;
    }

    /** @return array{float, float, TextMetrics} */
    private function lineStrut(FontStyle $font): array
    {
        $metrics = $this->measureText('', $font);
        $ascent = self::textBaseline($font, $metrics);

        return [$ascent, $font->lineHeight - $ascent, $metrics];
    }

    /**
     * @param array{float, float} $margins
     *
     * @return array{float, float, float, string, float, float, float, float, float}
     */
    private function inlineVerticalMetrics(Fragment $fragment, FontStyle $font, TextMetrics $metrics, array $style, array $margins = [0.0, 0.0], bool $emptyStrut = false): array
    {
        $align = $fragment->style['vertical-align'] ?? 'baseline';
        [$marginTop, $marginBottom] = $margins;
        $baseline = $marginTop + $this->inlineBaselineOffset($fragment);
        $height = $marginTop + $fragment->bounds->height + $marginBottom;
        $childFont = $this->font($fragment->style, $style);
        if ($emptyStrut) {
            [$ascent, $descent, $childMetrics] = $this->lineStrut($childFont);
            $state = [$ascent, $descent, 0.0];
            foreach ($fragment->children as $child) {
                if (null === $child->topLayer && !\in_array($child->style['position'] ?? 'static', ['absolute', 'fixed'], true) && 'none' === ($child->style['float'] ?? 'none')) {
                    $state = self::extendLineMetrics($state, $this->inlineVerticalMetrics($child, $childFont, $childMetrics, $fragment->style, [0.0, 0.0], true));
                }
            }
            $baseline = $marginTop + $state[0];
            $height = $marginTop + $this->lineBoxHeight($state) + $marginBottom;
        }
        $shift = match ($align) {
            'super' => $font->size * .5,
            'sub' => -$font->size * .25,
            'middle' => $height / 2 + $font->size / 4 - $baseline,
            'text-top' => $metrics->ascent - $baseline,
            'text-bottom' => $height - $metrics->descent - $baseline,
            default => $this->length($align, $childFont->lineHeight, $childFont, 'vertical-align', true, false) ?? 0.0,
        };
        $applied = $this->layoutMetrics?->constrainLength($shift, 'vertical-align-'.$align, true) ?? $shift;

        return [$baseline, $shift, $applied, $align, $height, $marginTop, $marginBottom, $emptyStrut ? 0.0 : -(float) ($fragment->style['-renderer-decoration-before'] ?? 0.0), $emptyStrut ? 0.0 : -(float) ($fragment->style['-renderer-decoration-after'] ?? 0.0)];
    }

    /**
     * @param array{float, float, float}                                            $state
     * @param array{float, float, float, string, float, float, float, float, float} $item
     *
     * @return array{float, float, float}
     */
    private static function extendLineMetrics(array $state, array $item): array
    {
        if (\in_array($item[3], ['top', 'bottom'], true)) {
            $state[2] = max($state[2], $item[4] + $item[7] + $item[8]);
        } else {
            $state[0] = max($state[0], $item[0] + $item[2] + $item[7]);
            $state[1] = max($state[1], $item[4] - $item[0] - $item[2] + $item[8]);
        }

        return $state;
    }

    /** @param array{float, float, float} $state */
    private function lineBoxHeight(array $state): float
    {
        $required = max(0.0, $state[0] + $state[1], $state[2]);

        return $this->layoutMetrics?->constrainLength($required, 'line-box-height', true) ?? $required;
    }

    /** @param array<int, array{float, float}> $inlineMargins */
    private function alignLine(array &$children, array &$indices, float $width, array $style, float &$lineHeight, float $lineTop, bool $trimEnd = true, bool $lastLine = false, array &$inlineOffsets = [], float &$floatLineShift = 0.0, array &$inlineMargins = [], bool $explicitBreak = false, ?Box $paragraph = null, array &$initialIndices = [], ?array &$runContext = null): void
    {
        if (!$indices) {
            $inlineMargins = [];
            $inlineOffsets = [];
            $floatLineShift = 0.0;

            return;
        }
        if ($inlineOffsets || 0.0 !== $floatLineShift) {
            foreach ($indices as $index) {
                $dx = $floatLineShift - ($inlineOffsets[$index] ?? 0.0);
                if (0.0 !== $dx) {
                    $children[$index] = $this->translate($children[$index], $dx, 0.0);
                }
            }
            $inlineOffsets = [];
            $floatLineShift = 0.0;
        }
        $alignment = $indices;
        if ($trimEnd) {
            foreach (array_reverse(array_keys($indices)) as $tail) {
                $index = $indices[$tail];
                [$children[$index], $empty] = $this->trimLineEnd($children[$index]);
                if (!$empty) {
                    break;
                }
                unset($alignment[$tail]);
            }
        }
        $phantom = true;
        foreach ($indices as $index) {
            if (!$this->phantomInline($children[$index], $style, $width)) {
                $phantom = false;
                break;
            }
        }
        $font = $this->font($style, []);
        [$ascent, $descent, $metrics] = $this->lineStrut($font);
        $state = [$ascent, $descent, 0.0];
        $items = [];
        foreach ($indices as $index) {
            $items[$index] = $this->inlineVerticalMetrics($children[$index], $font, $metrics, $style, $inlineMargins[$index] ?? [0.0, 0.0], $explicitBreak && $this->phantomInline($children[$index], $style, $width));
            $state = self::extendLineMetrics($state, $items[$index]);
        }
        $ascent = $state[0];
        $lineHeight = $this->lineBoxHeight($state);
        $left = $alignment ? min(array_map(static fn (int $index): float => $children[$index]->bounds->x, $alignment)) : $children[$indices[0]]->bounds->x;
        $right = $alignment ? max(array_map(static fn (int $index): float => $children[$index]->bounds->x + $children[$index]->bounds->width, $alignment)) : $left;
        $direction = $style['direction'] ?? 'ltr';
        foreach ($indices as $index) {
            if (isset($children[$index]->style['-renderer-paragraph-direction'])) {
                $direction = $children[$index]->style['-renderer-paragraph-direction'];
                break;
            }
        }
        $align = $style['text-align'] ?? 'start';
        if ($lastLine) {
            $last = $style['text-align-last'] ?? 'auto';
            $align = 'auto' === $last ? ('justify' === $align ? 'start' : $align) : $last;
        }
        if ('justify' === $align && 'none' === ($style['text-justify'] ?? 'auto')) {
            // A line left unjustified is at the start, like Chrome
            $align = 'start';
        }
        if ('justify' === $align && 'none' !== ($style['text-justify'] ?? 'auto') && \count($alignment) > 1 && $width > $right - $left) {
            $fonts = new \WeakMap();
            $measure = function (string $text, Fragment $fragment) use ($fonts): TextMetrics {
                $fonts[$fragment] ??= $this->font($fragment->style, []);

                return $this->measureText($text, $fonts[$fragment]);
            };
            $line = array_map(static fn (int $index): Fragment => $children[$index], $indices);
            $line = InlineJustification::apply($line, $width - $right + $left, $measure, $this->translate(...), fn (array $lengths): array => $this->distribute($lengths, false), $this->remainingJustificationFragments, $style['text-justify'] ?? 'auto');
            foreach ($indices as $index => $child) {
                $children[$child] = $line[$index];
            }
            $right = max(array_map(static fn (Fragment $fragment): float => $fragment->bounds->x + $fragment->bounds->width, $line));
        }
        if (null !== $paragraph && 'rtl' === $direction) {
            $this->reverseAtomicLine($paragraph, $children, $indices, $style, $left, $right, $width);
        }
        if (isset($style['-renderer-preserved-breaks']) && 'rtl' === $direction) {
            $segments = [];
            $segment = [];
            $hasTab = false;
            foreach ($indices as $index) {
                if (isset($children[$index]->style['-renderer-tab-gap'])) {
                    if ($segment) {
                        $segments[] = $segment;
                        $segment = [];
                    }
                    $segments[] = [$index];
                    $hasTab = true;
                } else {
                    $segment[] = $index;
                }
            }
            if ($hasTab) {
                if ($segment) {
                    $segments[] = $segment;
                }
                foreach ($segments as $segment) {
                    $segmentLeft = min(array_map(static fn (int $index): float => $children[$index]->bounds->x, $segment));
                    $segmentRight = max(array_map(static fn (int $index): float => $children[$index]->bounds->x + $children[$index]->bounds->width, $segment));
                    $dx = $left + $right - $segmentRight - $segmentLeft;
                    foreach ($segment as $index) {
                        $children[$index] = $this->translate($children[$index], $dx, 0.0);
                    }
                }
            }
        }
        $offset = InlineAlignment::offset($width, $right - $left, $align, $direction);
        foreach ($indices as $index) {
            $fragment = $children[$index];
            [$baseline, $shift, $applied, $align, , $marginTop, $marginBottom] = $items[$index];
            $top = match ($align) {
                'top' => $lineTop + $marginTop + $items[$index][7],
                'bottom' => $lineTop + ($lineHeight - $fragment->bounds->height - $marginBottom) - $items[$index][8],
                default => $lineTop + ($ascent - $baseline - $applied + $marginTop),
            };
            $top += (float) ($fragment->style['-renderer-relative-y'] ?? 0);
            $top = $this->layoutMetrics?->constrainLength($top, 'inline-baseline-position', true) ?? $top;
            $dy = $top - $fragment->bounds->y;
            if (0.0 !== $offset || 0.0 !== $dy) {
                $fragment = $this->translate($fragment, $offset, $dy);
            }
            if (0.0 !== $shift) {
                $fragment = new Fragment($fragment->node, $fragment->bounds, array_replace($fragment->style, ['-renderer-baseline-shift' => (string) $shift]), $fragment->text, $fragment->children, $fragment->image, $fragment->transform, $fragment->backgrounds, $fragment->run, $fragment->pseudoElement, $fragment->topLayer, $fragment->scroll, $fragment->borderImage, $fragment->anchor, $fragment->content, $fragment->surfaceBackground, $fragment->outline, $fragment->shadows, $fragment->fieldset, $fragment->clip, $fragment->mask, $fragment->paintOrder);
            }
            $children[$index] = $fragment;
        }
        if ($initialIndices) {
            $first = $children[$indices[0]];
            while (null === $first->text && $first->children) {
                $first = $first->children[0];
            }
            $baseline = $first->bounds->y + (float) ($first->style['-renderer-baseline'] ?? $first->bounds->height);
            $annotationHeight = 0.0;
            $pending = array_map(static fn (int $index): Fragment => $children[$index], $indices);
            while ($pending) {
                $part = array_pop($pending);
                if ('ruby-pair' === ($part->style['display'] ?? null) && $part->children) {
                    $base = $part->children[0];
                    $baseBaseline = $base->bounds->y + $this->inlineBaselineOffset($base);
                    if (abs($baseBaseline - $baseline) <= 8 * \PHP_FLOAT_EPSILON * max(1.0, abs($baseline), abs($baseBaseline))) {
                        $annotationHeight = max($annotationHeight, $base->bounds->y - $part->bounds->y);
                    }
                } else {
                    array_push($pending, ...$part->children);
                }
            }
            foreach ($initialIndices as $index) {
                $children[$index] = $this->translate($children[$index], 0.0, $annotationHeight);
            }
            $initialIndices = [];
        }
        // An otherwise empty line has no flow height; retain its source fragments and painting.
        if ($phantom && !$explicitBreak) {
            $lineHeight = 0.0;
        }
        if ('rtl' === $direction && \in_array($style['unicode-bidi'] ?? 'normal', ['normal', 'isolate'], true) && $this->textMeasurer instanceof \Symfony\Component\HtmlRenderer\Font\TextRunMeasurerInterface && isset($style['-renderer-inline-run-context'])) {
            $parts = array_map(static fn (int $index): Fragment => $children[$index], $indices);
            $ordered = InlineVisualOrder::apply($parts, self::paragraphFont($font, $direction), $this->textMeasurer, fn (array $values): FontStyle => $this->font($values, $style), $this->translate(...), $this->remainingInlineFragments, $runContext);
            if (null !== $ordered) {
                foreach ($ordered as $offset => $part) {
                    if (isset($indices[$offset])) {
                        $children[$indices[$offset]] = $part;
                    } else {
                        $indices[] = \count($children);
                        $children[] = $part;
                    }
                }
            }
        }
        if ($this->collectInlineLines) {
            $key = \sprintf('%.17H', $lineTop + $ascent).'#'.++$this->inlineLineId;
            $this->inlineLineKeys ??= new \WeakMap();
            $pending = array_map(static fn (int $index): Fragment => $children[$index], $indices);
            while ($pending) {
                $part = array_pop($pending);
                $this->inlineLineKeys[$part] = $key;
                array_push($pending, ...$part->children);
            }
        }
        $indices = [];
        $inlineMargins = [];
    }

    private function position(Fragment $fragment, Rect $containing, ?Rect $anchor = null, array $parentMatrix = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0], ?Rect $fixedContaining = null, ?Rect $referenceOverride = null, bool &$pendingSticky = false): Fragment
    {
        if (null === $this->placements || null !== $anchor || null !== $referenceOverride || !isset($this->placementRoots[$fragment])) {
            return $this->positionFragment($fragment, $containing, $anchor, $parentMatrix, $fixedContaining, $referenceOverride, $pendingSticky);
        }
        $inputs = [$containing, $parentMatrix, $fixedContaining];
        $previous = $this->placements->positions[$fragment] ?? null;
        if (null !== $previous && $previous[0] == $inputs) {
            $pendingSticky = $previous[2];

            return $previous[1];
        }
        $positioned = $this->positionFragment($fragment, $containing, $anchor, $parentMatrix, $fixedContaining, $referenceOverride, $pendingSticky);
        $this->placements->positions[$fragment] = [$inputs, $positioned, $pendingSticky];
        $this->placements->overflows[$positioned] = [];

        return $positioned;
    }

    private function positionFragment(Fragment $fragment, Rect $containing, ?Rect $anchor = null, array $parentMatrix = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0], ?Rect $fixedContaining = null, ?Rect $referenceOverride = null, bool &$pendingSticky = false): Fragment
    {
        $fragment = $this->flowFragment($fragment);
        $anchorSource = null;
        if (isset($this->positionedBoxes[$fragment])) {
            [$box, $inherited] = $this->positionedBoxes[$fragment];
            $flexArea = $this->positionedBoxes[$fragment][2] ?? null;
            if (null !== $box->anchor || $box->anchorReferences || array_any($box->style, static fn (string $value): bool => str_contains($value, 'anchor(') || str_contains($value, 'anchor-size('))) {
                $anchorSource = [$box, $inherited];
                $this->hasAnchors = true;
            }
            $reference = $referenceOverride ?? ('picker' === $box->pseudoElement && null !== $anchor ? $anchor : (null !== $box->topLayer ? new Rect(0.0, 0.0, $this->viewportWidth, $this->viewportHeight) : ('fixed' === ($box->style['position'] ?? '') ? ($fixedContaining ?? new Rect(0.0, 0.0, $this->viewportWidth, $this->viewportHeight)) : $containing)));
            $font = $this->font($box->style, $inherited);
            $style = $box->style;
            if (null !== $box->topLayer) {
                $style['position'] = 'fixed';
            }
            $left = $this->length($style['left'] ?? 'auto', $reference->width, $font, 'left');
            $right = $this->length($style['right'] ?? 'auto', $reference->width, $font, 'right');
            $top = $this->length($style['top'] ?? 'auto', $reference->height, $font, 'top', true);
            $bottom = $this->length($style['bottom'] ?? 'auto', $reference->height, $font, 'bottom', true);
            $forcedWidth = null;
            if (preg_match('/^(?:(?:-webkit-|-moz-)?(?:min-content|max-content|fit-content)|fit-content\()/i', $style['width'] ?? 'auto')) {
                $margin = $this->edges($style, 'margin', $reference->width, $font);
                $padding = $this->padding($box, $style, $reference->width, $font);
                $borders = $this->borders($style, $reference->width, $font);
                $chrome = $padding[1] + $padding[3] + $borders[1] + $borders[3];
                $available = max(0.0, $reference->width - ($left ?? 0.0) - ($right ?? 0.0) - $margin[1] - $margin[3] - $chrome);
                if (null !== $intrinsic = $this->intrinsicKeywordWidth($box, $font, $style['width'], $available, $reference->width, $chrome)) {
                    $forcedWidth = $this->layoutMetrics?->constrainLength($intrinsic + $chrome, 'width', false) ?? $intrinsic + $chrome;
                }
            }
            if (null === $box->replacedContent && (!isset($style['width']) || 'auto' === $style['width'])) {
                $margin = $this->edges($style, 'margin', $reference->width, $font);
                if (null !== $left && null !== $right) {
                    $forcedWidth = max(0.0, $reference->width - $left - $right - $margin[1] - $margin[3]);
                } else {
                    $padding = $this->padding($box, $style, $reference->width, $font);
                    $borders = $this->borders($style, $reference->width, $font);
                    $chrome = $padding[1] + $padding[3] + $borders[1] + $borders[3];
                    $available = max(0.0, $reference->width - ($left ?? 0.0) - ($right ?? 0.0) - $margin[1] - $margin[3]);
                    $forcedWidth = min(max($this->minimumWidth($box, $font) + $chrome, $available), $this->intrinsicWidth($box, $font) + $chrome);
                }
            }
            if ('picker' === $box->pseudoElement) {
                $this->hasPickers = true;
                if ('100%' === ($style['min-width'] ?? '')) {
                    $style['min-width'] = min($reference->width, $this->viewportWidth).'px';
                }
                $padding = $this->padding($box, $style, $reference->width, $font);
                $borders = $this->borders($style, $reference->width, $font);
                $natural = 0.0;
                foreach ($box->children as $option) {
                    $optionFont = $this->font($option->style, array_replace($inherited, $style));
                    $optionPadding = $this->padding($option, $option->style, $reference->width, $optionFont);
                    $optionBorders = $this->borders($option->style, $reference->width, $optionFont);
                    $natural = max($natural, $this->intrinsicWidth($option, $optionFont) + $optionPadding[1] + $optionPadding[3] + $optionBorders[1] + $optionBorders[3]);
                }
                if (\in_array($style['width'] ?? 'auto', ['auto', 'max-content'], true)) {
                    $forcedWidth = min($this->viewportWidth, max($reference->width, $natural + $padding[1] + $padding[3] + $borders[1] + $borders[3]));
                }
            }
            $forcedHeight = (!isset($style['height']) || 'auto' === $style['height']) && null !== $top && null !== $bottom ? max(0.0, $reference->height - $top - $bottom) : null;
            $display = null !== $box->topLayer ? match ($box->display) {
                'inline', 'inline-block' => 'block',
                'inline-flex' => 'flex',
                'inline-grid' => 'grid',
                'inline-table' => 'table',
                default => $box->display,
            } : $box->display;
            $box = $this->copiedBox($box, new Box($box->node, $display, $style, $box->children, $box->text, $box->image, $box->selection, $box->pseudoElement, $box->topLayer, $box->borderImage, $box->anchor, $box->replacedContent, $box->anchorReferences, $box->positionTries, $box->tableSpans));
            $placed = $this->place($box, 0.0, 0.0, $reference->width, $reference->height, $inherited, $forcedWidth, [], $forcedHeight);
            $x = null !== $left ? $reference->x + $left : (null !== $right ? $reference->x + $reference->width - $right - $placed->bounds->width : (null !== $box->topLayer ? 0.0 : $fragment->bounds->x));
            $y = null !== $top ? $reference->y + $top : (null !== $bottom ? $reference->y + $reference->height - $bottom - $placed->bounds->height : (null !== $box->topLayer ? 0.0 : $fragment->bounds->y));
            $margin = $this->edges($style, 'margin', $reference->width, $font);
            if (null !== $flexArea && null === $box->topLayer) {
                [$staticX, $staticY] = $this->absoluteFlexPosition($flexArea, $placed->bounds, $inherited, $style, $margin);
                if (null === $left && null === $right) {
                    $x += $staticX;
                }
                if (null === $top && null === $bottom) {
                    $y += $staticY;
                }
            }
            foreach ([['left', 'right', $left, $right, $reference->width, $placed->bounds->width, 3, 1], ['top', 'bottom', $top, $bottom, $reference->height, $placed->bounds->height, 0, 2]] as $axis => [$start, $end, $before, $after, $room, $size, $startIndex, $endIndex]) {
                $autoStart = 'auto' === ($style['margin-'.$start] ?? $style['margin'] ?? '0');
                $autoEnd = 'auto' === ($style['margin-'.$end] ?? $style['margin'] ?? '0');
                if (null !== $before && null !== $after && $autoStart) {
                    $free = max(0.0, $room - $before - $after - $size - $margin[$startIndex] - $margin[$endIndex]);
                    $shift = $free / ($autoEnd ? 2 : 1);
                    0 === $axis ? $x += $shift : $y += $shift;
                }
            }
            $fragment = $this->translate($placed, $x, $y);
        }
        if ('static' !== ($fragment->style['position'] ?? 'static') || Containment::fixed($fragment->style)) {
            $containing = $fragment->scroll->port ?? $fragment->getPaddingBox();
        }
        if (Containment::fixed($fragment->style)) {
            $fixedContaining = $containing;
        }
        $font = $this->font($fragment->style, []);
        $transform = Transform::resolve($fragment->style, $fragment->bounds, fn (string $value, bool $vertical): ?float => $this->length($value, $vertical ? $fragment->bounds->height : $fragment->bounds->width, $font, 'transform', $vertical));
        $parentMatrix = null !== $fragment->topLayer ? [1.0, 0.0, 0.0, 1.0, 0.0, 0.0] : $parentMatrix;
        $matrix = null === $transform ? $parentMatrix : \Symfony\Component\HtmlRenderer\Vector\Geometry::multiply($parentMatrix, $transform);
        $children = [];
        $descendantSticky = false;
        foreach ($fragment->children as $child) {
            $childSticky = false;
            $numericContent = 'numeric-content' === $child->pseudoElement && null === $child->node && $fragment->node instanceof \Dom\Element && 'http://www.w3.org/1999/xhtml' === $fragment->node->namespaceURI && (\in_array($fragment->node->localName, ['progress', 'meter'], true) || 'input' === $fragment->node->localName && 'range' === strtolower($fragment->node->getAttribute('type') ?? 'text'));
            $children[] = $this->position($child, $containing, 'picker' === $child->pseudoElement ? $this->transformedBounds($fragment->bounds, $matrix) : null, $matrix, $fixedContaining, $numericContent ? $fragment->getContentBox() : null, $childSticky);
            $descendantSticky = $descendantSticky || $childSticky;
        }
        $pendingSticky = 'sticky' === ($fragment->style['position'] ?? 'static') || $descendantSticky;
        if (null !== $fragment->topLayer || 'fixed' === ($fragment->style['position'] ?? 'static')) {
            $pendingSticky = false;
        }

        $scroll = null;
        $overflowX = $fragment->style['overflow-x'] ?? $fragment->style['overflow'] ?? 'visible';
        $overflowY = $fragment->style['overflow-y'] ?? $fragment->style['overflow'] ?? 'visible';
        $scrollX = \in_array($overflowX, ['auto', 'scroll', 'hidden'], true);
        $scrollY = \in_array($overflowY, ['auto', 'scroll', 'hidden'], true);
        if ($scrollX || $scrollY) {
            $port = $fragment->scroll->port ?? $fragment->getPaddingBox();
            $extent = null === $fragment->scroll ? $port : $this->union($port, $fragment->scroll->content);
            foreach ($children as $child) {
                if ('table-border' === $child->pseudoElement) {
                    continue;
                }
                if (null !== $overflow = $this->overflowBounds($child, Containment::fixed($fragment->style))) {
                    $extent = $this->union($extent, $overflow);
                }
            }
            $scroll = new ScrollGeometry($port, $extent, $scrollX ? (float) ($fragment->style['--html-scroll-x'] ?? 0) : 0.0, $scrollY ? (float) ($fragment->style['--html-scroll-y'] ?? 0) : 0.0, $scrollX, $scrollY, $fragment->scroll->reserved ?? [0.0, 0.0, 0.0, 0.0], $fragment->scroll->horizontalBar ?? false, $fragment->scroll->verticalBar ?? false, $fragment->scroll->cycleResolved ?? false);
            $scroll = $this->snapScroll($fragment, $children, $scroll);
            if (isset($fragment->style['-renderer-scrollbar-key'])) {
                $key = (int) $fragment->style['-renderer-scrollbar-key'];
                $policy = $this->scrollbars[$key];
                $this->requiredBars[$key] = [('scroll' === $overflowX || 'auto' === $overflowX && $scroll->maxX > 0) && $policy['horizontal'] > 0, ('scroll' === $overflowY || 'auto' === $overflowY && $scroll->maxY > 0) && $policy['vertical'] > 0];
            }
            if ($scroll->offsetX || $scroll->offsetY) {
                $fixed = Containment::fixed($fragment->style);
                $children = array_map(fn (Fragment $child): Fragment => 'table-border' === $child->pseudoElement ? $child : $this->scrollTranslate($child, -$scroll->offsetX, -$scroll->offsetY, $fixed), $children);
            }
            if ($descendantSticky) {
                $content = new Rect($scroll->content->x - $scroll->offsetX, $scroll->content->y - $scroll->offsetY, $scroll->content->width, $scroll->content->height);
                $children = array_map(fn (Fragment $child): Fragment => $this->stickyPosition($child, $scroll->port, $content, $fragment->getContentBox()->width), $children);
            }
            // Even a fitting hidden/auto port establishes the nearest sticky boundary.
            $pendingSticky = 'sticky' === ($fragment->style['position'] ?? 'static');
        }
        $borderImage = $fragment->borderImage;
        if (null === $borderImage && 'none' !== ($fragment->style['border-image-source'] ?? 'none')) {
            $sources = $this->backgrounds(array_replace($fragment->style, ['background-image' => $fragment->style['border-image-source'], 'background-origin' => 'border-box', 'background-size' => '100% 100%', 'background-position' => '0% 0%', 'background-repeat' => 'no-repeat']), $fragment->bounds, $font);
            if ($sources) {
                $borderImage = new BorderImageSource($sources[0]['gradient']);
            }
        }

        $style = $fragment->style;
        if (isset($style['scroll-margin']) || isset($style['scroll-margin-top']) || isset($style['scroll-margin-right']) || isset($style['scroll-margin-bottom']) || isset($style['scroll-margin-left'])) {
            $style = $this->scrollInsetHints($style, 'scroll-margin', 0.0, 0.0, $font);
        }
        if (null !== $scroll && (isset($style['scroll-padding']) || isset($style['scroll-padding-top']) || isset($style['scroll-padding-right']) || isset($style['scroll-padding-bottom']) || isset($style['scroll-padding-left']))) {
            $style = $this->scrollInsetHints($style, 'scroll-padding', $scroll->port->width, $scroll->port->height, $font);
        }
        $outline = null;
        if (!\in_array($style['outline-style'] ?? 'none', ['none', 'hidden'], true)) {
            $value = $style['outline-width'] ?? 'medium';
            $value = match (strtolower(trim($value))) {
                'thin' => '1px', 'medium' => '3px', 'thick' => '5px', default => $value,
            };
            $widthX = max(0.0, $this->length($value, $fragment->bounds->width, $font, 'outline-width', false) ?? 0.0);
            $offsetX = $this->length($style['outline-offset'] ?? '0', $fragment->bounds->width, $font, 'outline-offset', false) ?? 0.0;
            $widthY = max(0.0, $this->length($value, $fragment->bounds->height, $font, 'outline-width', true) ?? 0.0);
            $offsetY = $this->length($style['outline-offset'] ?? '0', $fragment->bounds->height, $font, 'outline-offset', true) ?? 0.0;
            $outline = new OutlineGeometry($widthX, $widthY, $offsetX, $offsetY);
        }
        if (isset($style['border-radius']) || isset($style['border-top-left-radius']) || isset($style['border-top-right-radius']) || isset($style['border-bottom-right-radius']) || isset($style['border-bottom-left-radius'])) {
            $radii = [];
            foreach (['top-left', 'top-right', 'bottom-right', 'bottom-left'] as $corner) {
                $property = 'border-'.$corner.'-radius';
                $value = $style[$property] ?? \Symfony\Component\HtmlRenderer\Css\DeclarationExpander::parentValue($style, $property) ?? '0';
                $values = \Symfony\Component\HtmlRenderer\Css\ValueTokenizer::split(implode(' ', Selector::splitTopLevel($value, '/')));
                $radii[] = [max(0.0, $this->length($values[0] ?? '0', $fragment->bounds->width, $font, $property) ?? 0.0), max(0.0, $this->length($values[1] ?? $values[0] ?? '0', $fragment->bounds->height, $font, $property, true) ?? 0.0)];
            }
            $factor = 1.0;
            foreach ([[$fragment->bounds->width, $radii[0][0] + $radii[1][0]], [$fragment->bounds->width, $radii[3][0] + $radii[2][0]], [$fragment->bounds->height, $radii[0][1] + $radii[3][1]], [$fragment->bounds->height, $radii[1][1] + $radii[2][1]]] as [$extent, $sum]) {
                if ($sum > 0) {
                    $factor = min($factor, $extent / $sum);
                }
            }
            foreach (['top-left', 'top-right', 'bottom-right', 'bottom-left'] as $index => $corner) {
                $style['border-'.$corner.'-radius'] = $radii[$index][0] * $factor.'px '.$radii[$index][1] * $factor.'px';
            }
        }

        $shadows = null;
        if (isset($style['box-shadow']) || isset($style['text-shadow'])) {
            $shadowLayers = [[], []];
            foreach (['box-shadow', 'text-shadow'] as $kind => $property) {
                $length = fn (string $value, bool $vertical = false): ?float => $this->length($value, 0.0, $font, $property, $vertical, false);
                $layers = \Symfony\Component\HtmlRenderer\Css\ShadowParser::parse($style[$property] ?? 'none', static fn (string $value, bool $positive): bool => (!is_numeric($value) || 0.0 === (float) $value) && null !== ($n = $length($value)) && (!$positive || Length::isMath($value) || $n >= 0), static fn (string $value): bool => \is_array(ColorValue::parse(\Symfony\Component\HtmlRenderer\Css\CurrentColor::replace($value, $style['color'] ?? 'black'))), 1 === $kind);
                foreach ($layers ?? [] as $layer) {
                    $shadowLayers[$kind][] = ['x' => $length($layer['x']), 'y' => $length($layer['y'], true), 'blur' => max(0.0, $length($layer['blur'])), 'spread' => $length($layer['spread']), 'color' => $layer['color'] ?? 'currentColor', 'inset' => $layer['inset']] + (null === $layer['color'] ? ['color-omitted' => true] : []);
                }
            }
            if ($shadowLayers[0] || $shadowLayers[1]) {
                $shadows = new \Symfony\Component\HtmlRenderer\Paint\ShadowGeometry(...$shadowLayers);
            }
        }

        if (str_contains(strtolower($style['filter'] ?? ''), 'drop-shadow(')) {
            $length = fn (string $value, bool $vertical): ?float => (!$this->allowUnitlessLengths && is_numeric($value) && 0.0 !== (float) $value) || str_contains($value, '%') ? null : $this->length($value, 0.0, $font, 'filter', $vertical, false);
            $effects = \Symfony\Component\HtmlRenderer\Paint\Filter::effects($style['filter'], $length, $style['color'] ?? 'black');
            $parts = [];
            foreach ($effects ?? [] as $effect) {
                if ('drop-shadow' === $effect['type']) {
                    $parts[] = \sprintf('drop-shadow(%.17Hpx %.17Hpx %.17Hpx %s)', $effect['x'], $effect['y'], $effect['blur'], $effect['color']);
                } else {
                    foreach ($effect['functions'] as [$function, $amount]) {
                        $parts[] = $function.'('.\sprintf('%.17H', $amount).('hue-rotate' === $function ? 'deg' : '').')';
                    }
                }
            }
            $style['filter'] = $parts ? implode(' ', $parts) : 'none';
        }

        $backgroundBox = null === $fragment->fieldset ? $fragment : new Fragment(null, $fragment->fieldset->getBorderBox($fragment->bounds), $fragment->style, null, [], null, null, [], null, null, null, null, null, null, null, null, null, null, null, null, null, $fragment->paintOrder);
        $result = new Fragment($fragment->node, $fragment->bounds, $style, $fragment->text, $children, $fragment->image, $transform, $this->backgrounds($fragment->style, $backgroundBox->bounds, $font, $backgroundBox), $fragment->run, $fragment->pseudoElement, $fragment->topLayer, $scroll, $borderImage, $fragment->anchor, $fragment->content, $fragment->surfaceBackground, $outline, $shadows, $fragment->fieldset, $this->clip($fragment, $font), $this->mask($fragment, $font), $fragment->paintOrder);
        if (null !== $anchorSource) {
            $this->anchorSources[$result] = $anchorSource;
        }

        return $result;
    }

    private function transformedBounds(Rect $bounds, array $matrix): Rect
    {
        $points = [];
        foreach ([[$bounds->x, $bounds->y], [$bounds->x + $bounds->width, $bounds->y], [$bounds->x, $bounds->y + $bounds->height], [$bounds->x + $bounds->width, $bounds->y + $bounds->height]] as [$x, $y]) {
            $points[] = [$matrix[0] * $x + $matrix[2] * $y + $matrix[4], $matrix[1] * $x + $matrix[3] * $y + $matrix[5]];
        }
        $x = min(array_column($points, 0));
        $y = min(array_column($points, 1));

        return new Rect($x, $y, max(array_column($points, 0)) - $x, max(array_column($points, 1)) - $y);
    }

    private function anchorLayers(Fragment $root): Fragment
    {
        $initialOverflowHeight = max($this->viewportHeight, $root->bounds->y + $root->bounds->height, null === $root->scroll ? 0.0 : $root->scroll->content->y + $root->scroll->content->height);
        $anchors = new \SplObjectStorage();
        $owners = new \SplObjectStorage();
        $principalPaths = new \SplObjectStorage();
        $layers = [];
        $collect = function (Fragment $fragment, array $parent, array &$layers, array $path = [], ?string $owner = null, ?Rect $containing = null, ?Rect $fixedContaining = null, bool $initial = true) use (&$collect, $anchors, $owners, $principalPaths): void {
            $containing ??= new Rect(0, 0, $this->viewportWidth, $this->viewportHeight);
            $pathKey = implode('.', $path);
            if (null !== $fragment->anchor || isset($this->anchorSources[$fragment]) || 'picker' === $fragment->pseudoElement) {
                $source = $this->anchorSources[$fragment] ?? null;
                $key = null !== $source ? 'box-'.spl_object_id($this->boxOrigins[$source[0]] ?? $source[0]) : ('picker' === $fragment->pseudoElement && null !== $fragment->node ? 'picker-'.spl_object_id($fragment->node) : 'path-'.$pathKey);
                $layers[$key] = ['path' => $path, 'anchor' => $fragment->anchor ?? ('picker' === $fragment->pseudoElement ? $fragment->node : null), 'parent' => $owner, 'matrix' => $parent, 'source' => $this->anchorSources[$fragment] ?? null, 'containing' => $containing, 'fixed-containing' => $fixedContaining, 'initial-containing' => $initial];
                $owner = $key;
            }
            $parent = null !== $fragment->topLayer ? [1.0, 0.0, 0.0, 1.0, 0.0, 0.0] : $parent;
            $matrix = null === $fragment->transform ? $parent : \Symfony\Component\HtmlRenderer\Vector\Geometry::multiply($parent, $fragment->transform);
            if (null === $fragment->pseudoElement && $fragment->node instanceof \Dom\Element && (!isset($principalPaths[$fragment->node]) || $principalPaths[$fragment->node] === $pathKey)) {
                $principalPaths[$fragment->node] = $pathKey;
                $anchors[$fragment->node] = $this->transformedBounds($fragment->bounds, $matrix);
                $owners[$fragment->node] = $owner;
            }
            if ('static' !== ($fragment->style['position'] ?? 'static') || Containment::fixed($fragment->style)) {
                $containing = $fragment->scroll->port ?? $fragment->getPaddingBox();
                $initial = false;
            }
            if (Containment::fixed($fragment->style)) {
                $fixedContaining = $containing;
            }
            foreach ($fragment->children as $index => $child) {
                $collect($child, $matrix, $layers, [...$path, $index], $owner, $containing, $fixedContaining, $initial);
            }
        };
        $collect($root, [1.0, 0.0, 0.0, 1.0, 0.0, 0.0], $layers);
        $sources = $this->anchorSources;
        $replace = static function (Fragment $fragment, array $path, Fragment $replacement) use (&$replace, $sources): Fragment {
            if (!$path) {
                return $replacement;
            }
            $index = array_shift($path);
            $children = $fragment->children;
            $children[$index] = $replace($children[$index], $path, $replacement);

            $result = new Fragment($fragment->node, $fragment->bounds, $fragment->style, $fragment->text, $children, $fragment->image, $fragment->transform, $fragment->backgrounds, $fragment->run, $fragment->pseudoElement, $fragment->topLayer, $fragment->scroll, $fragment->borderImage, $fragment->anchor, $fragment->content, $fragment->surfaceBackground, $fragment->outline, $fragment->shadows, $fragment->fieldset, $fragment->clip, $fragment->mask, $fragment->paintOrder);
            if (isset($sources[$fragment])) {
                $sources[$result] = $sources[$fragment];
            }

            return $result;
        };
        $states = [];
        $ready = function (array $pending, array $states, array $layers) use ($owners): bool {
            $visited = [];
            $stack = array_map(static fn (string $key): array => [$key, false], $pending);
            while ($stack) {
                [$key, $done] = array_pop($stack);
                if ($done) {
                    $visited[$key] = 2;
                    continue;
                }
                if (2 === ($states[$key] ?? 0) || 2 === ($visited[$key] ?? 0) || !isset($layers[$key])) {
                    continue;
                }
                if (1 === ($states[$key] ?? 0) || 1 === ($visited[$key] ?? 0)) {
                    return false;
                }
                $visited[$key] = 1;
                $stack[] = [$key, true];
                foreach ($this->anchorOwners($layers[$key], $owners) as $dependency) {
                    $stack[] = [$dependency, false];
                }
            }

            return true;
        };
        $place = function (string $key, Fragment &$root, array &$states, array &$layers) use (&$place, $anchors, $owners, $principalPaths, $collect, $replace, $ready, $initialOverflowHeight): bool {
            if (isset($states[$key])) {
                return 2 === $states[$key];
            }
            $states[$key] = 1;
            if (!isset($layers[$key])) {
                return true;
            }
            $layer = $layers[$key];
            foreach ($this->anchorOwners($layer, $owners) as $before) {
                if (!$place($before, $root, $states, $layers)) {
                    return false;
                }
            }
            if (!isset($layers[$key])) {
                return true;
            }
            $layer = $layers[$key];
            $fragment = $root;
            foreach ($layer['path'] as $index) {
                $fragment = $fragment->children[$index];
            }
            $fixed = null !== $fragment->topLayer || 'fixed' === ($fragment->style['position'] ?? 'static');
            $overflowHeight = ($fixed ? null === $layer['fixed-containing'] : $layer['initial-containing']) ? $initialOverflowHeight : $this->viewportHeight;
            if (null !== $layer['source']) {
                $resolved = $this->resolveAnchorLayout($fragment, $layer, $anchors);
                if ($resolved !== $fragment) {
                    $fragment = $resolved;
                    $root = $replace($root, $layer['path'], $fragment);
                    // Resizing can change fragment paths; stable box identities retain dependency state.
                    $layers = [];
                    $anchors->removeAll($anchors);
                    $owners->removeAll($owners);
                    $principalPaths->removeAll($principalPaths);
                    $collect($root, [1.0, 0.0, 0.0, 1.0, 0.0, 0.0], $layers);
                    $layer = $layers[$key];
                }
            }
            $position = $this->anchorPosition($fragment, $layer['source'][0] ?? null, $anchors, $overflowHeight);
            if (null !== $position) {
                $fits = fn (Fragment $part, array $at): bool => $at[0] >= 0 && $at[1] >= 0 && $at[0] + $part->bounds->width <= $this->viewportWidth && $at[1] + $part->bounds->height <= $this->viewportHeight;
                $source = $layer['source'][0] ?? null;
                if (null !== $source && !$fits($fragment, $position)) {
                    $tries = $source->positionTries;
                    $order = \Symfony\Component\HtmlRenderer\Css\Anchor::order($source->style['position-try-order'] ?? '')[0] ?? \Symfony\Component\HtmlRenderer\Css\Anchor::order($source->style['position-try'] ?? '')[0] ?? 'normal';
                    if ('normal' !== $order) {
                        $axis = 'most-width' === $order ? 0 : 1;
                        $ranked = [];
                        foreach ($tries as $try) {
                            $candidate = $this->anchorTry($source, $try[0], $try[1]);
                            $room = [0.0, 0.0];
                            if (null !== $candidate->anchor && isset($anchors[$candidate->anchor])) {
                                $area = \Symfony\Component\HtmlRenderer\Css\PositionArea::parse($candidate->style['position-area'] ?? 'none', $candidate->style['direction'] ?? 'ltr', $candidate->style['writing-mode'] ?? 'horizontal-tb');
                                $room = AnchorGeometry::room($anchors[$candidate->anchor], $this->viewportWidth, $this->viewportHeight, $area, $this->anchorEdges($candidate, $candidate->anchor, $anchors), fn (float $value, bool $vertical): float => $this->layoutMetrics?->constrainLength($value / 2, 'anchor-center-offset', $vertical) ?? $value / 2);
                            }
                            $ranked[] = [$try, $room[$axis]];
                        }
                        usort($ranked, static fn (array $first, array $second): int => $second[1] <=> $first[1]);
                        $tries = array_column($ranked, 0);
                    }
                    foreach ($tries as [$override, $tactics]) {
                        $candidate = $this->anchorTry($source, $override, $tactics);
                        $candidateLayer = $layer;
                        $candidateLayer['source'] = [$candidate, $layer['source'][1]];
                        $candidateLayer['anchor'] = $candidate->anchor;
                        $dependencies = $this->anchorOwners($candidateLayer, $owners);
                        if (!$ready($dependencies, $states, $layers)) {
                            continue;
                        }
                        foreach ($dependencies as $dependency) {
                            if (!$place($dependency, $root, $states, $layers)) {
                                continue 2;
                            }
                        }
                        $layer = $layers[$key];
                        $resolved = $this->resolveAnchorLayout($fragment, $candidateLayer, $anchors, true);
                        $at = $this->anchorPosition($resolved, $candidate, $anchors, $overflowHeight, true);
                        if (null === $at || !$fits($resolved, $at)) {
                            continue;
                        }
                        $fragment = $resolved;
                        $position = $at;
                        $root = $replace($root, $layer['path'], $fragment);
                        $layers = [];
                        $anchors->removeAll($anchors);
                        $owners->removeAll($owners);
                        $principalPaths->removeAll($principalPaths);
                        $collect($root, [1.0, 0.0, 0.0, 1.0, 0.0, 0.0], $layers);
                        $layer = $layers[$key];
                        break;
                    }
                }
                $position = [max(0.0, min($position[0], $this->viewportWidth - $fragment->bounds->width)), max(0.0, min($position[1], $overflowHeight - $fragment->bounds->height))];
            } elseif ('picker' === $fragment->pseudoElement && null !== $fragment->node && isset($anchors[$fragment->node])) {
                $anchor = $anchors[$fragment->node];
                $x = max(0.0, min($anchor->x, $this->viewportWidth - $fragment->bounds->width));
                $below = $anchor->y + $anchor->height;
                $position = [$x, $below + $fragment->bounds->height <= $this->viewportHeight ? $below : max(0.0, $anchor->y - $fragment->bounds->height)];
            }
            if (null !== $position) {
                $fragment = $this->translate($fragment, $position[0] - $fragment->bounds->x, $position[1] - $fragment->bounds->y);
                $root = $replace($root, $layer['path'], $fragment);
                // Translation preserves paths: only this subtree's principal geometry can have changed.
                $collect($fragment, $layer['matrix'], $layers, $layer['path'], $layer['parent'], $layer['containing'], $layer['fixed-containing'], $layer['initial-containing']);
            }
            $states[$key] = 2;

            return true;
        };
        foreach (array_keys($layers) as $key) {
            $place((string) $key, $root, $states, $layers);
        }

        return $root;
    }

    private function anchorLength(float $value, bool $vertical): string
    {
        if ($this->allowUnitlessLengths && null !== $this->layoutMetrics) {
            $domain = $this->layoutMetrics->resolveUnit(1.0, '', $vertical, 1.0);
            if (is_finite($domain) && $domain > 0.0 && 1.0 !== $domain) {
                $value /= $domain;
            }
        }

        return 'calc('.\sprintf('%.17H', $value).')';
    }

    private function anchorOwners(array $layer, \SplObjectStorage $owners): array
    {
        $anchor = $layer['anchor'];
        $dependencies = [$layer['parent'], null !== $anchor && isset($owners[$anchor]) ? $owners[$anchor] : null];
        $source = $layer['source'][0] ?? null;
        foreach (\Symfony\Component\HtmlRenderer\Css\Anchor::references($source->style ?? []) as $name) {
            $node = $source->anchorReferences[$name] ?? null;
            if (null !== $node && isset($owners[$node])) {
                $dependencies[] = $owners[$node];
            }
        }

        return array_values(array_unique(array_filter($dependencies, static fn (?string $key): bool => null !== $key)));
    }

    private function anchorEdges(?Box $source, \Dom\Element $anchor, \SplObjectStorage $anchors): array
    {
        $edges = [];
        foreach (['top', 'right', 'bottom', 'left'] as $side) {
            if (null !== $parsed = \Symfony\Component\HtmlRenderer\Css\Anchor::edge($source?->style[$side] ?? '')) {
                $node = null === $parsed[0] ? $anchor : ($source->anchorReferences[$parsed[0]] ?? null);
                if (null !== $node && isset($anchors[$node])) {
                    $edges[$side] = [$anchors[$node], $parsed[1]];
                }
            }
        }

        return $edges;
    }

    private function anchorTry(Box $source, array $override, array $tactics): Box
    {
        $style = \Symfony\Component\HtmlRenderer\Css\Anchor::applyFallback($source->style, $override);
        $style['position-try-fallbacks'] = $tactics ? implode(' ', $tactics) : 'none';
        $name = trim($style['position-anchor'] ?? '');
        $anchor = str_starts_with($name, '--') ? ($source->anchorReferences[$name] ?? null) : $source->anchor;

        return $this->copiedBox($source, new Box($source->node, $source->display, $style, $source->children, $source->text, $source->image, $source->selection, $source->pseudoElement, $source->topLayer, $source->borderImage, $anchor, $source->replacedContent, $source->anchorReferences));
    }

    private function anchorPosition(Fragment $fragment, ?Box $source, \SplObjectStorage $anchors, float $overflowHeight, bool $tryFallback = false): ?array
    {
        if (null === $fragment->anchor || !isset($anchors[$fragment->anchor])) {
            return null;
        }
        $area = \Symfony\Component\HtmlRenderer\Css\PositionArea::parse($fragment->style['position-area'] ?? 'none', $fragment->style['direction'] ?? 'ltr', $fragment->style['writing-mode'] ?? 'horizontal-tb');
        $flips = [];
        foreach ($tryFallback ? Selector::splitTopLevel($fragment->style['position-try-fallbacks'] ?? \Symfony\Component\HtmlRenderer\Css\Anchor::order($fragment->style['position-try'] ?? '')[1]) : [] as $fallback) {
            if (null !== $parsed = \Symfony\Component\HtmlRenderer\Css\Anchor::fallback($fallback)) {
                if (null === $parsed[0] && null === $parsed[2]) {
                    array_push($flips, ...$parsed[1]);
                }
            }
        }
        $edges = $this->anchorEdges($source, $fragment->anchor, $anchors);
        $center = ['anchor-center' === ($fragment->style['justify-self'] ?? ''), 'anchor-center' === ($fragment->style['align-self'] ?? '')];

        return AnchorGeometry::nextTo($anchors[$fragment->anchor], $fragment->bounds->width, $fragment->bounds->height, $this->viewportWidth, $tryFallback ? $this->viewportHeight : $overflowHeight, $area, $edges, $flips, $center, [$fragment->bounds->x, $fragment->bounds->y], fn (float $value, bool $vertical): float => $this->layoutMetrics?->constrainLength($value / 2, 'anchor-center-offset', $vertical) ?? $value / 2);
    }

    private function resolveAnchorLayout(Fragment $fragment, array $layer, \SplObjectStorage $anchors, bool $force = false): Fragment
    {
        [$box, $inherited] = $layer['source'];
        $style = $box->style;
        $resizeForArea = false;
        $reference = null !== $box->topLayer || 'fixed' === ($style['position'] ?? '') ? ($layer['fixed-containing'] ?? new Rect(0, 0, $this->viewportWidth, $this->viewportHeight)) : $layer['containing'];
        $lookup = static function (?string $name) use ($box, $anchors): ?Rect {
            $node = null === $name ? $box->anchor : ($box->anchorReferences[$name] ?? null);

            return null !== $node && isset($anchors[$node]) ? $anchors[$node] : null;
        };
        foreach (['width', 'height', 'min-width', 'max-width', 'min-height', 'max-height'] as $property) {
            $value = trim($style[$property] ?? '');
            if (null === $parsed = \Symfony\Component\HtmlRenderer\Css\Anchor::sizeFunction($value, str_ends_with($property, 'height'))) {
                continue;
            }
            [$name, $dimension, $start, $end, $fallback] = $parsed;
            $anchor = $lookup($name);
            $replacement = null !== $anchor ? $this->anchorLength($anchor->$dimension, str_ends_with($property, 'height')) : $fallback;
            $style[$property] = null === $replacement ? 'auto' : substr($value, 0, $start).$replacement.substr($value, $end + 1);
        }
        foreach (['top', 'right', 'bottom', 'left'] as $property) {
            if (null === $parsed = \Symfony\Component\HtmlRenderer\Css\Anchor::edge($style[$property] ?? '')) {
                continue;
            }
            [$name, $edge] = $parsed;
            if (null === $anchor = $lookup($name)) {
                $style[$property] = 'auto';
                continue;
            }
            $coordinate = match ($edge) {
                'left' => $anchor->x,
                'right' => $anchor->x + $anchor->width,
                'top' => $anchor->y,
                'bottom' => $anchor->y + $anchor->height,
                default => \in_array($property, ['left', 'right'], true) ? $anchor->x + $anchor->width / 2 : $anchor->y + $anchor->height / 2,
            };
            $offset = match ($property) {
                'left' => $coordinate - $reference->x,
                'right' => $reference->x + $reference->width - $coordinate,
                'top' => $coordinate - $reference->y,
                default => $reference->y + $reference->height - $coordinate,
            };
            $style[$property] = $this->anchorLength($offset, \in_array($property, ['top', 'bottom'], true));
        }
        if (null !== $anchor = $lookup(null)) {
            if (null !== $area = \Symfony\Component\HtmlRenderer\Css\PositionArea::parse($style['position-area'] ?? 'none', $style['direction'] ?? 'ltr', $style['writing-mode'] ?? 'horizontal-tb')) {
                $reference = AnchorGeometry::area($anchor, $reference, $area);
                $resizeForArea = \in_array($style['width'] ?? 'auto', ['auto', 'min-content', 'max-content', 'fit-content'], true) || \in_array($style['height'] ?? 'auto', ['auto', 'min-content', 'max-content', 'fit-content'], true);
                foreach (['width', 'height', 'min-width', 'max-width', 'min-height', 'max-height'] as $property) {
                    $resizeForArea = $resizeForArea || str_contains($style[$property] ?? '', '%');
                }
                foreach (['left', 'right', 'top', 'bottom'] as $property) {
                    if (isset($style[$property])) {
                        $style[$property] = 'auto';
                    }
                }
            }
        }
        if (!$force && !$resizeForArea && $style === $box->style) {
            return $fragment;
        }
        $box = $this->copiedBox($box, new Box($box->node, $box->display, $style, $box->children, $box->text, $box->image, $box->selection, $box->pseudoElement, $box->topLayer, $box->borderImage, $box->anchor, $box->replacedContent, $box->anchorReferences, $box->positionTries, $box->tableSpans));
        $placeholder = new Fragment($box->node, $fragment->bounds);
        $this->positionedBoxes[$placeholder] = [$box, $inherited];

        try {
            $result = $this->position($placeholder, $layer['containing'], null, $layer['matrix'], $layer['fixed-containing'], $reference);
        } finally {
            unset($this->positionedBoxes[$placeholder]);
        }
        $this->anchorSources[$result] = $layer['source'];

        return $result;
    }

    private function union(Rect $first, Rect $second): Rect
    {
        $x = min($first->x, $second->x);
        $y = min($first->y, $second->y);

        return new Rect($x, $y, max($first->x + $first->width, $second->x + $second->width) - $x, max($first->y + $first->height, $second->y + $second->height) - $y);
    }

    private function caretAffinity(array $fragments): array
    {
        $claimed = false;
        for ($index = \count($fragments) - 1; $index >= 0; --$index) {
            $fragment = $fragments[$index];
            $run = $fragment->run;
            $selection = $run?->selection;
            if (null === $selection || !$selection->caretVisible || $selection->focus < $run->start || $selection->focus > $run->end) {
                continue;
            }
            if (!$claimed) {
                $claimed = true;
                continue;
            }
            $selection = new TextSelection($selection->anchor, $selection->focus, false, $selection->foreground, $selection->background);
            $fragments[$index] = new Fragment($fragment->node, $fragment->bounds, $fragment->style, $fragment->text, $fragment->children, $fragment->image, $fragment->transform, $fragment->backgrounds, new TextRun($run->start, $run->end, $selection, $run->sourceOffsets, $run->caretPositions), $fragment->pseudoElement, $fragment->topLayer, $fragment->scroll, $fragment->borderImage, $fragment->anchor, $fragment->content, $fragment->surfaceBackground, $fragment->outline, $fragment->shadows, $fragment->fieldset, $fragment->clip, $fragment->mask, $fragment->paintOrder);
        }

        return $fragments;
    }

    private function overflowBounds(Fragment $fragment, bool $localFixed = false): ?Rect
    {
        if (null !== $fragment->topLayer || !$localFixed && 'fixed' === ($fragment->style['position'] ?? 'static')) {
            return null;
        }
        $overflows = $this->placements?->overflows[$fragment] ?? null;
        if (null !== $overflows) {
            if (\array_key_exists((int) $localFixed, $overflows)) {
                return $overflows[(int) $localFixed];
            }
            $overflows[(int) $localFixed] = $this->fragmentOverflow($fragment, $localFixed);
            $this->placements->overflows[$fragment] = $overflows;

            return $overflows[(int) $localFixed];
        }

        return $this->fragmentOverflow($fragment, $localFixed);
    }

    private function fragmentOverflow(Fragment $fragment, bool $localFixed): Rect
    {
        $bounds = $fragment->bounds;
        if (null !== $fragment->run && null !== $caret = CaretGeometry::bounds($fragment, $this->textMeasurer, $this->layoutMetrics)) {
            $bounds = $this->union($bounds, $caret);
        }
        $clipX = \in_array($fragment->style['overflow-x'] ?? $fragment->style['overflow'] ?? 'visible', ['auto', 'scroll', 'hidden', 'clip'], true);
        $clipY = \in_array($fragment->style['overflow-y'] ?? $fragment->style['overflow'] ?? 'visible', ['auto', 'scroll', 'hidden', 'clip'], true);
        foreach ($clipX && $clipY ? [] : $fragment->children as $child) {
            if (null !== $childBounds = $this->overflowBounds($child, $localFixed || Containment::fixed($fragment->style))) {
                $childBounds = new Rect($clipX ? $fragment->bounds->x : $childBounds->x, $clipY ? $fragment->bounds->y : $childBounds->y, $clipX ? $fragment->bounds->width : $childBounds->width, $clipY ? $fragment->bounds->height : $childBounds->height);
                $bounds = $this->union($bounds, $childBounds);
            }
        }
        if (null !== $matrix = $fragment->transform) {
            $bounds = $this->union($bounds, $this->transformedBounds($bounds, $matrix));
        }

        return $bounds;
    }

    private function scrollTranslate(Fragment $fragment, float $x, float $y, bool $localFixed = false): Fragment
    {
        if (null !== $fragment->topLayer || !$localFixed && 'fixed' === ($fragment->style['position'] ?? 'static')) {
            return $fragment;
        }
        $bounds = $fragment->bounds;
        $childrenFixed = $fragment->children && ($localFixed || Containment::fixed($fragment->style));

        $result = new Fragment($fragment->node, new Rect($bounds->x + $x, $bounds->y + $y, $bounds->width, $bounds->height), $fragment->style, $fragment->text, array_map(fn (Fragment $child): Fragment => $this->scrollTranslate($child, $x, $y, $childrenFixed), $fragment->children), $fragment->image, null === $fragment->transform ? null : Transform::moved($fragment->transform, $x, $y), $fragment->backgrounds, $fragment->run, $fragment->pseudoElement, $fragment->topLayer, $fragment->scroll?->moved($x, $y), $fragment->borderImage, $fragment->anchor, $fragment->content, $fragment->surfaceBackground, $fragment->outline, $fragment->shadows, $fragment->fieldset, $fragment->clip, $fragment->mask, $fragment->paintOrder);
        if (isset($this->anchorSources[$fragment])) {
            $this->anchorSources[$result] = $this->anchorSources[$fragment];
        }

        return $result;
    }

    private function marginFormattingRoot(Box $box, array $style, FontStyle $font, float $width): bool
    {
        return $box === $this->rootBox || !\in_array($box->display, ['block', 'list-item'], true) || $this->floatFormattingRoot($box, $style, $font, $width);
    }

    private function floatFormattingRoot(Box $box, array $style, FontStyle $font, float $width): bool
    {
        return \in_array($box->display, ['flow-root', 'inline-block', 'flex', 'inline-flex', 'grid', 'inline-grid', 'table', 'inline-table', 'table-cell', 'table-caption'], true)
            || \in_array($style['position'] ?? 'static', ['absolute', 'fixed'], true) || null !== $box->topLayer
            || 'none' !== ($style['float'] ?? 'none') || Containment::layout($style)
            || \in_array($style['overflow-x'] ?? $style['overflow'] ?? 'visible', ['hidden', 'scroll', 'auto'], true)
            || \in_array($style['overflow-y'] ?? $style['overflow'] ?? 'visible', ['hidden', 'scroll', 'auto'], true)
            || (isset($style['columns']) || isset($style['column-count']) || isset($style['column-width'])) && null !== $this->columnSpecification($style, $width, $font);
    }

    private function marginWhitespace(Box $box): bool
    {
        return 'inline' === $box->display && ($box->node instanceof \Dom\Text || null === $box->node) && null !== $box->text && '' === trim($box->text) && !\in_array($box->style['white-space'] ?? 'normal', ['pre', 'pre-wrap', 'break-spaces'], true);
    }

    /**
     * The two-bit side prefixes belong only to one parent computation in collapsedMargins().
     *
     * @param array{cursor: int, sides: int, first: array<int, int>, unsafe?: bool}|null $prefix
     */
    private function marginClearance(Box $parent, Box $child, float $width, FontStyle $font, ?string $clear = null, ?array &$prefix = null): bool
    {
        $clear ??= $child->style['clear'] ?? 'none';
        if ('none' === $clear) {
            return false;
        }
        $wanted = match ($clear) {
            'left' => 1, 'right' => 2, 'both' => 3, default => 0,
        };
        if (!$parent->children || array_is_list($parent->children) && $parent->children[0] === $child) {
            return false;
        }
        if (null === $prefix) {
            $prefix = ['cursor' => 0, 'sides' => 0, 'first' => []];
            if (!array_is_list($parent->children)) {
                $prefix['unsafe'] = true;
            } else {
                foreach ($parent->children as $index => $before) {
                    if (null !== \ReflectionReference::fromArrayElement($parent->children, $index)) {
                        $prefix['unsafe'] = true;
                        break;
                    }
                }
            }
        }
        if ($prefix['unsafe'] ?? false) {
            foreach ($parent->children as $before) {
                if ($before === $child) {
                    break;
                }
                $side = $before->style['float'] ?? 'none';
                if ('none' !== $before->display && null === $before->topLayer && !\in_array($before->style['position'] ?? 'static', ['absolute', 'fixed'], true) && \in_array($side, ['left', 'right'], true) && ('both' === $clear || $clear === $side)) {
                    return true;
                }
            }

            return false;
        }
        $identity = spl_object_id($child);
        if (isset($prefix['first'][$identity])) {
            return 0 !== ($prefix['first'][$identity] & $wanted);
        }
        $inputs = [...self::FONT_INPUTS, 'float', 'position', 'overflow', 'overflow-x', 'overflow-y', 'contain', 'container', 'container-type', 'content-visibility', 'display', 'columns', 'column-count', 'column-width'];
        for (; $prefix['cursor'] < \count($parent->children); ++$prefix['cursor']) {
            $before = $parent->children[$prefix['cursor']];
            $prefix['first'][spl_object_id($before)] ??= $prefix['sides'];
            if ($before === $child) {
                return 0 !== ($prefix['first'][$identity] & $wanted);
            }
            $pending = [[$before, $font]];
            while ($pending) {
                [$before, $parentFont] = array_pop($pending);
                foreach ($inputs as $property) {
                    $value = $before->style[$property] ?? null;
                    if (\array_key_exists($property, $before->style) && null !== \ReflectionReference::fromArrayElement($before->style, $property) || null !== $value && !\is_scalar($value)) {
                        $prefix['unsafe'] = true;

                        return $this->marginClearance($parent, $child, $width, $font, $clear, $prefix);
                    }
                }
                if ('none' === $before->display || null !== $before->topLayer || \in_array($before->style['position'] ?? 'static', ['absolute', 'fixed'], true)) {
                    continue;
                }
                $side = $before->style['float'] ?? 'none';
                if (\in_array($side, ['left', 'right'], true)) {
                    $prefix['sides'] |= 'left' === $side ? 1 : 2;
                    continue;
                }
                if (!$before->children) {
                    continue;
                }
                foreach ($before->children as $index => $descendant) {
                    if (null !== \ReflectionReference::fromArrayElement($before->children, $index)) {
                        $prefix['unsafe'] = true;

                        return $this->marginClearance($parent, $child, $width, $font, $clear, $prefix);
                    }
                }
                $beforeFont = $this->font($before->style, ['font-family' => $parentFont->family, 'font-size' => \sprintf('%.17Hpx', $parentFont->size), 'line-height' => \sprintf('%.17Hpx', $parentFont->lineHeight), 'font-weight' => \sprintf('%.17H', $parentFont->weight), 'direction' => $parentFont->direction, 'font-style' => $parentFont->style, 'font-variant-caps' => $parentFont->variantCaps, 'font-variant-numeric' => $parentFont->variantNumeric, 'font-variant-position' => $parentFont->variantPosition, 'letter-spacing' => \sprintf('%.17Hpx', $parentFont->letterSpacing), 'word-spacing' => \sprintf('%.17Hpx', $parentFont->wordSpacing)]);
                if (!$this->floatFormattingRoot($before, $before->style, $beforeFont, $width)) {
                    for ($index = \count($before->children) - 1; $index >= 0; --$index) {
                        $pending[] = [$before->children[$index], $beforeFont];
                    }
                }
            }
            if (0 !== ($prefix['sides'] & $wanted)) {
                ++$prefix['cursor'];

                return true;
            }
        }

        return 0 !== ($prefix['sides'] & $wanted);
    }

    private function collapsedMargins(Box $box, float $availableWidth, FontStyle $font, int $depth = 0, bool $independent = false, ?float $forcedWidth = null): array
    {
        $fontKey = $this->fontKey($font);
        $key = null === $fontKey ? null : serialize([pack('d', $availableWidth), $fontKey, $independent, null === $forcedWidth ? null : pack('d', $forcedWidth)]);
        $cached = null === $key ? [] : ($this->marginCache[$box] ?? []);
        if (null !== $key && isset($cached[$key])) {
            return $cached[$key];
        }
        $style = $box->style;
        $margin = $this->edges($style, 'margin', $availableWidth, $font);
        $top = MarginStrut::from($margin[0]);
        $bottom = MarginStrut::from($margin[2]);
        $info = ['margin' => $margin, 'top' => $top, 'bottom' => $bottom, 'through' => false, 'first' => [], 'last' => [], 'clearance-first' => [], 'clearance-bottom' => $bottom];
        if ($independent || $depth >= 64 || $this->marginFormattingRoot($box, $style, $font, $availableWidth)) {
            return $info;
        }
        $padding = $this->padding($box, $style, $availableWidth, $font);
        $border = $this->borders($style, $availableWidth, $font);
        $horizontal = $padding[1] + $padding[3] + $border[1] + $border[3];
        $specified = $this->length($style['width'] ?? 'auto', $availableWidth, $font, 'width');
        $outerWidth = $forcedWidth ?? (null === $specified ? max(0.0, $availableWidth - $margin[1] - $margin[3]) : max(0.0, $specified + ('border-box' === ($style['box-sizing'] ?? '') ? 0.0 : $horizontal)));
        if (null === $forcedWidth && null !== $intrinsic = $this->intrinsicKeywordWidth($box, $font, $style['width'] ?? 'auto', max(0.0, $availableWidth - $margin[1] - $margin[3] - $horizontal), $availableWidth, $horizontal)) {
            $outerWidth = $intrinsic + $horizontal;
        }
        $width = max(0.0, $this->constrain($outerWidth, $style, 'width', $availableWidth, $font, $horizontal) - $horizontal);
        $inFlow = array_values(array_filter($box->children, fn (Box $child): bool => 'none' !== $child->display && !$this->marginWhitespace($child) && null === $child->topLayer && 'none' === ($child->style['float'] ?? 'none') && !\in_array($child->style['position'] ?? 'static', ['absolute', 'fixed'], true)));
        $ownText = $box->text ?? ($box->node instanceof \Dom\Text ? $box->node->textContent : '');
        $hasText = null !== $box->replacedContent || null !== $box->image || '' !== trim($ownText) || \in_array($style['white-space'] ?? 'normal', ['pre', 'pre-wrap', 'break-spaces'], true) && '' !== $ownText;
        $minHeight = $this->length($style['min-height'] ?? '0', 0.0, $font, 'min-height', true) ?? 0.0;
        $height = $this->length($style['height'] ?? 'auto', 0.0, $font, 'height', true);
        $empty = !$hasText && (null === $height || 0.0 === $height) && 0.0 === $minHeight && 0.0 === $padding[0] + $padding[2] + $border[0] + $border[2];
        $children = [];
        foreach ($inFlow as $child) {
            if (!\in_array($child->display, ['block', 'flow-root', 'list-item', 'flex', 'grid', 'table'], true)) {
                $empty = false;
                $children[] = null;
                continue;
            }
            $childInfo = $this->collapsedMargins($child, $width, $this->font($child->style, ['font-family' => $font->family, 'font-size' => $font->size.'px', 'line-height' => $font->lineHeight.'px', 'font-weight' => (string) $font->weight, 'direction' => $font->direction, 'font-style' => $font->style, 'font-variant-caps' => $font->variantCaps, 'font-variant-numeric' => $font->variantNumeric, 'font-variant-position' => $font->variantPosition, 'letter-spacing' => $font->letterSpacing.'px', 'word-spacing' => $font->wordSpacing.'px']), $depth + 1);
            $children[] = $childInfo;
            $empty = $empty && $childInfo['through'];
        }
        if (!$hasText && 0.0 === $padding[0] + $border[0]) {
            $clearancePrefix = null;
            foreach ($inFlow as $index => $child) {
                if (null === $children[$index]) {
                    break;
                }
                if ('none' !== ($child->style['clear'] ?? 'none') && $this->marginClearance($box, $child, $width, $font, null, $clearancePrefix)) {
                    $info['clearance-first'][] = $child;
                    $empty = false;
                    break;
                }
                $clear = $child->style['clear'] ?? 'none';
                foreach (match ($clear) {
                    'left' => ['left'], 'right' => ['right'], 'both' => ['left', 'right'], default => [],
                } as $side) {
                    $info['leading-clearance'][$side] ??= $top;
                }
                $profile = null;
                // Insertion order follows the first clearing boxes, so the earliest
                // matching side determines which leading margins remain collapsible.
                foreach ($children[$index]['leading-clearance'] ?? [] as $side => $candidate) {
                    if ($this->marginClearance($box, $child, $width, $font, $side, $clearancePrefix)) {
                        $profile = $candidate;
                        break;
                    }
                    $info['leading-clearance'][$side] ??= $top->merge($candidate);
                }
                $top = $top->merge($profile ?? $children[$index]['top']);
                $info['first'][] = $child;
                if (null !== $profile) {
                    $empty = false;
                    break;
                }
                if (!$children[$index]['through']) {
                    break;
                }
            }
        }
        if (!$hasText && null === $height && 0.0 === $minHeight && 0.0 === $padding[2] + $border[2]) {
            for ($index = \count($inFlow) - 1; $index >= 0; --$index) {
                if (null === $children[$index]) {
                    break;
                }
                $bottom = $bottom->merge($children[$index]['bottom']);
                $info['last'][] = $inFlow[$index];
                if (!$children[$index]['through']) {
                    break;
                }
            }
        }
        $info['clearance-bottom'] = $bottom;
        if ($empty) {
            $top = $bottom = $top->merge($bottom);
        }
        $info['through'] = $empty;
        $info['top'] = $top;
        $info['bottom'] = $bottom;
        $info['margin'][0] = $top->value();
        $info['margin'][2] = $bottom->value();
        if (null !== $key) {
            $cached[$key] = $info;
            $this->marginCache[$box] = $cached;
        }

        return $info;
    }

    private function containedSize(array $style, bool $vertical, float $base, FontStyle $font): ?float
    {
        if (!Containment::axes($style)[$vertical ? 1 : 0]) {
            return null;
        }
        $size = Containment::intrinsicSize($style)[$vertical ? 1 : 0];

        return null === $size ? 0.0 : max(0.0, $this->length($size, $base, $font, $vertical ? 'contain-intrinsic-height' : 'contain-intrinsic-width', $vertical) ?? 0.0);
    }

    private function columnSpecification(array $style, float $width, FontStyle $font): ?array
    {
        $count = $style['column-count'] ?? 'auto';
        $columnWidth = $style['column-width'] ?? 'auto';
        foreach (\Symfony\Component\HtmlRenderer\Css\ValueTokenizer::split($style['columns'] ?? '') as $part) {
            if (ctype_digit($part)) {
                $count = $style['column-count'] ?? $part;
            } elseif ('auto' !== $part) {
                $columnWidth = $style['column-width'] ?? $part;
            }
        }
        $count = ctype_digit((string) $count) && (int) $count > 0 ? min(100, (int) $count) : null;
        $columnWidth = $this->length($columnWidth, $width, $font, 'column-width');
        $columnWidth = null !== $columnWidth && $columnWidth > 0 ? $columnWidth : null;
        if (null === $count && null === $columnWidth) {
            return null;
        }
        $gap = $style['column-gap'] ?? 'normal';
        $gap = 'normal' === $gap ? $font->size : ($this->length($gap, $width, $font, 'column-gap') ?? 0.0);
        [$count, $columnWidth] = ColumnGeometry::resolve($width, $count, $columnWidth, max(0.0, $gap));
        $columnWidth = $this->layoutMetrics?->constrainLength($columnWidth, 'column-width', false) ?? $columnWidth;

        return [$count, max(0.0, $columnWidth), max(0.0, $gap)];
    }

    private function columns(array $boxes, float $x, float $y, float $width, float $height, array $style, FontStyle $font, float $verticalChrome, array $specification, float $gutterBlock = 0.0): array
    {
        [$count, $columnWidth, $gap] = $specification;
        $children = [];
        $offset = 0.0;
        foreach ($this->columnSegments($boxes) as [$spans, $segment]) {
            if ($spans) {
                $fragment = $this->place(new Box(null, 'flow-root', [], $segment), $x, $y + $offset, $width, $height, $style, $width);
                array_push($children, ...$fragment->children);
                $offset += $fragment->bounds->height;
                continue;
            }
            $fragment = $this->place(new Box(null, 'flow-root', [], $segment), 0.0, 0.0, $columnWidth, $height, $style, $columnWidth);
            $total = max($fragment->bounds->height, $this->columnFlowBottom($fragment) - $fragment->bounds->y);
            $breaks = [0.0, $total];
            $forced = $blocked = $forbidden = $areas = $clones = [];
            $this->columnBreaks($fragment, $breaks, $forced, $blocked, $forbidden, $areas, $clones);
            $flowBottom = array_reduce($fragment->children, fn (float $bottom, Fragment $child): float => max($bottom, $this->columnFlowBottom($child)), 0.0) - $fragment->bounds->y;
            $resume = function (float $at) use ($fragment, $total): float {
                $start = null;
                foreach ($fragment->children as $child) {
                    if (null !== $part = $this->columnContentStart($child, $at)) {
                        $start = null === $start ? $part : min($start, $part);
                    }
                }

                return $start ?? $total;
            };
            $extent = static function (float $from, float $to) use ($flowBottom, $clones): float {
                $extent = min($to, $flowBottom) - $from;
                foreach ($clones as [$top, $bottom, $before, $after]) {
                    if ($top < $from - 1e-9 && $bottom > $from + 1e-9) {
                        $extent += $before;
                    }
                    if ($top < $to - 1e-9 && $bottom > $to + 1e-9) {
                        $extent += $after;
                    }
                }

                return $extent;
            };
            $continuous = $this->columnBlankIntervals($areas, $blocked, $forbidden);
            $breaks = array_values(array_filter($breaks, static fn (float $at): bool => !array_any($forced, static fn (float|array $pair): bool => \is_array($pair) && $at >= min($pair) - 1e-9 && $at <= max($pair) + 1e-9) && !array_any($blocked, static fn (array $range): bool => $at > $range[0] + 1e-9 && $at < $range[1] - 1e-9) && !array_any($forbidden, static fn (float $point): bool => abs($point - $at) < 1e-9)));
            $fill = 'auto' === ($style['column-fill'] ?? 'balance') ? $this->length($style['height'] ?? $style['max-height'] ?? 'auto', $height, $font, 'height', true) : null;
            if (null !== $fill) {
                $fill = max(0.0, $fill - ('border-box' === ($style['box-sizing'] ?? '') ? $verticalChrome : $gutterBlock));
            }
            $balanced = 0.0;
            $parts = ColumnGeometry::partition($total, $count, $breaks, $forced, $fill, false, $continuous, $resume, $extent, $balanced);
            $limit = $this->length($style['height'] ?? $style['max-height'] ?? 'auto', $height, $font, 'height', true);
            if (null !== $limit) {
                $limit = max(0.0, $limit - ('border-box' === ($style['box-sizing'] ?? '') ? $verticalChrome : $gutterBlock));
            }
            if (null !== $limit && $limit > 0 && array_any($parts, static fn (array $part): bool => $extent(...$part) > $limit + 1e-9)) {
                $parts = ColumnGeometry::partition($total, $count, $breaks, $forced, $limit, true, $continuous, $resume, $extent);
                $fill = $limit;
            }
            $usedHeight = !$parts ? 0.0 : (null === $fill ? $balanced : max(array_map(static fn (array $part): float => $extent(...$part), $parts)));
            foreach ($parts as $column => [$from, $to]) {
                $physicalColumn = 'rtl' === ($style['direction'] ?? 'ltr') ? $count - 1 - $column : $column;
                $pieces = [];
                $shift = 0.0;
                foreach ($fragment->children as $child) {
                    if (null !== $piece = $this->columnFragment($child, $from, $to, $from + $usedHeight, $shift)) {
                        $pieces[] = $this->translate($piece, $x + $physicalColumn * ($columnWidth + $gap), $y + $offset - $from);
                        $shift += $this->columnClonedChrome($child, $from, true);
                    }
                }
                $children[] = new Fragment(null, new Rect($x + $physicalColumn * ($columnWidth + $gap), $y + $offset, $columnWidth, $usedHeight), ['display' => 'block'], null, $pieces);
            }
            if (\count($parts) > 1 && $gap > 0 && null !== $rule = $this->columnRule($style, $width, $font)) {
                [$ruleWidth, $ruleStyle, $ruleColor] = $rule;
                for ($column = 1; $column < \count($parts); ++$column) {
                    $edge = 'rtl' === ($style['direction'] ?? 'ltr') ? $count - $column : $column;
                    $ruleX = $x + $edge * $columnWidth + ($edge - .5) * $gap - $ruleWidth / 2;
                    $children[] = new Fragment(null, new Rect($ruleX, $y + $offset, $ruleWidth, $usedHeight), ['border-left-width' => $ruleWidth.'px', 'border-left-style' => $ruleStyle, 'border-left-color' => $ruleColor]);
                }
            }
            $offset += $usedHeight;
        }

        return [$children, $offset];
    }

    private function columnRule(array $style, float $width, FontStyle $font): ?array
    {
        $kind = $style['column-rule-style'] ?? 'none';
        $size = $style['column-rule-width'] ?? 'medium';
        $color = $style['column-rule-color'] ?? $style['color'] ?? 'black';
        $scheme = ColorScheme::used($style['color-scheme'] ?? 'normal', $this->preferredColorScheme);
        $alias = fn (string $value) => $this->colorAlias($value, $scheme);
        foreach (\Symfony\Component\HtmlRenderer\Css\ValueTokenizer::split($style['column-rule'] ?? '') as $part) {
            if (\in_array($part, ['none', 'hidden', 'solid', 'double', 'dashed', 'dotted', 'groove', 'ridge', 'inset', 'outset'], true)) {
                $kind = $style['column-rule-style'] ?? $part;
            } elseif (\in_array($part, ['thin', 'medium', 'thick'], true) || null !== $this->length($part, $width, $font, 'column-rule-width')) {
                $size = $style['column-rule-width'] ?? $part;
            } else {
                $color = $style['column-rule-color'] ?? $part;
            }
        }
        $size = $this->length(match ($size) {
            'thin' => '1px', 'medium' => '3px', 'thick' => '5px', default => $size,
        }, $width, $font, 'column-rule-width') ?? 0.0;
        if (\in_array($kind, ['none', 'hidden'], true) || $size <= 0) {
            return null;
        }
        $color = 'currentcolor' === strtolower($color) ? ($style['color'] ?? 'black') : $color;
        $resolved = ColorValue::parse($color, $scheme, $alias);

        return [$size, $kind, \is_array($resolved) ? ColorValue::stringify($resolved) : 'black'];
    }

    /**
     * @param list<Box> $boxes
     *
     * @return list<array{bool, list<Box>}>
     */
    private function columnSegments(array $boxes, int $depth = 0): array
    {
        $segments = [];
        $run = [];
        foreach ($boxes as $box) {
            $inner = null;
            if ('all' === ($box->style['column-span'] ?? 'none')) {
                $inner = [[true, [$box]]];
            } elseif ($depth < 8 && 'block' === $box->display && $box->children && 'static' === ($box->style['position'] ?? 'static') && !isset($box->style['height']) && !isset($box->style['width']) && !$this->floatFormattingRoot($box, $box->style, $this->font($box->style, []), 0.0)) {
                $nested = $this->columnSegments($box->children, $depth + 1);
                if (array_any($nested, static fn (array $part): bool => $part[0])) {
                    $pieces = array_keys(array_filter($nested, static fn (array $part): bool => !$part[0]));
                    $clone = 'clone' === strtolower($box->style['box-decoration-break'] ?? $box->style['-webkit-box-decoration-break'] ?? 'slice');
                    $inner = [];
                    foreach ($nested as $index => [$spans, $children]) {
                        if ($spans) {
                            $inner[] = [true, $children];
                            continue;
                        }
                        $style = $box->style;
                        foreach ([[$index !== $pieces[0], 'top'], [$index !== $pieces[\count($pieces) - 1], 'bottom']] as [$cut, $edge]) {
                            if ($cut) {
                                $style['margin-'.$edge] = '0';
                                if (!$clone) {
                                    $style['border-'.$edge.'-width'] = $style['padding-'.$edge] = '0';
                                }
                            }
                        }
                        $inner[] = [false, [$this->copiedBox($box, new Box($box->node, $box->display, $style, $children, $box->text, $box->image, $box->selection, $box->pseudoElement, $box->topLayer, $box->borderImage, $box->anchor, $box->replacedContent, $box->anchorReferences, $box->positionTries, $box->tableSpans))]];
                    }
                }
            }
            if (null === $inner) {
                $run[] = $box;
                continue;
            }
            if ($run) {
                $segments[] = [false, $run];
                $run = [];
            }
            array_push($segments, ...$inner);
        }
        if ($run) {
            $segments[] = [false, $run];
        }

        return $segments;
    }

    private function columnFlowBottom(Fragment $fragment, float $relative = 0.0): float
    {
        if (null !== $fragment->topLayer || isset($this->positionedBoxes[$fragment])) {
            return 0.0;
        }
        $relative += (float) ($fragment->style['-renderer-relative-y'] ?? 0.0);
        $bottom = $fragment->bounds->y + $fragment->bounds->height - $relative;
        if (null !== $fragment->image || null !== $fragment->content || null !== $fragment->scroll || \in_array($fragment->style['display'] ?? '', ['inline-block', 'inline-flex', 'inline-grid', 'flex', 'grid'], true)) {
            return $bottom;
        }
        foreach ($fragment->children as $child) {
            $bottom = max($bottom, $this->columnFlowBottom($child, $relative));
        }

        return $bottom;
    }

    /**
     * @param list<array{float, float}> $areas
     * @param list<array{float, float}> $blocked
     * @param list<float>               $forbidden
     *
     * @return list<array{float, float}>
     */
    private function columnBlankIntervals(array $areas, array $blocked, array $forbidden): array
    {
        if (!$areas) {
            return [];
        }
        $events = [];
        foreach ([$areas, $blocked] as $kind => $ranges) {
            foreach ($ranges as [$from, $to]) {
                if ($to > $from) {
                    $events[] = [$from, $kind, 1];
                    $events[] = [$to, $kind, -1];
                }
            }
        }
        usort($events, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $depth = [0, 0];
        $last = null;
        $intervals = [];
        foreach ($events as [$at, $kind, $change]) {
            if (null !== $last && $at > $last && $depth[0] > 0 && 0 === $depth[1]) {
                $index = \count($intervals) - 1;
                if ($index >= 0 && $intervals[$index][1] === $last) {
                    $intervals[$index][1] = $at;
                } else {
                    $intervals[] = [$last, $at];
                }
            }
            $depth[$kind] += $change;
            $last = $at;
        }

        // Keep orphan and widow restrictions authoritative at the ends of blank areas.
        sort($forbidden, \SORT_NUMERIC);
        $point = 0;
        $allowed = [];
        foreach ($intervals as [$from, $to]) {
            while (isset($forbidden[$point]) && $forbidden[$point] < $from - 1e-9) {
                ++$point;
            }
            if (!isset($forbidden[$point]) || $forbidden[$point] > $to + 1e-9) {
                $allowed[] = [$from, $to];
            }
        }

        return $allowed;
    }

    /**
     * @param list<float>                     $breaks
     * @param list<float|array{float, float}> $forced
     * @param list<array{float, float}>       $blocked
     * @param list<float>                     $forbidden
     * @param list<array{float, float}>       $areas
     */
    private function columnBreaks(Fragment $fragment, array &$breaks, array &$forced, array &$blocked, array &$forbidden, array &$areas, array &$clones, float $relative = 0.0): void
    {
        $parentRelative = $relative;
        $relative += (float) ($fragment->style['-renderer-relative-y'] ?? 0.0);
        $top = $fragment->bounds->y - $relative;
        $bottom = $top + $fragment->bounds->height;
        $breaks[] = $bottom;
        $style = $fragment->style;
        if ('auto' !== ($style['height'] ?? 'auto') && \in_array($style['display'] ?? '', ['block', 'flow-root', 'list-item'], true)) {
            $areas[] = [$top, $bottom];
        }
        if ('clone' === strtolower($style['box-decoration-break'] ?? $style['-webkit-box-decoration-break'] ?? 'slice') && \in_array($style['display'] ?? '', ['block', 'flow-root', 'list-item'], true)) {
            $clones[] = [$top, $bottom, (float) ($style['border-top-width'] ?? 0) + (float) ($style['padding-top'] ?? 0), (float) ($style['border-bottom-width'] ?? 0) + (float) ($style['padding-bottom'] ?? 0)];
        }
        if (null !== $fragment->text || null !== $fragment->image || null !== $fragment->content || null !== $fragment->scroll || \in_array($style['break-inside'] ?? 'auto', ['avoid', 'avoid-column'], true) || \in_array($style['display'] ?? '', ['inline-block', 'inline-flex', 'inline-grid', 'flex', 'grid'], true)) {
            $blocked[] = [$top, $bottom];
        }
        if ('block' === ($style['display'] ?? '')) {
            $lines = [];
            $collect = static function (Fragment $part, float $shift) use (&$collect, &$lines): void {
                $shift += (float) ($part->style['-renderer-relative-y'] ?? 0.0);
                if (null !== $part->text) {
                    $lines[] = [$part->bounds->y - $shift, $part->bounds->y + $part->bounds->height - $shift];
                }
                foreach ($part->children as $child) {
                    if ('block' !== ($child->style['display'] ?? 'inline')) {
                        $collect($child, $shift);
                    }
                }
            };
            $collect($fragment, $parentRelative);
            $ends = array_values(array_unique(array_column($lines, 1)));
            sort($ends, \SORT_NUMERIC);
            foreach ($ends as $index => $end) {
                if ($index < \count($ends) - 1 && ($index + 1 < (int) ($style['orphans'] ?? 2) || \count($ends) - $index - 1 < (int) ($style['widows'] ?? 2))) {
                    $forbidden[] = $end;
                }
            }
        }
        $base = $fragment->getContentBox()->width;
        $margin = fn (Fragment $part, string $edge): float => max(0.0, $this->edges($part->style, 'margin', $base, $this->font($part->style, []))['top' === $edge ? 0 : 2]);
        $edges = static function (Fragment $part) use ($relative): array {
            $top = $part->bounds->y - $relative - (float) ($part->style['-renderer-relative-y'] ?? 0.0);

            return [$top, $top + $part->bounds->height];
        };
        if ($fragment->children && (float) ($style['border-bottom-width'] ?? 0) + (float) ($style['padding-bottom'] ?? 0) > 0) {
            // The end of a box stays with its last content
            $forbidden[] = max(array_map(static fn (Fragment $child): float => $edges($child)[1], $fragment->children));
        }
        // Margins around a forced break stay in the columns on both sides of it
        foreach ($fragment->children as $index => $child) {
            [$childTop, $childBottom] = $edges($child);
            if (\in_array($child->style['break-before'] ?? 'auto', ['column', 'always'], true)) {
                $previous = $fragment->children[$index - 1] ?? null;
                if (null === $previous) {
                    $forced[] = $childTop;
                } else {
                    $previousBottom = $edges($previous)[1];
                    $forced[] = [min($childTop, $previousBottom + $margin($previous, 'bottom')), max($previousBottom, $childTop - $margin($child, 'top'))];
                }
            }
            if (\in_array($child->style['break-after'] ?? 'auto', ['column', 'always'], true)) {
                $next = $fragment->children[$index + 1] ?? null;
                if (null === $next) {
                    $forced[] = $childBottom;
                } else {
                    $nextTop = $edges($next)[0];
                    $forced[] = [min($nextTop, $childBottom + $margin($child, 'bottom')), max($childBottom, $nextTop - $margin($next, 'top'))];
                }
            }
            $this->columnBreaks($child, $breaks, $forced, $blocked, $forbidden, $areas, $clones, $relative);
        }
    }

    /**
     * Where the content after a position starts, past the margins that end at an unforced break.
     */
    private function columnContentStart(Fragment $fragment, float $at): ?float
    {
        $top = $fragment->bounds->y;
        $bottom = $top + $fragment->bounds->height;
        if (null !== $fragment->topLayer || isset($this->positionedBoxes[$fragment])) {
            return null;
        }
        $style = $fragment->style;
        $atomic = null !== $fragment->text || null !== $fragment->image || null !== $fragment->content || null !== $fragment->scroll || \in_array($style['display'] ?? '', ['inline-block', 'inline-flex', 'inline-grid', 'flex', 'grid'], true);
        if ($bottom <= $at + 1e-9) {
            // Only visible overflow continues past the end of its box
            $start = null;
            foreach ($atomic ? [] : $fragment->children as $child) {
                if (null !== $part = $this->columnContentStart($child, $at)) {
                    $start = null === $start ? $part : min($start, $part);
                }
            }

            return $start;
        }
        if (!$fragment->children || null !== $fragment->text || null !== $fragment->image || null !== $fragment->content || null !== $fragment->scroll || \in_array($style['display'] ?? '', ['inline-block', 'inline-flex', 'inline-grid', 'flex', 'grid'], true)) {
            return max($top, $at);
        }
        if ($top >= $at - 1e-9 && (float) ($style['border-top-width'] ?? 0) + (float) ($style['padding-top'] ?? 0) > 0) {
            return $top;
        }
        $start = null;
        foreach ($fragment->children as $child) {
            if (null !== $part = $this->columnContentStart($child, $at)) {
                $start = null === $start ? $part : min($start, $part);
            }
        }
        if (null !== $start || $top >= $at - 1e-9) {
            return $start ?? $top;
        }

        return (float) ($style['border-bottom-width'] ?? 0) + (float) ($style['padding-bottom'] ?? 0) > 0 || 'auto' !== ($style['height'] ?? 'auto') ? $at : null;
    }

    /**
     * The borders and paddings that cloned boxes repeat on one side of a break.
     */
    private function columnClonedChrome(Fragment $fragment, float $at, bool $before): float
    {
        $top = $fragment->bounds->y;
        if ($top >= $at - 1e-9 || $top + $fragment->bounds->height <= $at + 1e-9 || null !== $fragment->topLayer || isset($this->positionedBoxes[$fragment])) {
            return 0.0;
        }
        $chrome = 0.0;
        $style = $fragment->style;
        if ('clone' === strtolower($style['box-decoration-break'] ?? $style['-webkit-box-decoration-break'] ?? 'slice') && \in_array($style['display'] ?? '', ['block', 'flow-root', 'list-item'], true)) {
            $edge = $before ? 'top' : 'bottom';
            $chrome = (float) ($style['border-'.$edge.'-width'] ?? 0) + (float) ($style['padding-'.$edge] ?? 0);
        }
        foreach ($fragment->children as $child) {
            $chrome += $this->columnClonedChrome($child, $at, $before);
        }

        return $chrome;
    }

    /**
     * @param float $end   The end of the column in the flow, which a piece continuing in the next column reaches
     * @param float $shift How far the cloned edges before it move the piece down
     */
    private function columnFragment(Fragment $fragment, float $from, float $to, float $end = \INF, float $shift = 0.0): ?Fragment
    {
        $bounds = $fragment->bounds;
        if (null !== $fragment->topLayer || isset($this->positionedBoxes[$fragment])) {
            return $from <= $bounds->y && $bounds->y < $to ? $fragment : null;
        }
        $top = max($from, $bounds->y);
        $bottom = min($to, $bounds->y + $bounds->height);
        $outside = $bottom <= $top;
        if ($outside && (null !== $fragment->image || null !== $fragment->content || null !== $fragment->scroll || \in_array($fragment->style['display'] ?? '', ['inline-block', 'inline-flex', 'inline-grid', 'flex', 'grid'], true))) {
            return null;
        }
        $style = $fragment->style;
        $clone = 'clone' === strtolower($style['box-decoration-break'] ?? $style['-webkit-box-decoration-break'] ?? 'slice') && \in_array($style['display'] ?? '', ['block', 'flow-root', 'list-item'], true);
        $inner = $clone && !$outside && $top > $bounds->y ? (float) ($style['border-top-width'] ?? 0) + (float) ($style['padding-top'] ?? 0) : 0.0;
        $children = [];
        $room = $clone && $bottom < $bounds->y + $bounds->height - 1e-9 ? $end - (float) ($style['border-bottom-width'] ?? 0) - (float) ($style['padding-bottom'] ?? 0) : $end;
        foreach ($fragment->children as $child) {
            if (null !== $part = $this->columnFragment($child, $from, $to, $room, $shift + $inner)) {
                $children[] = $inner ? $this->translate($part, 0.0, $inner) : $part;
                $inner += $this->columnClonedChrome($child, $from, true);
            }
        }
        if ($outside && !$children) {
            return null;
        }
        if ($outside) {
            // Visible overflow can continue after its owner's border box has ended.
            // Keep the semantic carrier and effects, without repeating its own decoration.
            foreach (['top', 'right', 'bottom', 'left'] as $edge) {
                $style['border-'.$edge.'-width'] = '0';
            }
            $style['background'] = $style['background-image'] = 'none';
            $style['background-color'] = 'transparent';

            return new Fragment($fragment->node, new Rect($bounds->x, $top, $bounds->width, 0.0), $style, null, $children, null, $fragment->transform, [], null, $fragment->pseudoElement, $fragment->topLayer, null, null, $fragment->anchor, null, null, null, null, null, $fragment->clip, $fragment->mask, $fragment->paintOrder);
        }
        if ($top > $bounds->y && !$clone) {
            $style['border-top-width'] = '0';
        }
        if ($bottom < $bounds->y + $bounds->height && !$clone) {
            $style['border-bottom-width'] = '0';
        }
        $height = $bottom - $top + $this->columnClonedChrome($fragment, $from, true) + $this->columnClonedChrome($fragment, $to, false);
        if ($bottom < $bounds->y + $bounds->height - 1e-9 && null === $fragment->text) {
            $height = max($height, $end - $top - $shift);
        }

        return new Fragment($fragment->node, new Rect($bounds->x, $top, $bounds->width, $height), $style, $fragment->text, $children, $fragment->image, $fragment->transform, $fragment->backgrounds, $fragment->run, $fragment->pseudoElement, $fragment->topLayer, $fragment->scroll, $fragment->borderImage, $fragment->anchor, $fragment->content, $fragment->surfaceBackground, $fragment->outline, $fragment->shadows, $fragment->fieldset, $fragment->clip, $fragment->mask, $fragment->paintOrder);
    }

    private function grid(Box $owner, array $boxes, float $x, float $y, float $width, float $height, array $style, FontStyle $font, float $verticalChrome, float $gutterBlock = 0.0, ?float $usedContentHeight = null, array $positioned = [], bool $autoWidthAllowed = false): array
    {
        if (!$boxes) {
            return [[], 0.0, null];
        }
        usort($boxes, static fn (Box $first, Box $second): int => (int) ($first->style['order'] ?? 0) <=> (int) ($second->style['order'] ?? 0));
        $writingMode = strtolower($style['writing-mode'] ?? 'horizontal-tb');
        $verticalWriting = \in_array($writingMode, ['vertical-rl', 'vertical-lr'], true);
        $emptyItems = $verticalWriting && array_all($boxes, static fn (Box $item): bool => !$item->children && null === $item->text && !$item->node instanceof \Dom\Text && null === $item->image && null === $item->replacedContent);
        $closedEmptyItems = $emptyItems && !array_any($boxes, static fn (Box $item): bool => isset($item->style['aspect-ratio']) || array_any(['width', 'height', 'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left', 'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left'], static fn (string $property): bool => str_contains($item->style[$property] ?? '', '%')) || array_any(['min-width', 'max-width', 'min-height', 'max-height'], static fn (string $property): bool => !\in_array(strtolower(trim($item->style[$property] ?? 'auto')), ['auto', 'none'], true)));
        $autoInlineTracks = null;
        $autoInline = $verticalWriting && $closedEmptyItems && null === $usedContentHeight && 'auto' === strtolower(trim($style['height'] ?? 'auto')) && 'auto' !== strtolower(trim($style['width'] ?? 'auto'))
            && !isset($this->subgridTracks[$owner]) && 'none' === ($style['grid-template-areas'] ?? 'none') && !str_contains($style['grid-auto-flow'] ?? '', 'column')
            && !array_any(['grid-template-columns', 'grid-auto-columns', 'gap', 'row-gap', 'column-gap'], static fn (string $property): bool => str_contains($style[$property] ?? '', '%'))
            && !array_any(['min-width', 'max-width', 'min-height', 'max-height'], static fn (string $property): bool => !\in_array(strtolower(trim($style[$property] ?? 'auto')), ['auto', 'none'], true))
            && !array_any($boxes, static fn (Box $item): bool => array_any(['grid-column', 'grid-column-start', 'grid-column-end'], static fn (string $property): bool => isset($item->style[$property])));
        if ($autoInline) {
            $autoInlineTracks = GridGeometry::tracks($style['grid-template-columns'] ?? 'none', 0.0, 0.0, fn (string $value): ?float => $this->length($value, 0.0, $font, 'grid-template-columns', true), \count($boxes), 0, $autoInlineLines);
            $autoInline = $autoInlineTracks && array_all($autoInlineTracks, static fn (array $track): bool => 'fixed' === $track['kind']);
        }
        $autoBlock = $verticalWriting && $closedEmptyItems && $autoWidthAllowed && null !== $usedContentHeight
            && !array_any(['min-height', 'max-height'], static fn (string $property): bool => !\in_array(strtolower(trim($style[$property] ?? 'auto')), ['auto', 'none'], true))
            && !isset($this->subgridTracks[$owner]) && !array_any(['grid-template-rows', 'grid-auto-rows', 'gap', 'row-gap', 'column-gap'], static fn (string $property): bool => str_contains($style[$property] ?? '', '%'));
        $verticalGrid = $verticalWriting && (null !== $usedContentHeight || $autoInline) && ('auto' !== strtolower(trim($style['width'] ?? 'auto')) || $autoBlock);
        if ($verticalGrid) {
            foreach ($boxes as $item) {
                if (!$item->children && null === $item->text && !$item->node instanceof \Dom\Text && null === $item->image && null === $item->replacedContent) {
                    continue;
                }
                $inline = $item->style['height'] ?? 'auto';
                if ('auto' === strtolower(trim($inline)) || str_contains($inline, '%')) {
                    $verticalGrid = false;
                    break;
                }
                $itemFont = $this->font($item->style, $style);
                $knownHeight = $this->length($inline, $height, $itemFont, 'height', true);
                if (null === $knownHeight || !is_finite($knownHeight)) {
                    $verticalGrid = false;
                    break;
                }
            }
        }
        $inlineReverse = ($verticalGrid || !$verticalWriting) && 'rtl' === strtolower($style['direction'] ?? 'ltr');
        $blockReverse = $verticalGrid && 'vertical-rl' === $writingMode;
        $columnRoom = $verticalGrid ? ($autoInline ? 0.0 : $height) : $width;
        $rowRoom = $verticalGrid ? ($autoBlock ? 0.0 : $width) : $height;
        $gaps = \Symfony\Component\HtmlRenderer\Css\ValueTokenizer::split($style['gap'] ?? '0');
        $rowGap = max(0.0, $this->length($style['row-gap'] ?? $gaps[0] ?? '0', $width, $font, 'row-gap', !$verticalGrid) ?? 0.0);
        $columnGap = max(0.0, $this->length($style['column-gap'] ?? $gaps[1] ?? $gaps[0] ?? '0', $width, $font, 'column-gap', $verticalGrid) ?? 0.0);
        $inheritedTracks = $this->subgridTracks[$owner] ?? null;
        if (isset($inheritedTracks['columns']) && !isset($style['column-gap']) && !isset($style['gap'])) {
            $columnGap = $inheritedTracks['column-gap'];
        }
        $length = fn (string $value): ?float => $this->length($value, $columnRoom, $font, 'grid-template-columns', $verticalGrid);
        $areas = GridGeometry::areas($style['grid-template-areas'] ?? 'none') ?? [];
        $areaColumns = $areas ? max(array_column($areas, 3)) + 1 : 1;
        $areaRows = $areas ? max(array_column($areas, 2)) + 1 : 1;
        $columnLines = [];
        $tracks = $verticalGrid && $autoInline ? $autoInlineTracks : GridGeometry::tracks($style['grid-template-columns'] ?? 'none', $columnRoom, $columnGap, $length, \count($boxes), 0, $columnLines);
        if ($verticalGrid && $autoInline) {
            $columnLines = $autoInlineLines;
            $columnRoom = array_sum(array_column($tracks, 'size')) + $columnGap * max(0, \count($tracks) - 1);
        }
        if (isset($inheritedTracks['columns'])) {
            $tracks = array_map(static fn (float $size): array => ['kind' => 'fixed', 'size' => $size, 'minimum' => 0.0, 'stretch' => false], $inheritedTracks['columns']);
        }

        if (isset($inheritedTracks['row-span'])) {
            $rowGap = $inheritedTracks['row-gap'];
        }
        $rowLength = fn (string $value): ?float => $this->length($value, $rowRoom, $font, 'grid-template-rows', !$verticalGrid);
        $rowTracks = GridGeometry::tracks($style['grid-template-rows'] ?? 'none', $rowRoom, $rowGap, $rowLength, null, 0, $rowLines);
        if (isset($inheritedTracks['row-span'])) {
            $rowTracks = GridGeometry::tracks(implode(' ', array_fill(0, $inheritedTracks['row-span'], 'auto')), $rowRoom, $rowGap, $rowLength);
        }
        $explicitColumns = max(\count($tracks), $areas && !isset($inheritedTracks['columns']) ? $areaColumns : 0);
        if ($explicitColumns > 1000 && $explicitColumns > \count($tracks)) {
            throw new LengthException('A grid cannot generate more than 1000 tracks along either axis.');
        }
        $explicitRows = max(\count($rowTracks), $areas && !isset($inheritedTracks['row-span']) ? $areaRows : 0);
        if ($explicitRows > 1000 && $explicitRows > \count($rowTracks)) {
            throw new LengthException('A grid cannot generate more than 1000 tracks along either axis.');
        }
        $placed = GridGeometry::place(GridGeometry::namedStyles(array_column($boxes, 'style'), $areas, $columnLines, $rowLines, $explicitColumns, $explicitRows), $explicitColumns, str_contains($style['grid-auto-flow'] ?? '', 'dense'), str_contains($style['grid-auto-flow'] ?? '', 'column'), $explicitRows, $columnLead, $rowLead, isset($inheritedTracks['columns']), isset($inheritedTracks['row-span']));
        $readingFlow = $style['reading-flow'] ?? 'normal';
        if (\in_array($readingFlow, ['grid-rows', 'grid-columns', 'grid-order'], true)) {
            $indices = array_keys($boxes);
            if ('grid-order' !== $readingFlow) {
                $first = 'grid-columns' === $readingFlow ? 1 : 0;
                $second = 1 - $first;
                usort($indices, static fn (int $left, int $right): int => ($placed[$left][$first] <=> $placed[$right][$first]) ?: $placed[$left][$second] <=> $placed[$right][$second]);
            }
            $this->recordReadingFlow($owner, [...array_map(static fn (int $index): Box => $boxes[$index], $indices), ...$positioned]);
        }
        $columnCount = max($explicitColumns + $columnLead, ...array_map(static fn (array $item): int => $item[1] + $item[3], $placed));
        $rowCount = max($explicitRows + $rowLead, ...array_map(static fn (array $item): int => $item[0] + $item[2], $placed));
        $autoColumns = GridGeometry::tracks($style['grid-auto-columns'] ?? 'auto', $columnRoom, $columnGap, $length) ?: GridGeometry::tracks('auto', $columnRoom, $columnGap, $length);
        if ($columnLead) {
            $leading = [];
            for ($column = -$columnLead; $column < 0; ++$column) {
                $leading[] = $autoColumns[($column % \count($autoColumns) + \count($autoColumns)) % \count($autoColumns)];
            }
            $tracks = [...$leading, ...$tracks];
        }
        $sizedColumns = \count($tracks);
        for ($column = $sizedColumns; $column < $columnCount; ++$column) {
            $tracks[] = $autoColumns[($column - $sizedColumns) % \count($autoColumns)];
        }
        $autoRows = GridGeometry::tracks($style['grid-auto-rows'] ?? 'auto', $rowRoom, $rowGap, $rowLength) ?: GridGeometry::tracks('auto', $rowRoom, $rowGap, $rowLength);
        if ($rowLead) {
            $leading = [];
            for ($row = -$rowLead; $row < 0; ++$row) {
                $leading[] = $autoRows[($row % \count($autoRows) + \count($autoRows)) % \count($autoRows)];
            }
            $rowTracks = [...$leading, ...$rowTracks];
        }
        $sizedRows = \count($rowTracks);
        for ($row = $sizedRows; $row < $rowCount; ++$row) {
            $rowTracks[] = $autoRows[($row - $sizedRows) % \count($autoRows)];
        }
        $inlineNeedsContent = $verticalGrid && array_any($tracks, static fn (array $track): bool => 'auto' === $track['kind'] || $track['minimum'] < 0);
        $blockNeedsContent = $verticalGrid && array_any($rowTracks, static fn (array $track): bool => 'auto' === $track['kind'] || $track['minimum'] < 0);
        $intrinsic = $minContent = $blockIntrinsic = [];
        foreach ($boxes as $index => $box) {
            $itemFont = $this->font($box->style, $style);
            $margin = $this->edges($box->style, 'margin', $width, $itemFont);
            $padding = $this->padding($box, $box->style, $width, $itemFont);
            $border = $this->borders($box->style, $width, $itemFont);
            if ($verticalGrid) {
                $blockIntrinsic[$index] = $blockNeedsContent ? $this->inlineOuterWidth($box, $width, $itemFont) : 0.0;
                $inline = 0.0;
                if ($inlineNeedsContent) {
                    $inline = $this->gridHeightContribution($box, $itemFont, $columnRoom, [$padding, $border]);
                }
                $intrinsic[$index] = $minContent[$index] = $inline + $margin[0] + $margin[2];
            } else {
                $intrinsic[$index] = $this->inlineOuterWidth($box, $width, $itemFont);
                $minContent[$index] = $this->minimumWidth($box, $itemFont) + $margin[1] + $margin[3] + $padding[1] + $padding[3] + $border[1] + $border[3];
            }
        }
        $content = $minimum = array_fill(0, $columnCount, 0.0);
        foreach ($placed as $index => [, $column, , $span]) {
            if ($this->isColumnSubgrid($boxes[$index])) {
                foreach ($this->subgridContributions($boxes[$index], $span, $width, $style) as $offset => [$preferred, $least]) {
                    $content[$column + $offset] = max($content[$column + $offset], $preferred);
                    $minimum[$column + $offset] = max($minimum[$column + $offset], $least);
                }
                continue;
            }
            if (1 === $span) {
                $content[$column] = max($content[$column], $intrinsic[$index]);
                $minimum[$column] = max($minimum[$column], $minContent[$index]);
            }
        }
        $spanning = array_keys($placed);
        usort($spanning, static fn (int $first, int $second): int => $placed[$first][3] <=> $placed[$second][3]);
        foreach ($spanning as $index) {
            [, $column, , $span] = $placed[$index];
            if ($span < 2 || $this->isColumnSubgrid($boxes[$index]) || array_filter(\array_slice($tracks, $column, $span), static fn (array $track): bool => 'auto' !== $track['kind'])) {
                continue;
            }
            $missing = $intrinsic[$index] - array_sum(\array_slice($content, $column, $span)) - $columnGap * ($span - 1);
            if ($missing > 0) {
                for ($i = 0; $i < $span; ++$i) {
                    $content[$column + $i] += $missing / $span;
                }
            }
        }
        $widths = $this->distribute(GridGeometry::resolve($tracks, $columnRoom, $columnGap, $content, $minimum, \in_array($style['justify-content'] ?? 'normal', ['normal', 'stretch'], true)), $verticalGrid);
        $measured = $rowMetrics = $itemMargins = $itemWidths = $percentageEdges = [];
        $deferHorizontal = !$verticalWriting && null !== $usedContentHeight
            && array_all($rowTracks, static fn (array $track): bool => \in_array($track['kind'], ['fixed', 'fr'], true))
            && array_all($boxes, static fn (Box $box): bool => !$box->children && null === $box->text && !$box->node instanceof \Dom\Text && null === $box->image && null === $box->replacedContent)
            && array_any($boxes, static fn (Box $box): bool => str_contains($box->style['height'] ?? '', '%'))
            && !array_any($boxes, static fn (Box $box): bool => array_any(['min-height', 'max-height'], static fn (string $property): bool => !\in_array(strtolower(trim($box->style[$property] ?? 'auto')), ['auto', 'none'], true)));
        foreach ($placed as $index => [$row, $column, $rowSpan, $columnSpan]) {
            $box = $boxes[$index];
            $areaWidth = array_sum(\array_slice($widths, $column, $columnSpan)) + $columnGap * ($columnSpan - 1);
            $itemFont = $this->font($box->style, $style);
            $percentageEdges[$index] = false;
            $marginPercent = false;
            foreach (['margin', 'padding'] as $property) {
                foreach (['', '-top', '-right', '-bottom', '-left'] as $edge) {
                    if (str_contains($box->style[$property.$edge] ?? '', '%')) {
                        $percentageEdges[$index] = true;
                        $marginPercent = $marginPercent || 'margin' === $property;
                    }
                }
            }
            $margin = $itemMargins[$index] = $this->edges($box->style, 'margin', $marginPercent && ($verticalGrid || $deferHorizontal) ? $areaWidth : $width, $itemFont);
            if ($this->isColumnSubgrid($box)) {
                $this->subgridTracks[$box] = ['columns' => \array_slice($widths, $column, $columnSpan), 'column-gap' => $columnGap];
            }
            if ($this->isRowSubgrid($box)) {
                $this->subgridTracks[$box] = ($this->subgridTracks[$box] ?? []) + ['row-span' => $rowSpan, 'row-gap' => $rowGap, 'rows' => []];
                if ($row + $rowSpan <= \count($inheritedTracks['rows'] ?? [])) {
                    $tracks = $this->subgridTracks[$box];
                    $tracks['rows'] = \array_slice($inheritedTracks['rows'], $row, $rowSpan);
                    $this->subgridTracks[$box] = $tracks;
                }
            }
            if ($verticalGrid) {
                if ($blockNeedsContent && !$box->children && null === $box->text && !$box->node instanceof \Dom\Text && null === $box->image && null === $box->replacedContent && (str_contains($box->style['width'] ?? '', '%') || $percentageEdges[$index])) {
                    $blockIntrinsic[$index] = $this->intrinsicChildContribution($box, $itemFont, null, false, 0.0, $areaWidth);
                }
                $naturalWidth = $blockNeedsContent ? max(0.0, $blockIntrinsic[$index] - $margin[1] - $margin[3]) : 0.0;
                $rowMetrics[] = ['row' => $row, 'span' => $rowSpan, 'height' => max(0.0, $naturalWidth + $margin[1] + $margin[3])];
                continue;
            }
            $availableItemWidth = max(0.0, $areaWidth - $margin[1] - $margin[3]);
            $justify = $box->style['justify-self'] ?? $style['justify-items'] ?? 'stretch';
            $forced = 'auto' === ($box->style['width'] ?? 'auto') ? (\in_array($justify, ['normal', 'stretch'], true) ? $availableItemWidth : max(0.0, min($areaWidth, $this->inlineOuterWidth($box, $width, $itemFont)) - $margin[1] - $margin[3])) : null;
            $itemWidths[$index] = $forced;
            if ($deferHorizontal) {
                $padding = $this->padding($box, $box->style, $areaWidth, $itemFont);
                $border = $this->borders($box->style, $areaWidth, $itemFont);
                $rowMetrics[] = ['row' => $row, 'span' => $rowSpan, 'height' => $this->gridHeightContribution($box, $itemFont, 0.0, [$padding, $border], true) + $margin[0] + $margin[2]];
                continue;
            }
            $measured[$index] = $this->place($box, 0.0, 0.0, $areaWidth, $height, $style, $forced);
            $needed = ($this->subgridTracks[$box] ?? [])['needed'] ?? null;
            if (null !== $needed && \count($needed) <= $rowSpan) {
                foreach ($needed as $offset => $neededHeight) {
                    $rowMetrics[] = ['row' => $row + $offset, 'span' => 1, 'height' => $neededHeight];
                }
            }
            $naturalHeight = null !== $needed && \count($needed) <= $rowSpan ? array_sum($needed) + $rowGap * ($rowSpan - 1) : $measured[$index]->bounds->height;
            $rowMetrics[] = ['row' => $row, 'span' => $rowSpan, 'height' => max(0.0, $naturalHeight + $margin[0] + $margin[2])];
        }
        $rowContent = TableGeometry::rows($rowMetrics, $rowCount, $rowGap);
        $definiteHeight = $verticalGrid ? ($autoBlock ? null : $width) : ($usedContentHeight ?? $this->length($style['height'] ?? 'auto', $height, $font, 'height', true));
        if (!$verticalGrid && null === $usedContentHeight && null !== $definiteHeight) {
            $definiteHeight = max(0.0, $definiteHeight - ('border-box' === ($style['box-sizing'] ?? '') ? $verticalChrome : $gutterBlock));
        }
        if (null !== $definiteHeight) {
            $heights = GridGeometry::resolve($rowTracks, $definiteHeight, $rowGap, $rowContent, $rowContent, \in_array($style['align-content'] ?? 'normal', ['normal', 'stretch'], true));
        } else {
            $unit = 0.0;
            foreach ($rowTracks as $index => $track) {
                if ('fr' === $track['kind'] && $track['size'] > 0) {
                    $unit = max($unit, $rowContent[$index] / $track['size']);
                }
            }
            $heights = [];
            foreach ($rowTracks as $index => $track) {
                $heights[$index] = match ($track['kind']) {
                    'fixed' => max($track['minimum'], $track['size']),
                    'fr' => max($track['minimum'], $unit * $track['size']),
                    default => max($track['minimum'], $rowContent[$index]),
                };
            }
        }
        if (isset($inheritedTracks['row-span'])) {
            $padding = $this->padding($owner, $style, $width, $font);
            $border = $this->borders($style, $width, $font);
            $above = $padding[0] + $border[0];
            $below = $padding[2] + $border[2];
            $needed = $heights;
            if ($needed) {
                $needed[0] += $above;
                $needed[array_key_last($needed)] += $below;
            }
            $this->subgridTracks[$owner] = ($this->subgridTracks[$owner] ?? []) + ['needed' => $needed];
            if ($rowCount <= \count($inheritedTracks['rows'])) {
                foreach ($inheritedTracks['rows'] as $row => $size) {
                    $heights[$row] = max($heights[$row], $size - (0 === $row ? $above : 0.0) - ($row === $rowCount - 1 ? $below : 0.0));
                }
            }
        }
        $heights = $this->distribute($heights, !$verticalGrid);
        $contentHeight = array_sum($heights) + $rowGap * max(0, $rowCount - 1);
        $justifyContent = $style['justify-content'] ?? 'normal';
        if ($inlineReverse) {
            $justifyContent = match ($justifyContent) {
                'left' => 'end', 'right' => 'start', default => $justifyContent,
            };
        }
        $columnSpaces = FlexGeometry::spaces($columnCount, $columnRoom - array_sum($widths) - $columnGap * max(0, $columnCount - 1), $columnGap, $justifyContent);
        $rowSpaces = FlexGeometry::spaces($rowCount, ($definiteHeight ?? $contentHeight) - $contentHeight, $rowGap, $style['align-content'] ?? 'normal');
        // Free space before a track snapped like the tracks, centering leaving its odd unit after them
        if (null !== $this->layoutMetrics && array_sum(\array_slice($columnSpaces, 0, -1)) > $columnGap * max(0, $columnCount - 1)) {
            $columnSpaces = 'center' === $justifyContent ? array_reverse($this->distribute(array_reverse($columnSpaces), $verticalGrid)) : $this->distribute($columnSpaces, $verticalGrid);
        }
        if (null !== $this->layoutMetrics && array_sum(\array_slice($rowSpaces, 0, -1)) > $rowGap * max(0, $rowCount - 1)) {
            $rowSpaces = 'center' === ($style['align-content'] ?? 'normal') ? array_reverse($this->distribute(array_reverse($rowSpaces), !$verticalGrid)) : $this->distribute($rowSpaces, !$verticalGrid);
        }
        $columnOffsets = $rowOffsets = [];
        $offset = 0.0;
        foreach ($widths as $index => $trackWidth) {
            $columnOffsets[$index] = $offset += $columnSpaces[$index];
            $offset += $trackWidth;
        }
        $offset = 0.0;
        foreach ($heights as $index => $trackHeight) {
            $rowOffsets[$index] = $offset += $rowSpaces[$index];
            $offset += $trackHeight;
        }
        $children = [];
        foreach ($placed as $index => [$row, $column, $rowSpan, $columnSpan]) {
            $margin = $itemMargins[$index];
            $areaWidth = array_sum(\array_slice($widths, $column, $columnSpan)) + array_sum(\array_slice($columnSpaces, $column + 1, $columnSpan - 1));
            $areaHeight = array_sum(\array_slice($heights, $row, $rowSpan)) + array_sum(\array_slice($rowSpaces, $row + 1, $rowSpan - 1));
            if ($verticalGrid) {
                $box = $boxes[$index];
                $justify = $box->style['justify-self'] ?? $style['justify-items'] ?? 'stretch';
                $align = $box->style['align-self'] ?? $style['align-items'] ?? 'stretch';
                $forcedWidth = null;
                if ('auto' === ($box->style['width'] ?? 'auto')) {
                    $forcedWidth = \in_array($align, ['normal', 'stretch'], true) ? max(0.0, $areaHeight - $margin[1] - $margin[3]) : max(0.0, min($areaHeight, $this->inlineOuterWidth($box, $width, $this->font($box->style, $style))) - $margin[1] - $margin[3]);
                }
                $forcedHeight = 'auto' === ($box->style['height'] ?? 'auto') && \in_array($justify, ['normal', 'stretch'], true) ? max(0.0, $areaWidth - $margin[0] - $margin[2]) : null;
                $fragment = $this->place($box, 0.0, 0.0, $areaHeight, $areaWidth, $style, $forcedWidth, [], $forcedHeight, null, 0.0, $percentageEdges[$index] ? $areaWidth : null);
            } else {
                $fragment = $deferHorizontal ? $this->place($boxes[$index], 0.0, 0.0, $areaWidth, $areaHeight, $style, $itemWidths[$index]) : $measured[$index];
            }
            if (!$verticalGrid && $this->isRowSubgrid($boxes[$index]) && \count(($this->subgridTracks[$boxes[$index]] ?? [])['needed'] ?? []) <= $rowSpan) {
                $tracks = $this->subgridTracks[$boxes[$index]];
                $given = \array_slice($heights, $row, $rowSpan);
                if ($tracks['rows'] !== $given && ($tracks['needed'] ?? []) !== $given) {
                    $tracks['rows'] = $given;
                    $this->subgridTracks[$boxes[$index]] = $tracks;
                    $fragment = $this->place($boxes[$index], 0.0, 0.0, $areaWidth, $height, $style, $itemWidths[$index]);
                }
            }
            $justify = $boxes[$index]->style['justify-self'] ?? $style['justify-items'] ?? 'stretch';
            $align = $boxes[$index]->style['align-self'] ?? $style['align-items'] ?? 'stretch';
            $dx = match ($justify) {
                'center' => ($areaWidth - $fragment->bounds->width - $margin[1] - $margin[3]) / 2,
                'end', 'right', 'flex-end' => $areaWidth - $fragment->bounds->width - $margin[1] - $margin[3],
                default => 0.0,
            };
            $dy = match ($align) {
                'center' => ($areaHeight - $fragment->bounds->height - $margin[0] - $margin[2]) / 2,
                'end', 'flex-end' => $areaHeight - $fragment->bounds->height - $margin[0] - $margin[2],
                default => 0.0,
            };
            if (!$verticalGrid && \in_array($align, ['normal', 'stretch'], true) && 'auto' === ($boxes[$index]->style['height'] ?? 'auto')) {
                $fragment = new Fragment($fragment->node, new Rect($fragment->bounds->x, $fragment->bounds->y, $fragment->bounds->width, max(0.0, $areaHeight - $margin[0] - $margin[2])), $fragment->style, $fragment->text, $fragment->children, $fragment->image, $fragment->transform, $fragment->backgrounds, $fragment->run, $fragment->pseudoElement, $fragment->topLayer, $fragment->scroll, $fragment->borderImage, $fragment->anchor, $fragment->content, $fragment->surfaceBackground, $fragment->outline, $fragment->shadows, $fragment->fieldset, $fragment->clip, $fragment->mask, $fragment->paintOrder);
            }
            if ($verticalGrid || $inlineReverse) {
                $inlineSize = $verticalGrid ? $fragment->bounds->height + $margin[0] + $margin[2] : $fragment->bounds->width + $margin[1] + $margin[3];
                $blockSize = $verticalGrid ? $fragment->bounds->width + $margin[1] + $margin[3] : $fragment->bounds->height + $margin[0] + $margin[2];
                $inlineOffset = self::gridAlignment($justify, $areaWidth - $inlineSize, $inlineReverse);
                $blockOffset = self::gridAlignment($align, $areaHeight - $blockSize, $blockReverse);
                $inline = $inlineReverse ? $columnRoom - $columnOffsets[$column] - $inlineOffset - $inlineSize : $columnOffsets[$column] + $inlineOffset;
                $block = $blockReverse ? ($autoBlock ? $contentHeight : $width) - $rowOffsets[$row] - $blockOffset - $blockSize : $rowOffsets[$row] + $blockOffset;
                $children[] = $this->translate($fragment, $x + ($verticalGrid ? $block : $inline), $y + ($verticalGrid ? $inline : $block));
            } else {
                $children[] = $this->translate($fragment, $x + $columnOffsets[$column] + $dx, $y + $rowOffsets[$row] + $dy);
            }
        }

        return [$children, $verticalGrid ? $columnRoom : ($definiteHeight ?? $contentHeight), $verticalGrid && $autoBlock ? $contentHeight : null];
    }

    private function gridHeightContribution(Box $box, FontStyle $font, float $base, array $edges, bool $ignorePercentage = false): float
    {
        [$padding, $border] = $edges;
        $chrome = $padding[0] + $padding[2] + $border[0] + $border[2];
        $value = $box->style['height'] ?? 'auto';
        $specified = $ignorePercentage && str_contains($value, '%') ? null : $this->length($value, $base, $font, 'height', true);
        $size = 0.0;
        if (null !== $specified) {
            $size = $this->constrain($specified + ('border-box' === ($box->style['box-sizing'] ?? '') ? 0.0 : $chrome), $box->style, 'height', $base, $font, $chrome);
        } elseif (!$box->children && null === $box->text && null === $box->image && null === $box->replacedContent) {
            $size = $this->constrain(($this->containedSize($box->style, true, $base, $font) ?? 0.0) + $chrome, $box->style, 'height', $base, $font, $chrome);
        }

        return $size;
    }

    private static function gridAlignment(string $alignment, float $free, bool $reverse): float
    {
        return match (strtolower($alignment)) {
            'center' => $free / 2,
            'end', 'flex-end' => $free,
            'left' => $reverse ? $free : 0.0,
            'right' => $reverse ? 0.0 : $free,
            default => 0.0,
        };
    }

    private function isRowSubgrid(Box $box): bool
    {
        return \in_array($box->display, ['grid', 'inline-grid'], true) && 'subgrid' === trim($box->style['grid-template-rows'] ?? '');
    }

    private function isColumnSubgrid(Box $box): bool
    {
        return \in_array($box->display, ['grid', 'inline-grid'], true) && 'subgrid' === trim($box->style['grid-template-columns'] ?? '');
    }

    /** @return array<int, array{float, float}> */
    private function subgridContributions(Box $box, int $span, float $width, array $inherited, int $depth = 0): array
    {
        $children = array_values(array_filter($box->children, static fn (Box $child): bool => 'none' !== $child->display && !\in_array($child->style['position'] ?? 'static', ['absolute', 'fixed'], true)));
        usort($children, static fn (Box $a, Box $b): int => (int) ($a->style['order'] ?? 0) <=> (int) ($b->style['order'] ?? 0));
        $placed = GridGeometry::place(array_column($children, 'style'), $span, str_contains($box->style['grid-auto-flow'] ?? '', 'dense'), str_contains($box->style['grid-auto-flow'] ?? '', 'column'), 1, $columnLead, $rowLead, true);
        $contributions = [];
        foreach ($placed as $index => [, $column, , $childSpan]) {
            $child = $children[$index];
            if ($depth < 8 && $this->isColumnSubgrid($child)) {
                foreach ($this->subgridContributions($child, $childSpan, $width, $box->style, $depth + 1) as $offset => [$preferred, $minimum]) {
                    $at = $column + $offset;
                    $contributions[$at] = [max($contributions[$at][0] ?? 0.0, $preferred), max($contributions[$at][1] ?? 0.0, $minimum)];
                }
            } elseif (1 === $childSpan) {
                $font = $this->font($child->style, $box->style ?: $inherited);
                $margin = $this->edges($child->style, 'margin', $width, $font);
                $padding = $this->padding($child, $child->style, $width, $font);
                $border = $this->borders($child->style, $width, $font);
                $minimum = $this->minimumWidth($child, $font) + $margin[1] + $margin[3] + $padding[1] + $padding[3] + $border[1] + $border[3];
                $contributions[$column] = [max($contributions[$column][0] ?? 0.0, $this->inlineOuterWidth($child, $width, $font)), max($contributions[$column][1] ?? 0.0, $minimum)];
            }
        }

        return array_filter($contributions, static fn (int $column): bool => $column < $span, \ARRAY_FILTER_USE_KEY);
    }

    private function flex(Box $owner, array $boxes, float $x, float $y, float $width, float $height, array $style, FontStyle $font, float $verticalChrome, float $gutterBlock = 0.0, ?float $usedContentHeight = null, array $positioned = []): array
    {
        $boxes = array_values(array_filter(array_map(function (Box $box) use ($style): ?Box {
            if (($box->node instanceof \Dom\Text || null === $box->node && null === $box->replacedContent && null === $box->image && 'block' === $box->display && !array_any($box->children, static fn (Box $child): bool => 'inline' !== $child->display)) && \in_array($box->style['white-space'] ?? 'normal', ['normal', 'nowrap', 'pre-line'], true)) {
                $box = $this->trimBoundary($this->trimBoundary($box, false), true);
                if ('' === $box->text) {
                    return null;
                }
            }

            return isset($style['text-indent']) ? $this->indentFlexBox($box, $style) : $box;
        }, $boxes)));
        if (!$boxes) {
            return [[], 0.0];
        }
        usort($boxes, static fn (Box $first, Box $second): int => (int) ($first->style['order'] ?? 0) <=> (int) ($second->style['order'] ?? 0));
        $column = str_starts_with($style['flex-direction'] ?? 'row', 'column');
        $horizontalWriting = 'horizontal-tb' === ($style['writing-mode'] ?? 'horizontal-tb');
        $reverse = str_ends_with($style['flex-direction'] ?? 'row', 'reverse');
        $physicalReverse = $reverse !== (!$column && 'rtl' === ($style['direction'] ?? 'ltr'));
        $justify = $style['justify-content'] ?? 'flex-start';
        $justify = match ($justify) {
            'start' => $reverse ? 'flex-end' : 'flex-start',
            'end' => $reverse ? 'flex-start' : 'flex-end',
            'left' => !$column ? ($physicalReverse ? 'flex-end' : 'flex-start') : $justify,
            'right' => !$column ? ($physicalReverse ? 'flex-start' : 'flex-end') : $justify,
            default => $justify,
        };
        $gaps = \Symfony\Component\HtmlRenderer\Css\ValueTokenizer::split($style['gap'] ?? '0');
        $rowGap = max(0.0, $this->length($style['row-gap'] ?? $gaps[0] ?? '0', $width, $font, 'row-gap', true) ?? 0.0);
        $columnGap = max(0.0, $this->length($style['column-gap'] ?? $gaps[1] ?? $gaps[0] ?? '0', $width, $font, 'column-gap') ?? 0.0);
        $gap = $column ? $rowGap : $columnGap;
        $crossGap = $column ? $columnGap : $rowGap;
        $definiteHeight = $usedContentHeight ?? $this->length($style['height'] ?? 'auto', $height, $font, 'height', true);
        if (null === $usedContentHeight && null !== $definiteHeight) {
            $definiteHeight = max(0.0, $definiteHeight - ('border-box' === ($style['box-sizing'] ?? '') ? $verticalChrome : $gutterBlock));
        }
        $mainRoom = $column ? $definiteHeight : $width;
        $metrics = $margins = $autoMargins = $autoCrossMargins = $crossWidths = [];
        foreach ($boxes as $index => $box) {
            $childFont = $this->font($box->style, $style);
            $margin = $margins[$index] = $this->edges($box->style, 'margin', $width, $childFont);
            $padding = $this->padding($box, $box->style, $width, $childFont);
            $borders = $this->borders($box->style, $width, $childFont);
            $chrome = $column ? $padding[0] + $padding[2] + $borders[0] + $borders[2] : $padding[1] + $padding[3] + $borders[1] + $borders[3];
            $around = $column ? $margin[0] + $margin[2] : $margin[1] + $margin[3];
            $flex = \Symfony\Component\HtmlRenderer\Css\ValueTokenizer::split($box->style['flex'] ?? '0 1 auto');
            if (['none'] === $flex) {
                $flex = ['0', '0', 'auto'];
            } elseif (['auto'] === $flex) {
                $flex = ['1', '1', 'auto'];
            }
            $grow = max(0.0, (float) ($box->style['flex-grow'] ?? $flex[0] ?? 0));
            $shrink = max(0.0, (float) ($box->style['flex-shrink'] ?? (isset($flex[1]) && is_numeric($flex[1]) ? $flex[1] : 1)));
            $basis = $box->style['flex-basis'] ?? $flex[2] ?? (isset($flex[1]) && !is_numeric($flex[1]) ? $flex[1] : '0%');
            $autoBasis = 'auto' === $basis;
            $axis = $column ? 'height' : 'width';
            $basis = 'auto' === $basis ? ($box->style[$axis] ?? 'auto') : $basis;
            $alignment = $box->style['align-self'] ?? $style['align-items'] ?? 'stretch';
            if ('auto' === $alignment) {
                $alignment = $style['align-items'] ?? 'stretch';
            }
            [$autoCrossStart, $autoCrossEnd] = $autoCrossMargins[$index] = [$horizontalWriting && $this->autoMargin($box->style, $column ? 'left' : 'top'), $horizontalWriting && $this->autoMargin($box->style, $column ? 'right' : 'bottom')];
            $crossWidths[$index] = null;
            if ($column && ($autoCrossStart || $autoCrossEnd || !\in_array($alignment, ['normal', 'stretch'], true)) && 'auto' === ($box->style['width'] ?? 'auto')) {
                $horizontalChrome = $padding[1] + $padding[3] + $borders[1] + $borders[3];
                $crossWidths[$index] = max($this->minimumWidth($box, $childFont) + $horizontalChrome, min(max(0.0, $width - $margin[1] - $margin[3]), $this->intrinsicWidth($box, $childFont) + $horizontalChrome));
            }
            $natural = $column ? $this->place($box, 0.0, 0.0, $width, $height, $style, $crossWidths[$index])->bounds->height : $this->intrinsicWidth($box, $childFont) + $chrome;
            $resolved = $this->length($basis, $mainRoom ?? $height, $childFont, 'flex-basis', $column);
            $base = null === $resolved ? $natural : $resolved + ('border-box' === ($box->style['box-sizing'] ?? '') ? 0.0 : $chrome);
            $minimum = $this->length($box->style['min-'.$axis] ?? 'auto', $mainRoom ?? $height, $childFont, 'min-'.$axis, $column);
            $maximum = $this->length($box->style['max-'.$axis] ?? 'none', $mainRoom ?? $height, $childFont, 'max-'.$axis, $column);
            $minContent = $column ? $natural : $this->minimumWidth($box, $childFont) + $chrome;
            $automaticMinimum = min($base, $minContent);
            if (!$column && null === $minimum && 'auto' === ($box->style['min-width'] ?? 'auto') && null === $box->image && null === $box->replacedContent && 'auto' === ($box->style['aspect-ratio'] ?? 'auto')) {
                $automaticMinimum = $chrome;
                if (\in_array($box->style['overflow-x'] ?? $box->style['overflow'] ?? 'visible', ['visible', 'clip'], true)) {
                    $automaticMinimum = $minContent;
                    $preferred = $this->length($box->style['width'] ?? 'auto', $width, $childFont, 'width');
                    if (null !== $preferred) {
                        $automaticMinimum = min($automaticMinimum, max(0.0, $preferred + ('border-box' === ($box->style['box-sizing'] ?? '') ? 0.0 : $chrome)));
                    }
                    if (null !== $maximum) {
                        $automaticMinimum = min($automaticMinimum, max(0.0, $maximum + ('border-box' === ($box->style['box-sizing'] ?? '') ? 0.0 : $chrome)));
                    }
                }
            }
            if ($this->layoutMetrics instanceof MarginBoxMetricsInterface && !$column && 0.0 === $grow && $autoBasis) {
                $used = max($chrome, min($base, null === $maximum ? $base : $maximum + ('border-box' === ($box->style['box-sizing'] ?? '') ? 0.0 : $chrome)));
                $used = max($used, null === $minimum ? $automaticMinimum : $minimum + ('border-box' === ($box->style['box-sizing'] ?? '') ? 0.0 : $chrome));
                $margin = $margins[$index] = $this->marginBox($box->style, $width, $childFont, $used, $chrome, $margin);
                $around = $margin[1] + $margin[3];
            }
            $metrics[] = ['basis' => $base + $around, 'innerBasis' => $base - $chrome, 'minimum' => max($chrome + $around, null === $minimum ? $automaticMinimum + $around : $minimum + $around + ('border-box' === ($box->style['box-sizing'] ?? '') ? 0.0 : $chrome)), 'maximum' => null === $maximum ? null : $maximum + $around + ('border-box' === ($box->style['box-sizing'] ?? '') ? 0.0 : $chrome), 'grow' => $grow, 'shrink' => $shrink];
            $before = $column ? 'top' : 'left';
            $after = $column ? 'bottom' : 'right';
            if ($physicalReverse) {
                [$before, $after] = [$after, $before];
            }
            $autoMargins[] = [$this->autoMargin($box->style, $before), $this->autoMargin($box->style, $after)];
        }
        $mainRoom ??= array_sum(array_column($metrics, 'basis')) + $gap * max(0, \count($boxes) - 1);
        $lines = [[]];
        $used = 0.0;
        foreach ($metrics as $index => $metric) {
            $hypothetical = max($metric['minimum'], min($metric['basis'], $metric['maximum'] ?? \INF));
            $last = array_key_last($lines);
            if ('nowrap' !== ($style['flex-wrap'] ?? 'nowrap') && $lines[$last] && $used + $gap + $hypothetical > $mainRoom) {
                $lines[] = [];
                $last = array_key_last($lines);
                $used = 0.0;
            }
            $used += ($lines[$last] ? $gap : 0.0) + $hypothetical;
            $lines[$last][] = $index;
        }
        $readingFlow = $style['reading-flow'] ?? 'normal';
        if ('flex-flow' === $readingFlow) {
            $this->recordReadingFlow($owner, [...$boxes, ...$positioned]);
        } elseif ('flex-visual' === $readingFlow) {
            $ordered = [];
            foreach ('wrap-reverse' === ($style['flex-wrap'] ?? '') ? array_reverse($lines) : $lines as $line) {
                foreach ($reverse ? array_reverse($line) : $line as $index) {
                    $ordered[] = $boxes[$index];
                }
            }
            $this->recordReadingFlow($owner, [...$ordered, ...$positioned]);
        }
        $measured = $crossSizes = $mainSizes = [];
        foreach ($lines as $lineIndex => $line) {
            $sizes = $this->distribute(FlexGeometry::resolve(array_map(static fn (int $index): array => $metrics[$index], $line), $mainRoom, $gap), $column);
            $crossSizes[$lineIndex] = 0.0;
            foreach ($line as $offset => $index) {
                $margin = $margins[$index];
                $box = $boxes[$index];
                $childStyle = array_replace($box->style, ['margin' => '0', 'margin-top' => '0', 'margin-right' => '0', 'margin-bottom' => '0', 'margin-left' => '0']);
                $child = $this->copiedBox($box, new Box($box->node, $box->display, $childStyle, $box->children, $box->text, $box->image, $box->selection, $box->pseudoElement, $box->topLayer, $box->borderImage, $box->anchor, $box->replacedContent, $box->anchorReferences, $box->positionTries, $box->tableSpans));
                if (isset($this->markerGutters[$box])) {
                    $this->markerGutters[$child] = $this->markerGutters[$box];
                }
                $fragment = $this->place($child, 0.0, 0.0, $width, $height, $style, $column ? $crossWidths[$index] : max(0.0, $sizes[$offset] - $margin[1] - $margin[3]), [], $column ? max(0.0, $sizes[$offset] - $margin[0] - $margin[2]) : null);
                $measured[$index] = $fragment;
                $mainSizes[$index] = $sizes[$offset];
                $crossSizes[$lineIndex] = max($crossSizes[$lineIndex], $column ? $fragment->bounds->width + $margin[1] + $margin[3] : $fragment->bounds->height + $margin[0] + $margin[2]);
            }
        }
        $naturalCross = array_sum($crossSizes) + $crossGap * max(0, \count($lines) - 1);
        $crossRoom = $column ? $width : ($definiteHeight ?? $naturalCross);
        $crossFree = max(0.0, $crossRoom - $naturalCross);
        if ('nowrap' === ($style['flex-wrap'] ?? 'nowrap') || \in_array($style['align-content'] ?? 'normal', ['normal', 'stretch'], true)) {
            foreach ($crossSizes as &$crossSize) {
                $crossSize = 'nowrap' === ($style['flex-wrap'] ?? 'nowrap') ? $crossRoom : $crossSize + $crossFree / \count($lines);
            }
            unset($crossSize);
            $crossFree = 0.0;
        }
        $crossSizes = $this->distribute($crossSizes, !$column);
        $contentAlignment = $style['align-content'] ?? 'stretch';
        if ($horizontalWriting) {
            $contentAlignment = match ($contentAlignment) {
                'start' => 'wrap-reverse' === ($style['flex-wrap'] ?? '') ? 'flex-end' : 'flex-start',
                'end' => 'wrap-reverse' === ($style['flex-wrap'] ?? '') ? 'flex-start' : 'flex-end',
                default => $contentAlignment,
            };
        }
        $crossSpaces = FlexGeometry::spaces(\count($lines), $crossFree, $crossGap, $contentAlignment);
        if (null !== $this->layoutMetrics && array_sum($crossSpaces) > 0) {
            $crossSpaces = $this->distribute($crossSpaces, !$column);
        }
        $children = [];
        $crossRtl = $horizontalWriting && $column && 'rtl' === ($style['direction'] ?? 'ltr');
        $crossReverse = ('wrap-reverse' === ($style['flex-wrap'] ?? '')) !== $crossRtl;
        $crossAt = 0.0;
        foreach ($lines as $lineIndex => $line) {
            $crossAt += $crossSpaces[$lineIndex];
            $lineCross = $crossSizes[$lineIndex];
            $crossStart = $crossReverse ? $crossRoom - $crossAt - $lineCross : $crossAt;
            $spaces = FlexGeometry::spaces(\count($line), $mainRoom - array_sum(array_map(static fn (int $index): float => $mainSizes[$index], $line)) - $gap * max(0, \count($line) - 1), $gap, $justify, array_map(static fn (int $index): array => $autoMargins[$index], $line));
            if (null !== $this->layoutMetrics && array_sum($spaces) > 0) {
                $spaces = $this->distribute($spaces, $column);
            }
            $mainAt = 0.0;
            foreach ($line as $offset => $index) {
                $mainAt += $spaces[$offset];
                $margin = $margins[$index];
                $fragment = $measured[$index];
                $alignment = $boxes[$index]->style['align-self'] ?? $style['align-items'] ?? 'stretch';
                if ('auto' === $alignment) {
                    $alignment = $style['align-items'] ?? 'stretch';
                }
                $crossDimension = $column ? $fragment->bounds->width : $fragment->bounds->height;
                $crossAround = $column ? $margin[1] + $margin[3] : $margin[0] + $margin[2];
                $slack = $lineCross - $crossDimension - $crossAround;
                [$autoCrossStart, $autoCrossEnd] = $autoCrossMargins[$index];
                if (!$autoCrossStart && !$autoCrossEnd && \in_array($alignment, ['normal', 'stretch'], true) && 'auto' === ($boxes[$index]->style[$column ? 'width' : 'height'] ?? 'auto') && $crossDimension !== max(0.0, $lineCross - $crossAround)) {
                    $contentBox = $fragment->getContentBox();
                    $crossChrome = $crossDimension - ($column ? $contentBox->width : $contentBox->height);
                    $crossSize = $this->constrain(max(0.0, $lineCross - $crossAround), $boxes[$index]->style, $column ? 'width' : 'height', $column ? $width : ($definiteHeight ?? $height), $this->font($boxes[$index]->style, $style), $crossChrome);
                    $fragment = new Fragment($fragment->node, new Rect(0.0, 0.0, $column ? $crossSize : $fragment->bounds->width, $column ? $fragment->bounds->height : $crossSize), $fragment->style, $fragment->text, $fragment->children, $fragment->image, $fragment->transform, $fragment->backgrounds, $fragment->run, $fragment->pseudoElement, $fragment->topLayer, $fragment->scroll, $fragment->borderImage, $fragment->anchor, $fragment->content, $fragment->surfaceBackground, $fragment->outline, $fragment->shadows, $fragment->fieldset, $fragment->clip, $fragment->mask, $fragment->paintOrder);
                    $slack = $lineCross - $crossSize - $crossAround;
                }
                if (($autoCrossStart || $autoCrossEnd) && $slack < 0) {
                    $crossShift = $crossRtl ? $slack : 0.0;
                } else {
                    $crossShift = $autoCrossStart || $autoCrossEnd ? ($autoCrossStart ? ($autoCrossEnd ? $slack / 2 : $slack) : 0.0) : match ($alignment) {
                        'center' => $slack / 2,
                        'normal', 'stretch', 'flex-start' => $horizontalWriting && $crossReverse ? $slack : 0.0,
                        'flex-end' => $horizontalWriting && $crossReverse ? 0.0 : $slack,
                        'start' => $crossRtl ? $slack : 0.0,
                        'end' => $crossRtl ? 0.0 : $slack,
                        default => 0.0,
                    };
                }
                $main = $physicalReverse ? $mainRoom - $mainAt - $mainSizes[$index] : $mainAt;
                $children[] = $this->translate($fragment, $x + ($column ? $crossStart + $crossShift : $main) + $margin[3], $y + ($column ? $main : $crossStart + $crossShift) + $margin[0]);
                $mainAt += $mainSizes[$index];
            }
            $crossAt += $lineCross;
        }

        return [$children, $column ? $mainRoom : $crossRoom];
    }

    private function distribute(array $lengths, bool $vertical): array
    {
        return $this->layoutMetrics?->distribute($lengths, $vertical) ?? $lengths;
    }

    private function constrain(float $size, array $style, string $axis, float $base, FontStyle $font, float $decoration, bool $constrain = true): float
    {
        $chrome = 'border-box' === ($style['box-sizing'] ?? '') ? 0.0 : $decoration;
        $maximum = $this->length($style['max-'.$axis] ?? 'none', $base, $font, 'max-'.$axis, 'height' === $axis, $constrain);
        $minimum = $this->length($style['min-'.$axis] ?? 'auto', $base, $font, 'min-'.$axis, 'height' === $axis, $constrain);
        if (null !== $maximum && $maximum >= 0) {
            $size = min($size, $maximum + $chrome);
        }
        if (null !== $minimum && $minimum >= 0) {
            $size = max($size, $minimum + $chrome);
        }

        return max($decoration, $size);
    }

    private function isCaption(Box $box): bool
    {
        return 'table-caption' === $box->display;
    }

    private function captionedTable(Box $box, array $style, float $x, float $y, float $availableWidth, float $availableHeight, array $inherited, ?float $forcedWidth, ?float $forcedHeight, float $lengthWidth): Fragment
    {
        $font = $this->font($style, $inherited);
        $margin = $this->edges($style, 'margin', $lengthWidth, $font);
        $top = $bottom = $gridChildren = [];
        $minimum = 0.0;
        foreach ($box->children as $child) {
            if (!$this->isCaption($child)) {
                $gridChildren[] = $child;
                continue;
            }
            if ('none' === $child->display) {
                continue;
            }
            $captionFont = $this->font($child->style, $style);
            $padding = $this->padding($child, $child->style, $lengthWidth, $captionFont);
            $border = $this->borders($child->style, $lengthWidth, $captionFont);
            $captionMargin = $this->edges($child->style, 'margin', $lengthWidth, $captionFont);
            $minimum = max($minimum, $this->minimumWidth($child, $captionFont) + $padding[1] + $padding[3] + $border[1] + $border[3] + $captionMargin[1] + $captionMargin[3]);
            'bottom' === ($child->style['caption-side'] ?? $style['caption-side'] ?? 'top') ? $bottom[] = $child : $top[] = $child;
        }
        $gridStyle = array_replace($style, ['overflow' => 'visible', 'overflow-x' => 'visible', 'overflow-y' => 'visible', 'scrollbar-gutter' => 'auto', 'margin' => '0', 'margin-top' => '0', 'margin-right' => '0', 'margin-bottom' => '0', 'margin-left' => '0', 'position' => 'static', 'float' => 'none', 'transform' => 'none', 'translate' => 'none', 'rotate' => 'none', 'scale' => 'none', 'opacity' => '1', 'z-index' => 'auto']);
        unset($gridStyle['-renderer-scrollbar-key'], $gridStyle['--html-scroll-x'], $gridStyle['--html-scroll-y']);
        $gridBox = $this->copiedBox($box, new Box($box->node, $box->display, $gridStyle, $gridChildren, $box->text, $box->image, $box->selection, 'table-grid', null, $box->borderImage));
        $room = max(0.0, $availableWidth - $margin[1] - $margin[3]);
        $grid = $this->place($gridBox, 0.0, 0.0, $room, $availableHeight, $inherited, $forcedWidth, [], $forcedHeight, $lengthWidth);
        if ($grid->bounds->width < $minimum) {
            $padding = $this->padding($gridBox, $gridStyle, $lengthWidth, $font);
            $border = $this->borders($gridStyle, $lengthWidth, $font);
            $chrome = $padding[1] + $padding[3] + $border[1] + $border[3];
            $specified = max(0.0, $minimum - ('border-box' === ($gridStyle['box-sizing'] ?? '') ? 0.0 : $chrome));
            $gridStyle['width'] = $gridStyle['min-width'] = $specified.'px';
            $gridBox = $this->copiedBox($box, new Box($box->node, $box->display, $gridStyle, $gridChildren, $box->text, $box->image, $box->selection, 'table-grid', null, $box->borderImage));
            $grid = $this->place($gridBox, 0.0, 0.0, $room, $availableHeight, $inherited, null, [], $forcedHeight, $lengthWidth);
        }
        $x += $margin[3];
        $y += $margin[0];
        $offset = 0.0;
        $children = [];
        foreach ([$top, $bottom] as $side => $captions) {
            if (1 === $side) {
                $children[] = $this->translate($grid, $x, $y + $offset);
                $offset += $grid->bounds->height;
            }
            foreach ($captions as $caption) {
                $captionFont = $this->font($caption->style, $style);
                $captionMargin = $this->edges($caption->style, 'margin', $grid->bounds->width, $captionFont);
                $captionBox = $this->copiedBox($caption, new Box($caption->node, 'table-caption', $caption->style, $caption->children, $caption->text, $caption->image, $caption->selection, $caption->pseudoElement, $caption->topLayer, $caption->borderImage, $caption->anchor, $caption->replacedContent, $caption->anchorReferences, $caption->positionTries, $caption->tableSpans));
                $fragment = $this->place($captionBox, $x, $y + $offset, $grid->bounds->width, $availableHeight, $style);
                $children[] = $fragment;
                $offset += $captionMargin[0] + $fragment->bounds->height + $captionMargin[2];
            }
        }
        $wrapperStyle = [];
        foreach ($style as $property => $value) {
            if (!preg_match('/^(?:border|padding|background)(?:-|$)/', $property) && !\in_array($property, ['width', 'height', 'min-width', 'max-width', 'min-height', 'max-height', 'box-shadow'], true)) {
                $wrapperStyle[$property] = $value;
            }
        }
        $wrapperStyle['display'] = 'inline-table' === $box->display ? 'inline-block' : 'flow-root';

        return new Fragment($box->node, new Rect($x, $y, $grid->bounds->width, max(0.0, $offset)), $wrapperStyle, null, $children, null, null, [], null, $box->pseudoElement, $box->topLayer, null, null, $box->anchor, null, null, null, null, null, null, null, $this->paintOrdinals[$this->boxOrigins[$box] ?? $box] ?? null);
    }

    private function tableChildren(array $children): array
    {
        $out = $row = $cell = [];
        $flushCell = static function (array &$row, array &$cell): void {
            if ($cell) {
                $row[] = new Box(null, 'table-cell', [], $cell);
                $cell = [];
            }
        };
        $flushRow = static function (array &$out, array &$row, array &$cell) use ($flushCell): void {
            $flushCell($row, $cell);
            if ($row) {
                $out[] = new Box(null, 'table-row', [], $row);
                $row = [];
            }
        };
        foreach ($children as $child) {
            if ('none' === $child->display || $this->marginWhitespace($child) || null !== $child->topLayer || \in_array($child->style['position'] ?? 'static', ['absolute', 'fixed'], true)) {
                continue;
            }
            if (\in_array($child->display, ['table-row', 'table-row-group', 'table-header-group', 'table-footer-group', 'table-caption', 'table-column', 'table-column-group'], true)) {
                $flushRow($out, $row, $cell);
                $out[] = $child;
            } elseif ('table-cell' === $child->display) {
                $flushCell($row, $cell);
                $row[] = $child;
            } else {
                $cell[] = $child;
            }
        }
        $flushRow($out, $row, $cell);

        return $out;
    }

    /** @return list<float|null> */
    private function tableColumnWidths(Box $table, float $width): array
    {
        $widths = [];
        foreach ($table->children as $child) {
            if (!\in_array($child->display, ['table-column', 'table-column-group'], true)) {
                continue;
            }
            $columns = 'table-column-group' === $child->display ? array_filter($child->children, static fn (Box $column): bool => 'table-column' === $column->display) : [];
            foreach ($columns ?: [$child] as $column) {
                $span = min(1000, max(1, self::tableSpan($column, 'span')));
                $size = $this->length($column->style['width'] ?? 'auto', $width, $this->font($column->style, $table->style), 'width');
                array_push($widths, ...array_fill(0, min($span, 1000 - \count($widths)), $size));
            }
        }

        return $widths;
    }

    /** @return array<int, list<Box>> The column of each index, after its group when it has one */
    private function tableColumnBoxes(Box $table): array
    {
        $boxes = [];
        foreach ($table->children as $child) {
            if (!\in_array($child->display, ['table-column', 'table-column-group'], true)) {
                continue;
            }
            $columns = 'table-column-group' === $child->display ? array_filter($child->children, static fn (Box $column): bool => 'table-column' === $column->display) : [];
            foreach ($columns ?: [$child] as $column) {
                $parts = $columns ? [$child, $column] : [$column];
                $boxes = [...$boxes, ...array_fill(0, min(max(1, self::tableSpan($column, 'span')), 1000 - \count($boxes)), $parts)];
            }
        }

        return $boxes;
    }

    /** @return list<Fragment> */
    private function collapsedSegments(array $model, array $widths, array $heights, float $x, float $y): array
    {
        $columns = [0.0];
        foreach ($widths as $width) {
            $columns[] = $columns[array_key_last($columns)] + $width;
        }
        $rows = [0.0];
        foreach ($heights as $height) {
            $rows[] = $rows[array_key_last($rows)] + $height;
        }
        $joins = static fn (int $row, int $column): string => implode('', [($model['vertical'][$row - 1][$column]['width'] ?? 0) > 0 ? '1' : '0', ($model['horizontal'][$row][$column]['width'] ?? 0) > 0 ? '1' : '0', ($model['vertical'][$row][$column]['width'] ?? 0) > 0 ? '1' : '0', ($model['horizontal'][$row][$column - 1]['width'] ?? 0) > 0 ? '1' : '0']);
        $offset = static function (?array $first, ?array $second = null): float {
            $border = ($first['width'] ?? 0) >= ($second['width'] ?? 0) ? $first : $second;

            return null === $border ? 0.0 : ($border['halves'][1] - $border['halves'][0]) / 2;
        };
        $segments = [];
        foreach (['horizontal', 'vertical'] as $axis) {
            foreach ($model[$axis] as $row => $line) {
                foreach ($line as $column => $border) {
                    if ($border['width'] <= 0) {
                        continue;
                    }
                    $horizontal = 'horizontal' === $axis;
                    if ($horizontal) {
                        $start = $columns[$column] + $offset($model['vertical'][$row - 1][$column] ?? null, $model['vertical'][$row][$column] ?? null);
                        $end = $columns[$column + 1] + $offset($model['vertical'][$row - 1][$column + 1] ?? null, $model['vertical'][$row][$column + 1] ?? null);
                        $bounds = new Rect($x + $start, $y + $rows[$row] + $offset($border), max(0.0, $end - $start), 0.0);
                    } else {
                        $start = $rows[$row] + $offset($model['horizontal'][$row][$column - 1] ?? null, $model['horizontal'][$row][$column] ?? null);
                        $end = $rows[$row + 1] + $offset($model['horizontal'][$row + 1][$column - 1] ?? null, $model['horizontal'][$row + 1][$column] ?? null);
                        $bounds = new Rect($x + $columns[$column] + $offset($border), $y + $start, 0.0, max(0.0, $end - $start));
                    }
                    $segments[] = new Fragment(null, $bounds, ['color' => $border['color'], 'border-style' => match ($border['style']) {
                        'inset' => 'ridge', 'outset' => 'groove', default => $border['style'],
                    }, '-renderer-line-width' => (string) $border['width'], '-renderer-line-axis' => $horizontal ? 'x' : 'y', '-renderer-line-start' => $joins($row, $column), '-renderer-line-end' => $joins($row + ($horizontal ? 0 : 1), $column + ($horizontal ? 1 : 0))], null, [], null, null, [], null, 'table-border');
                }
            }
        }

        return $segments;
    }

    private function tablePartStyle(Box $box): array
    {
        if (!isset($this->collapsedWidths[$box])) {
            return $box->style;
        }
        $style = $box->style;
        $style['-renderer-collapsed-border'] = '1';
        foreach (['top', 'right', 'bottom', 'left'] as $side) {
            $style['border-'.$side.'-width'] = '0px';
        }

        return $style;
    }

    private function collapsedTable(Box $table, array $style, float $width, FontStyle $font): array
    {
        $source = $this->boxOrigins[$table] ?? $table;
        if (isset($this->collapsedTables[$source])) {
            return $this->collapsedTables[$source];
        }
        $structure = $this->tableStructure($table);
        $columns = max($structure['columns'], \count($this->tableColumnWidths($table, $width)));
        $rows = \count($structure['rows']);
        if ($rows * $columns > self::MAX_COLLAPSED_POSITIONS) {
            throw new LengthException('A collapsed table exceeds the border grid position limit.');
        }
        $this->tableStructures[$table] = $structure;
        $owners = $bounds = $sides = [];
        $candidates = new \SplObjectStorage();
        $register = function (Box $box, int $origin, int $row, int $column) use ($candidates, $width, $style): void {
            $cellStyle = $box->style;
            $font = $this->font($cellStyle, $style);
            $widths = $this->borders($cellStyle, $width, $font);
            $edges = [];
            $scheme = ColorScheme::used($cellStyle['color-scheme'] ?? 'normal', $this->preferredColorScheme);
            foreach (['top', 'right', 'bottom', 'left'] as $side => $name) {
                $color = \Symfony\Component\HtmlRenderer\Css\CurrentColor::replace($cellStyle['border-'.$name.'-color'] ?? $cellStyle['border-color'] ?? 'currentcolor', $cellStyle['color'] ?? $style['color'] ?? 'black');
                $resolved = ColorValue::parse($color, $scheme, fn (string $value) => $this->colorAlias($value, $scheme));
                $color = \is_array($resolved) ? ColorValue::stringify($resolved) : 'black';
                $edges[] = ['width' => $widths[$side], 'style' => $cellStyle['border-'.$name.'-style'] ?? $cellStyle['border-style'] ?? 'solid', 'color' => $color, 'origin' => $origin, 'row' => $row, 'column' => $column];
            }
            $candidates[$box] = $edges;
        };
        $register($table, 0, 0, 0);
        $groupAt = [];
        $at = 0;
        foreach ($structure['groups'] as $group) {
            $count = \count($group['rows']);
            if (null !== $group['box']) {
                $register($group['box'], 3, $at, 0);
                $this->collapsedWidths[$group['box']] = [0.0, 0.0, 0.0, 0.0];
            }
            foreach ($group['rows'] as $offset => $row) {
                $register($row, 4, $at + $offset, 0);
                $this->collapsedWidths[$row] = [0.0, 0.0, 0.0, 0.0];
                $groupAt[$at + $offset] = [$group['box'], $at, $at + $count];
            }
            $at += $count;
        }
        foreach ($structure['cells'] as $index => $cell) {
            $register($cell['box'], 5, $cell['row'], $cell['column']);
            $bounds[] = [$cell['row'], $cell['column'], $cell['rowSpan'], $cell['span']];
            [$top, $right, $bottom, $left] = $candidates[$cell['box']];
            $sides[] = [$top['width'] > 0, $right['width'] > 0, $bottom['width'] > 0, $left['width'] > 0];
            for ($row = $cell['row']; $row < $cell['row'] + $cell['rowSpan']; ++$row) {
                for ($column = $cell['column']; $column < $cell['column'] + $cell['span']; ++$column) {
                    $owners[$row][$column] = $index;
                }
            }
        }
        $columnAt = [];
        $at = 0;
        foreach ($table->children as $columnGroup) {
            if (!\in_array($columnGroup->display, ['table-column', 'table-column-group'], true)) {
                continue;
            }
            $children = 'table-column-group' === $columnGroup->display ? array_filter($columnGroup->children, static fn (Box $box): bool => 'table-column' === $box->display) : [];
            $first = $at;
            foreach ($children ?: [$columnGroup] as $column) {
                $span = min(1000, max(1, self::tableSpan($column, 'span')));
                $register($column, 'table-column' === $column->display ? 2 : 1, 0, $at);
                for ($offset = 0; $offset < $span && $at + $offset < $columns; ++$offset) {
                    $columnAt[$at + $offset] = [$column, $at, min($columns, $at + $span), null, 0, 0];
                }
                $at += $span;
            }
            if ($children) {
                $register($columnGroup, 1, 0, $first);
                for ($column = $first; $column < min($at, $columns); ++$column) {
                    $columnAt[$column][3] = $columnGroup;
                    $columnAt[$column][4] = $first;
                    $columnAt[$column][5] = min($at, $columns);
                }
            }
        }
        $grid = new CollapsedBorderGrid($owners, $bounds, $sides, array_fill(0, $rows, [false, false, false, false]), [false, false, false, false], $columns);
        $edge = static fn (Box $box, int $side): array => $candidates[$box][$side];
        $cellEdge = static function (?int $row, int $column, int $side) use ($owners, $structure, $edge): array {
            if (null === $row || !isset($owners[$row][$column])) {
                return [];
            }
            $cell = $structure['cells'][$owners[$row][$column]];
            $onSide = match ($side) {
                0 => $row === $cell['row'],
                1 => $cell['column'] + $cell['span'] === $column + 1,
                2 => $cell['row'] + $cell['rowSpan'] === $row + 1,
                default => $column === $cell['column'],
            };

            return $onSide ? [$edge($cell['box'], $side)] : [];
        };
        $horizontal = $vertical = [];
        $rtl = 'rtl' === ($style['direction'] ?? 'ltr');
        for ($row = 0; $row <= $rows; ++$row) {
            for ($column = 0; $column < $columns; ++$column) {
                $above = $row > 0 ? $row - 1 : null;
                $below = $row < $rows ? $row : null;
                if (!$grid->horizontalBoundary($above, $below, $column)) {
                    continue;
                }
                $pool = [...$cellEdge($above, $column, 2), ...$cellEdge($below, $column, 0)];
                foreach ([[$above, 2], [$below, 0]] as [$index, $side]) {
                    if (null !== $index) {
                        $pool[] = $edge($structure['rows'][$index], $side);
                        [$group, $start, $end] = $groupAt[$index];
                        if (null !== $group && (0 === $side ? $row === $start : $row === $end)) {
                            $pool[] = $edge($group, $side);
                        }
                    }
                }
                if (0 === $row || $rows === $row) {
                    $side = 0 === $row ? 0 : 2;
                    $pool[] = $edge($table, $side);
                    if (isset($columnAt[$column])) {
                        $pool[] = $edge($columnAt[$column][0], $side);
                        if (null !== $columnAt[$column][3]) {
                            $pool[] = $edge($columnAt[$column][3], $side);
                        }
                    }
                }
                if (null !== $winner = CollapsedBorderGrid::winner($pool, $rtl)) {
                    $winner['halves'] = CollapsedBorderGrid::halves($winner['width'], true, $this->layoutMetrics);
                    $horizontal[$row][$column] = $winner;
                }
            }
        }
        for ($row = 0; $row < $rows; ++$row) {
            for ($column = 0; $column <= $columns; ++$column) {
                if (!$grid->verticalBoundary($row, $column)) {
                    continue;
                }
                $pool = [...$cellEdge($row, $column - 1, 1), ...$cellEdge($row, $column, 3)];
                foreach ([[$column - 1, 1], [$column, 3]] as [$index, $side]) {
                    if (isset($columnAt[$index])) {
                        [$col, $start, $end, $group, $groupStart, $groupEnd] = $columnAt[$index];
                        if (1 === $side ? $column === $end : $column === $start) {
                            $pool[] = $edge($col, $side);
                        }
                        if (null !== $group && (1 === $side ? $column === $groupEnd : $column === $groupStart)) {
                            $pool[] = $edge($group, $side);
                        }
                    }
                }
                if (0 === $column || $columns === $column) {
                    $side = 0 === $column ? 3 : 1;
                    $pool[] = $edge($table, $side);
                    $pool[] = $edge($structure['rows'][$row], $side);
                    if (null !== $groupAt[$row][0]) {
                        $pool[] = $edge($groupAt[$row][0], $side);
                    }
                }
                if (null !== $winner = CollapsedBorderGrid::winner($pool, $rtl)) {
                    $winner['halves'] = CollapsedBorderGrid::halves($winner['width'], false, $this->layoutMetrics);
                    $vertical[$row][$column] = $winner;
                }
            }
        }
        foreach ($structure['cells'] as $cell) {
            $used = [0.0, 0.0, 0.0, 0.0];
            for ($column = $cell['column']; $column < $cell['column'] + $cell['span']; ++$column) {
                $used[0] = max($used[0], $horizontal[$cell['row']][$column]['halves'][1] ?? 0.0);
                $used[2] = max($used[2], $horizontal[$cell['row'] + $cell['rowSpan']][$column]['halves'][0] ?? 0.0);
            }
            for ($row = $cell['row']; $row < $cell['row'] + $cell['rowSpan']; ++$row) {
                $used[3] = max($used[3], $vertical[$row][$cell['column']]['halves'][1] ?? 0.0);
                $used[1] = max($used[1], $vertical[$row][$cell['column'] + $cell['span']]['halves'][0] ?? 0.0);
            }
            $this->collapsedWidths[$cell['box']] = $used;
        }
        $outer = [0.0, 0.0, 0.0, 0.0];
        foreach ($horizontal[0] ?? [] as $border) {
            $outer[0] = max($outer[0], $border['halves'][0]);
        }
        foreach ($horizontal[$rows] ?? [] as $border) {
            $outer[2] = max($outer[2], $border['halves'][1]);
        }
        $outer[3] = $vertical[0][0]['halves'][0] ?? 0.0;
        $outer[1] = $vertical[0][$columns]['halves'][1] ?? 0.0;
        $this->collapsedWidths[$source] = $outer;

        return $this->collapsedTables[$source] = ['horizontal' => $horizontal, 'vertical' => $vertical];
    }

    /** @return array{groups: list<array{box: Box|null, rows: list<Box>}>, rows: list<Box>, cells: list<array{box: Box, column: int, span: int, row: int, rowSpan: int}>, columns: int} */
    private function tableStructure(Box $table): array
    {
        if (isset($this->tableStructures[$table])) {
            return $this->tableStructures[$table];
        }
        $groups = [];
        foreach ($this->tableChildren($table->children) as $child) {
            if ('none' === $child->display) {
                continue;
            }
            $tag = $child->node instanceof \Dom\Element ? strtolower($child->node->localName) : '';
            if ('table-row' === $child->display || 'tr' === $tag) {
                $last = array_key_last($groups);
                if (null === $last || null !== $groups[$last]['box']) {
                    $groups[] = ['box' => null, 'rows' => []];
                    $last = array_key_last($groups);
                }
                $groups[$last]['rows'][] = $child;
            } elseif (\in_array($child->display, ['table-row-group', 'table-header-group', 'table-footer-group'], true) || \in_array($tag, ['thead', 'tbody', 'tfoot'], true)) {
                // What is not a row in a group is in anonymous rows, like CSS
                $rows = array_values(array_filter($this->tableChildren($child->children), static fn (Box $row): bool => 'none' !== $row->display && ('table-row' === $row->display || $row->node instanceof \Dom\Element && 'tr' === strtolower($row->node->localName))));
                $groups[] = ['box' => $child, 'rows' => $rows];
            }
        }
        $roles = [];
        foreach ($groups as $index => $group) {
            $node = $group['box']?->node;
            $display = $group['box']?->display;
            $header = 'table-header-group' === $display || $node instanceof \Dom\Element && 'thead' === $node->localName;
            $footer = 'table-footer-group' === $display || $node instanceof \Dom\Element && 'tfoot' === $node->localName;
            $roles[$index] = $header ? ($footer ? 'both' : 'header') : ($footer ? 'footer' : 'row');
        }
        if (null !== $order = TableGeometry::groupOrder($roles)) {
            $groups = array_map(static fn (int $index): array => $groups[$index], $order);
        }
        $rows = $ends = [];
        foreach ($groups as $group) {
            $end = \count($rows) + \count($group['rows']);
            foreach ($group['rows'] as $row) {
                $rows[] = $row;
                $ends[] = $end;
            }
        }
        if (!$rows) {
            return ['groups' => [], 'rows' => [], 'cells' => [], 'columns' => 0];
        }
        $cells = $taken = [];
        $columns = 0;
        foreach ($rows as $rowIndex => $row) {
            $column = 0;
            foreach ($row->children as $cell) {
                if ('none' === $cell->display) {
                    continue;
                }
                $span = min(1000, max(1, self::tableSpan($cell, 'colspan')));
                $available = 0;
                for ($probe = $column; $probe < 1000; ++$probe) {
                    if (isset($taken[$rowIndex][$probe])) {
                        $available = 0;
                        $column = $probe + 1;
                    } elseif (++$available >= $span) {
                        break;
                    }
                }
                if ($column >= 1000 || 0 === $available) {
                    break;
                }
                $span = min($span, $available);
                $rowSpan = self::tableSpan($cell, 'rowspan');
                $rowSpan = min(100, $ends[$rowIndex] - $rowIndex, 0 === $rowSpan ? $ends[$rowIndex] - $rowIndex : max(1, $rowSpan));
                if ('collapse' === ($table->style['border-collapse'] ?? 'separate') && \count($rows) * max($columns, $column + $span) > self::MAX_COLLAPSED_POSITIONS) {
                    throw new LengthException('A collapsed table exceeds the border grid position limit.');
                }
                for ($below = 1; $below < $rowSpan; ++$below) {
                    for ($i = 0; $i < $span; ++$i) {
                        $taken[$rowIndex + $below][$column + $i] = true;
                    }
                }
                $cells[] = ['box' => $cell, 'column' => $column, 'span' => $span, 'row' => $rowIndex, 'rowSpan' => $rowSpan];
                $column += $span;
                $columns = max($columns, $column);
            }
        }

        return ['groups' => $groups, 'rows' => $rows, 'cells' => $cells, 'columns' => $columns];
    }

    private function table(Box $table, float $x, float $y, float $width, float $height, array $style, FontStyle $font): array
    {
        ['groups' => $groups, 'rows' => $rows, 'cells' => $cells, 'columns' => $columns] = $this->tableStructure($table);
        if (!$rows) {
            return [[], 0.0, 0.0];
        }
        // Like Chrome, rows and their groups in source order keep the reading order of what is in them
        foreach ([...array_filter(array_column($groups, 'box')), ...$rows] as $part) {
            if ('source-order' === ($part->style['reading-flow'] ?? 'normal')) {
                $this->recordReadingFlow($part, $part->children);
            }
        }
        $spacing = preg_split('/\s+/', trim($style['border-spacing'] ?? '0')) ?: ['0'];
        $gapX = max(0.0, $this->length($spacing[0], $width, $font, 'border-spacing') ?? 0.0);
        $gapY = max(0.0, $this->length($spacing[1] ?? $spacing[0], $width, $font, 'border-spacing', true) ?? 0.0);
        if ('collapse' === ($style['border-collapse'] ?? 'separate')) {
            $gapX = $gapY = 0.0;
        }
        $columnWidths = $this->tableColumnWidths($table, $width);
        $fixed = 'fixed' === ($style['table-layout'] ?? 'auto') && null !== $this->length($style['width'] ?? 'auto', $width, $font, 'width');
        $specified = [];
        $given = [];
        foreach ($columnWidths as $column => $size) {
            if (null !== $size) {
                $specified[$column] = true;
                $given[$column] = max(0.0, $size);
            }
        }
        $columns = max($columns, \count($columnWidths));
        $constraints = [];
        foreach ($cells as &$entry) {
            $cell = $entry['box'];
            $column = $entry['column'];
            $span = $entry['span'];
            $rowIndex = $entry['row'];
            $cellFont = $this->font($cell->style, $style);
            $padding = $this->padding($cell, $cell->style, $width, $cellFont);
            $borders = $this->collapsedWidths[$cell] ?? $this->borders($cell->style, $width, $cellFont);
            $decoration = $padding[1] + $padding[3] + $borders[1] + $borders[3];
            $declared = $this->length($cell->style['width'] ?? 'auto', $width, $cellFont, 'width');
            if (null !== $declared) {
                for ($i = $column; $i < $column + $span; ++$i) {
                    $specified[$i] = true;
                }
                if ($fixed && 0 === $rowIndex) {
                    $open = array_values(array_filter(range($column, $column + $span - 1), static fn (int $at): bool => !isset($given[$at])));
                    $left = $declared + $decoration - $gapX * ($span - 1) - array_sum(array_intersect_key($given, array_flip(range($column, $column + $span - 1))));
                    foreach ($open as $at) {
                        $given[$at] = max(0.0, $left / \count($open));
                    }
                }
            }
            $natural = $fixed ? 0.0 : max($this->intrinsicWidth($cell, $cellFont), $declared ?? 0.0) + $decoration;
            $entry['width'] = $natural;
            $entry['minimum'] = $fixed ? 0.0 : $this->minimumWidth($cell, $cellFont) + $decoration;
            $constraints[] = ['column' => $column, 'span' => $span, 'width' => $natural, 'minimum' => $entry['minimum']];
        }
        unset($entry);
        if (0 === $columns) {
            return [[], 0.0, 0.0];
        }
        if ($fixed) {
            $widths = TableGeometry::fixedColumns($columns, max(0.0, $width - $gapX * ($columns - 1)), $given);
        } else {
            foreach ($given as $column => $size) {
                $constraints[] = ['column' => $column, 'span' => 1, 'width' => $size, 'minimum' => $size];
            }
            $widths = TableGeometry::columns($constraints, $columns, $width, $gapX, 'auto' !== ($table->style['width'] ?? 'auto'), $specified);
        }
        $widths = $this->distribute($widths, false);
        $tableWidth = array_sum($widths) + $gapX * ($columns - 1);
        $rowMetrics = [];
        foreach ($rows as $rowIndex => $row) {
            $rowMetrics[] = ['row' => $rowIndex, 'span' => 1, 'height' => max(0.0, $this->length($row->style['height'] ?? '0', $height, $font, 'height', true) ?? 0.0)];
        }
        foreach ($cells as &$cell) {
            $cellWidth = array_sum(\array_slice($widths, $cell['column'], $cell['span'])) + $gapX * ($cell['span'] - 1);
            $box = $cell['box'];
            $box = $this->copiedBox($box, new Box($box->node, $box->display, array_replace($box->style, ['box-sizing' => 'border-box', 'margin' => '0']), $box->children, $box->text, $box->image, $box->selection, $box->pseudoElement, $box->topLayer, $box->borderImage, $box->anchor, $box->replacedContent, $box->anchorReferences, $box->positionTries, $box->tableSpans));
            $cell['fragment'] = $this->place($box, 0.0, 0.0, $cellWidth, $height, $style, $cellWidth);
            $rowMetrics[] = ['row' => $cell['row'], 'span' => $cell['rowSpan'], 'height' => $cell['fragment']->bounds->height];
        }
        unset($cell);
        $heights = $this->distribute(TableGeometry::rows($rowMetrics, \count($rows), $gapY), true);
        $collapsed = [];
        foreach ($groups as $group) {
            $groupCollapsed = 'collapse' === ($group['box']?->style['visibility'] ?? 'visible');
            foreach ($group['rows'] as $row) {
                $collapsed[] = $groupCollapsed || 'collapse' === ($row->style['visibility'] ?? 'visible');
            }
        }
        $rowY = [];
        $offset = 0.0;
        $visibleRows = 0;
        foreach ($heights as $index => $rowHeight) {
            if (!$collapsed[$index] && $visibleRows++) {
                $offset += $gapY;
            }
            $rowY[$index] = $offset;
            if ($collapsed[$index]) {
                $heights[$index] = 0.0;
            } else {
                $offset += $rowHeight;
            }
        }
        $rowChildren = array_fill(0, \count($rows), []);
        $columnBackgrounds = [];
        $columnBoxes = $this->tableColumnBoxes($table);
        foreach ($cells as $cell) {
            $fragment = $cell['fragment'];
            $cellX = array_sum(\array_slice($widths, 0, $cell['column'])) + $gapX * $cell['column'];
            $spanVisible = \count(array_filter(\array_slice($collapsed, $cell['row'], $cell['rowSpan']), static fn (bool $hidden): bool => !$hidden));
            $cellHeight = $collapsed[$cell['row']] ? 0.0 : array_sum(\array_slice($heights, $cell['row'], $cell['rowSpan'])) + $gapY * max(0, $spanVisible - 1);
            $fragment = $this->translate($fragment, $x + $cellX, $y + $rowY[$cell['row']]);
            // Like Chrome, a cell has the backgrounds of the column it starts in, and of its group, over all its width
            foreach ($columnBoxes[$cell['column']] ?? [] as $part) {
                if (!$collapsed[$cell['row']] && 'transparent' !== ($background = $part->style['background-color'] ?? 'transparent')) {
                    $columnBackgrounds[] = new Fragment(null, new Rect($fragment->bounds->x, $fragment->bounds->y, $fragment->bounds->width, $cellHeight), ['background-color' => $background, 'color' => $part->style['color'] ?? $style['color'] ?? 'black']);
                }
            }
            $extra = max(0.0, $cellHeight - $fragment->bounds->height);
            $align = $cell['box']->style['vertical-align'] ?? 'middle';
            $shift = 'bottom' === $align ? $extra : ('middle' === $align ? $extra / 2 : 0.0);
            $cellStyle = $fragment->style;
            $backgrounds = $fragment->backgrounds;
            // empty-cells: hide, in a separate table: a cell without content keeps its room and draws no border nor background
            if ('hide' === ($cell['box']->style['empty-cells'] ?? 'show') && 'collapse' !== ($style['border-collapse'] ?? 'separate') && self::isEmptyTableCell($cell['box'])) {
                $cellStyle = array_replace($cellStyle, ['background-color' => 'transparent', 'background-image' => 'none', 'border-top-style' => 'none', 'border-right-style' => 'none', 'border-bottom-style' => 'none', 'border-left-style' => 'none']);
                unset($cellStyle['background'], $cellStyle['border-style']);
                $backgrounds = [];
            }
            $rowChildren[$cell['row']][] = new Fragment($fragment->node, new Rect($fragment->bounds->x, $fragment->bounds->y, $fragment->bounds->width, $cellHeight), $cellStyle, null, array_map(fn (Fragment $child): Fragment => $this->translate($child, 0.0, $shift), $fragment->children), $fragment->image, $fragment->transform, $backgrounds, $fragment->run, $fragment->pseudoElement, $fragment->topLayer, $fragment->scroll, $fragment->borderImage, $fragment->anchor, $fragment->content, $fragment->surfaceBackground, $fragment->outline, $fragment->shadows, $fragment->fieldset, $collapsed[$cell['row']] ? new Rect(0.0, 0.0, 0.0, 0.0) : $fragment->clip, $fragment->mask, $fragment->paintOrder);
        }
        $rowFragments = [];
        foreach ($rows as $index => $row) {
            $rowFragments[] = new Fragment($row->node, new Rect($x, $y + $rowY[$index], $tableWidth, $heights[$index]), $this->tablePartStyle($row), null, $rowChildren[$index], null, null, [], null, $row->pseudoElement, $row->topLayer, null, null === $row->borderImage ? null : new BorderImageSource($row->borderImage), $row->anchor, null, null, null, null, null, $collapsed[$index] ? new Rect(0.0, 0.0, 0.0, 0.0) : null);
        }
        $children = $columnBackgrounds;
        $index = 0;
        foreach ($groups as $group) {
            $count = \count($group['rows']);
            $fragments = \array_slice($rowFragments, $index, $count);
            if (null === $group['box']) {
                array_push($children, ...$fragments);
            } elseif ($fragments) {
                $children[] = new Fragment($group['box']->node, new Rect($x, $y + $rowY[$index], $tableWidth, array_sum(\array_slice($heights, $index, $count)) + $gapY * max(0, \count(array_filter(\array_slice($collapsed, $index, $count), static fn (bool $hidden): bool => !$hidden)) - 1)), $this->tablePartStyle($group['box']), null, $fragments, null, null, [], null, $group['box']->pseudoElement, $group['box']->topLayer, null, null === $group['box']->borderImage ? null : new BorderImageSource($group['box']->borderImage), $group['box']->anchor);
            }
            $index += $count;
        }

        $source = $this->boxOrigins[$table] ?? $table;
        if (isset($this->collapsedTables[$source])) {
            array_push($children, ...$this->collapsedSegments($this->collapsedTables[$source], $widths, $heights, $x, $y));
        }

        return [$children, $offset, $tableWidth];
    }

    private static function tableSpan(Box $box, string $attribute): int
    {
        return $box->tableSpans[$attribute] ?? ($box->node instanceof \Dom\Element ? (int) ($box->node->getAttribute($attribute) ?? 1) : 1);
    }

    private static function isEmptyTableCell(Box $cell): bool
    {
        foreach ($cell->children as $child) {
            if ('none' === $child->display || \in_array($child->style['position'] ?? 'static', ['absolute', 'fixed'], true)) {
                continue;
            }
            $text = $child->text ?? ($child->node instanceof \Dom\Text ? $child->node->textContent : null);
            if (null === $text || $child->children || '' !== trim($text, " \t\n\r\f") || \in_array($child->style['white-space'] ?? 'normal', ['pre', 'pre-wrap', 'break-spaces'], true)) {
                return false;
            }
        }

        return true;
    }

    private function minimumWidth(Box $box, FontStyle $font, ?array &$paragraphMeasurement = null, float $inlineAdvance = 0.0, ?float $inlineBase = null, ?array &$indentMinimum = null): float
    {
        if (isset($box->style['-renderer-option-labels'])) {
            return $this->optionLabelsWidth($box, $font);
        }
        if (null !== $continuation = $this->inlineContinuations[$box] ?? null) {
            return $continuation->bounds->width;
        }

        if (null !== $inlineBase && !$this->inlineDecoration($box, $box->style)) {
            $inlineBase = null;
        }
        if (null !== $fieldsetWidth = $this->fieldsetBoxes[$box]['minimumContentWidth'] ?? null) {
            return $fieldsetWidth;
        }
        if ($this->isFieldset($box)) {
            return $this->fieldsetIntrinsic($box, $font, true);
        }
        if ('ruby-pair' === $box->display) {
            return $this->intrinsicWidth($box, $font);
        }
        if (null !== $contained = $this->containedSize($box->style, false, $this->viewportWidth, $font)) {
            return $contained;
        }
        if ($box->replacedContent instanceof \Symfony\Component\HtmlRenderer\Content\FragmentableContentInterface && (\in_array($box->style['white-space'] ?? 'normal', ['nowrap', 'pre'], true) || 'anywhere' !== ($box->style['overflow-wrap'] ?? '') && 'break-all' !== ($box->style['word-break'] ?? 'normal'))) {
            return $this->intrinsicWidth($box, $font);
        }
        if (null !== $box->replacedContent) {
            return null !== $box->replacedContent->getIntrinsicSize()->aspectRatio ? min($box->replacedContent->getIntrinsicSize()->minimumWidth, $this->imageIntrinsicWidth($box, $font, $box->replacedContent)) : $box->replacedContent->getIntrinsicSize()->minimumWidth;
        }
        if (null !== $box->image) {
            return $this->imageIntrinsicWidth($box, $font, $box->image);
        }
        if ('pre' === ($box->style['white-space'] ?? 'normal')) {
            return $this->intrinsicWidth($box, $font, $paragraphMeasurement, $inlineAdvance, $inlineBase);
        }
        if (null === $indentMinimum && isset($box->style['text-indent']) && null !== $indent = $this->textIndent($box, $box->style, 0.0, $font)) {
            $indentMinimum = [$indent[0], $indent[2], true];
        }
        $text = $box->text ?? ($box->node instanceof \Dom\Text ? $box->node->textContent : null);
        if (null !== $text) {
            if (isset($box->style['-renderer-paragraph-direction']) && !isset($box->style['-renderer-paragraph-isolate'])) {
                $font = self::paragraphFont($font, $box->style['-renderer-paragraph-direction']);
            }
            $text = self::preparedWhitespace($text, $box->style);
            if (\in_array($box->style['white-space'] ?? 'normal', ['nowrap', 'pre'], true)) {
                $tabs = 'pre' === ($box->style['white-space'] ?? '') && str_contains($text, "\t") ? $this->tabSize($box->style, $font) : null;
                $paragraphs = explode("\n", $text);

                return max(0.0, ...array_map(function (string $line, int $index) use ($font, $tabs, $inlineAdvance, $box, &$indentMinimum): float {
                    if ('plaintext' === ($box->style['unicode-bidi'] ?? 'normal')) {
                        $font = self::paragraphFont($font, LanguageDirection::firstStrong([$line]) ?? 'ltr');
                    }

                    $offset = null !== $indentMinimum && ($indentMinimum[2] || $indentMinimum[1]) ? $indentMinimum[0] : 0.0;
                    if (null !== $indentMinimum) {
                        $indentMinimum[2] = false;
                    }

                    return $offset + (null === $tabs ? $this->measureText($line, $font)->width : $this->tabWidth($line, $font, $tabs, 0 === $index ? $inlineAdvance : 0.0));
                }, $paragraphs, array_keys($paragraphs)));
            }
            $width = 0.0;
            foreach ($this->paragraphs($text, $box->style['white-space'] ?? 'normal') as $paragraphIndex => $paragraph) {
                if ($paragraphIndex > 0 && null !== $indentMinimum) {
                    $indentMinimum[2] = $indentMinimum[1];
                }
                if ('plaintext' === ($box->style['unicode-bidi'] ?? 'normal')) {
                    $font = self::paragraphFont($font, LanguageDirection::firstStrong([$paragraph]) ?? 'ltr');
                }
                foreach ($this->breakTokens($paragraph, $font, 'anywhere' === ($box->style['overflow-wrap'] ?? '') ? 'break-all' : ($box->style['word-break'] ?? 'normal'), $paragraphMeasurement) as $word) {
                    $hyphenated = $this->hyphenate($word, $box, $box->style);
                    $parts = explode("\u{00AD}", $hyphenated);
                    $allowed = \count($parts) > 1 ? $this->atomicBreaks($hyphenated, $font) : null;
                    $piece = '';
                    $boundary = 0;
                    foreach ($parts as $index => $part) {
                        $piece .= $part;
                        $boundary += LineBreaks::graphemeCount($part);
                        if ($index < \count($parts) - 1 && null !== $allowed && !isset($allowed[$boundary])) {
                            continue;
                        }
                        $offset = 0.0;
                        if (null !== $indentMinimum && $indentMinimum[2] && '' !== trim($piece)) {
                            $offset = $indentMinimum[0];
                            $indentMinimum[2] = false;
                        }
                        $width = max($width, $offset + $this->measureText(rtrim($piece).($index < \count($parts) - 1 ? $this->hyphenCharacter($box->style) : ''), $font)->width);
                        $piece = '';
                    }
                }
            }

            return $width;
        }
        if ('nowrap' === ($box->style['white-space'] ?? 'normal') && $this->uniformNowrapInline($box)) {
            return $this->intrinsicWidth($box, $font, $paragraphMeasurement, $inlineAdvance, $inlineBase);
        }
        $width = 0.0;
        $nowrapRowFlex = \in_array($box->display, ['flex', 'inline-flex'], true) && !str_starts_with($box->style['flex-direction'] ?? 'row', 'column') && 'nowrap' === ($box->style['flex-wrap'] ?? 'nowrap');
        $flexItems = 0;
        $base = $inlineBase ?? $this->intrinsicContentBase($box, $font);
        foreach ('plaintext' === ($box->style['unicode-bidi'] ?? 'normal') ? $this->plaintextChildren($box) : $box->children as $child) {
            if (isset($box->style['text-indent'])) {
                $child = $this->indentFlexBox($child, $box->style);
            }
            if (str_contains($box->display, 'list-item') && 'marker' === $child->pseudoElement && 'inside' !== ($child->style['list-style-position'] ?? $box->style['list-style-position'] ?? 'outside')) {
                continue;
            }
            if ($nowrapRowFlex && (null !== $child->topLayer || \in_array($child->style['position'] ?? 'static', ['absolute', 'fixed'], true))) {
                continue;
            }
            if ('none' !== $child->display) {
                ++$flexItems;
                $childFont = $this->font($child->style, ['font-family' => $font->family, 'font-size' => $font->size.'px', 'line-height' => $font->lineHeight.'px', 'font-weight' => (string) $font->weight, 'direction' => $font->direction, 'font-style' => $font->style, 'font-variant-caps' => $font->variantCaps, 'font-variant-numeric' => $font->variantNumeric, 'font-variant-position' => $font->variantPosition, 'letter-spacing' => $font->letterSpacing.'px', 'word-spacing' => $font->wordSpacing.'px']);
                if (null !== $indentMinimum && \in_array($child->display, ['inline', 'ruby'], true)) {
                    $contribution = $this->intrinsicChildContribution($child, $childFont, $base, true, 0.0, null, $inlineBase, null, $indentMinimum);
                } else {
                    $contribution = $this->intrinsicChildContribution($child, $childFont, $base, true, 0.0, null, $inlineBase);
                    if (null !== $indentMinimum && 'line-break' === $child->display) {
                        $indentMinimum[2] = $indentMinimum[1];
                    }
                }
                $width = $nowrapRowFlex ? $width + $contribution : max($width, $contribution);
            }
        }

        if ($nowrapRowFlex && $flexItems > 1) {
            $gaps = \Symfony\Component\HtmlRenderer\Css\ValueTokenizer::split($box->style['gap'] ?? '0');
            $gap = max(0.0, $this->length($box->style['column-gap'] ?? $gaps[1] ?? $gaps[0] ?? '0', $base ?? 0.0, $font, 'column-gap') ?? 0.0);
            $width += ($flexItems - 1) * $gap;
        }

        return $width;
    }

    /** @param (\Closure(Fragment): Fragment)|null $childTransform */
    private function translate(Fragment $fragment, float $x, float $y, ?\Closure $childTransform = null): Fragment
    {
        $bounds = $fragment->bounds;
        $translated = new Fragment($fragment->node, new Rect($bounds->x + $x, $bounds->y + $y, $bounds->width, $bounds->height), $fragment->style, $fragment->text, array_map($childTransform ?? fn (Fragment $child): Fragment => $this->translate($child, $x, $y), $fragment->children), $fragment->image, null === $fragment->transform ? null : Transform::moved($fragment->transform, $x, $y), $fragment->backgrounds, $fragment->run, $fragment->pseudoElement, $fragment->topLayer, $fragment->scroll?->moved($x, $y), $fragment->borderImage, $fragment->anchor, $fragment->content, $fragment->surfaceBackground, $fragment->outline, $fragment->shadows, $fragment->fieldset, $fragment->clip, $fragment->mask, $fragment->paintOrder);
        if (isset($this->positionedBoxes[$fragment])) {
            $this->positionedBoxes[$translated] = $this->positionedBoxes[$fragment];
        }
        if (isset($this->anchorSources[$fragment])) {
            $this->anchorSources[$translated] = $this->anchorSources[$fragment];
        }

        return $translated;
    }

    /**
     * @return array{box: Box, raise: float, exclusion: float, side: string, offset: float, width: float, height: float, align: bool}|null
     */
    private function initialLetterBox(Box $box, FontStyle $bodyFont, array $inherited): ?array
    {
        if (null === $box->text || '' === $box->text || null === $parameters = \Symfony\Component\HtmlRenderer\Text\InitialLetter::parameters($box->style['initial-letter'] ?? 'normal')) {
            return null;
        }
        [$size, $sink] = $parameters;
        $font = $this->font($box->style, $inherited);
        $bodyMetrics = $this->measureText('H', $bodyFont);
        $cap = $bodyMetrics->capHeight ?? $bodyMetrics->ascent;
        $fontMetrics = $this->measureText('H', $font);
        $initialCap = $fontMetrics->capHeight ?? $fontMetrics->ascent;
        $lineHeight = $this->layoutMetrics?->constrainLength($bodyFont->lineHeight, 'initial-letter-line-height', true, $bodyFont) ?? $bodyFont->lineHeight;
        $height = ($size - 1) * $lineHeight + $cap;
        $raise = max(0.0, $size - $sink) * $lineHeight;
        $exclusion = $raise + $sink * $lineHeight;
        $usedSize = $initialCap > 0 ? $font->size * $height / $initialCap : $font->size;
        if (!is_finite($height) || !is_finite($raise) || !is_finite($exclusion) || !is_finite($usedSize) || $usedSize < 0) {
            return null;
        }
        $usedFont = new FontStyle($font->family, $usedSize, $usedSize, $font->weight, $font->direction, $font->style, $font->letterSpacing, $font->wordSpacing, $font->variantCaps, $font->variantNumeric, $font->variantPosition);
        if ($this->textMeasurer instanceof \Symfony\Component\HtmlRenderer\Font\InitialLetterTextMeasurerInterface) {
            $usedFont = $this->textMeasurer->fitInitialLetter($font, $height);
        }
        $usedCap = $this->measureText('H', $usedFont);
        $usedCap = $usedCap->capHeight ?? $usedCap->ascent;
        $metrics = $this->measureText($box->text, $usedFont);
        $ink = $metrics->inkBounds ?? new Rect(0.0, -$metrics->ascent, $metrics->width, $metrics->ascent + $metrics->descent);
        $left = $this->layoutMetrics?->constrainLength($ink->x, 'initial-letter-ink-start', false, $usedFont) ?? $ink->x;
        $right = $this->layoutMetrics?->constrainLength($ink->x + $ink->width, 'initial-letter-ink-end', false, $usedFont) ?? $ink->x + $ink->width;
        $top = $this->layoutMetrics?->constrainLength($ink->y, 'initial-letter-ink-start', true, $usedFont) ?? $ink->y;
        $bottom = $this->layoutMetrics?->constrainLength($ink->y + $ink->height, 'initial-letter-ink-end', true, $usedFont) ?? $ink->y + $ink->height;
        $ink = new Rect($left, $top, max(0.0, $right - $left), max(0.0, $bottom - $top));
        $offset = self::textBaseline($bodyFont, $bodyMetrics) - $cap + $usedCap + $ink->y;
        $style = $box->style;
        $floating = \in_array($style['float'] ?? 'none', ['left', 'right'], true);
        $side = $floating ? $style['float'] : ('rtl' === $bodyFont->direction ? 'right' : 'left');
        if ($floating) {
            $offset = 0.0;
        }
        $style['white-space'] = 'nowrap';
        $style['position'] = 'static';
        $copy = $this->copiedBox($box, new Box($box->node, $box->display, $style, $box->children, $box->text, $box->image, $box->selection, $box->pseudoElement, $box->topLayer, $box->borderImage, $box->anchor, $box->replacedContent, $box->anchorReferences, $box->positionTries, $box->tableSpans));
        $this->initialLetters ??= new \WeakMap();
        $this->initialLetters[$copy] = ['font' => $usedFont, 'ink' => $ink, 'advance' => $metrics->width, 'ascent' => $metrics->ascent, 'logicalHeight' => $fontMetrics->ascent + $fontMetrics->descent];

        return ['box' => $copy, 'raise' => $raise, 'exclusion' => $exclusion, 'side' => $side, 'offset' => $offset, 'width' => $ink->width, 'height' => $ink->height, 'align' => !$floating];
    }

    private function font(array $style, array $inherited): FontStyle
    {
        // Siblings share their computed style arrays, so the last inputs usually come again
        if (null !== $this->lastFont && $style === $this->lastFont[0] && $inherited === $this->lastFont[1]) {
            return $this->lastFont[2];
        }
        // Inputs listed in another order only miss the cache
        $own = array_intersect_key($style, self::FONT_KEYS);
        $parent = array_intersect_key($inherited, self::FONT_KEYS);
        $key = [$own, $parent];
        foreach ($key as $values) {
            foreach ($values as $value) {
                if (!\is_scalar($value) && null !== $value || \is_string($value) && \strlen($value) > 256) {
                    $key = null;
                    break 2;
                }
            }
        }
        $key = null === $key ? null : serialize($key);
        if (null !== $key && isset($this->fonts[$key])) {
            $this->lastFont = [$style, $inherited, $this->fonts[$key]];

            return $this->fonts[$key];
        }
        $family = $style['font-family'] ?? $inherited['font-family'] ?? 'sans-serif';
        $weight = (float) ($style['font-weight'] ?? $inherited['font-weight'] ?? 400);
        $direction = $style['direction'] ?? $inherited['direction'] ?? 'ltr';
        $fontStyle = strtolower(trim($style['font-style'] ?? $inherited['font-style'] ?? 'normal'));
        $fontStyle = \in_array($fontStyle, ['normal', 'italic', 'oblique'], true) ? $fontStyle : 'normal';
        $variantCaps = $style['font-variant-caps'] ?? $inherited['font-variant-caps'] ?? 'normal';
        $variantNumeric = $style['font-variant-numeric'] ?? $inherited['font-variant-numeric'] ?? 'normal';
        $variantPosition = $style['font-variant-position'] ?? $inherited['font-variant-position'] ?? 'normal';
        $parentSize = (float) ($inherited['font-size'] ?? 16);
        $parentFont = new FontStyle($inherited['font-family'] ?? $family, $parentSize, (float) ($inherited['line-height'] ?? $parentSize * 1.2), (float) ($inherited['font-weight'] ?? $weight), $inherited['direction'] ?? $direction, $inherited['font-style'] ?? $fontStyle, 0.0, 0.0, $inherited['font-variant-caps'] ?? 'normal', $inherited['font-variant-numeric'] ?? 'normal', $inherited['font-variant-position'] ?? 'normal');
        $size = $this->length($style['font-size'] ?? $parentSize.'px', $parentSize, $parentFont, 'font-size') ?? $parentSize;
        $metricsFont = new FontStyle($family, max(0.0, $size), max(0.0, $size * 1.2), $weight, $direction, $fontStyle, 0.0, 0.0, $variantCaps, $variantNumeric, $variantPosition);
        $line = $style['line-height'] ?? 'normal';
        $lineHeight = 'normal' === $line ? ($this->measureText('', $metricsFont)->normalLineHeight ?? $size * 1.2) : (is_numeric($line) && !isset($inherited['line-height']) ? (float) $line * $size : ($this->length($line, $size, $metricsFont, 'line-height', true) ?? $size * 1.2));

        $letterSpacing = $this->length($style['letter-spacing'] ?? $inherited['letter-spacing'] ?? 'normal', 0.0, $metricsFont, 'letter-spacing') ?? 0.0;
        $wordSpacing = $this->length($style['word-spacing'] ?? $inherited['word-spacing'] ?? 'normal', 0.0, $metricsFont, 'word-spacing') ?? 0.0;
        $font = new FontStyle($family, max(0.0, $size), max(0.0, $lineHeight), $weight, $direction, $fontStyle, $letterSpacing, $wordSpacing, $variantCaps, $variantNumeric, $variantPosition);
        $lineHeight = $this->layoutMetrics?->constrainLength($font->lineHeight, 'line-height', true, $font) ?? $font->lineHeight;

        $font = $lineHeight === $font->lineHeight ? $font : new FontStyle($font->family, $font->size, max(0.0, $lineHeight), $font->weight, $font->direction, $font->style, $font->letterSpacing, $font->wordSpacing, $font->variantCaps, $font->variantNumeric, $font->variantPosition);
        if (null !== $key && \strlen($key) <= 4096 && \count($this->fonts) < 64) {
            $this->fonts[$key] = $font;
            $this->lastFont = [$style, $inherited, $font];
        }

        return $font;
    }

    /** @return array{float, float, float, float} */
    private function borders(array $style, float $base, FontStyle $font): array
    {
        $key = null;
        if (null !== $this->geometryCache) {
            $key = $this->geometryCacheKey($style, self::GEOMETRY_INPUTS['borders'], 'borders', $base, $font);
            if (null !== $key && isset($this->geometryCache[$key])) {
                return $this->geometryCache[$key];
            }
        }

        $values = \Symfony\Component\HtmlRenderer\Css\ValueTokenizer::split($style['border-width'] ?? '0');
        $values = match (\count($values)) {
            1 => [$values[0], $values[0], $values[0], $values[0]],
            2 => [$values[0], $values[1], $values[0], $values[1]],
            3 => [$values[0], $values[1], $values[2], $values[1]],
            default => [...\array_slice($values, 0, 4), ...array_fill(0, max(0, 4 - \count($values)), '0')],
        };
        foreach (['top', 'right', 'bottom', 'left'] as $index => $edge) {
            $value = $style['border-'.$edge.'-width'] ?? $values[$index];
            if (!isset($style['border-width']) && !isset($style['border-'.$edge.'-width']) && (isset($style['border-style']) || isset($style['border-'.$edge.'-style']))) {
                $value = 'medium';
            }
            $value = match ($value) {
                'thin' => '1px',
                'medium' => '3px',
                'thick' => '5px',
                default => $value,
            };
            $borderStyle = $style['border-'.$edge.'-style'] ?? $style['border-style'] ?? 'solid';
            $purpose = ('1' === ($style['-renderer-inline-decoration'] ?? null) ? 'inline-border-' : 'border-').$edge.'-width';
            $values[$index] = \in_array($borderStyle, ['none', 'hidden'], true) ? 0.0 : max(0.0, $this->length($value, $base, $font, $purpose, \in_array($edge, ['top', 'bottom'], true)) ?? 0.0);
        }

        if (null !== $key) {
            $this->rememberGeometry($key, $values);
        }

        return $values;
    }

    /** @return array{float, float, float, float} */
    private function edges(array $style, string $property, float $base, FontStyle $font): array
    {
        $key = null;
        if (null !== $this->geometryCache && isset(self::GEOMETRY_INPUTS[$property])) {
            $key = $this->geometryCacheKey($style, self::GEOMETRY_INPUTS[$property], 'edges:'.$property, $base, $font);
            if (null !== $key && isset($this->geometryCache[$key])) {
                return $this->geometryCache[$key];
            }
        }

        $values = preg_split('/\s+/', trim($style[$property] ?? '0')) ?: ['0'];
        $values = match (\count($values)) {
            1 => [$values[0], $values[0], $values[0], $values[0]],
            2 => [$values[0], $values[1], $values[0], $values[1]],
            3 => [$values[0], $values[1], $values[2], $values[1]],
            default => \array_slice($values, 0, 4),
        };
        foreach (['top', 'right', 'bottom', 'left'] as $i => $edge) {
            $values[$i] = $this->length($style[$property.'-'.$edge] ?? $values[$i], $base, $font, $property.'-'.$edge, \in_array($edge, ['top', 'bottom'], true)) ?? 0.0;
            if ('padding' === $property) {
                $values[$i] = max(0.0, $values[$i]);
            }
        }

        if (null !== $key) {
            $this->rememberGeometry($key, $values);
        }

        return $values;
    }

    private function inlineOuterWidth(Box $box, float $width, FontStyle $font, float $inlineAdvance = 0.0): float
    {
        if (null !== $continuation = $this->inlineContinuations[$box] ?? null) {
            return $this->inlineAdvances[$box] ?? $continuation->bounds->width;
        }
        $measurement = null;
        $margin = $this->edges($box->style, 'margin', $width, $font);
        $padding = $this->padding($box, $box->style, $width, $font);
        $border = $this->borders($box->style, $width, $font);
        $chrome = $padding[1] + $padding[3] + $border[1] + $border[3];
        $available = max(0.0, $width - $margin[1] - $margin[3] - $chrome);
        $intrinsic = $this->intrinsicKeywordWidth($box, $font, $box->style['width'] ?? 'auto', $available, $width, $chrome);
        $specified = $this->length($box->style['width'] ?? 'auto', $width, $font, 'width');
        $borderWidth = null !== $intrinsic ? $intrinsic + $chrome : (null !== $specified ? $specified + ('border-box' === ($box->style['box-sizing'] ?? '') ? 0.0 : $chrome) : $this->intrinsicWidth($box, $font, $measurement, $inlineAdvance + $padding['rtl' === $font->direction ? 1 : 3] + $border['rtl' === $font->direction ? 1 : 3], $box->children && $this->inlineDecoration($box, $box->style) ? $width : null) + $chrome);

        return $this->constrain($borderWidth, $box->style, 'width', $width, $font, $chrome) + $margin[1] + $margin[3];
    }

    private function intrinsicKeywordWidth(Box $box, FontStyle $font, string $value, float $available, float $base, float $chrome = 0.0): ?float
    {
        if (false === stripos($value, 'content')) {
            return null;
        }
        $value = strtolower(trim($value));
        if (str_starts_with($value, '-')) {
            $value = (string) preg_replace('/^-(?:webkit|moz)-/', '', $value);
        }
        if ('min-content' === $value) {
            return $this->minimumWidth($box, $font);
        }
        if ('max-content' === $value) {
            return $this->intrinsicWidth($box, $font);
        }
        if (preg_match('/^fit-content\((.+)\)$/s', $value, $match)) {
            $available = $this->length($match[1], $base, $font, 'width');
            if (null === $available || $available < 0) {
                return null;
            }
            if ('border-box' === ($box->style['box-sizing'] ?? '')) {
                $available = max(0.0, $available - $chrome);
            }
        } elseif ('fit-content' !== $value) {
            return null;
        }

        return min($this->intrinsicWidth($box, $font), max($this->minimumWidth($box, $font), $available));
    }

    private function imageRatio(Box $box): ?float
    {
        $value = strtolower(trim($box->style['aspect-ratio'] ?? 'auto'));
        if (preg_match('/(?:^|\s)auto(?:$|\s)/', $value)) {
            return null;
        }
        $ratio = \Symfony\Component\HtmlRenderer\Css\MediaQuery::ratio($value);

        return null !== $ratio && $ratio > 0 && is_finite($ratio) ? $ratio : null;
    }

    /** Intrinsic contributions are content-box sizes; percentages need a definite containing axis. */
    private function imageIntrinsicWidth(Box $box, FontStyle $font, ImageResource|ReplacedContentInterface $content, ?float $baseWidth = null, ?float $baseHeight = null): float
    {
        $style = $box->style;
        $intrinsic = null;
        if ($content instanceof ImageResource) {
            $naturalWidth = $content->width;
            $naturalRatio = $content->width / $content->height;
        } else {
            $intrinsic = $content->getIntrinsicSize();
            $naturalWidth = $intrinsic->preferredWidth;
            $naturalRatio = $intrinsic->aspectRatio;
        }
        $padding = $this->padding($box, $style, $baseWidth ?? $this->viewportWidth, $font);
        $border = $this->borders($style, $baseWidth ?? $this->viewportWidth, $font);
        $horizontal = $padding[1] + $padding[3] + $border[1] + $border[3];
        $vertical = $padding[0] + $padding[2] + $border[0] + $border[2];
        $borderBox = 'border-box' === ($style['box-sizing'] ?? '');
        $widthValue = $style['width'] ?? 'auto';
        $width = null === $baseWidth && str_contains($widthValue, '%') ? null : $this->length($widthValue, $baseWidth ?? $this->viewportWidth, $font, 'width');
        if (null !== $width) {
            return max(0.0, $width - ($borderBox ? $horizontal : 0.0));
        }
        $heightValue = $style['height'] ?? 'auto';
        $height = null === $baseHeight && str_contains($heightValue, '%') ? null : $this->length($heightValue, $baseHeight ?? $this->viewportHeight, $font, 'height', true);
        $ratio = $this->imageRatio($box);
        $heightStyle = $style;
        if (null === $baseHeight) {
            foreach (['min-height', 'max-height'] as $property) {
                if (str_contains($heightStyle[$property] ?? '', '%')) {
                    unset($heightStyle[$property]);
                }
            }
        }
        if (null === $height) {
            $naturalWidth = null !== $intrinsic ? $naturalWidth : ($this->length($naturalWidth.'px', $baseWidth ?? $this->viewportWidth, $font, 'width') ?? 0.0);
            if (\in_array($heightStyle['min-height'] ?? 'auto', ['auto', '0', '0px'], true) && \in_array($heightStyle['max-height'] ?? 'none', ['none', 'auto'], true)) {
                return $naturalWidth;
            }
            if (null !== $ratio && $borderBox) {
                $borderHeight = ($naturalWidth + $horizontal) / $ratio;
            } else {
                $naturalHeight = null !== $intrinsic && null === $ratio ? $intrinsic->height : $naturalWidth / ($ratio ?? $naturalRatio);
                $naturalHeight = $this->layoutMetrics?->constrainLength($naturalHeight, 'height', true) ?? $naturalHeight;
                $borderHeight = $naturalHeight + $vertical;
            }
            $bounded = $this->constrain($borderHeight, $heightStyle, 'height', $baseHeight ?? $this->viewportHeight, $font, $vertical);
            if ($bounded === $borderHeight) {
                return $naturalWidth;
            }
            $borderHeight = $bounded;
        } else {
            $borderHeight = $this->constrain($height + ($borderBox ? 0.0 : $vertical), $heightStyle, 'height', $baseHeight ?? $this->viewportHeight, $font, $vertical);
        }
        $width = null !== $ratio && $borderBox ? max(0.0, $borderHeight * $ratio - $horizontal) : max(0.0, $borderHeight - $vertical) * ($ratio ?? $naturalRatio);

        return $this->layoutMetrics?->constrainLength($width, 'width', false) ?? $width;
    }

    private function intrinsicWidth(Box $box, FontStyle $font, ?array &$paragraphMeasurement = null, float $inlineAdvance = 0.0, ?float $inlineBase = null): float
    {
        if (isset($box->style['-renderer-option-labels'])) {
            return $this->optionLabelsWidth($box, $font);
        }
        if (null !== $continuation = $this->inlineContinuations[$box] ?? null) {
            return $continuation->bounds->width;
        }

        if (null !== $inlineBase && !$this->inlineDecoration($box, $box->style)) {
            $inlineBase = null;
        }
        if (null !== $fieldsetWidth = $this->fieldsetBoxes[$box]['preferredContentWidth'] ?? null) {
            return $fieldsetWidth;
        }
        if ($this->isFieldset($box)) {
            return $this->fieldsetIntrinsic($box, $font, false);
        }
        if (null !== $contained = $this->containedSize($box->style, false, $this->viewportWidth, $font)) {
            return $contained;
        }
        if (null !== $box->replacedContent) {
            return null !== $box->replacedContent->getIntrinsicSize()->aspectRatio ? $this->imageIntrinsicWidth($box, $font, $box->replacedContent) : $box->replacedContent->getIntrinsicSize()->preferredWidth;
        }
        if (null !== $box->image) {
            return $this->imageIntrinsicWidth($box, $font, $box->image);
        }
        $indent = isset($box->style['text-indent']) ? $this->textIndent($box, $box->style, 0.0, $font) : null;
        $text = $box->text ?? ($box->node instanceof \Dom\Text ? $box->node->textContent : null);
        if (null !== $text) {
            if (isset($box->style['-renderer-paragraph-direction']) && !isset($box->style['-renderer-paragraph-isolate'])) {
                $font = self::paragraphFont($font, $box->style['-renderer-paragraph-direction']);
            }
            $text = self::preparedWhitespace($text, $box->style);
            if ('1' === ($box->style['-renderer-collapse-leading-space'] ?? null)) {
                $text = ltrim($text, 'pre-line' === ($box->style['white-space'] ?? 'normal') ? " \t\r\f" : " \t\r\n\f");
            }
            $paragraphs = $this->paragraphs(str_replace("\u{00AD}", '', $text), $box->style['white-space'] ?? 'normal');

            $tabs = \in_array($box->style['white-space'] ?? 'normal', ['pre', 'pre-wrap', 'break-spaces'], true) && str_contains($text, "\t") ? $this->tabSize($box->style, $font) : null;

            return max(0.0, ...array_map(function (string $paragraph, int $index) use ($font, &$paragraphMeasurement, $tabs, $inlineAdvance, $box, $indent): float {
                if ('plaintext' === ($box->style['unicode-bidi'] ?? 'normal')) {
                    $font = self::paragraphFont($font, LanguageDirection::firstStrong([$paragraph]) ?? 'ltr');
                }

                $offset = null === $indent ? 0.0 : $indent[0 === $index || $indent[2] ? 0 : 1];

                return $offset + (null === $tabs ? $this->paragraphMetrics($paragraph, $font, $paragraphMeasurement)->width : $this->tabWidth($paragraph, $font, $tabs, 0 === $index ? $inlineAdvance : 0.0));
            }, $paragraphs, array_keys($paragraphs)));
        }
        $width = $inline = 0.0;
        $indentFirst = true;
        $hasInline = false;
        $flexItems = 0;
        $base = $inlineBase ?? $this->intrinsicContentBase($box, $font);
        $blockFlow = \in_array($box->display, ['block', 'flow-root', 'list-item', 'inline', 'inline-block', 'table-cell', 'table-caption'], true);
        $children = 'plaintext' === ($box->style['unicode-bidi'] ?? 'normal') ? $this->plaintextChildren($box) : $box->children;
        if ($blockFlow) {
            $children = $this->preservedChildren($children);
        }
        $floatItems = \in_array($box->display, ['block', 'flow-root', 'list-item', 'inline-block'], true) && 'horizontal-tb' === ($box->style['writing-mode'] ?? 'horizontal-tb') && array_all($children, static function (Box $child): bool {
            if ('none' === $child->display || null !== $child->topLayer || \in_array($child->style['position'] ?? 'static', ['absolute', 'fixed'], true)) {
                return true;
            }
            if (!\in_array($child->style['float'] ?? 'none', ['left', 'right'], true) || 'horizontal-tb' !== ($child->style['writing-mode'] ?? 'horizontal-tb')) {
                return false;
            }
            foreach (array_intersect_key($child->style, self::GEOMETRY_INPUTS['margin'] + self::GEOMETRY_INPUTS['padding'] + ['width' => true, 'min-width' => true, 'max-width' => true]) as $value) {
                foreach (\Symfony\Component\HtmlRenderer\Css\ValueTokenizer::split($value) as $token) {
                    if (str_contains($token, '%') || str_contains($token, '(') || str_starts_with($token, '-')) {
                        return false;
                    }
                }
            }

            return true;
        }) ? [] : null;
        $mixed = null;
        $mixedChecked = null !== $floatItems;
        $mixedPrefixSafe = true;
        $mixedPrefixInline = $mixedPrefixWidth = 0.0;
        $position = -1;
        foreach ($children as $child) {
            ++$position;
            if (isset($box->style['text-indent'])) {
                $child = $this->indentFlexBox($child, $box->style);
            }
            if ($blockFlow && 'line-break' === $child->display) {
                $width = max($width, $inline);
                $inline = 0.0;
                $hasInline = false;
                $indentFirst = false;
                continue;
            }
            if (str_contains($box->display, 'list-item') && 'marker' === $child->pseudoElement && 'inside' !== ($child->style['list-style-position'] ?? $box->style['list-style-position'] ?? 'outside')) {
                continue;
            }
            if ('none' === $child->display || null !== $child->topLayer || \in_array($child->style['position'] ?? 'static', ['absolute', 'fixed'], true)) {
                continue;
            }
            if (null === $floatItems && !$mixedChecked && \in_array($child->style['float'] ?? 'none', ['left', 'right'], true)) {
                $mixedChecked = true;
                $facts = [];
                $sides = 0;
                $inlineSeen = $hasMixedBand = false;
                $eligible = $mixedPrefixSafe && \in_array($box->display, ['block', 'flow-root', 'list-item', 'inline-block'], true) && 'horizontal-tb' === ($box->style['writing-mode'] ?? 'horizontal-tb') && !isset($box->style['text-indent']);
                foreach ($box->style as $property => $value) {
                    if (null !== \ReflectionReference::fromArrayElement($box->style, $property)) {
                        $eligible = false;
                        break;
                    }
                }
                $partPosition = -1;
                foreach ($children as $index => $part) {
                    ++$partPosition;
                    if (!$eligible || null !== \ReflectionReference::fromArrayElement($children, $index)) {
                        $eligible = false;
                        break;
                    }
                    if (\array_key_exists('position', $part->style) && null !== \ReflectionReference::fromArrayElement($part->style, 'position')) {
                        $eligible = false;
                        break;
                    }
                    if ('none' === $part->display || null !== $part->topLayer || \in_array($part->style['position'] ?? 'static', ['absolute', 'fixed'], true)) {
                        continue;
                    }
                    $side = $part->style['float'] ?? 'none';
                    $clear = $part->style['clear'] ?? 'none';
                    $bits = match ($clear) {
                        'left' => 1, 'right' => 2, 'both' => 3, default => 0,
                    };
                    $role = \in_array($side, ['left', 'right'], true) ? $side : (\in_array($part->display, ['inline', 'inline-block', 'inline-flex', 'inline-grid', 'inline-table', 'ruby', 'ruby-pair'], true) ? 'inline' : 'break');
                    $pending = [$part];
                    while ($pending) {
                        $check = array_pop($pending);
                        foreach ($check->style as $property => $value) {
                            if (null !== \ReflectionReference::fromArrayElement($check->style, $property)) {
                                $eligible = false;
                                break 2;
                            }
                        }
                        if ('horizontal-tb' !== ($check->style['writing-mode'] ?? 'horizontal-tb') || 'none' !== ($check->style['shape-outside'] ?? 'none') || isset($check->style['text-indent'])) {
                            $eligible = false;
                            break;
                        }
                        foreach (array_intersect_key($check->style, self::GEOMETRY_INPUTS['margin'] + self::GEOMETRY_INPUTS['padding'] + ['width' => true, 'min-width' => true, 'max-width' => true]) as $value) {
                            foreach (\Symfony\Component\HtmlRenderer\Css\ValueTokenizer::split($value) as $token) {
                                if (str_contains($token, '%') || str_contains($token, '(') || str_starts_with($token, '-')) {
                                    $eligible = false;
                                    break 3;
                                }
                            }
                        }
                        if ('inline' === $role) {
                            if (null !== $check->replacedContent || null !== $check->image || !\in_array($check->display, ['inline', 'none'], true) || 'none' !== ($check->style['float'] ?? 'none') || !\in_array($check->style['white-space'] ?? 'normal', ['normal', 'nowrap'], true) || null !== $check->text && str_contains($check->text, "\t")) {
                                $eligible = false;
                                break;
                            }
                            foreach ($check->children as $key => $nested) {
                                if (null !== \ReflectionReference::fromArrayElement($check->children, $key)) {
                                    $eligible = false;
                                    break 2;
                                }
                                $pending[] = $nested;
                            }
                        }
                    }
                    if (!$eligible) {
                        break;
                    }
                    if (\in_array($role, ['left', 'right'], true)) {
                        if ($bits & $sides && ($inlineSeen || 3 === $sides && 3 !== $bits)) {
                            $eligible = false;
                            break;
                        }
                        $sides &= ~$bits;
                        $bit = 'left' === $role ? 1 : 2;
                        if ($inlineSeen && $sides & $bit) {
                            $eligible = false;
                            break;
                        }
                        $sides |= $bit;
                        $hasMixedBand = $hasMixedBand || $inlineSeen;
                    } elseif ('inline' === $role) {
                        $inlineSeen = true;
                        $hasMixedBand = $hasMixedBand || 0 !== $sides;
                    } else {
                        $sides = 0;
                        $inlineSeen = false;
                    }
                    if ($partPosition >= $position) {
                        $facts[$partPosition] = [$role, $clear, 0.0, $font, $part];
                    }
                }
                if ($eligible && $hasMixedBand) {
                    $mixed = $facts;
                    $mixedPrefixInline = $inline;
                    $mixedPrefixWidth = $width;
                }
                unset($facts);
            }
            ++$flexItems;
            $childFont = $this->font($child->style, ['font-family' => $font->family, 'font-size' => $font->size.'px', 'line-height' => $font->lineHeight.'px', 'font-weight' => (string) $font->weight, 'direction' => $font->direction, 'font-style' => $font->style, 'font-variant-caps' => $font->variantCaps, 'font-variant-numeric' => $font->variantNumeric, 'font-variant-position' => $font->variantPosition, 'letter-spacing' => $font->letterSpacing.'px', 'word-spacing' => $font->wordSpacing.'px']);
            $inflexibleBasis = null;
            if (\in_array($box->display, ['flex', 'inline-flex'], true) && !str_starts_with($box->style['flex-direction'] ?? 'row', 'column') && 'horizontal-tb' === ($box->style['writing-mode'] ?? 'horizontal-tb')) {
                $flex = \Symfony\Component\HtmlRenderer\Css\ValueTokenizer::split($child->style['flex'] ?? '0 1 auto');
                if (['none'] === $flex) {
                    $flex = ['0', '0', 'auto'];
                } elseif (['auto'] === $flex) {
                    $flex = ['1', '1', 'auto'];
                }
                $shrink = max(0.0, (float) ($child->style['flex-shrink'] ?? (isset($flex[1]) && is_numeric($flex[1]) ? $flex[1] : 1)));
                $basis = $child->style['flex-basis'] ?? $flex[2] ?? (isset($flex[1]) && !is_numeric($flex[1]) ? $flex[1] : '0%');
                $basis = 'auto' === $basis ? ($child->style['width'] ?? 'auto') : $basis;
                if (0.0 === $shrink && !str_contains($basis, '%')) {
                    $inflexibleBasis = $this->length($basis, $base ?? 0.0, $childFont, 'flex-basis');
                }
            }
            $outer = $this->intrinsicChildContribution($child, $childFont, $base, false, $inlineAdvance + $inline, null, $inlineBase, $inflexibleBasis);
            $mixedPrefixSafe = $mixedPrefixSafe && is_finite($outer) && $outer >= 0.0;
            if (null !== $mixed) {
                if (!$mixedPrefixSafe) {
                    $mixed = null;
                } else {
                    $mixed[$position][2] = $outer;
                    $mixed[$position][3] = $childFont;
                }
            }
            if (null !== $floatItems) {
                if (!is_finite($outer) || $outer < 0.0) {
                    $floatItems = null;
                } else {
                    $floatItems[] = [$child, $childFont, $outer];
                }
            }
            if ('ruby-pair' === $box->display) {
                $width = max($width, $outer);
                continue;
            }
            if (!$blockFlow || \in_array($child->display, ['inline', 'inline-block', 'inline-flex', 'inline-grid', 'inline-table', 'ruby', 'ruby-pair'], true) || \in_array($child->style['float'] ?? 'none', ['left', 'right'], true)) {
                if (!$hasInline && null !== $indent && 'none' === ($child->style['float'] ?? 'none')) {
                    $inline += $indent[$indentFirst || $indent[2] ? 0 : 1];
                    $hasInline = true;
                }
                $inline += $outer;
            } else {
                $width = max($width, $inline, $outer);
                $inline = 0.0;
                $hasInline = false;
                $indentFirst = false;
            }
        }

        $floatWidth = null;
        if (null !== $floatItems) {
            $floatRuns = ['left' => 0.0, 'right' => 0.0];
            $floatWidth = 0.0;
            foreach ($floatItems as [$child, $childFont, $outer]) {
                foreach (match ($child->style['clear'] ?? 'none') {
                    'left' => ['left'],
                    'right' => ['right'],
                    'both' => ['left', 'right'],
                    default => [],
                } as $side) {
                    $floatRuns[$side] = 0.0;
                }
                $gap = $this->floatGap($child, $childFont);
                $floatRuns[$child->style['float']] += $outer + $gap;
                $preferred = $floatRuns['left'] + $floatRuns['right'] - $gap;
                if (!is_finite($preferred)) {
                    $floatWidth = null;
                    break;
                }
                $floatWidth = max($floatWidth, $preferred);
            }
        }

        if (null !== $mixed && $mixedPrefixSafe && ($mixedPrefixInline > 0.0 || array_any($mixed, static fn (array $item): bool => 'inline' === $item[0] && $item[2] > 0.0))) {
            $runs = ['left' => 0.0, 'right' => 0.0];
            $line = $mixedPrefixInline;
            $preferred = $mixedPrefixWidth;
            foreach ($mixed as [$role, $clear, $outer, $childFont, $child]) {
                if ('break' === $role) {
                    $preferred = max($preferred, $outer);
                    $runs = ['left' => 0.0, 'right' => 0.0];
                    $line = 0.0;
                    continue;
                }
                if ('inline' === $role) {
                    $line += $outer;
                    $preferred = max($preferred, $line + $runs['left'] + $runs['right']);
                    continue;
                }
                foreach (match ($clear) {
                    'left' => ['left'], 'right' => ['right'], 'both' => ['left', 'right'], default => [],
                } as $side) {
                    $runs[$side] = 0.0;
                }
                $gap = $this->floatGap($child, $childFont);
                $runs[$role] += $outer + $gap;
                $candidate = $line + $runs['left'] + $runs['right'] - ($line > 0.0 ? 0.0 : $gap);
                if (!is_finite($candidate)) {
                    $preferred = null;
                    break;
                }
                $preferred = max($preferred, $candidate);
            }
            if (null !== $preferred) {
                return $preferred;
            }
        }

        if (\in_array($box->display, ['flex', 'inline-flex'], true) && !str_starts_with($box->style['flex-direction'] ?? 'row', 'column') && $flexItems > 1) {
            $gaps = \Symfony\Component\HtmlRenderer\Css\ValueTokenizer::split($box->style['gap'] ?? '0');
            $gap = max(0.0, $this->length($box->style['column-gap'] ?? $gaps[1] ?? $gaps[0] ?? '0', $base ?? 0.0, $font, 'column-gap') ?? 0.0);
            $inline += ($flexItems - 1) * $gap;
        }

        return $floatWidth ?? max($width, $inline);
    }

    private function intrinsicChildContribution(Box $child, FontStyle $font, ?float $base, bool $minimum, float $inlineAdvance = 0.0, ?float $edgeBase = null, ?float $inlineBase = null, ?float $inflexibleBasis = null, ?array &$indentMinimum = null): float
    {
        $style = $child->style;
        $reference = $base ?? 0.0;
        $padding = $this->padding($child, $style, $edgeBase ?? $reference, $font);
        $border = $this->borders($style, $edgeBase ?? $reference, $font);
        $margin = $this->edges($style, 'margin', $edgeBase ?? $reference, $font);
        $chrome = $padding[1] + $padding[3] + $border[1] + $border[3];
        $value = $style['width'] ?? 'auto';
        $specified = null === $base && str_contains($value, '%') ? null : $this->length($value, $reference, $font, 'width');
        $measurement = null;
        if (\in_array($child->display, ['inline', 'ruby'], true)) {
            $edge = 'rtl' === $font->direction ? 1 : 3;
            $inlineAdvance += $padding[$edge] + $border[$edge];
        }
        $natural = $minimum ? $this->minimumWidth($child, $font, $measurement, $inlineAdvance, $inlineBase, $indentMinimum) : $this->intrinsicWidth($child, $font, $measurement, $inlineAdvance, $inlineBase);
        $outer = null === $specified ? $natural + $chrome : $specified + ('border-box' === ($style['box-sizing'] ?? '') ? 0.0 : $chrome);
        if (null !== $inflexibleBasis) {
            $outer = max($outer, $inflexibleBasis + ('border-box' === ($style['box-sizing'] ?? '') ? 0.0 : $chrome));
        }
        if (null === $base) {
            foreach (['min-width', 'max-width'] as $property) {
                if (str_contains($style[$property] ?? '', '%')) {
                    unset($style[$property]);
                }
            }
        }

        return $this->constrain($outer, $style, 'width', $reference, $font, $chrome) + $margin[1] + $margin[3];
    }

    private function intrinsicContentBase(Box $box, FontStyle $font): ?float
    {
        $style = $box->style;
        foreach (['width', 'min-width', 'max-width'] as $property) {
            if (str_contains($style[$property] ?? '', '%')) {
                return null;
            }
        }
        if (null === $width = $this->length($style['width'] ?? 'auto', $this->viewportWidth, $font, 'width')) {
            return null;
        }
        if ('border-box' === ($style['box-sizing'] ?? '')) {
            foreach (['padding', 'padding-left', 'padding-right'] as $property) {
                if (str_contains($style[$property] ?? '', '%')) {
                    return null;
                }
            }
        }
        $padding = $this->padding($box, $style, $this->viewportWidth, $font);
        $border = $this->borders($style, $this->viewportWidth, $font);
        $chrome = $padding[1] + $padding[3] + $border[1] + $border[3];
        $outer = $width + ('border-box' === ($style['box-sizing'] ?? '') ? 0.0 : $chrome);

        return max(0.0, $this->constrain($outer, $style, 'width', $this->viewportWidth, $font, $chrome) - $chrome);
    }

    private function trimBoundary(Box $box, bool $end, string $whiteSpace = 'normal'): Box
    {
        if (isset($this->inlineContinuations[$box])) {
            return $box;
        }
        $copy = InlineFormatting::trimBoundary($box, $end, $whiteSpace);
        if (null !== $this->layoutMetrics) {
            $remember = function (Box $source, Box $copy) use (&$remember): void {
                $this->copiedBox($source, $copy);
                foreach ($copy->children as $index => $child) {
                    $remember($source->children[$index], $child);
                }
            };
            $remember($box, $copy);
        }

        return $copy;
    }

    private function copiedBox(Box $source, Box $copy): Box
    {
        $this->boxOrigins[$copy] = $this->boxOrigins[$source] ?? $source;
        if (isset($this->initialLetters[$source])) {
            $this->initialLetters[$copy] = $this->initialLetters[$source];
        }
        if (isset($this->fieldsetBoxes[$source])) {
            $this->fieldsetBoxes[$copy] = $this->fieldsetBoxes[$source];
        }
        if (isset($this->markerGutters[$source])) {
            $this->markerGutters[$copy] = $this->markerGutters[$source];
        }

        return $copy;
    }

    private function scanScrollbars(Box $box, array $inherited): void
    {
        if ('none' === $box->display) {
            return;
        }
        $style = array_replace(array_intersect_key($inherited, ['direction' => true]), $box->style);
        $this->scrollbarKey($box, $this->tableOverflow($box, $style));
        foreach ($box->children as $child) {
            $this->scanScrollbars($child, $style);
        }
    }

    private function tableOverflow(Box $box, array $style): array
    {
        if (\in_array($box->display, ['table', 'inline-table'], true)) {
            foreach (['x', 'y'] as $axis) {
                $property = 'overflow-'.$axis;
                if (\in_array($style[$property] ?? $style['overflow'] ?? 'visible', ['auto', 'scroll'], true)) {
                    $style[$property] = 'visible';
                }
            }
        }

        return $style;
    }

    private function scrollbarKey(Box $box, array $style): ?int
    {
        if (null === $this->layoutMetrics || \in_array($box->display, ['inline', 'ruby', 'ruby-base', 'ruby-text', 'ruby-pair', 'none'], true) || 'none' === ($style['scrollbar-width'] ?? 'auto')) {
            return null;
        }
        $x = $style['overflow-x'] ?? $style['overflow'] ?? 'visible';
        $y = $style['overflow-y'] ?? $style['overflow'] ?? 'visible';
        $stable = str_contains($style['scrollbar-gutter'] ?? 'auto', 'stable') && \in_array($y, ['auto', 'scroll', 'hidden'], true);
        if (!\in_array($x, ['auto', 'scroll'], true) && !\in_array($y, ['auto', 'scroll'], true) && !$stable) {
            return null;
        }
        $owner = $this->boxOrigins[$box] ?? $box;
        $role = $box->pseudoElement ?? '';
        $keys = $this->scrollKeys[$owner] ?? [];
        if (isset($keys[$role])) {
            return $keys[$role];
        }
        $thin = 'thin' === ($style['scrollbar-width'] ?? 'auto');
        $vertical = $this->layoutMetrics->scrollbarThickness(true, $thin);
        $horizontal = $this->layoutMetrics->scrollbarThickness(false, $thin);
        if (!is_finite($vertical) || !is_finite($horizontal) || $vertical < 0 || $horizontal < 0) {
            throw new InvalidArgumentException('Scrollbar thickness must be finite and non-negative.');
        }
        if (0.0 === $vertical && 0.0 === $horizontal) {
            return null;
        }
        $key = \count($this->scrollbars);
        $keys[$role] = $key;
        $this->scrollKeys[$owner] = $keys;
        $this->scrollbars[$key] = ['overflow-x' => $x, 'overflow-y' => $y, 'stable' => $stable, 'both' => $stable && str_contains($style['scrollbar-gutter'], 'both-edges'), 'rtl' => 'rtl' === ($style['direction'] ?? 'ltr'), 'thin' => $thin, 'horizontal' => $horizontal, 'vertical' => $vertical, 'x' => 'scroll' === $x && $horizontal > 0, 'y' => 'scroll' === $y && $vertical > 0, 'lock-x' => false, 'lock-y' => false];

        return $key;
    }

    private function scrollbarInsets(?int $key): array
    {
        if (null === $key) {
            return [0.0, 0.0, 0.0, 0.0];
        }
        $policy = $this->scrollbars[$key];
        $insets = [0.0, 0.0, $policy['x'] ? $policy['horizontal'] : 0.0, 0.0];
        if ($policy['y'] || $policy['stable']) {
            $insets[$policy['rtl'] ? 3 : 1] = $policy['vertical'];
            if ($policy['both']) {
                $insets[$policy['rtl'] ? 1 : 3] = $policy['vertical'];
            }
        }

        return $insets;
    }

    private function scrollPort(Rect $padding, array $reserved): Rect
    {
        return new Rect($padding->x + $reserved[3], $padding->y + $reserved[0], max(0.0, $padding->width - $reserved[1] - $reserved[3]), max(0.0, $padding->height - $reserved[0] - $reserved[2]));
    }

    private function prepareMarkerGutters(Box $root): void
    {
        $groups = new \SplObjectStorage();
        $walk = function (Box $box, array $inherited, ?Box $parent) use (&$walk, $groups): void {
            if ('none' === $box->display) {
                return;
            }
            $style = array_replace(array_intersect_key($inherited, array_flip(['font-family', 'font-size', 'font-weight', 'font-style', 'font-variant-caps', 'font-variant-numeric', 'font-variant-position', 'letter-spacing', 'word-spacing', 'line-height', 'direction', 'list-style-position'])), $box->style);
            if (str_contains($box->display, 'list-item') && 'inside' !== ($style['list-style-position'] ?? 'outside')) {
                $width = 0.0;
                foreach ($box->children as $marker) {
                    if ('marker' === $marker->pseudoElement && 'none' !== $marker->display) {
                        $width = max($width, $this->intrinsicWidth($marker, $this->font($marker->style, $style)));
                    }
                }
                $group = $box->node->parentNode ?? $parent ?? $box;
                if ($width > 0) {
                    $entry = $groups[$group] ?? ['width' => 0.0, 'items' => []];
                    $entry['width'] = max($entry['width'], $width);
                    $entry['items'][] = $box;
                    $groups[$group] = $entry;
                }
            }
            foreach ($box->children as $child) {
                $walk($child, $style, $box);
            }
        };
        $walk($root, [], null);
        foreach ($groups as $group) {
            $entry = $groups[$group];
            $gutter = $this->layoutMetrics->outsideMarkerGutter($entry['width']);
            if (!is_finite($gutter) || $gutter < 0) {
                throw new InvalidArgumentException('The outside marker gutter must be finite and non-negative.');
            }
            foreach ($entry['items'] as $item) {
                $this->markerGutters[$item] = $gutter;
                if (null !== $item->node) {
                    $this->markerNodes[$item->node] = $gutter;
                }
            }
        }
    }

    /** @return array{float, float, float, float} */
    private function padding(Box $box, array $style, float $base, FontStyle $font): array
    {
        if (null !== $fieldsetPadding = $this->fieldsetBoxes[$box]['padding'] ?? null) {
            return $fieldsetPadding;
        }
        $padding = $this->edges($style, 'padding', $base, $font);
        if (str_contains($box->display, 'list-item')) {
            $gutter = $this->markerGutters[$box] ?? (null !== $box->node ? ($this->markerNodes[$box->node] ?? 0.0) : 0.0);
            $padding['rtl' === ($style['direction'] ?? 'ltr') ? 1 : 3] += $gutter;
        }

        return $padding;
    }

    private function geometryCacheKey(array $style, array $properties, string $purpose, float $base, FontStyle $font): ?string
    {
        $inputs = [];
        $bytes = 0;
        foreach (array_intersect_key($properties, $style) as $property => $unused) {
            $value = $style[$property];
            if (null !== \ReflectionReference::fromArrayElement($style, $property) || null !== $value && (!\is_string($value) || \strlen($value) > 128 || ($bytes += \strlen($value)) > 1024)) {
                $this->geometryCacheMiss();

                return null;
            }
            $inputs[$property] = $value;
        }
        if (null === $fontKey = $this->fontKey($font)) {
            $this->geometryCacheMiss();

            return null;
        }
        $key = serialize([$purpose, pack('d', $base), $fontKey, $inputs]);
        if (\strlen($key) > 4096) {
            $this->geometryCacheMiss();

            return null;
        }

        return $key;
    }

    /** @param array{float, float, float, float} $values */
    private function rememberGeometry(string $key, array $values): void
    {
        if (null === $this->geometryCache) {
            return;
        }
        if (!isset($this->geometryCache[$key]) && \count($this->geometryCache) < 64 && $this->geometryCacheBytes + \strlen($key) <= 65536) {
            $this->geometryCache[$key] = $values;
            $this->geometryCacheBytes += \strlen($key);
        }
        $this->geometryCacheMiss();
    }

    private function geometryCacheMiss(): void
    {
        if (++$this->geometryCacheMisses >= 64) {
            $this->geometryCache = null;
            $this->geometryCacheBytes = 0;
        }
    }

    private function fontKey(FontStyle $font): int|string|null
    {
        if (isset($this->fontKeys[$font])) {
            return $this->fontKeys[$font];
        }
        if (\strlen($font->family) > 256 || \strlen($font->style) > 256 || !\in_array($font->style, ['normal', 'italic', 'oblique'], true) || !\in_array($font->direction, ['ltr', 'rtl', 'auto'], true)) {
            return null;
        }
        if ('normal' === $font->variantCaps && 'normal' === $font->variantNumeric && 'normal' === $font->variantPosition) {
            // The shorter tuple encodes all three normal defaults without repeating them in every length key.
            $key = serialize([$font->family, pack('ddddd', $font->size, $font->lineHeight, $font->letterSpacing, $font->wordSpacing, (float) $font->weight), $font->direction, $font->style]);
        } else {
            if (\strlen($font->variantCaps) > 256 || \strlen($font->variantNumeric) > 256 || \strlen($font->variantPosition) > 256) {
                return null;
            }
            $key = serialize([$font->family, pack('ddddd', $font->size, $font->lineHeight, $font->letterSpacing, $font->wordSpacing, (float) $font->weight), $font->direction, $font->style, $font->variantCaps, $font->variantNumeric, $font->variantPosition]);
        }
        if (isset($this->fontKeyIds[$key])) {
            $key = $this->fontKeyIds[$key];
        } elseif (\count($this->fontKeyIds) < 64) {
            $key = $this->fontKeyIds[$key] = \count($this->fontKeyIds);
        }
        if (\count($this->fontKeys) < 64) {
            $this->fontKeys[$font] = $key;
        }

        return $key;
    }

    private function measureText(string $text, FontStyle $font): TextMetrics
    {
        $key = null;
        if (\strlen($text) <= 256 && null !== $fontKey = $this->fontKey($font)) {
            // Binary floats keep distinct metrics distinct regardless of serialize_precision.
            $key = serialize([$text, $fontKey]);
            if (isset($this->textMeasurements[$key])) {
                return $this->textMeasurements[$key];
            }
        }
        $metrics = $this->textMeasurer->measure($text, $font);
        if (null !== $boundaries = $metrics->atomicClusterBoundaries) {
            $count = LineBreaks::graphemeCount($text);
            if ($boundaries[\count($boundaries) - 1] !== $count) {
                throw new InvalidArgumentException('Atomic cluster boundaries must end at the measured logical grapheme count.');
            }
        }
        if (null !== $key && \count($this->textMeasurements) < 1024) {
            $this->textMeasurements[$key] = $metrics;
        }

        return $metrics;
    }

    private function clip(Fragment $fragment, FontStyle $font): ?Rect
    {
        $clip = $fragment->clip ?? $this->legacyClip($fragment, $font);
        $value = $fragment->style['clip-path'] ?? 'none';
        if ('none' === $value || null === \Symfony\Component\HtmlRenderer\Css\DeclarationExpander::resolvedValue('clip-path', 'clip-path', $value)) {
            return $clip;
        }
        $path = RectClipParser::parsePath($value, static fn (string $part, bool $negative): bool => true);
        if (!$path || !\in_array($path[2], ['border-box', 'padding-box', 'content-box'], true)) {
            return $clip;
        }
        $box = match ($path[2]) {
            'padding-box' => $fragment->getPaddingBox(),
            'content-box' => $fragment->getContentBox(),
            default => $fragment->bounds,
        };
        $edges = [0.0, $box->width, $box->height, 0.0];
        foreach ($path[1] as $index => $value) {
            if ('auto' === $value) {
                continue;
            }
            $vertical = 0 === $index || 2 === $index;
            $length = $this->length($value, $vertical ? $box->height : $box->width, $font, 'clip-path', $vertical, false);
            if (null === $length || !is_finite($length)) {
                return $clip;
            }
            $edges[$index] = 'inset' === $path[0] && (1 === $index || 2 === $index) ? ($vertical ? $box->height : $box->width) - $length : $length;
        }
        if ($edges[1] > $edges[3] && $edges[2] > $edges[0]) {
            return $clip;
        }

        return new Rect($box->x - $fragment->bounds->x + $edges[3], $box->y - $fragment->bounds->y + $edges[0], 0, 0);
    }

    private function legacyClip(Fragment $fragment, FontStyle $font): ?Rect
    {
        if (!\in_array($fragment->style['position'] ?? 'static', ['absolute', 'fixed'], true)) {
            return null;
        }
        $sides = RectClipParser::parse($fragment->style['clip'] ?? 'auto', static fn (string $value): bool => null !== ($length = Length::evaluate($value, static fn (string $primitive): ?float => is_numeric($primitive) || PropertySyntax::matches('<length>', $primitive) ? (float) $primitive : null, null, 'length')) && is_finite($length));
        if (!$sides) {
            return null;
        }
        $edges = [0.0, $fragment->bounds->width, $fragment->bounds->height, 0.0];
        foreach ($sides as $index => $value) {
            $value = trim($value);
            if ('auto' === strtolower($value)) {
                continue;
            }
            $vertical = 0 === $index || 2 === $index;
            $length = $this->length($value, $vertical ? $fragment->bounds->height : $fragment->bounds->width, $font, 'clip', $vertical, false);
            if (null === $length) {
                return null;
            }
            $edges[$index] = $length;
        }

        return new Rect($edges[3], $edges[0], max(0.0, $edges[1] - $edges[3]), max(0.0, $edges[2] - $edges[0]));
    }

    private function length(string|int|float $value, float $base, FontStyle $font, string $property = 'length', bool $vertical = false, bool $constrain = true): ?float
    {
        if (\in_array($value, ['auto', 'none', 'normal'], true)) {
            return null;
        }
        $key = null;
        if (\strlen((string) $value) <= 128 && null !== $fontKey = $this->fontKey($font)) {
            $key = serialize([(string) $value, pack('d', $base), $fontKey, $property, $vertical, $constrain]);
            if (\array_key_exists($key, $this->lengthCache)) {
                return $this->lengthCache[$key];
            }
            if (\count($this->lengthCache) >= 4096) {
                $key = null;
            }
        }
        $math = Length::isMath((string) $value);
        $logicalMath = $math && $this->allowUnitlessLengths && null !== $this->layoutMetrics && !\in_array($property, ['font-size', 'line-height'], true);
        $primitives = [];
        $resolved = Length::evaluate((string) $value, function (string $primitive) use ($base, $font, $vertical, $math, $property, $logicalMath, &$primitives): ?float {
            if (!preg_match('/^(-?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?)(px|pt|pc|in|cm|mm|q|%|em|rem|r?ch|r?ex|r?lh|[sld]?v(?:w|h|min|max))?$/i', trim($primitive), $matches)) {
                return null;
            }
            $number = (float) $matches[1];

            $unit = strtolower($matches[2] ?? '');
            if ($math && '' === $unit) {
                if ($logicalMath) {
                    $primitives[] = [$number, true];
                }

                return $number;
            }
            $metricsFont = str_starts_with($unit, 'r') ? $this->rootFont : $font;
            $primitiveValue = Length::absolute($number, $unit) ?? $number * match ($unit) {
                '%' => $base / 100,
                'em' => $font->size,
                'rem' => $this->rootFont->size,
                'ch', 'rch' => $this->measureText('0', new FontStyle($metricsFont->family, $metricsFont->size, $metricsFont->lineHeight, $metricsFont->weight, $metricsFont->direction, $metricsFont->style, 0.0, 0.0, $metricsFont->variantCaps, $metricsFont->variantNumeric, $metricsFont->variantPosition))->width,
                // The measurement contract has no x-height; CSS Values specifies this fallback.
                'ex', 'rex' => $metricsFont->size / 2,
                'lh', 'rlh' => $metricsFont->lineHeight,
                'vw', 'svw', 'lvw', 'dvw' => $this->viewportWidth / 100,
                'vh', 'svh', 'lvh', 'dvh' => $this->viewportHeight / 100,
                'vmin', 'svmin', 'lvmin', 'dvmin' => min($this->viewportWidth, $this->viewportHeight) / 100,
                'vmax', 'svmax', 'lvmax', 'dvmax' => max($this->viewportWidth, $this->viewportHeight) / 100,
                default => 1.0,
            };

            $primitiveValue = \in_array($property, ['font-size', 'line-height'], true) ? $primitiveValue : ($this->layoutMetrics?->resolveUnit($number, $unit, $vertical, $primitiveValue) ?? $primitiveValue);
            if ($logicalMath) {
                $primitives[] = [$primitiveValue, false];
            }

            return $primitiveValue;
        });

        if ($logicalMath && null !== $resolved) {
            $index = 0;
            $typed = Length::evaluate((string) $value, static function (string $primitive) use (&$index, $primitives): ?float {
                return $primitives[$index++][0] ?? null;
            }, null, 'length');
            if (null === $typed) {
                $domain = $this->layoutMetrics->resolveUnit(1.0, '', $vertical, 1.0);
                if (is_finite($domain) && $domain > 0.0 && 1.0 !== $domain) {
                    $index = 0;
                    $logical = Length::evaluate((string) $value, static function (string $primitive) use (&$index, $primitives, $domain): ?float {
                        if (!isset($primitives[$index])) {
                            return null;
                        }
                        [$number, $scalar] = $primitives[$index++];

                        return $scalar ? $number : $number / $domain;
                    });
                    if (null !== $logical) {
                        $resolved = $logical * $domain;
                    }
                }
            }
        }

        if (null === $resolved) {
            if (null !== $key) {
                $this->lengthCache[$key] = null;
            }

            return null;
        }
        $negativeInfinity = -\INF === $resolved;
        if (is_nan($resolved)) {
            $resolved = 0.0;
        }
        if ($constrain && 'font-size' !== $property) {
            $resolved = $this->layoutMetrics?->constrainLength($resolved, str_contains((string) $value, '%') && \in_array($property, ['top', 'right', 'bottom', 'left'], true) ? 'percentage-inset' : $property, $vertical) ?? $resolved;
        }

        if ($negativeInfinity && -\INF === $resolved && \in_array($property, ['width', 'height', 'min-width', 'max-width', 'min-height', 'max-height'], true)) {
            $resolved = 0.0;
        }
        $resolved = is_finite($resolved) ? $resolved : null;
        if (null !== $key) {
            $this->lengthCache[$key] = $resolved;
        }

        return $resolved;
    }

    private function paragraphs(string $text, string $whiteSpace): array
    {
        if (\in_array($whiteSpace, ['pre', 'pre-wrap', 'pre-line', 'break-spaces'], true)) {
            $paragraphs = preg_split('/\r\n|\r|\n/', $text) ?: [''];
            if ('pre-line' === $whiteSpace) {
                $last = \count($paragraphs) - 1;
                foreach ($paragraphs as $index => &$paragraph) {
                    $paragraph = (string) preg_replace('/[\t\f ]+/', ' ', $paragraph);
                    if ($index > 0) {
                        $paragraph = ltrim($paragraph, ' ');
                    }
                    if ($index < $last) {
                        $paragraph = rtrim($paragraph, ' ');
                    }
                }
                unset($paragraph);
            }

            return $paragraphs;
        }

        return [(string) preg_replace('/[\t\r\n\f ]+/', ' ', $text)];
    }

    private function hyphenate(string $text, Box $box, array $style): string
    {
        if ('none' === ($style['hyphens'] ?? 'manual')) {
            return str_replace("\u{00AD}", '', $text);
        }
        $hyphenator = null;
        if (null !== $this->hyphenator && 'auto' === ($style['hyphens'] ?? 'manual')) {
            for ($node = $box->node; null !== $node; $node = $node->parentNode) {
                if ($node instanceof \Dom\Element && $node->hasAttribute('lang')) {
                    $language = strtolower(trim($node->getAttribute('lang')));
                    if ('' !== $language && \strlen($language) <= 256) {
                        if (!isset($this->hyphenators[$language]) && \count($this->hyphenators) >= 64) {
                            $this->hyphenators = [];
                        }
                        $hyphenator = $this->hyphenators[$language] ??= new LanguageHyphenator($this->hyphenator, $language);
                    }
                    break;
                }
            }
        }

        return Hyphenation::prepare($text, null === $hyphenator ? null : $hyphenator->hyphenate(...), true, Hyphenation::limits($style['hyphenate-limit-chars'] ?? 'auto'));
    }

    private function hyphenCharacter(array $style): string
    {
        $value = $style['hyphenate-character'] ?? 'auto';

        return Hyphenation::character($value) ?? '-';
    }

    /**
     * Reuse one exact whole-paragraph result only inside its text-leaf placement.
     * No provider maps are retained, and the witness is discarded before child placement.
     *
     * @param array{}|array{string, FontStyle, TextMetrics}|null $paragraphMeasurement
     */
    private function paragraphMetrics(string $text, FontStyle $font, ?array &$paragraphMeasurement): TextMetrics
    {
        if (isset($paragraphMeasurement[0]) && $text === $paragraphMeasurement[0] && $font === $paragraphMeasurement[1]) {
            return $paragraphMeasurement[2];
        }
        $metrics = $this->measureText($text, $font);
        if (null !== $paragraphMeasurement) {
            $paragraphMeasurement = [];
            if (\strlen($text) <= 65536 && null === $metrics->caretPositions && null === $metrics->atomicClusterBoundaries) {
                $paragraphMeasurement = [$text, $font, $metrics];
            }
        }

        return $metrics;
    }

    /** @return array<int, true>|null */
    private function atomicBreaks(string $text, FontStyle $font, ?array &$paragraphMeasurement = null): ?array
    {
        $boundaries = $this->paragraphMetrics(str_replace("\u{00AD}", '', $text), $font, $paragraphMeasurement)->atomicClusterBoundaries;

        return null === $boundaries ? null : array_fill_keys($boundaries, true);
    }

    /** Existing CSS opportunities may be restricted by atomic measurement clusters, never extended. */
    private function breakTokens(string $text, FontStyle $font, string $wordBreak, ?array &$paragraphMeasurement = null): array
    {
        $tokens = LineBreaks::tokens($text, $wordBreak);
        if (\count($tokens) < 2 || null === $allowed = $this->atomicBreaks($text, $font, $paragraphMeasurement)) {
            return $tokens;
        }

        return LineBreaks::atomicTokens($tokens, $allowed);
    }

    private function emergencyPieces(string $text, FontStyle $font): array
    {
        return LineBreaks::atomicTokens(LineBreaks::graphemes($text), $this->atomicBreaks($text, $font));
    }

    private function lines(string $text, float $width, FontStyle $font, string $whiteSpace, ?\Closure $available = null, string $wordBreak = 'normal', string $hyphen = '-', ?array &$sourceLines = null, bool $anywhere = false, ?array &$paragraphMeasurement = null, ?array $tabs = null, float $inlineAdvance = 0.0, ?array &$paragraphDirections = null, ?array $indent = null, ?array &$lineIndents = null): array
    {
        $paragraphs = $this->paragraphs($text, $whiteSpace);
        $indentFirst = true;
        if (null !== $indent) {
            $lineIndents = [];
        }
        if (\in_array($whiteSpace, ['pre', 'nowrap'], true)) {
            if (null !== $paragraphDirections) {
                $paragraphDirections = array_map(static fn (string $paragraph): array => [LanguageDirection::firstStrong([$paragraph]) ?? 'ltr', true], $paragraphs);
            }
            if (null !== $sourceLines) {
                $sourceLines = $paragraphs;
            }

            if (null !== $indent) {
                foreach ($paragraphs as $index => $paragraph) {
                    $lineIndents[] = $indent[0 === $index || $indent[2] ? 0 : 1];
                }
            }

            return array_map(static fn (string $line): string => str_replace("\u{00AD}", '', $line), $paragraphs);
        }
        $lines = [];
        foreach ($paragraphs as $paragraph) {
            $indentForced = true;
            $firstLine = \count($lines);
            if (null !== $paragraphDirections) {
                $direction = LanguageDirection::firstStrong([$paragraph]) ?? 'ltr';
                $font = self::paragraphFont($font, $direction);
            }
            $line = $sourceLine = '';
            $pending = array_reverse($this->breakTokens($paragraph, $font, $wordBreak, $paragraphMeasurement) ?: ['']);
            while ($pending) {
                $word = array_pop($pending);
                $wordWidth = (null === $tabs ? $this->measureText(rtrim(str_replace("\u{00AD}", '', $word)), $font)->width : $this->tabWidth(rtrim(str_replace("\u{00AD}", '', $word)), $font, $tabs, !$lines ? $inlineAdvance : 0.0));
                while ('' === $line && null !== $available && $wordWidth <= $width && $wordWidth > $available(\count($lines)) && \count($lines) < 10000) {
                    $lines[] = '';
                    if (null !== $indent) {
                        $lineIndents[] = 0.0;
                    }
                    if (null !== $sourceLines) {
                        $sourceLines[] = '';
                    }
                }
                while (true) {
                    $clean = str_replace("\u{00AD}", '', $word);
                    $room = null === $available ? $width : $available(\count($lines));
                    if (null !== $indent) {
                        $room = max(0.0, $room - $indent[$indentFirst || $indent[2] && $indentForced ? 0 : 1]);
                    }
                    if ((null === $tabs ? $this->measureText(rtrim($line.$clean), $font)->width : $this->tabWidth(rtrim($line.$clean), $font, $tabs, !$lines ? $inlineAdvance : 0.0)) <= $room) {
                        $line .= $clean;
                        if (null !== $sourceLines) {
                            $sourceLine .= $word;
                        }
                        break;
                    }
                    $parts = explode("\u{00AD}", $word);
                    $allowed = \count($parts) > 1 ? $this->atomicBreaks($word, $font) : null;
                    $prefix = '';
                    $split = null;
                    foreach ($parts as $index => $part) {
                        $prefix .= $part;
                        if ($index >= \count($parts) - 1 || '' === $prefix) {
                            continue;
                        }
                        if (null !== $allowed && !isset($allowed[LineBreaks::graphemeCount($prefix)])) {
                            continue;
                        }
                        // Greedy line breaking stops at the first opportunity that exceeds the current line.
                        if ($this->measureText($line.$prefix.$hyphen, $font)->width > $room) {
                            break;
                        }
                        $split = $index;
                    }
                    if (null !== $split) {
                        $lines[] = $line.implode('', \array_slice($parts, 0, $split + 1)).$hyphen;
                        if (null !== $indent) {
                            $lineIndents[] = $indent[$indentFirst || $indent[2] && $indentForced ? 0 : 1];
                        }
                        $indentFirst = $indentForced = false;
                        if (null !== $sourceLines) {
                            $sourceLines[] = $sourceLine.implode("\u{00AD}", \array_slice($parts, 0, $split + 1))."\u{00AD}";
                        }
                        $line = $sourceLine = '';
                        $word = implode("\u{00AD}", \array_slice($parts, $split + 1));
                    } elseif ('' !== $line) {
                        $lines[] = rtrim($line);
                        if (null !== $indent) {
                            $lineIndents[] = $indent[$indentFirst || $indent[2] && $indentForced ? 0 : 1];
                        }
                        $indentFirst = $indentForced = false;
                        if (null !== $sourceLines) {
                            $sourceLines[] = rtrim($sourceLine);
                        }
                        $line = $sourceLine = '';
                        $word = ltrim($word);
                    } elseif ($anywhere && \count($pieces = $this->emergencyPieces($word, $font)) > 1) {
                        $word = array_shift($pieces);
                        array_push($pending, ...array_reverse($pieces));
                    } else {
                        $line = $clean;
                        if (null !== $sourceLines) {
                            $sourceLine = $word;
                        }
                        break;
                    }
                }
            }
            $lines[] = $line;
            if (null !== $indent) {
                $lineIndents[] = $indent[$indentFirst || $indent[2] && $indentForced ? 0 : 1];
            }
            $indentFirst = $indentForced = false;
            if (null !== $paragraphDirections) {
                for ($index = $firstLine; $index < \count($lines); ++$index) {
                    $paragraphDirections[$index] = [$direction, $index === \count($lines) - 1];
                }
            }
            if (null !== $sourceLines) {
                $sourceLines[] = $sourceLine;
            }
        }

        return $lines;
    }

    private function snapScroll(Fragment $owner, array $children, ScrollGeometry $scroll): ScrollGeometry
    {
        if ('none' === ($owner->style['scroll-snap-type'] ?? 'none') && !isset($owner->style['--html-scroll-progress'])) {
            return $scroll;
        }
        $offsets = [$scroll->offsetX, $scroll->offsetY];
        $snapped = [];
        foreach ([false, true] as $vertical) {
            $maximum = $vertical ? $scroll->maxY : $scroll->maxX;
            $mode = ScrollSnapGeometry::mode($owner->style['scroll-snap-type'] ?? 'none', $vertical);
            if (!$mode || $maximum <= 0) {
                if (isset($owner->style['--html-scroll-progress'])) {
                    $offsets[$vertical ? 1 : 0] = $this->smoothScrollOffset($owner->style, $vertical, $offsets[$vertical ? 1 : 0], $maximum);
                }
                continue;
            }
            $extent = $vertical ? $scroll->port->height : $scroll->port->width;
            $origin = $vertical ? $scroll->port->y : $scroll->port->x;
            $font = $this->font($owner->style, []);
            $padding = $this->edges($owner->style, 'scroll-padding', $extent, $font);
            [$beforeIndex, $afterIndex] = $vertical ? [0, 2] : [3, 1];
            $points = [];
            $collect = function (array $fragments) use (&$collect, &$points, $vertical, $maximum, $extent, $origin, $padding, $beforeIndex, $afterIndex): void {
                foreach ($fragments as $fragment) {
                    if (null !== $fragment->pseudoElement) {
                        continue;
                    }
                    $alignment = ScrollSnapGeometry::alignment($fragment->style['scroll-snap-align'] ?? 'none', $vertical);
                    if ($fragment->node instanceof \Dom\Element && null !== $alignment) {
                        $margin = $this->edges($fragment->style, 'scroll-margin', $extent, $this->font($fragment->style, []));
                        $start = ($vertical ? $fragment->bounds->y : $fragment->bounds->x) - $origin;
                        $size = $vertical ? $fragment->bounds->height : $fragment->bounds->width;
                        $position = ScrollSnapGeometry::position($alignment, $start, $size, $margin[$beforeIndex], $margin[$afterIndex], $padding[$beforeIndex], $padding[$afterIndex], $extent, $maximum);
                        $position = $this->layoutMetrics?->constrainLength($position, 'scroll-snap-position', $vertical) ?? $position;
                        $points[] = [max(0.0, min($maximum, $position)), 'always' === ($fragment->style['scroll-snap-stop'] ?? 'normal'), $fragment->node];
                    }
                    if (null === $fragment->scroll) {
                        $collect($fragment->children);
                    }
                }
            };
            $collect($children);
            $proximity = 'proximity' === $mode ? ($this->layoutMetrics?->constrainLength($extent / 3, 'scroll-snap-proximity', $vertical) ?? $extent / 3) : null;
            $previous = $owner->style[$vertical ? '--html-scroll-snap-y' : '--html-scroll-snap-x'] ?? null;
            $offset = ScrollSnapGeometry::select(array_map(static fn (array $point): array => [$point[0], $point[1]], $points), $offsets[$vertical ? 1 : 0], null === $previous ? null : (float) $previous, $proximity);
            if (isset($owner->style['--html-scroll-progress'])) {
                $offset = $this->smoothScrollOffset($owner->style, $vertical, $offset, $maximum);
            }
            $offsets[$vertical ? 1 : 0] = $offset;
            foreach ($points as [$position, , $target]) {
                if ($position === $offset) {
                    $snapped[$vertical ? 'y' : 'x'][] = $target;
                }
            }
        }

        if ($offsets === [$scroll->offsetX, $scroll->offsetY] && !$snapped) {
            return $scroll;
        }

        return new ScrollGeometry($scroll->port, $scroll->content, $offsets[0], $offsets[1], $scroll->horizontal, $scroll->vertical, $scroll->reserved, $scroll->horizontalBar, $scroll->verticalBar, $scroll->cycleResolved, $snapped);
    }

    private function preparePaintOrder(Box $root): void
    {
        $this->paintOrdinals = new \WeakMap();
        $ordinal = 0;
        $visit = function (Box $box) use (&$visit, &$ordinal): void {
            if (isset($this->paintOrdinals[$box])) {
                return;
            }
            $this->paintOrdinals[$box] = $ordinal++;
            $children = $box->children;
            if (\in_array($box->display, ['flex', 'inline-flex', 'grid', 'inline-grid'], true)) {
                usort($children, static fn (Box $first, Box $second): int => (\in_array($first->style['position'] ?? 'static', ['absolute', 'fixed'], true) ? 0 : (int) ($first->style['order'] ?? 0)) <=> (\in_array($second->style['position'] ?? 'static', ['absolute', 'fixed'], true) ? 0 : (int) ($second->style['order'] ?? 0)));
            }
            foreach ($children as $child) {
                $visit($child);
            }
        };
        $visit($root);
    }

    private function absoluteFlexPosition(array $area, Rect $bounds, array $parent, array $style, array $margin): array
    {
        $column = str_starts_with($parent['flex-direction'] ?? 'row', 'column');
        $reverse = str_ends_with($parent['flex-direction'] ?? 'row', 'reverse');
        $main = $column ? $area[1] - $bounds->height - $margin[0] - $margin[2] : $area[0] - $bounds->width - $margin[1] - $margin[3];
        $cross = $column ? $area[0] - $bounds->width - $margin[1] - $margin[3] : $area[1] - $bounds->height - $margin[0] - $margin[2];
        $rtl = 'rtl' === ($parent['direction'] ?? 'ltr');
        $reverse = $reverse !== (!$column && $rtl);
        $justify = $parent['justify-content'] ?? 'flex-start';
        if (\in_array($justify, ['start', 'end'], true)) {
            $reverse = !$column && $rtl;
            $justify = 'start' === $justify ? 'flex-start' : 'flex-end';
        } elseif (\in_array($justify, ['left', 'right'], true)) {
            $reverse = false;
            $justify = 'left' === $justify ? 'flex-start' : 'flex-end';
        }
        $mainShift = $main < 0 ? match ($justify) {
            'center', 'space-around', 'space-evenly' => $main / 2,
            'flex-end' => $main,
            default => 0.0,
        } : FlexGeometry::spaces(1, $main, 0.0, $justify)[0];
        if ($reverse) {
            $mainShift = $main - $mainShift;
        }
        $align = $style['align-self'] ?? 'auto';
        if ('auto' === $align) {
            $align = $parent['align-items'] ?? 'stretch';
        }
        $crossShift = match ($align) {
            'center' => $cross / 2,
            'end', 'flex-end' => $cross,
            default => 0.0,
        };

        if ($column && $rtl) {
            $crossShift = $cross - $crossShift;
        }

        return $column ? [$crossShift, $mainShift] : [$mainShift, $crossShift];
    }

    /** @return array{float, float} */
    private function tabSize(array $style, FontStyle $font): array
    {
        $space = $this->measureText(' ', $font)->width;
        $value = $style['tab-size'] ?? '8';
        $number = Length::evaluate($value, static fn (string $token): ?float => is_numeric($token) ? (float) $token : null);
        $size = null !== $number ? max(0.0, $number) * $space : max(0.0, $this->length($value, $font->size, $font, 'tab-size', false, false) ?? 8 * $space);
        $size = $this->layoutMetrics?->constrainLength($size, 'tab-size', false, $font) ?? $size;

        return [$size, $space / 2];
    }

    /** @return list<string> */
    private function tabParts(string $text, bool $consume = false): array
    {
        $count = substr_count($text, "\t") + preg_match_all('/[^\t]+/', $text);
        if ($count > $this->remainingInlineFragments) {
            throw new LengthException('Tab layout exceeds the inline fragment limit.');
        }
        if ($consume) {
            $this->remainingInlineFragments -= $count;
        }

        return preg_split('/(\t)/', $text, -1, \PREG_SPLIT_DELIM_CAPTURE | \PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /** @param array{float, float} $tabs */
    private static function tabAdvance(float $advance, array $tabs): float
    {
        if ($tabs[0] <= 0) {
            return 0.0;
        }
        $quotient = $advance / $tabs[0];
        if (is_finite($quotient)) {
            $next = (floor($quotient) + 1) * $tabs[0];
            if (is_finite($next)) {
                if ($next - $advance < $tabs[1]) {
                    $next += $tabs[0];
                }
                if (is_finite($next)) {
                    return max(0.0, $next - $advance);
                }
            }
        }
        $remainder = fmod($advance, $tabs[0]);
        if ($remainder < 0) {
            $remainder += $tabs[0];
        }
        $distance = $tabs[0] - $remainder;
        if ($distance < $tabs[1]) {
            $distance += $tabs[0];
        }

        return $distance;
    }

    /** @param array{float, float} $tabs */
    private function tabWidth(string $text, FontStyle $font, array $tabs, float $initial): float
    {
        $advance = $initial;
        foreach ($this->tabParts($text) as $part) {
            $advance += "\t" === $part ? self::tabAdvance($advance, $tabs) : $this->measureText($part, $font)->width;
        }

        return $advance - $initial;
    }

    /**
     * @param array{float, float} $tabs
     *
     * @return array{metrics: TextMetrics, parts: list<array{text: string, width: float, offset: int, length: int, metrics: ?TextMetrics, tab: bool}>}
     */
    private function tabLine(string $text, FontStyle $font, array $tabs, float $initial): array
    {
        $advance = $initial;
        $offset = 0;
        $ascent = $descent = 0.0;
        $normal = null;
        $baseline = -\INF;
        $providerBaseline = false;
        $parts = [];
        foreach ($this->tabParts($text, true) as $part) {
            $tab = "\t" === $part;
            $metrics = $tab ? null : $this->measureText($part, $font);
            $width = $tab ? self::tabAdvance($advance, $tabs) : $metrics->width;
            $length = $tab ? 1 : LineBreaks::graphemeCount($part);
            if (null !== $metrics) {
                $ascent = max($ascent, $metrics->ascent);
                $descent = max($descent, $metrics->descent);
                $normal ??= $metrics->normalLineHeight;
                $baseline = max($baseline, self::textBaseline($font, $metrics));
                $providerBaseline = $providerBaseline || null !== $metrics->lineBaseline;
            }
            $parts[] = ['text' => $tab ? ' ' : $part, 'width' => $width, 'offset' => $offset, 'length' => $length, 'metrics' => $metrics, 'tab' => $tab];
            $advance += $width;
            $offset += $length;
        }
        if (0.0 === $ascent + $descent) {
            $metrics = $this->measureText('', $font);
            $ascent = $metrics->ascent;
            $descent = $metrics->descent;
            $normal = $metrics->normalLineHeight;
            $baseline = $metrics->lineBaseline;
            $providerBaseline = null !== $baseline;
        }

        return ['metrics' => new TextMetrics($advance - $initial, $ascent, $descent, null, null, $normal, null, null, null, $providerBaseline ? $baseline : null), 'parts' => $parts];
    }

    /**
     * @param array{metrics: TextMetrics, parts: list<array{text: string, width: float, offset: int, length: int, metrics: ?TextMetrics, tab: bool}>} $line
     *
     * @return list<Fragment>
     */
    private function tabFragments(array $line, Box $box, float $x, float $y, array $style, FontStyle $font, ?TextRun $run): array
    {
        $result = [];
        $advance = 0.0;
        foreach ($line['parts'] as $part) {
            $partStyle = $style;
            $partRun = $run?->slice($part['offset'], $part['length']);
            if ($part['tab']) {
                $partStyle = array_replace($style, ['text-decoration-line' => 'none', 'text-decoration' => 'none', 'text-shadow' => 'none', 'letter-spacing' => '0', 'word-spacing' => '0']);
                $positions = 'rtl' === $font->direction ? [$part['width'], 0.0] : [0.0, $part['width']];
            } else {
                $positions = $part['metrics']->caretPositions;
            }
            if (null !== $partRun) {
                $partRun = new TextRun($partRun->start, $partRun->end, $partRun->selection, $partRun->sourceOffsets, $positions);
            }
            $left = 'rtl' === $font->direction ? $line['metrics']->width - $advance - $part['width'] : $advance;
            $result[] = new Fragment($box->node, new Rect($x + $left, $y, $part['width'], $font->lineHeight), $partStyle, $part['text'], [], null, null, [], $partRun, $box->pseudoElement);
            $advance += $part['width'];
        }

        return $result;
    }

    /**
     * @param list<Box> $boxes
     *
     * @return list<Box>
     */
    private function preservedChildren(array $boxes): array
    {
        $result = null;
        foreach ($boxes as $index => $box) {
            $parts = isset($box->style['-renderer-preserved-breaks']) ? $this->preservedParts($box) : null;
            if (null !== $parts) {
                $result ??= \array_slice($boxes, 0, $index);
                foreach ($parts as $part) {
                    $result[] = $part;
                }
            } elseif (null !== $result) {
                $result[] = $box;
            }
        }

        return $result ?? $boxes;
    }

    /** @return list<Box>|null */
    private function preservedParts(Box $box): ?array
    {
        $this->preservedParts ??= new \WeakMap();
        if (!isset($this->preservedParts[$box])) {
            $this->preservedParts[$box] = [InlineFormatting::splitPreserved($box, $this->remainingInlineFragments, $this->preservedTextPart(...))];
        }

        return $this->preservedParts[$box][0];
    }

    private function preservedTextPart(Box $source, array $style, string $text, int $start, int $end, bool $ownsEnd): Box
    {
        $selection = $source->selection;
        if (null !== $selection && $selection->caretVisible && !$ownsEnd && $selection->focus === $end) {
            $selection = new TextSelection($selection->anchor, $selection->focus, false, $selection->foreground, $selection->background);
        }
        $box = new Box($source->node, $source->display, $style, [], $text, null, $selection, $source->pseudoElement, null, $source->borderImage, $source->anchor, null, $source->anchorReferences, $source->positionTries, $source->tableSpans);
        $this->sourceRuns ??= new \WeakMap();
        $this->sourceRuns[$box] = new TextRun($start, $end, $selection, 1 === LineBreaks::graphemeCount($text) && $end - $start > 1 ? [$start, $end] : null);

        return $box;
    }

    private static function preparedWhitespace(string $text, array $style): string
    {
        return match ($style['white-space-collapse'] ?? null) {
            'preserve-breaks' => (string) preg_replace('/[ \t\f]+/', ' ', $text),
            'preserve-spaces' => (string) preg_replace('/\r\n|[\t\r\n]/', ' ', $text),
            default => $text,
        };
    }

    private function phantomInline(Fragment $fragment, array $inherited, float $width): bool
    {
        if ('inline' !== ($fragment->style['display'] ?? 'inline') || null !== $fragment->image || null !== $fragment->content || null !== $fragment->run?->selection || '' !== ($fragment->text ?? '') || 0.0 !== $fragment->bounds->width || '1' === ($fragment->style['-renderer-replaced'] ?? null) || '1' === ($fragment->style['-renderer-atomic-inline'] ?? null)) {
            return false;
        }
        $margin = $this->edges($fragment->style, 'margin', $width, $this->font($fragment->style, $inherited));
        if (0.0 !== $margin[1] || 0.0 !== $margin[3]) {
            return false;
        }
        foreach ($fragment->children as $child) {
            if (null !== $child->topLayer || \in_array($child->style['position'] ?? 'static', ['absolute', 'fixed'], true) || 'none' !== ($child->style['float'] ?? 'none')) {
                continue;
            }
            if (!$this->phantomInline($child, $fragment->style, $width)) {
                return false;
            }
        }

        return true;
    }

    private static function paragraphFont(FontStyle $font, string $direction): FontStyle
    {
        return $direction === $font->direction ? $font : new FontStyle($font->family, $font->size, $font->lineHeight, $font->weight, $direction, $font->style, $font->letterSpacing, $font->wordSpacing, $font->variantCaps, $font->variantNumeric, $font->variantPosition);
    }

    /** @return list<Box> */
    private function plaintextChildren(Box $box): array
    {
        $this->plaintextParagraphs ??= new \WeakMap();

        return $this->plaintextParagraphs[$box] ??= $this->plaintextBoxes($box->children);
    }

    /**
     * @param list<Box> $boxes
     *
     * @return list<Box>
     */
    private function plaintextBoxes(array $boxes): array
    {
        $paragraphs = [[]];
        $owners = new \WeakMap();
        $prepare = function (array $boxes, bool $isolated = false) use (&$prepare, &$paragraphs, $owners): array {
            $prepared = [];
            foreach ($boxes as $box) {
                $text = $box->text ?? ($box->node instanceof \Dom\Text ? $box->node->textContent : null);
                if ('pre-line' === ($box->style['white-space'] ?? 'normal') && null !== $text && false !== strpbrk($text, "\r\n") && !isset($box->style['-renderer-preserved-breaks'])) {
                    $box = $this->copiedBox($box, new Box($box->node, $box->display, array_replace($box->style, ['-renderer-preserved-breaks' => '1', 'white-space-collapse' => 'preserve-breaks']), $box->children, $box->text, $box->image, $box->selection, $box->pseudoElement, $box->topLayer, $box->borderImage, $box->anchor, $box->replacedContent, $box->anchorReferences, $box->positionTries, $box->tableSpans));
                }
                if (isset($box->style['-renderer-preserved-breaks']) && null !== $parts = $this->preservedParts($box)) {
                    array_push($prepared, ...$prepare($parts, $isolated));
                    continue;
                }
                if ('line-break' === $box->display) {
                    $paragraphs[] = [];
                    $prepared[] = $box;
                    continue;
                }
                if ('none' === $box->display || 'marker' === $box->pseudoElement && 'inside' !== ($box->style['list-style-position'] ?? 'outside') || null !== $box->topLayer || \in_array($box->style['position'] ?? 'static', ['absolute', 'fixed'], true) || 'none' !== ($box->style['float'] ?? 'none')) {
                    $prepared[] = $box;
                    continue;
                }
                $inline = \in_array($box->display, ['inline', 'ruby', 'ruby-pair'], true);
                if (!$inline && !str_starts_with($box->display, 'inline-')) {
                    $paragraphs[] = [];
                    $prepared[] = $box;
                    continue;
                }
                $paragraph = array_key_last($paragraphs);
                $isolate = \in_array($box->style['unicode-bidi'] ?? 'normal', ['isolate', 'isolate-override', 'plaintext'], true);
                $atomic = !$inline || null !== $box->image || null !== $box->replacedContent || '1' === ($box->style['-renderer-atomic-inline'] ?? null);
                if (!$isolated && !$isolate && !$atomic) {
                    $text = $box->text ?? ($box->node instanceof \Dom\Text ? $box->node->textContent : null);
                    if (null !== $text) {
                        $paragraphs[$paragraph][] = $this->paragraphs(self::preparedWhitespace($text, $box->style), $box->style['white-space'] ?? 'normal')[0];
                    }
                }
                $children = $atomic ? $box->children : $prepare($box->children, $isolated || $isolate);
                $copy = $this->copiedBox($box, new Box($box->node, $box->display, $box->style, $children, $box->text, $box->image, $box->selection, $box->pseudoElement, $box->topLayer, $box->borderImage, $box->anchor, $box->replacedContent, $box->anchorReferences, $box->positionTries, $box->tableSpans));
                $owners[$copy] = [$paragraph, !$isolated && !$isolate && !$atomic];
                $prepared[] = $copy;
            }

            return $prepared;
        };
        $boxes = $prepare($boxes);
        $directions = array_map(static fn (array $chunks): string => LanguageDirection::firstStrong($chunks) ?? 'ltr', $paragraphs);
        $apply = function (Box $box) use (&$apply, $owners, $directions): Box {
            if (!isset($owners[$box])) {
                return $box;
            }
            [$paragraph, $textDirection] = $owners[$box];
            $style = $box->style;
            $style['-renderer-paragraph-direction'] = $directions[$paragraph];
            // Isolated and atomic descendants keep their own shaping direction.
            if (!$textDirection) {
                $style['-renderer-paragraph-isolate'] = '1';
            }

            return $this->copiedBox($box, new Box($box->node, $box->display, $style, array_map($apply, $box->children), $box->text, $box->image, $box->selection, $box->pseudoElement, $box->topLayer, $box->borderImage, $box->anchor, $box->replacedContent, $box->anchorReferences, $box->positionTries, $box->tableSpans));
        };

        return array_map($apply, $boxes);
    }

    private function placementEffects(): array
    {
        return [\count($this->positionedBoxes), \count($this->escapingFloats), \count($this->clearanceMargins), \count($this->fieldsetBoxes), \count($this->anchorSources), \count($this->subgridTracks), \count($this->tableStructures), \count($this->collapsedTables), \count($this->markerNodes), \count($this->readingFlows ?? []), \count($this->inlineContinuations ?? []), \count($this->inlineAdvances ?? []), \count($this->inlineIndents ?? []), \count($this->initialLetters ?? []), \count($this->sourceRuns ?? []), \count($this->plaintextParagraphs ?? []), \count($this->preservedParts ?? []), \count($this->uniformNowrap ?? []), $this->scrollbars, $this->requiredBars, $this->hasPickers, $this->hasAnchors];
    }

    private function samePlacement(Box $previous, Box $box): bool
    {
        if ($previous === $box) {
            return $this->placeableShape($box);
        }
        if ($previous->node !== $box->node || $previous->display !== $box->display || $previous->text !== $box->text || $previous->pseudoElement !== $box->pseudoElement || $previous->style !== $box->style || \count($previous->children) !== \count($box->children)
            || null !== $box->image || null !== $box->replacedContent || null !== $box->selection || null !== $box->topLayer || null !== $box->borderImage || null !== $box->anchor || $box->anchorReferences || $box->positionTries || $box->tableSpans) {
            return false;
        }
        foreach ($box->children as $index => $child) {
            if (!$this->samePlacement($previous->children[$index], $child)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a box and its descendants have none of the parts that keep a placement from being reused.
     */
    private function placeableShape(Box $box): bool
    {
        return $this->placeableShapes[$box] ??= null === $box->image && null === $box->replacedContent && null === $box->selection && null === $box->topLayer && null === $box->borderImage && null === $box->anchor && !$box->anchorReferences && !$box->positionTries && !$box->tableSpans && array_all($box->children, $this->placeableShape(...));
    }

    private function reusablePlacement(Box $box): bool
    {
        if (null !== $known = $this->reusableBoxes[$box] ?? null) {
            return $known;
        }
        $style = $box->style;
        if (null !== $box->image || null !== $box->replacedContent || null !== $box->selection || null !== $box->topLayer || null !== $box->borderImage || null !== $box->anchor || $box->anchorReferences || $box->positionTries || $box->tableSpans
            || !\in_array($box->display, ['block', 'inline', 'none'], true) || 'static' !== ($style['position'] ?? 'static') || 'none' !== ($style['float'] ?? 'none')
            || 'visible' !== ($style['overflow-x'] ?? $style['overflow'] ?? 'visible') || 'visible' !== ($style['overflow-y'] ?? $style['overflow'] ?? 'visible')) {
            return false;
        }

        return $this->reusableBoxes[$box] = array_all($box->children, $this->reusablePlacement(...));
    }

    /** @return array{key: string, offsets: array<string, array{?string, ?string}|array{?string, ?string, ?string, ?string, string}>}|null */
    private function flowWitness(Box $root, float $width, float $height): ?array
    {
        $hash = hash_init('sha256');
        // The hash takes the records in chunks, as one call per record costs more than the hashing
        $records = pack('dd', $width, $height);
        $nodes = $bytes = 0;
        $source = $root->node;
        $stack = null === $source ? [] : [$source];
        while ($stack) {
            $node = array_pop($stack);
            if (++$nodes > self::MAX_FLOW_NODES) {
                return null;
            }
            $bytes += \strlen($node->nodeName) + \strlen($node instanceof \Dom\CharacterData ? $node->data : '') + 128;
            if ($bytes > self::MAX_FLOW_BYTES) {
                return null;
            }
            $records .= serialize([$node->nodeType, $node->nodeName, $node->childNodes->length, $node instanceof \Dom\CharacterData ? $node->data : null]);
            if ($node instanceof \Dom\Element) {
                foreach ($node->attributes as $attribute) {
                    $bytes += \strlen($attribute->namespaceURI ?? '') + \strlen($attribute->name) + \strlen($attribute->value) + 64;
                    if ($bytes > self::MAX_FLOW_BYTES) {
                        return null;
                    }
                    $records .= serialize([$attribute->namespaceURI, $attribute->name, $attribute->value]);
                }
            }
            $records .= ';';
            if (\strlen($records) > 65536) {
                hash_update($hash, $records);
                $records = '';
            }
            for ($child = $node->lastChild; null !== $child; $child = $child->previousSibling) {
                if (\count($stack) >= self::MAX_FLOW_NODES - $nodes) {
                    return null;
                }
                $stack[] = $child;
            }
        }
        $stack = [$root];
        $nodes = 0;
        $offsets = $styles = [];
        while ($stack) {
            $box = array_pop($stack);
            if (++$nodes > self::MAX_FLOW_NODES || \count($stack) + \count($box->children) > self::MAX_FLOW_NODES - $nodes) {
                return null;
            }
            $style = $box->style;
            if (null !== $box->image || null !== $box->replacedContent || null !== $box->selection || null !== $box->topLayer || null !== $box->borderImage || null !== $box->anchor || $box->anchorReferences || $box->positionTries || $box->tableSpans
                || !\in_array($box->display, ['block', 'inline', 'none'], true)) {
                return null;
            }
            $base = $box->node?->baseURI;
            $bytes += \strlen($base ?? '');
            if ($bytes > self::MAX_FLOW_BYTES) {
                return null;
            }
            $owner = null === $box->node ? null : spl_object_id($box->node);
            if (null !== $owner) {
                $role = $owner.':'.($box->pseudoElement ?? '');
                $offset = [$style['--html-scroll-x'] ?? null, $style['--html-scroll-y'] ?? null];
                if (isset($style['--html-scroll-progress'])) {
                    array_push($offset, $style['--html-scroll-from-x'] ?? null, $style['--html-scroll-from-y'] ?? null, $style['--html-scroll-progress']);
                }
                if (isset($offsets[$role]) && $offsets[$role] !== $offset) {
                    return null;
                }
                $offsets[$role] = $offset;
                foreach (['--html-scroll-x', '--html-scroll-y', '--html-scroll-from-x', '--html-scroll-from-y', '--html-scroll-progress'] as $hint) {
                    if (\array_key_exists($hint, $style)) {
                        $style[$hint] = '';
                    }
                }
            }
            $attributes = [];
            if ($box->node instanceof \Dom\Element) {
                if (\in_array($box->node->localName, ['iframe', 'object', 'embed', 'input', 'textarea', 'select', 'button', 'video', 'audio', 'canvas'], true)) {
                    return null;
                }
                foreach ($box->node->attributes as $attribute) {
                    $bytes += \strlen($attribute->namespaceURI ?? '') + \strlen($attribute->name) + \strlen($attribute->value) + 64;
                    if ($bytes > self::MAX_FLOW_BYTES) {
                        return null;
                    }
                    $attributes[] = [$attribute->namespaceURI, $attribute->name, $attribute->value];
                }
            }
            // Boxes share few distinct styles: each is checked and hashed once, then referred to by its number
            $serializedStyle = serialize($style);
            if (!isset($styles[$serializedStyle])) {
                // The scroll hints left out of the style above take no part in these checks
                if ('static' !== ($style['position'] ?? 'static') || 'none' !== ($style['float'] ?? 'none')
                    || 'none' !== ($style['transform'] ?? 'none') || 'none' !== ($style['box-shadow'] ?? 'none') || 'none' !== ($style['text-shadow'] ?? 'none')
                    || 'none' !== ($style['animation-name'] ?? 'none') || 'none' !== ($style['animation'] ?? 'none') || 'none' !== ($style['transition'] ?? 'none') || 'none' !== ($style['transition-property'] ?? 'none')
                    || 'none' !== ($style['filter'] ?? 'none') || '1' !== ($style['opacity'] ?? '1') || 'none' !== ($style['contain'] ?? 'none') || isset($style['-renderer-atomic-inline'])) {
                    return null;
                }
                $styleBytes = 0;
                foreach ($style as $key => $value) {
                    $styleBytes += \strlen($key) + \strlen($value) + 64;
                }
                $styles[$serializedStyle] = [\count($styles), $styleBytes];
                $records .= serialize($serializedStyle);
            }
            [$styleNumber, $styleBytes] = $styles[$serializedStyle];
            $bytes += \strlen($box->text ?? '') + \strlen($box->display) + \strlen($box->pseudoElement ?? '') + 256 + $styleBytes;
            if ($bytes > self::MAX_FLOW_BYTES) {
                return null;
            }
            $records .= serialize([$owner, $box->display, $styleNumber, $box->text, $box->pseudoElement, \count($box->children), $attributes, $base]);
            if (\strlen($records) > 65536) {
                hash_update($hash, $records);
                $records = '';
            }
            foreach (array_reverse($box->children) as $child) {
                $stack[] = $child;
            }
        }

        hash_update($hash, $records);

        return ['key' => hash_final($hash), 'offsets' => $offsets];
    }

    private function flowSize(Fragment &$root): bool
    {
        $stack = [$root];
        $nodes = $bytes = 0;
        while ($stack) {
            $fragment = array_pop($stack);
            if (null !== $shared = $this->sharedSubtrees[$fragment] ?? null) {
                $nodes += $shared[0];
                $bytes += $shared[2];
                if ($nodes > self::MAX_FLOW_NODES) {
                    return false;
                }
                if ($bytes > self::MAX_FLOW_BYTES) {
                    unset($stack);

                    return $this->shareFlowStyles($root);
                }
                continue;
            }
            if (++$nodes > self::MAX_FLOW_NODES || \count($stack) + \count($fragment->children) > self::MAX_FLOW_NODES - $nodes) {
                return false;
            }
            $bytes += \strlen($fragment->text ?? '') + 256;
            foreach ($fragment->style as $key => $value) {
                $bytes += \strlen($key) + \strlen($value) + 64;
            }
            if (null !== $fragment->image || null !== $fragment->content || null !== $fragment->run && (null !== $fragment->run->caretPositions || null !== $fragment->run->sourceOffsets || null !== $fragment->run->selection)) {
                return false;
            }
            if ($bytes > self::MAX_FLOW_BYTES) {
                unset($stack);

                return $this->shareFlowStyles($root);
            }
            foreach (array_reverse($fragment->children) as $child) {
                $stack[] = $child;
            }
        }

        return true;
    }

    private function shareFlowStyles(Fragment &$root): bool
    {
        $stack = [$root];
        $nodes = $bytes = 0;
        while ($stack) {
            $fragment = array_pop($stack);
            if (null !== $shared = $this->sharedSubtrees[$fragment] ?? null) {
                $nodes += $shared[0];
                $bytes += $shared[1];
                if ($nodes > self::MAX_FLOW_NODES || $bytes > self::MAX_FLOW_BYTES) {
                    return false;
                }
                continue;
            }
            if (++$nodes > self::MAX_FLOW_NODES || \count($stack) + \count($fragment->children) > self::MAX_FLOW_NODES - $nodes
                || null !== $fragment->image || null !== $fragment->content || null !== $fragment->run && (null !== $fragment->run->caretPositions || null !== $fragment->run->sourceOffsets || null !== $fragment->run->selection)) {
                return false;
            }
            $bytes += \strlen($fragment->text ?? '') + 256;
            if ($bytes > self::MAX_FLOW_BYTES) {
                return false;
            }
            foreach (array_reverse($fragment->children) as $child) {
                $stack[] = $child;
            }
        }

        $stack = [$root];
        $order = $styles = $pool = $own = [];
        // Repeated styles need a serialization work limit even when their shared data fits.
        $remainingWork = self::MAX_FLOW_BYTES;
        while ($stack) {
            $fragment = array_pop($stack);
            if (null !== $shared = $this->sharedSubtrees[$fragment] ?? null) {
                if ($shared[3] > $remainingWork) {
                    return false;
                }
                $remainingWork -= $shared[3];
                foreach ($shared[4] as $key => [$cost, $style]) {
                    if (isset($pool[$key])) {
                        if ($pool[$key] !== $style) {
                            return false;
                        }
                    } else {
                        if (($bytes += $cost) > self::MAX_FLOW_BYTES) {
                            return false;
                        }
                        $pool[$key] = $style;
                    }
                }
                $order[] = $fragment;
                continue;
            }
            $cost = 0;
            $work = 32;
            foreach ($fragment->style as $key => $value) {
                if (!\is_string($value) || null !== \ReflectionReference::fromArrayElement($fragment->style, $key)) {
                    return false;
                }
                $size = \strlen($key) + \strlen($value);
                $cost += $size + 64;
                $work += $size + 32;
                if ($cost > self::MAX_FLOW_BYTES || $work > $remainingWork) {
                    return false;
                }
            }
            $remainingWork -= $work;
            // The pool compares the arrays it shares, so a fast hash is enough
            $key = hash('xxh128', serialize($fragment->style), true);
            if (isset($pool[$key])) {
                if ($pool[$key] !== $fragment->style) {
                    return false;
                }
            } else {
                if (($bytes += $cost) > self::MAX_FLOW_BYTES) {
                    return false;
                }
                $pool[$key] = $fragment->style;
            }
            $styles[spl_object_id($fragment)] = $pool[$key];
            $own[spl_object_id($fragment)] = [\strlen($fragment->text ?? '') + 256, $cost, $work, $key];
            $order[] = $fragment;
            foreach (array_reverse($fragment->children) as $child) {
                $stack[] = $child;
            }
        }

        // Count each style once only after rebuilding the retained graph with shared arrays.
        $replacements = [];
        foreach (array_reverse($order) as $fragment) {
            if (isset($this->sharedSubtrees[$fragment])) {
                $replacements[spl_object_id($fragment)] = $fragment;
                continue;
            }
            $children = array_map(static fn (Fragment $child): Fragment => $replacements[spl_object_id($child)], $fragment->children);
            $replacements[spl_object_id($fragment)] = new Fragment($fragment->node, $fragment->bounds, $styles[spl_object_id($fragment)], $fragment->text, $children, $fragment->image, $fragment->transform, $fragment->backgrounds, $fragment->run, $fragment->pseudoElement, $fragment->topLayer, $fragment->scroll, $fragment->borderImage, $fragment->anchor, $fragment->content, $fragment->surfaceBackground, $fragment->outline, $fragment->shadows, $fragment->fieldset, $fragment->clip, $fragment->mask, $fragment->paintOrder);
        }
        $root = $replacements[spl_object_id($root)];
        $this->sharedSubtrees ??= new \WeakMap();
        $totals = [];
        foreach (array_reverse($order) as $fragment) {
            $id = spl_object_id($fragment);
            if (isset($this->sharedSubtrees[$fragment])) {
                $totals[$id] = $this->sharedSubtrees[$fragment];
                continue;
            }
            [$text, $cost, $work, $key] = $own[$id];
            $total = [1, $text, $text + $cost, $work, [$key => [$cost, $styles[$id]]]];
            foreach ($fragment->children as $child) {
                $childTotal = $totals[spl_object_id($child)];
                $total[0] += $childTotal[0];
                $total[1] += $childTotal[1];
                $total[2] += $childTotal[2];
                $total[3] += $childTotal[3];
                $total[4] += $childTotal[4];
            }
            $totals[$id] = $total;
        }
        foreach ($this->placementReuse ?? [] as $node => $placements) {
            foreach ($placements as $index => $placement) {
                if (null !== $replacement = $replacements[spl_object_id($placement[2])] ?? null) {
                    $placements[$index][2] = $replacement;
                    if (isset($this->placementRoots[$placement[2]])) {
                        $this->placementRoots[$replacement] = true;
                    }
                    // The next frames add up the shared subtree of an unchanged placement instead of walking it
                    $this->sharedSubtrees[$replacement] ??= $totals[spl_object_id($placement[2])];
                }
            }
            $this->placementReuse[$node] = $placements;
        }

        return true;
    }

    private function flowFragment(Fragment $fragment): Fragment
    {
        if (!$this->flowOffsets || null === $fragment->node) {
            return $fragment;
        }
        $offsets = $this->flowOffsets[spl_object_id($fragment->node).':'.($fragment->pseudoElement ?? '')] ?? [null, null];
        if ([null, null] === $offsets && !isset($fragment->style['--html-scroll-x'], $fragment->style['--html-scroll-y'])) {
            return $fragment;
        }
        $style = $fragment->style;
        $hints = ['--html-scroll-x', '--html-scroll-y'];
        if (\count($offsets) > 2 || isset($style['--html-scroll-progress'])) {
            array_push($hints, '--html-scroll-from-x', '--html-scroll-from-y', '--html-scroll-progress');
        }
        foreach ($hints as $axis => $hint) {
            if (\array_key_exists($hint, $style)) {
                if (null === ($offsets[$axis] ?? null)) {
                    unset($style[$hint]);
                } else {
                    $style[$hint] = $offsets[$axis];
                }
            }
        }

        return $style === $fragment->style ? $fragment : new Fragment($fragment->node, $fragment->bounds, $style, $fragment->text, $fragment->children, $fragment->image, $fragment->transform, $fragment->backgrounds, $fragment->run, $fragment->pseudoElement, $fragment->topLayer, $fragment->scroll, $fragment->borderImage, $fragment->anchor, $fragment->content, $fragment->surfaceBackground, $fragment->outline, $fragment->shadows, $fragment->fieldset, $fragment->clip, $fragment->mask, $fragment->paintOrder);
    }

    /** @param list<Box> $boxes */
    private function recordReadingFlow(Box $owner, array $boxes): void
    {
        if (!$owner->node instanceof \Dom\Element || null !== $owner->pseudoElement) {
            return;
        }
        $items = $seen = [];
        $stack = array_reverse($boxes);
        while ($stack) {
            $box = array_pop($stack);
            if ('none' === $box->display || null !== $box->pseudoElement) {
                continue;
            }
            if ($box->node instanceof \Dom\Element && $box->node !== $owner->node && 'contents' !== $box->display) {
                $id = spl_object_id($box->node);
                if (!isset($seen[$id])) {
                    $items[] = $box->node;
                    $seen[$id] = true;
                }
                continue;
            }
            foreach (array_reverse($box->children) as $child) {
                $stack[] = $child;
            }
        }
        $this->readingFlows ??= new \SplObjectStorage();
        $this->readingFlows[$owner->node] = $items;
    }

    private function autoMargin(array $style, string $edge): bool
    {
        if (isset($style['margin-'.$edge])) {
            return 'auto' === strtolower(trim($style['margin-'.$edge]));
        }
        if (!isset($style['margin']) || false === stripos($style['margin'], 'auto')) {
            return false;
        }
        $values = \Symfony\Component\HtmlRenderer\Css\ValueTokenizer::split($style['margin']);
        $value = match ($edge) {
            'top' => $values[0] ?? '0',
            'right' => $values[1] ?? $values[0] ?? '0',
            'bottom' => $values[2] ?? $values[0] ?? '0',
            default => $values[3] ?? $values[1] ?? $values[0] ?? '0',
        };

        return 'auto' === strtolower($value);
    }

    /** @param array{float, float, float, float} $margin */
    private function marginBox(array $style, float $base, FontStyle $font, float $usedSize, float $chrome, array $margin): array
    {
        if (!$this->layoutMetrics instanceof MarginBoxMetricsInterface || 0.0 !== $chrome || $usedSize <= 0 || !isset($style['width']) || !isset($style['margin']) && !isset($style['margin-left']) && !isset($style['margin-right']) || 'horizontal-tb' !== ($style['writing-mode'] ?? 'horizontal-tb') || $margin[1] < 0 || $margin[3] < 0 || 0.0 === $margin[1] + $margin[3]) {
            return $margin;
        }
        $values = \Symfony\Component\HtmlRenderer\Css\ValueTokenizer::split($style['margin'] ?? '0');
        $left = $style['margin-left'] ?? $values[3] ?? $values[1] ?? $values[0] ?? '0';
        $right = $style['margin-right'] ?? $values[1] ?? $values[0] ?? '0';
        foreach ([$style['width'], $style['min-width'] ?? '0', $style['max-width'] ?? 'none', $left, $right] as $value) {
            if (str_contains($value, '%') || 'auto' === strtolower(trim($value))) {
                return $margin;
            }
        }
        $preferredSize = $this->length($style['width'], $base, $font, 'width', false, false);
        $preferredLeft = $this->length($left, $base, $font, 'margin-left', false, false);
        $preferredRight = $this->length($right, $base, $font, 'margin-right', false, false);
        if (null === $preferredSize || null === $preferredLeft || null === $preferredRight || $preferredLeft < 0 || $preferredRight < 0) {
            return $margin;
        }
        $preferredSize = $this->constrain($preferredSize, $style, 'width', $base, $font, 0.0, false);
        if ($preferredSize <= 0 || !is_finite($preferredSize) || !is_finite($preferredLeft) || !is_finite($preferredRight) || !is_finite($usedSize)) {
            return $margin;
        }
        $pair = $this->layoutMetrics->constrainMarginBox($preferredSize, $usedSize, [$preferredLeft, $preferredRight], [$margin[3], $margin[1]], false);
        if (!array_is_list($pair) || 2 !== \count($pair)) {
            throw new InvalidArgumentException('Margin allocation must return two finite, non-negative lengths.');
        }
        foreach ($pair as $value) {
            if (!\is_int($value) && !\is_float($value) || !is_finite($value) || $value < 0) {
                throw new InvalidArgumentException('Margin allocation must return two finite, non-negative lengths.');
            }
        }
        [$margin[3], $margin[1]] = $pair;

        return $margin;
    }

    private function autoMarginOffset(array $style, array $margin, float $room, string $direction): float
    {
        $left = $this->autoMargin($style, 'left');
        $right = $this->autoMargin($style, 'right');
        $free = $room - $margin[1] - $margin[3];
        if (!is_finite($free)) {
            return 0.0;
        }
        if (!$left && !$right) {
            return 'rtl' === $direction ? $free : 0.0;
        }
        if ($free <= 0) {
            return 'rtl' === $direction ? $free : 0.0;
        }
        if ($left && $right) {
            return $this->distribute([$free / 2, $free / 2], false)[0];
        }

        return $left ? $free : 0.0;
    }

    private static function borderWidthKeywords(array $style): array
    {
        foreach (['top', 'right', 'bottom', 'left'] as $edge) {
            $keyword = strtolower($style['border-'.$edge.'-width'] ?? $style['border-width'] ?? '');
            if (\in_array($keyword, ['thin', 'medium', 'thick'], true)) {
                $style['-renderer-border-'.$edge.'-width-keyword'] = $keyword;
            }
        }

        return $style;
    }

    /**
     * @return list<Box>|null
     */
    private function decoratedInlineParts(Box $box, float $width, float $firstRoom, array $inherited): ?array
    {
        if (!isset($box->style['padding-left']) && !isset($box->style['padding-right']) && !isset($box->style['border-left-width']) && !isset($box->style['border-right-width']) && !isset($box->style['border-left-style']) && !isset($box->style['border-right-style'])) {
            return null;
        }
        if ('inline' !== $box->display || isset($box->style['-renderer-decorated-continuation']) || null !== $box->pseudoElement || !$box->children || null !== $box->image || null !== $box->replacedContent || 'horizontal-tb' !== ($box->style['writing-mode'] ?? 'horizontal-tb') || !\in_array($inherited['text-align'] ?? 'start', ['start', 'left'], true)) {
            return null;
        }
        $font = $this->font($box->style, $inherited);
        if (array_any($this->edges($box->style, 'margin', $width, $font), static fn (float $margin): bool => 0.0 !== $margin)) {
            return null;
        }
        $padding = $this->edges($box->style, 'padding', $width, $font);
        $border = $this->borders(array_replace($box->style, ['-renderer-inline-decoration' => '1']), $width, $font);
        if (0.0 === $padding[1] + $padding[3] + $border[1] + $border[3]) {
            return null;
        }
        $stack = [$box];
        while ($stack) {
            $part = array_pop($stack);
            if ('inline' !== $part->display || null !== $part->image || null !== $part->replacedContent || null !== $part->topLayer || null !== $part->pseudoElement || null !== $part->borderImage || null !== $part->anchor || 'static' !== ($part->style['position'] ?? 'static') || 'none' !== ($part->style['float'] ?? 'none') || 'none' !== ($part->style['transform'] ?? 'none') || 'none' !== ($part->style['filter'] ?? 'none') || '1' !== ($part->style['opacity'] ?? '1') || 'none' !== ($part->style['box-shadow'] ?? 'none') || 'none' !== ($part->style['text-shadow'] ?? 'none') || 'none' !== ($part->style['clip-path'] ?? 'none') || 'none' !== ($part->style['mask-image'] ?? 'none') || 'none' !== ($part->style['contain'] ?? 'none') || 'normal' !== ($part->style['container-type'] ?? 'normal') || 'normal' !== ($part->style['unicode-bidi'] ?? 'normal') || !\in_array($part->style['white-space'] ?? 'normal', ['normal', 'pre-line', 'pre', 'pre-wrap', 'break-spaces'], true) || 'baseline' !== ($part->style['vertical-align'] ?? 'baseline') || isset($part->style['initial-letter']) || isset($part->style['-renderer-first-line-root']) || isset($part->style['background-image']) && 'none' !== $part->style['background-image']) {
                return null;
            }
            if ($part !== $box) {
                foreach ($part->style as $property => $value) {
                    if (preg_match('/^(?:padding|margin|border)(?:-|$)/', $property) && !\in_array($value, ['0', '0px', 'none', 'hidden', 'currentcolor', 'currentColor'], true)) {
                        return null;
                    }
                }
            }
            array_push($stack, ...$part->children);
        }
        $clone = 'clone' === strtolower($box->style['box-decoration-break'] ?? $box->style['-webkit-box-decoration-break'] ?? 'slice');
        $rtl = 'rtl' === $font->direction;
        $startEdge = $rtl ? 'right' : 'left';
        $endEdge = $rtl ? 'left' : 'right';
        $startIndex = $rtl ? 1 : 3;
        $endIndex = $rtl ? 3 : 1;
        $used = self::borderWidthKeywords($box->style);
        $used['padding-'.$endEdge] = $used['border-'.$endEdge.'-width'] = '0px';
        if (!$clone) {
            $used['padding-'.$startEdge] = $used['border-'.$startEdge.'-width'] = '0px';
        }
        $content = $box->children;
        $closingAttached = !InlineFormatting::hasCollapsibleTrailingSpace($content[array_key_last($content)], $box->style['white-space'] ?? 'normal');
        if ($closingAttached && $padding[$endIndex] + $border[$endIndex] > 0) {
            $tail = new Box(null, 'inline', ['-renderer-decorated-continuation' => '1'], [], "\u{2060}");
            $this->inlineContinuations ??= new \WeakMap();
            $this->inlineContinuations[$tail] = new Fragment(null, new Rect(0.0, 0.0, $padding[$endIndex] + $border[$endIndex], 0.0), ['display' => 'inline-block']);
            $content[] = $tail;
        }
        $virtual = new Box($box->node, 'inline', $used, $content);
        $this->boxOrigins[$virtual] = $this->boxOrigins[$box] ?? $box;
        $prefix = max(0.0, $width - $firstRoom) + ($clone ? 0.0 : $padding[$startIndex] + $border[$startIndex]);
        $this->inlineIndents ??= new \WeakMap();
        $this->inlineIndents[$virtual] = [$prefix, 0.0, false];
        $collect = function (Fragment $root): array {
            $groups = [];
            foreach ($root->children as $child) {
                foreach ($this->inlineFragmentLines($child) as $key => $piece) {
                    $groups[$key][] = $piece;
                }
            }

            return $groups;
        };
        $collectLines = $this->collectInlineLines;
        $this->collectInlineLines = $collectLines || 0.0 === $font->lineHeight && 'normal' === ($box->style['white-space'] ?? 'normal');
        try {
            $fragment = $this->place($virtual, 0.0, 0.0, $width, $this->viewportHeight, $inherited, $width);
        } finally {
            $this->collectInlineLines = $collectLines;
        }
        $groups = $collect($fragment);
        if (!$groups) {
            return null;
        }
        uksort($groups, static fn (string $a, string $b): int => (float) $a <=> (float) $b);
        $metrics = $this->measureText('', $font);
        $ownerBaseline = self::textBaseline($font, $metrics);
        $decorationHeight = $metrics->ascent + $metrics->descent + $padding[0] + $padding[2] + $border[0] + $border[2];
        $parts = [];
        $last = array_key_last($groups);
        foreach ($groups as $key => $children) {
            if (($this->remainingInlineFragments -= 2) < 0) {
                throw new LengthException('Inline fragmentation exceeds the box count limit.');
            }
            $leftEdge = $clone || ($rtl ? $key === $last : !$parts) ? $padding[3] + $border[3] : 0.0;
            $rightEdge = $clone || ($rtl ? !$parts : $key === $last) ? $padding[1] + $border[1] : 0.0;
            $x = min(array_map(static fn (Fragment $child): float => $child->bounds->x, $children));
            $y = min(array_map(static fn (Fragment $child): float => $child->bounds->y, $children));
            $right = max(array_map(static fn (Fragment $child): float => $child->bounds->x + $child->bounds->width, $children));
            $bottom = max(array_map(static fn (Fragment $child): float => $child->bounds->y + $child->bounds->height, $children));
            $baseline = (float) $key;
            $top = $baseline - $metrics->ascent - $padding[0] - $border[0];
            $before = min($y, $baseline - $ownerBaseline) - $top;
            $after = $top + $decorationHeight - max($bottom, $baseline + $font->lineHeight - $ownerBaseline);
            $bounds = new Rect($x - $leftEdge, $top, $right - $x + $leftEdge + $rightEdge, $decorationHeight);
            $style = $fragment->style;
            $style['-renderer-decoration-before'] = \sprintf('%.17H', $before);
            $style['-renderer-decoration-after'] = \sprintf('%.17H', $after);
            $style['padding-left'] = $style['border-left-width'] = '0px';
            $style['padding-right'] = $style['border-right-width'] = '0px';
            if ($leftEdge > 0) {
                $style['padding-left'] = \sprintf('%.17Hpx', $padding[3]);
                $style['border-left-width'] = \sprintf('%.17Hpx', $border[3]);
            }
            if ($rightEdge > 0) {
                $style['padding-right'] = \sprintf('%.17Hpx', $padding[1]);
                $style['border-right-width'] = \sprintf('%.17Hpx', $border[1]);
            }
            $prepared = new Fragment($box->node, $bounds, $style, null, $children, null, null, [], null, null, null, null, null, null, null, null, null, null, null, null, null, $fragment->paintOrder);
            $partStyle = array_replace($style, ['-renderer-decorated-continuation' => '1']);
            $text = implode('', array_map($this->inlineFragmentText(...), $children));
            $part = new Box($box->node, 'inline', $partStyle, [], $text);
            $this->inlineContinuations ??= new \WeakMap();
            $this->inlineContinuations[$part] = $prepared;
            if ($clone && (!$closingAttached || $key !== $last)) {
                $this->inlineAdvances ??= new \WeakMap();
                $this->inlineAdvances[$part] = max(0.0, $bounds->width - $padding[$endIndex] - $border[$endIndex]);
            }
            $this->boxOrigins[$part] = $this->boxOrigins[$box] ?? $box;
            if ($parts) {
                $parts[] = new Box(null, 'line-break');
            }
            $parts[] = $part;
        }

        return $parts;
    }

    private function inlineFragmentText(Fragment $fragment): string
    {
        return $fragment->text ?? implode('', array_map($this->inlineFragmentText(...), $fragment->children));
    }

    private function inlineFragmentLines(Fragment $fragment): array
    {
        if (null !== $fragment->text) {
            $baseline = $fragment->bounds->y + (float) ($fragment->style['-renderer-baseline'] ?? $fragment->bounds->height);

            return [$this->inlineLineKeys[$fragment] ?? \sprintf('%.17H', $baseline) => $fragment];
        }
        $groups = [];
        foreach ($fragment->children as $child) {
            foreach ($this->inlineFragmentLines($child) as $key => $piece) {
                $groups[$key][] = $piece;
            }
        }
        $result = [];
        foreach ($groups as $key => $children) {
            $x = min(array_map(static fn (Fragment $child): float => $child->bounds->x, $children));
            $y = min(array_map(static fn (Fragment $child): float => $child->bounds->y, $children));
            $right = max(array_map(static fn (Fragment $child): float => $child->bounds->x + $child->bounds->width, $children));
            $bottom = max(array_map(static fn (Fragment $child): float => $child->bounds->y + $child->bounds->height, $children));
            if (--$this->remainingInlineFragments < 0) {
                throw new LengthException('Inline fragmentation exceeds the box count limit.');
            }
            $result[$key] = new Fragment($fragment->node, new Rect($x, $y, $right - $x, $bottom - $y), $fragment->style, null, $children, null, null, [], null, null, null, null, null, null, null, null, null, null, null, null, null, $fragment->paintOrder);
        }

        return $result;
    }

    private function inlineDecoration(Box $box, array $style, array $inherited = []): bool
    {
        return 'inline' === $box->display && null === $box->image && null === $box->replacedContent
            && !(null === $box->pseudoElement && $box->node instanceof \Dom\Element && \in_array($box->node->localName, ['input', 'textarea', 'select', 'button'], true))
            && !\in_array($inherited['display'] ?? 'block', ['flex', 'inline-flex', 'grid', 'inline-grid'], true)
            && !\in_array($style['position'] ?? 'static', ['absolute', 'fixed'], true) && 'none' === ($style['float'] ?? 'none');
    }

    private function stickyPosition(Fragment $fragment, Rect $port, Rect $containing, float $marginWidth): Fragment
    {
        if (null !== $fragment->topLayer || 'fixed' === ($fragment->style['position'] ?? 'static')) {
            return $fragment;
        }
        $source = $fragment;
        if ('sticky' === ($fragment->style['position'] ?? 'static')) {
            $font = $this->font($fragment->style, []);
            $margin = $this->edges($fragment->style, 'margin', $marginWidth, $font);
            $bounds = $fragment->bounds;
            $offsets = [0.0, 0.0];
            $stuck = [];
            $mode = $fragment->style['writing-mode'] ?? 'horizontal-tb';
            $direction = $fragment->style['direction'] ?? 'ltr';
            $starts = [\Symfony\Component\HtmlRenderer\Css\LogicalProperties::physical('inset-inline-start', $mode, $direction), \Symfony\Component\HtmlRenderer\Css\LogicalProperties::physical('inset-block-start', $mode, $direction)];
            foreach ([['left', 'right', $bounds->x, $bounds->width, $port->x, $port->width, $containing->x, $containing->width, 3, 1], ['top', 'bottom', $bounds->y, $bounds->height, $port->y, $port->height, $containing->y, $containing->height, 0, 2]] as $axis => [$start, $end, $position, $size, $portStart, $extent, $limitStart, $limitExtent, $before, $after]) {
                $insetStart = $this->length($fragment->style[$start] ?? 'auto', $extent, $font, $start, 1 === $axis);
                $insetEnd = $this->length($fragment->style[$end] ?? 'auto', $extent, $font, $end, 1 === $axis);
                if (null === $insetStart && null === $insetEnd) {
                    continue;
                }
                $usedStart = $insetStart ?? 0.0;
                $usedEnd = $insetEnd ?? 0.0;
                if ($extent - $usedStart - $usedEnd < $size) {
                    if (\in_array($start, $starts, true)) {
                        $usedEnd = $extent - $usedStart - $size;
                    } else {
                        $usedStart = $extent - $usedEnd - $size;
                    }
                }
                $target = $position;
                if (null !== $insetStart) {
                    $target = max($target, $portStart + $usedStart);
                }
                if (null !== $insetEnd) {
                    $target = min($target, $portStart + $extent - $usedEnd - $size);
                }
                if ($target > $position) {
                    $edge = min($margin[$after], $limitStart + $limitExtent - $position - $size);
                    $target = max($position, min($target, $limitStart + $limitExtent - $size - $edge));
                } elseif ($target < $position) {
                    $edge = min($margin[$before], $position - $limitStart);
                    $target = min($position, max($target, $limitStart + $edge));
                }
                $offsets[$axis] = $target - $position;
                if (0.0 !== $offsets[$axis]) {
                    $stuck[] = $offsets[$axis] > 0 ? $start : $end;
                }
            }
            if ($offsets[0] || $offsets[1]) {
                $fragment = $this->scrollTranslate($fragment, ...$offsets);
            }
            $style = $fragment->style;
            unset($style['-renderer-stuck']);
            if ($stuck) {
                $style['-renderer-stuck'] = implode(' ', $stuck);
            }
            if ($style !== $fragment->style) {
                $fragment = new Fragment($fragment->node, $fragment->bounds, $style, $fragment->text, $fragment->children, $fragment->image, $fragment->transform, $fragment->backgrounds, $fragment->run, $fragment->pseudoElement, $fragment->topLayer, $fragment->scroll, $fragment->borderImage, $fragment->anchor, $fragment->content, $fragment->surfaceBackground, $fragment->outline, $fragment->shadows, $fragment->fieldset, $fragment->clip, $fragment->mask, $fragment->paintOrder);
            }
        }
        $children = $fragment->children;
        if (null === $fragment->scroll) {
            $content = \in_array($fragment->style['display'] ?? 'block', ['table-row', 'table-row-group', 'table-header-group', 'table-footer-group'], true) ? $containing : $fragment->getContentBox();
            $children = array_map(fn (Fragment $child): Fragment => $this->stickyPosition($child, $port, $content, $content->width), $children);
        }

        $result = $children === $fragment->children ? $fragment : new Fragment($fragment->node, $fragment->bounds, $fragment->style, $fragment->text, $children, $fragment->image, $fragment->transform, $fragment->backgrounds, $fragment->run, $fragment->pseudoElement, $fragment->topLayer, $fragment->scroll, $fragment->borderImage, $fragment->anchor, $fragment->content, $fragment->surfaceBackground, $fragment->outline, $fragment->shadows, $fragment->fieldset, $fragment->clip, $fragment->mask, $fragment->paintOrder);
        if ($result !== $source && isset($this->anchorSources[$source])) {
            $this->anchorSources[$result] = $this->anchorSources[$source];
        }

        return $result;
    }

    private static function atomicInline(Box|Fragment $part): bool
    {
        return null !== $part->image || null !== ($part instanceof Box ? $part->replacedContent : $part->content)
            || \in_array($part instanceof Box ? $part->display : ($part->style['display'] ?? 'inline'), ['inline-block', 'inline-flex', 'inline-grid', 'inline-table', 'ruby-pair'], true);
    }

    private function inlineParagraphSource(Box $paragraph, array $style, FontStyle $font, bool $decorated = false): ?array
    {
        $fontValues = get_object_vars($font);
        unset($fontValues['direction']);
        $text = '';
        $characters = $nodes = $bytes = 0;
        $sources = [];
        if (\count($paragraph->children) > self::MAX_FLOW_NODES) {
            return null;
        }
        $pending = array_reverse($paragraph->children);
        while ($pending) {
            $part = array_pop($pending);
            if (\is_string($part)) {
                if (($bytes += \strlen($part)) > self::MAX_FLOW_BYTES) {
                    return null;
                }
                $text .= $part;
                ++$characters;
                continue;
            }
            if (++$nodes > self::MAX_FLOW_NODES) {
                return null;
            }
            if ('none' === $part->display) {
                continue;
            }
            $values = $part->style;
            if (!\in_array($part->display, ['inline', 'contents'], true) || null !== $part->pseudoElement || null !== $part->topLayer || self::atomicInline($part)
                || 'static' !== ($values['position'] ?? 'static') || 'none' !== ($values['float'] ?? 'none') || 'baseline' !== ($values['vertical-align'] ?? 'baseline')
                || 'horizontal-tb' !== ($values['writing-mode'] ?? 'horizontal-tb') || !\in_array($values['white-space'] ?? 'normal', ['normal', 'nowrap'], true) || 'collapse' !== ($values['white-space-collapse'] ?? 'collapse')
                || array_any(['transform', 'translate', 'rotate', 'scale'], static fn (string $property): bool => 'none' !== ($values[$property] ?? 'none'))) {
                return null;
            }
            if (!$decorated) {
                foreach (['padding', 'padding-left', 'padding-right', 'margin', 'margin-left', 'margin-right', 'border-width', 'border-left-width', 'border-right-width'] as $property) {
                    if (!\in_array($values[$property] ?? '0', ['0', '0px'], true)) {
                        return null;
                    }
                }
            }
            $partFont = get_object_vars($this->font($values, $style));
            unset($partFont['direction']);
            if ($partFont !== $fontValues || !\in_array($values['unicode-bidi'] ?? 'normal', ['normal', 'isolate'], true)) {
                return null;
            }
            if ('isolate' === ($values['unicode-bidi'] ?? 'normal')) {
                if (($bytes += 3) > self::MAX_FLOW_BYTES) {
                    return null;
                }
                $text .= 'rtl' === ($values['direction'] ?? 'ltr') ? "\u{2067}" : "\u{2066}";
                ++$characters;
                $pending[] = "\u{2069}";
            }
            if (null !== $part->text) {
                if (!$part->node instanceof \Dom\Text || $part->children || isset($sources[spl_object_id($part->node)]) || false !== strpbrk($part->node->data, "\t\r\n\f") || preg_match('/[\x00-\x1f\x{2028}-\x{202e}\x{2066}-\x{2069}]/u', $part->text)) {
                    return null;
                }
                if (($bytes += \strlen($part->text) + 128) > self::MAX_FLOW_BYTES) {
                    return null;
                }
                $sources[spl_object_id($part->node)] = [$part->node, $characters, $part->text, 0, 0];
                $text .= $part->text;
                $characters += LineBreaks::graphemeCount($part->text);
            }
            if (\count($pending) + \count($part->children) > self::MAX_FLOW_NODES) {
                return null;
            }
            foreach (array_reverse($part->children) as $child) {
                $pending[] = $child;
            }
        }
        if ($characters + 1 > intdiv(self::MAX_FLOW_BYTES - $bytes, 64)) {
            return null;
        }

        return ['text' => $text, 'sources' => $sources, 'characters' => $characters, 'bytes' => $bytes];
    }

    /** @param list<Fragment> $children */
    private function contextualInlineDirection(Box $paragraph, array $children, array $style, FontStyle $font): array
    {
        if ('rtl' !== ($style['direction'] ?? 'ltr') || null !== $paragraph->replacedContent || null !== $paragraph->image || null !== $paragraph->topLayer || 'static' !== ($style['position'] ?? 'static') || 'none' !== ($style['float'] ?? 'none')
            || array_any(['transform', 'translate', 'rotate', 'scale'], static fn (string $property): bool => 'none' !== ($style[$property] ?? 'none')) || !\in_array($paragraph->display, ['block', 'flow-root', 'list-item'], true) || \count($paragraph->children) < 2
            || 'horizontal-tb' !== ($style['writing-mode'] ?? 'horizontal-tb') || !\in_array($style['white-space'] ?? 'normal', ['normal', 'nowrap'], true) || 'collapse' !== ($style['white-space-collapse'] ?? 'collapse')
            || 'justify' === ($style['text-align'] ?? 'start') || 'justify' === ($style['text-align-last'] ?? 'auto') || !\in_array($style['unicode-bidi'] ?? 'normal', ['normal', 'isolate'], true)) {
            return $children;
        }
        $source = $this->inlineParagraphSource($paragraph, $style, $font);
        if (null === $source) {
            return $children;
        }
        ['text' => $text, 'sources' => $sources, 'characters' => $characters, 'bytes' => $bytes] = $source;
        if (\count($sources) < 2 || \count($children) > self::MAX_FLOW_NODES || $characters + 1 > intdiv(self::MAX_FLOW_BYTES - $bytes, 64)) {
            return $children;
        }
        $bytes += ($characters + 1) * 64;
        $measurement = $this->measureText($text, $font);
        $positions = $measurement->caretPositions;
        if (null !== $measurement->atomicClusterBoundaries || null === $positions || \count($positions) !== $characters + 1 || 0 !== $positions[0] && 0.0 !== $positions[0]) {
            return $children;
        }
        for ($i = 1; $i < \count($positions); ++$i) {
            if (!is_finite($positions[$i]) || $positions[$i] < $positions[$i - 1]) {
                return $children;
            }
        }
        $pending = array_reverse($children);
        $order = $mapped = $lines = [];
        while ($pending) {
            $fragment = array_pop($pending);
            if (\count($order) >= self::MAX_FLOW_NODES || ($bytes += 128) > self::MAX_FLOW_BYTES || \count($pending) + \count($fragment->children) > self::MAX_FLOW_NODES) {
                return $children;
            }
            $order[] = $fragment;
            foreach (array_reverse($fragment->children) as $child) {
                $pending[] = $child;
            }
            if (null === $fragment->text || '' === $fragment->text) {
                continue;
            }
            if (!$fragment->node instanceof \Dom\Text || !isset($sources[$id = spl_object_id($fragment->node)])) {
                return $children;
            }
            $source = $sources[$id];
            $start = strpos($source[2], $fragment->text, $source[3]);
            if (false === $start || '' !== trim(substr($source[2], $source[3], $start - $source[3]), ' ')) {
                return $children;
            }
            $from = $source[1] + $source[4] + $start - $source[3];
            $length = LineBreaks::graphemeCount($fragment->text);
            $sources[$id][3] = $start + \strlen($fragment->text);
            $sources[$id][4] = $from - $source[1] + $length;
            $advance = (float) ($positions[$from + $length] - $positions[$from]);
            $line = pack('d', 0.0 === $fragment->bounds->y ? 0.0 : $fragment->bounds->y);
            $lines[$line] ??= [$fragment->bounds->x, $positions[$from]];
            if ($advance !== $fragment->bounds->width || $fragment->bounds->x !== $lines[$line][0] + ($positions[$from] - $lines[$line][1])) {
                return $children;
            }
            $mapped[spl_object_id($fragment)] = [$from, $length];
        }
        $replacements = [];
        foreach (array_reverse($order) as $fragment) {
            $nested = array_map(static fn (Fragment $child): Fragment => $replacements[spl_object_id($child)] ?? $child, $fragment->children);
            $values = $fragment->style;
            $run = $fragment->run;
            if (isset($mapped[spl_object_id($fragment)])) {
                [$from, $length] = $mapped[spl_object_id($fragment)];
                $values['direction'] = 'ltr';
                if (null !== $run) {
                    $carets = array_map(static fn (int|float $position): float => $position - $positions[$from], \array_slice($positions, $from, $length + 1));
                    $run = new TextRun($run->start, $run->end, $run->selection, $run->sourceOffsets, $carets);
                }
            }
            if ($values !== $fragment->style || $nested !== $fragment->children || $run !== $fragment->run) {
                $replacements[spl_object_id($fragment)] = new Fragment($fragment->node, $fragment->bounds, $values, $fragment->text, $nested, $fragment->image, $fragment->transform, $fragment->backgrounds, $run, $fragment->pseudoElement, $fragment->topLayer, $fragment->scroll, $fragment->borderImage, $fragment->anchor, $fragment->content, $fragment->surfaceBackground, $fragment->outline, $fragment->shadows, $fragment->fieldset, $fragment->clip, $fragment->mask, $fragment->paintOrder);
            }
        }

        return array_map(static fn (Fragment $child): Fragment => $replacements[spl_object_id($child)] ?? $child, $children);
    }

    /** @param list<int> $indices */
    private function reverseAtomicLine(Box $paragraph, array &$children, array $indices, array $style, float $left, float $right, float $width): void
    {
        $bidi = $style['unicode-bidi'] ?? 'normal';
        if (!$indices || !is_finite($left) || !is_finite($right) || $right - $left > $width || 'horizontal-tb' !== ($style['writing-mode'] ?? 'horizontal-tb')
            || !\in_array($style['text-indent'] ?? '0', ['0', '0px'], true) || !\in_array($bidi, ['normal', 'isolate'], true) || 'justify' === ($style['text-align'] ?? 'start') || 'justify' === ($style['text-align-last'] ?? 'auto')
            || 'isolate' !== $bidi && !\in_array($paragraph->display, ['block', 'flow-root', 'list-item', 'inline-block'], true)) {
            return;
        }
        $valid = static function (Box|Fragment $part) use ($paragraph, $bidi): bool {
            $values = $part->style;
            if (null !== $part->topLayer || $part instanceof Fragment && null !== $part->transform || 'static' !== ($values['position'] ?? 'static') || 'none' !== ($values['float'] ?? 'none')
                || array_any(['transform', 'translate', 'rotate', 'scale'], static fn (string $property): bool => 'none' !== ($values[$property] ?? 'none'))
                || 'rtl' !== ($values['direction'] ?? 'rtl') || 'horizontal-tb' !== ($values['writing-mode'] ?? 'horizontal-tb') || !\in_array($values['white-space'] ?? 'normal', ['normal', 'nowrap'], true)
                || 'normal' !== ($values['unicode-bidi'] ?? 'normal') && ($values['unicode-bidi'] !== $bidi || null === $paragraph->node || $part->node !== $paragraph->node || $part->pseudoElement !== $paragraph->pseudoElement)) {
                return false;
            }
            foreach (['margin', 'margin-left', 'margin-right', 'margin-inline', 'margin-inline-start', 'margin-inline-end', 'text-indent'] as $property) {
                if (isset($values[$property]) && !\in_array($values[$property], ['0', '0px'], true)) {
                    return false;
                }
            }

            return true;
        };
        $atomic = 0;
        $run = null;
        $leaf = static function (Fragment $part) use (&$leaf, &$atomic, &$run, $valid): bool {
            if (!$valid($part)) {
                return false;
            }
            if (self::atomicInline($part)) {
                ++$atomic;

                return true;
            }
            if ($part->children) {
                if (null !== $part->text) {
                    return false;
                }
                $start = \INF;
                $end = -\INF;
                foreach ($part->children as $child) {
                    $offset = $child->bounds->x - $part->bounds->x;
                    $start = min($start, $offset);
                    $end = max($end, $offset + $child->bounds->width);
                    if (!$leaf($child)) {
                        return false;
                    }
                }

                return 0.0 === $start && $part->bounds->width === $end;
            }
            if (null === $part->text || '' === $part->text || null !== $run || 0.0 === $part->bounds->width) {
                return false;
            }
            $run = $part->text;

            return true;
        };
        foreach ($indices as $index) {
            if (!$leaf($children[$index])) {
                return;
            }
        }
        if (!$atomic || $atomic + (null === $run ? 0 : 1) < 2) {
            return;
        }
        $sourceText = null;
        $source = static function (Box $part) use (&$source, &$sourceText, $valid): bool {
            if ('none' === $part->display) {
                return true;
            }
            if (!$valid($part) || $part->replacedContent instanceof \Symfony\Component\HtmlRenderer\Content\FragmentableContentInterface) {
                return false;
            }
            if (self::atomicInline($part)) {
                return true;
            }
            if (!\in_array($part->display, ['inline', 'contents'], true)) {
                return false;
            }
            $text = $part->text ?? ($part->node instanceof \Dom\Text ? $part->node->textContent : null);
            if (null !== $text && '' !== $text) {
                if (null !== $sourceText || preg_match('/[\x00-\x1f\x{85}\x{2028}-\x{202e}\x{2066}-\x{206f}]/u', $text)) {
                    return false;
                }
                $sourceText = $text;
            }
            foreach ($part->children as $child) {
                if (!$source($child)) {
                    return false;
                }
            }

            return true;
        };
        foreach ($paragraph->children as $child) {
            if (!$source($child)) {
                return;
            }
        }
        if (null !== $paragraph->text || null !== $sourceText && trim(preg_replace('/ +/', ' ', $sourceText)) !== trim($run ?? '') || null === $sourceText && null !== $run) {
            return;
        }
        foreach ($indices as $index) {
            $children[$index] = $this->mirrorAtomicPart($children[$index], $left, $right);
        }
    }

    private function mirrorAtomicPart(Fragment $part, float $left, float $right): Fragment
    {
        $offset = $right - $part->bounds->x - $part->bounds->width - ($part->bounds->x - $left);
        if (self::atomicInline($part) || !$part->children) {
            return 0.0 === $offset ? $part : $this->translate($part, $offset, 0.0);
        }

        return $this->translate($part, $offset, 0.0, fn (Fragment $child): Fragment => $this->mirrorAtomicPart($child, $left, $right));
    }

    private function uniformNowrapInline(Box $box, bool $root = true): bool
    {
        if ($root ? !\in_array($box->display, ['block', 'flow-root', 'inline', 'inline-block', 'list-item'], true) : 'inline' !== $box->display) {
            return false;
        }
        foreach (['white-space', 'writing-mode', 'unicode-bidi', 'column-count', 'column-width', 'position', 'float', 'list-style-position'] as $property) {
            if (\array_key_exists($property, $box->style) && null !== \ReflectionReference::fromArrayElement($box->style, $property)) {
                return false;
            }
        }
        if (null !== $uniform = $this->uniformNowrap[$box] ?? null) {
            return $uniform;
        }
        $this->uniformNowrap ??= new \WeakMap();
        if (null !== $box->image || null !== $box->replacedContent || 'nowrap' !== ($box->style['white-space'] ?? 'normal') || 'horizontal-tb' !== ($box->style['writing-mode'] ?? 'horizontal-tb') || 'plaintext' === ($box->style['unicode-bidi'] ?? 'normal') || 'auto' !== ($box->style['column-count'] ?? 'auto') || 'auto' !== ($box->style['column-width'] ?? 'auto')) {
            return $this->uniformNowrap[$box] = false;
        }
        foreach ($box->children as $index => $child) {
            if (null !== \ReflectionReference::fromArrayElement($box->children, $index)) {
                return $this->uniformNowrap[$box] = false;
            }
            foreach (['position', 'float', 'list-style-position'] as $property) {
                if (\array_key_exists($property, $child->style) && null !== \ReflectionReference::fromArrayElement($child->style, $property)) {
                    return $this->uniformNowrap[$box] = false;
                }
            }
            if ('none' === $child->display || null !== $child->topLayer || \in_array($child->style['position'] ?? 'static', ['absolute', 'fixed'], true) || str_contains($box->display, 'list-item') && 'marker' === $child->pseudoElement && 'inside' !== ($child->style['list-style-position'] ?? $box->style['list-style-position'] ?? 'outside')) {
                continue;
            }
            if ('none' !== ($child->style['float'] ?? 'none') || 'line-break' !== $child->display && !$this->uniformNowrapInline($child, false)) {
                return $this->uniformNowrap[$box] = false;
            }
        }

        return $this->uniformNowrap[$box] = true;
    }

    private function floatShape(array $style, FontStyle $font, Fragment $fragment, Rect $outer, array $margin, array $border, array $padding, float $base, bool $imageBacked): ?FloatShapeGeometry
    {
        if (!isset($style['shape-outside'])) {
            return null;
        }
        if (null !== $url = ImageSource::imageSet($style['shape-outside'], $this->resolution) ?? ImageSource::url($style['shape-outside'])) {
            return $this->imageFloatShape($url, $style, $font, $fragment, $margin, $border, $padding, $base, $imageBacked);
        }
        if (null === $shape = FloatShapeParser::parse($style['shape-outside'])) {
            return null;
        }
        $reference = new Rect(0.0, 0.0, $outer->width, $outer->height);
        if ('margin-box' !== $shape['box']) {
            $reference = new Rect($margin[3], $margin[0], $fragment->bounds->width, $fragment->bounds->height);
            foreach (\array_slice([$border, $padding], 0, array_search($shape['box'], ['border-box', 'padding-box', 'content-box'], true)) as $edges) {
                $reference = new Rect($reference->x + $edges[3], $reference->y + $edges[0], max(0.0, $reference->width - $edges[1] - $edges[3]), max(0.0, $reference->height - $edges[0] - $edges[2]));
            }
        }
        $grow = max(0.0, $this->length($style['shape-margin'] ?? '0', $base, $font, 'shape-margin', false, false) ?? 0.0);

        return FloatShapeGeometry::resolve($shape, $reference, fn (string $value, float $size, bool $vertical): ?float => $this->length($value, $size, $font, 'shape-outside', $vertical, false), $grow);
    }

    private function scrollInsetHints(array $style, string $property, float $width, float $height, FontStyle $font): array
    {
        $active = false;
        foreach (array_intersect_key(self::GEOMETRY_INPUTS[$property], $style) as $name => $_) {
            foreach (\Symfony\Component\HtmlRenderer\Css\ValueTokenizer::split($style[$name]) as $value) {
                if ('auto' !== strtolower($value) && !preg_match('/^[+-]?(?:0+(?:\.0*)?|\.0+)(?:e[+-]?\d+)?[a-z%]*$/iD', $value)) {
                    $active = true;
                    break 2;
                }
            }
        }
        if (!$active) {
            return $style;
        }
        $horizontal = $this->edges($style, $property, $width, $font);
        $vertical = $width === $height ? $horizontal : $this->edges($style, $property, $height, $font);
        foreach (['top', 'right', 'bottom', 'left'] as $index => $side) {
            $value = \in_array($index, [0, 2], true) ? $vertical[$index] : $horizontal[$index];
            $value = 'scroll-padding' === $property ? max(0.0, $value) : $value;
            if (0.0 !== $value) {
                $style['-renderer-'.$property.'-'.$side] = \sprintf('%.17H', $value);
            }
        }

        return $style;
    }

    private function imageFloatShape(string $url, array $style, FontStyle $font, Fragment $fragment, array $margin, array $border, array $padding, float $base, bool $imageBacked): ?FloatShapeGeometry
    {
        $content = new Rect($margin[3] + $border[3] + $padding[3], $margin[0] + $border[0] + $padding[0], max(0.0, $fragment->bounds->width - $border[1] - $border[3] - $padding[1] - $padding[3]), max(0.0, $fragment->bounds->height - $border[0] - $border[2] - $padding[0] - $padding[2]));
        if ($content->width <= 0 || $content->height <= 0) {
            return null;
        }
        $grow = max(0.0, $this->length($style['shape-margin'] ?? '0', $base, $font, 'shape-margin', false, false) ?? 0.0);
        $device = null;
        if ($this->layoutMetrics instanceof ImageShapeMetricsInterface) {
            $device = $this->layoutMetrics->imageShapeMetrics($content->width, $content->height, $grow, $this->forcedColors);
            if (null === $device) {
                return null;
            }
            foreach ($device['size'] as $number) {
                if (!is_finite($number) || $number <= 0) {
                    return null;
                }
            }
        }
        foreach ($device['padding'] ?? [] as $number) {
            if (!is_finite($number) || $number < 0) {
                return null;
            }
        }
        $resource = $this->resources?->image($url);
        if (null === $resource || 'image/svg+xml' === $resource->mimeType) {
            return null;
        }
        $samplingWork = null === $device ? 0 : array_product($device['sampling']);
        $work = $resource->width * $resource->height + $samplingWork;
        if (!is_finite($work) || $samplingWork < 0 || $work > $this->remainingImageShapeWork) {
            return null;
        }
        $this->remainingImageShapeWork -= $work;
        $threshold = \Symfony\Component\HtmlRenderer\Css\DeclarationExpander::opacity($style['shape-image-threshold'] ?? '0') ?? 0.0;
        $threshold = is_nan($threshold) ? 0.0 : max(0.0, min(1.0, $threshold));
        if (null === $alpha = \Symfony\Component\HtmlRenderer\Resource\ImageAlpha::fromImage($resource, $threshold, $device['sampling'] ?? null)) {
            return null;
        }
        $width = $device['size'][0] ?? $resource->width;
        $height = $device['size'][1] ?? $resource->height;
        $left = $content->x;
        $top = $content->y;
        $clip = null;
        if (null === $device && $imageBacked) {
            [$width, $height] = ObjectGeometry::size($content->width, $content->height, $resource->width / $resource->height, $style['object-fit'] ?? 'fill', $resource->width, $resource->height);
            $position = GradientParser::position(\Symfony\Component\HtmlRenderer\Css\ValueTokenizer::split($style['object-position'] ?? '50% 50%'), fn (string $value, bool $axis): ?float => str_contains($value, '%') ? null : $this->length($value, $axis ? $content->height : $content->width, $font, 'object-position', $axis));
            $position ??= [['percent' => 50.0, 'offset' => 0.0, 'fromEnd' => false], ['percent' => 50.0, 'offset' => 0.0, 'fromEnd' => false]];
            $left = \Symfony\Component\HtmlRenderer\Paint\BackgroundGeometry::axis($content->x, $content->width, $width, $position[0], 'no-repeat')['start'];
            $top = \Symfony\Component\HtmlRenderer\Paint\BackgroundGeometry::axis($content->y, $content->height, $height, $position[1], 'no-repeat')['start'];
            $clip = $content;
        }
        if ($width <= 0 || $height <= 0) {
            return null;
        }

        return FloatShapeGeometry::image($alpha, new Rect($left, $top, $width, $height), $grow, $device['padding'] ?? null, $clip);
    }

    private function smoothScrollOffset(array $style, bool $vertical, float $destination, float $maximum): float
    {
        $from = max(0.0, min($maximum, (float) ($style[$vertical ? '--html-scroll-from-y' : '--html-scroll-from-x'] ?? $destination)));
        $progress = max(0.0, min(1.0, (float) $style['--html-scroll-progress']));
        if ($progress >= 1.0) {
            return $destination;
        }
        if ($progress <= 0.0) {
            return $from;
        }
        $offset = $from + ($destination - $from) * $progress;
        $offset = $this->layoutMetrics?->constrainLength($offset, 'scroll-animation-position', $vertical) ?? $offset;

        return max(min($from, $destination), min(max($from, $destination), $offset));
    }

    /** @return array{float, float, bool}|null */
    private function textIndent(Box $box, array $style, float $base, FontStyle $font, array $padding = [0.0, 0.0, 0.0, 0.0]): ?array
    {
        if (!isset($style['text-indent']) || \in_array($style['text-indent'], ['0', '0px', '0%'], true) || \in_array($box->display, ['inline', 'ruby', 'flex', 'inline-flex', 'grid', 'inline-grid', 'table', 'inline-table', 'none'], true) || null === $parsed = TextIndent::parse($style['text-indent'])) {
            return null;
        }
        $value = $this->length($parsed[0], $base, $font, 'text-indent');
        if (null === $value || 0.0 === $value) {
            return null;
        }
        [$first, $others] = $parsed[1] ? [0.0, $value] : [$value, 0.0];
        $start = min($first, $others) + $padding['rtl' === ($style['direction'] ?? 'ltr') ? 1 : 3];
        $shift = null === $this->layoutMetrics ? 0.0 : $this->layoutMetrics->constrainLength($start, 'text-indent-start', false, $font) - $start;

        return [$first + $shift, $others + $shift, $parsed[2]];
    }

    /** @return array{float, float} */
    private static function indentInterval(float $start, float $width, float $indent, string $direction): array
    {
        return [$start + ('rtl' === $direction ? 0.0 : $indent), max(0.0, $width - $indent)];
    }

    /**
     * @param list<Box> $boxes
     *
     * @return list<Box>
     */
    private function indentBoxes(array $boxes): array
    {
        $prepare = function (Box $box) use (&$prepare): Box {
            if (!\in_array($box->display, ['inline', 'ruby'], true)) {
                return $box;
            }
            $style = $box->style;
            $children = array_map($prepare, $box->children);
            $text = $box->text ?? ($box->node instanceof \Dom\Text ? $box->node->data : null);
            if ('pre-line' === ($style['white-space'] ?? 'normal') && (null !== $text && false !== strpbrk($text, "\r\n") || array_any($children, static fn (Box $child): bool => isset($child->style['-renderer-preserved-breaks'])))) {
                $style['-renderer-preserved-breaks'] = '1';
                $style['white-space-collapse'] = 'preserve-breaks';
            }

            return $style === $box->style && $children === $box->children ? $box : $this->copiedBox($box, new Box($box->node, $box->display, $style, $children, $box->text, $box->image, $box->selection, $box->pseudoElement, $box->topLayer, $box->borderImage, $box->anchor, $box->replacedContent, $box->anchorReferences, $box->positionTries, $box->tableSpans));
        };
        $result = [];
        $this->preservedParts ??= new \WeakMap();
        foreach ($boxes as $source) {
            if (null === $parts = $this->preservedParts[$source][1] ?? null) {
                $parts = [];
                foreach ($this->preservedChildren([$prepare($source)]) as $box) {
                    array_push($parts, ...(InlineFormatting::split($box, false, $this->remainingInlineFragments) ?? [$box]));
                }
                $entry = $this->preservedParts[$source] ?? [null];
                $entry[1] = $parts;
                $this->preservedParts[$source] = $entry;
            }
            array_push($result, ...$parts);
        }

        return $result;
    }

    private function indentFlexBox(Box $box, array $parent): Box
    {
        if (!$box->node instanceof \Dom\Text || !\in_array($parent['display'] ?? '', ['flex', 'inline-flex'], true) || !isset($parent['text-indent']) || \in_array($parent['text-indent'], ['0', '0px', '0%'], true)) {
            return $box;
        }
        $style = $box->style;
        $style['text-indent'] = $parent['text-indent'];

        return $this->copiedBox($box, new Box($box->node, 'block', $style, $box->children, $box->text, $box->image, $box->selection, $box->pseudoElement, $box->topLayer, $box->borderImage, $box->anchor, $box->replacedContent, $box->anchorReferences, $box->positionTries, $box->tableSpans));
    }

    private function floatGap(Box $box, FontStyle $font): float
    {
        return null === $box->node && null !== $box->image ? 0.0 : max(0.0, $this->layoutMetrics?->constrainLength(0.0, 'float-exclusion-gap', false, $font) ?? 0.0);
    }

    private static function receivesEmphasis(string $grapheme): bool
    {
        if (preg_match('/^[\s\p{Z}\p{Cc}\p{Cf}\p{Cn}]/u', $grapheme)) {
            return false;
        }

        return !preg_match('/^\p{P}/u', $grapheme) || preg_match('/^[#%&@§¶؉؊٪‰‱⁊⁋⁓〽﹟﹠﹪﹫＃％＆＠]/u', $grapheme);
    }

    private function rubyEmphasis(Fragment $fragment, bool $under, float $offset): array
    {
        if ('text-emphasis' === $fragment->pseudoElement) {
            $markUnder = \in_array('under', \Symfony\Component\HtmlRenderer\Css\ValueTokenizer::split(strtolower($fragment->style['text-emphasis-position'] ?? 'over')), true);

            return $markUnder === $under ? [$this->translate($fragment, 0.0, $offset), $fragment->bounds->height] : [$fragment, 0.0];
        }
        $children = [];
        $extent = 0.0;
        foreach ($fragment->children as $child) {
            [$next, $height] = $this->rubyEmphasis($child, $under, $offset);
            $children[] = $next;
            $extent = max($extent, $height);
        }
        if ($children === $fragment->children) {
            return [$fragment, $extent];
        }

        return [new Fragment($fragment->node, $fragment->bounds, $fragment->style, $fragment->text, $children, $fragment->image, $fragment->transform, $fragment->backgrounds, $fragment->run, $fragment->pseudoElement, $fragment->topLayer, $fragment->scroll, $fragment->borderImage, $fragment->anchor, $fragment->content, $fragment->surfaceBackground, $fragment->outline, $fragment->shadows, $fragment->fieldset, $fragment->clip, $fragment->mask, $fragment->paintOrder), $extent];
    }

    private function emphasisGeometry(FontStyle $font, string $mark): array
    {
        $markFont = new FontStyle($font->family, $font->size / 2, $font->size / 2, $font->weight, $font->direction, $font->style, 0.0, 0.0, $font->variantCaps, $font->variantNumeric, $font->variantPosition);
        $markMetrics = $this->measureText($mark, $markFont);
        $height = $markMetrics->ascent + $markMetrics->descent;
        $height = $this->layoutMetrics?->constrainLength($height, 'text-emphasis-height', true, $font) ?? $height;
        $metrics = $this->measureText('', $font);
        $leading = ($font->lineHeight - $metrics->ascent - $metrics->descent) / 2;

        return [$height, max(0.0, $height - $leading), $leading];
    }

    private function emphasizeLine(array $parts, FontStyle $font, array $style, string $mark, float $height, float $extra, float $leading): array
    {
        $under = \in_array('under', \Symfony\Component\HtmlRenderer\Css\ValueTokenizer::split(strtolower($style['text-emphasis-position'] ?? 'over')), true);
        $result = [];
        foreach ($parts as $part) {
            if (null === $part->text || '' === $part->text) {
                $result[] = $part;
                continue;
            }
            $markStyle = array_replace($part->style, ['font-size' => ($font->size / 2).'px', 'line-height' => $height.'px', 'letter-spacing' => '0', 'word-spacing' => '0', 'text-decoration' => 'none', 'text-decoration-line' => 'none', '-webkit-text-fill-color' => 'currentColor']);
            $color = $style['text-emphasis-color'] ?? 'currentColor';
            $markStyle['color'] = 'currentcolor' === strtolower(trim($color)) ? ($part->style['color'] ?? 'black') : $color;
            $markFont = $this->font($markStyle, []);
            $markMetrics = $this->measureText($mark, $markFont);
            $markStyle['-renderer-baseline'] = (string) self::textBaseline($markFont, $markMetrics);
            $sourceCount = preg_match_all('/\X/u', $part->text);
            if ($sourceCount > $this->remainingInlineFragments) {
                throw new LengthException('Text emphasis exceeds the inline fragment limit.');
            }
            preg_match_all('/\X/u', $part->text, $matches);
            $metrics = $this->textMeasurer instanceof \Symfony\Component\HtmlRenderer\Font\TextRunMeasurerInterface ? $this->textMeasurer->measureRun($part->text, $font) : $this->measureText($part->text, $font);
            $clusters = $metrics->glyphClusters;
            if (null === $clusters) {
                $positions = $metrics->caretPositions;
                $prefix = '';
                $previous = 'rtl' === $font->direction ? $metrics->width : 0.0;
                $clusters = [];
                foreach ($matches[0] as $index => $grapheme) {
                    $prefix .= $grapheme;
                    $advance = (float) ($positions[$index + 1] ?? ('rtl' === $font->direction ? $metrics->width - $this->measureText($prefix, $font)->width : $this->measureText($prefix, $font)->width));
                    $start = (float) ($positions[$index] ?? $previous);
                    $clusters[] = ['start' => $index, 'end' => $index + 1, 'bounds' => new Rect(min($start, $advance), 0.0, abs($advance - $start), $part->bounds->height)];
                    $previous = $advance;
                }
            }
            if (\count($clusters) > $this->remainingInlineFragments) {
                throw new LengthException('Text emphasis exceeds the inline fragment limit.');
            }
            $marks = [];
            foreach ($clusters as $cluster) {
                if ($cluster['end'] > \count($matches[0])) {
                    throw new InvalidArgumentException('A glyph cluster exceeds its source text.');
                }
                $grapheme = implode('', \array_slice($matches[0], $cluster['start'], $cluster['end'] - $cluster['start']));
                $bounds = $cluster['bounds'];
                if ($bounds->width > 0 && self::receivesEmphasis($grapheme)) {
                    $x = $part->bounds->x + $bounds->x + ($bounds->width - $markMetrics->width) / 2;
                    $y = $part->bounds->y + ($under ? $part->bounds->height - $leading : $extra + $leading - $height);
                    --$this->remainingInlineFragments;
                    $marks[] = new Fragment($part->node, new Rect($x, $y, $markMetrics->width, $height), $markStyle, $mark, [], null, null, [], null, 'text-emphasis', null, null, null, null, null, null, null, null, null, null, null, $part->paintOrder);
                }
            }
            $base = $under ? $part : $this->translate($part, 0.0, $extra);
            $result[] = new Fragment(null, new Rect($part->bounds->x, $part->bounds->y, $part->bounds->width, $part->bounds->height + $extra), ['display' => 'inline'], null, [...$marks, $base]);
        }

        return $result;
    }

    private function textHitTop(float $top, FontStyle $font): float
    {
        if (null === $this->layoutMetrics) {
            return $top;
        }
        $fontKey = $this->fontKey($font);
        $key = null === $fontKey ? null : serialize(['text-hit-top', $fontKey, pack('d', $top)]);
        if (null !== $key && isset($this->lengthCache[$key])) {
            return $this->lengthCache[$key];
        }
        $top = $this->layoutMetrics->constrainLength($top, 'text-hit-top', true, $font);
        if (null !== $key && \count($this->lengthCache) < 4096) {
            $this->lengthCache[$key] = $top;
        }

        return $top;
    }

    private static function contentless(Fragment $fragment): bool
    {
        if ('inline' !== ($fragment->style['display'] ?? null) || null !== $fragment->text || null !== $fragment->image || null !== $fragment->content || null !== $fragment->pseudoElement) {
            return false;
        }

        return array_all($fragment->children, self::contentless(...));
    }

    private function optionLabelsWidth(Box $box, FontStyle $font): float
    {
        $style = $box->style;
        unset($style['-renderer-option-labels']);
        $style['white-space'] = 'pre';

        return max(0.0, ...array_map(fn (string $label): float => $this->intrinsicWidth(new Box(null, 'inline', $style, [], $label), $font), [$box->text ?? '', ...json_decode($box->style['-renderer-option-labels'], true, 2, \JSON_THROW_ON_ERROR)]));
    }

    /**
     * Adds up, until it passes $limit, the line heights of the blocks of a flow that hold text.
     *
     * The sum is a lower bound of the height of the flow when each of its blocks has no set size and holds either inline content or such blocks:
     * a line box is at least as tall as the strut of its block, and nothing pulls content back up.
     * Tables, flex, grid and flow-root boxes start a formatting context whose inner margins cannot pull the flow back, so they only need margins that are not negative; any other box in the flow gives null.
     *
     * @param list<Box> $boxes
     */
    private function textHeight(array $boxes, array $inherited, float $limit): ?float
    {
        $height = 0.0;
        foreach ($boxes as $box) {
            $style = $box->style;
            if (self::outOfLines($box) || self::inlineLevel($box)) {
                // Lines of the flow itself only add height
                continue;
            }
            if (\in_array($box->display, ['table', 'flex', 'grid', 'flow-root'], true)) {
                if (self::negativeMargin($style)) {
                    return null;
                }
                continue;
            }
            if (!\in_array($box->display, ['block', 'list-item'], true) || !self::plainTextBlock($style)) {
                return null;
            }
            if (self::inlineContent($box->children)) {
                $height += self::holdsText($box->children) ? max(0.0, $this->font($style, $inherited)->lineHeight) : 0.0;
            } elseif (null === $inner = $this->textHeight($box->children, $style, $limit - $height)) {
                return null;
            } else {
                $height += $inner;
            }
            if ($height > $limit) {
                return $height;
            }
        }

        return $height;
    }

    /** Whether a block of this style is at least as tall as its line boxes, and leaves the content after it below them */
    private static function plainTextBlock(array $style): bool
    {
        foreach (['height' => ['auto'], 'max-height' => ['none'], 'contain' => ['none'], 'container-type' => ['normal', 'inline-size'], 'aspect-ratio' => ['auto'], 'column-count' => ['auto'], 'column-width' => ['auto'], 'columns' => ['auto', 'auto auto']] as $property => $values) {
            if (isset($style[$property]) && !\in_array(strtolower(trim($style[$property])), $values, true)) {
                return false;
            }
        }

        // The shorthand may give size containment too
        return !self::negativeMargin($style) && !preg_match('/(?<![\w-])size(?![\w-])/i', $style['container'] ?? '');
    }

    /** @param list<Box> $boxes */
    private static function inlineContent(array $boxes): bool
    {
        foreach ($boxes as $box) {
            if (!self::outOfLines($box) && !self::inlineLevel($box)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether some text of these inline boxes is laid out in the lines, which then take at least the strut.
     *
     * @param list<Box> $boxes
     */
    private static function holdsText(array $boxes): bool
    {
        foreach ($boxes as $box) {
            if (!self::outOfLines($box) && (null !== $box->text ? '' !== trim($box->text) : self::holdsText($box->children))) {
                return true;
            }
        }

        return false;
    }

    /** Whether a box takes no room in the lines or the blocks of its flow: floats, absolutely positioned boxes, boxes in the top layer and list markers */
    private static function outOfLines(Box $box): bool
    {
        return 'marker' === $box->pseudoElement || null !== $box->topLayer || 'none' !== ($box->style['float'] ?? 'none') || \in_array($box->style['position'] ?? 'static', ['absolute', 'fixed'], true);
    }

    /** Whether a box is laid out inside lines, which it may make taller but never shorter than the strut */
    private static function inlineLevel(Box $box): bool
    {
        if ('inline' === $box->display) {
            return null !== $box->text || self::inlineContent($box->children);
        }

        return \in_array($box->display, ['line-break', 'inline-block', 'inline-flex', 'inline-grid', 'inline-table'], true);
    }

    private static function negativeMargin(array $style): bool
    {
        return str_contains(($style['margin-top'] ?? '').($style['margin-bottom'] ?? ''), '-');
    }
}
