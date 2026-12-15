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

use Symfony\Component\HtmlRenderer\Content\BlankContent;
use Symfony\Component\HtmlRenderer\Content\ContentLayout;
use Symfony\Component\HtmlRenderer\Content\FragmentableContentInterface;
use Symfony\Component\HtmlRenderer\Content\ReplacedContentInterface;
use Symfony\Component\HtmlRenderer\Css\Anchor;
use Symfony\Component\HtmlRenderer\Css\ColorValue;
use Symfony\Component\HtmlRenderer\Css\ComputedValues;
use Symfony\Component\HtmlRenderer\Css\CurrentColor;
use Symfony\Component\HtmlRenderer\Css\DeclarationExpander;
use Symfony\Component\HtmlRenderer\Css\FloatShapeParser;
use Symfony\Component\HtmlRenderer\Css\GradientParser;
use Symfony\Component\HtmlRenderer\Css\ImageSource;
use Symfony\Component\HtmlRenderer\Css\Length;
use Symfony\Component\HtmlRenderer\Css\LogicalProperties;
use Symfony\Component\HtmlRenderer\Css\PropertySyntax;
use Symfony\Component\HtmlRenderer\Css\Selector;
use Symfony\Component\HtmlRenderer\Css\ShadowParser;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\Css\TextEmphasis;
use Symfony\Component\HtmlRenderer\Css\TextIndent;
use Symfony\Component\HtmlRenderer\Css\ValueTokenizer;
use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Exception\LengthException;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\InitialLetterTextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\RunContextTextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\Font\TextRunMeasurerInterface;
use Symfony\Component\HtmlRenderer\Form\ControlState;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Html\BoxBuilder;
use Symfony\Component\HtmlRenderer\Html\LanguageDirection;
use Symfony\Component\HtmlRenderer\Html\Marquee;
use Symfony\Component\HtmlRenderer\Html\Namespaces;
use Symfony\Component\HtmlRenderer\Hyphenation\HyphenatorInterface;
use Symfony\Component\HtmlRenderer\Paint\BackgroundGeometry;
use Symfony\Component\HtmlRenderer\Paint\BorderImageSource;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\HtmlRenderer\Paint\FieldsetGeometry;
use Symfony\Component\HtmlRenderer\Paint\Filter;
use Symfony\Component\HtmlRenderer\Paint\OutlineGeometry;
use Symfony\Component\HtmlRenderer\Paint\ShadowGeometry;
use Symfony\Component\HtmlRenderer\Paint\Transform;
use Symfony\Component\HtmlRenderer\Resource\ImageAlpha;
use Symfony\Component\HtmlRenderer\Resource\ImageResource;
use Symfony\Component\HtmlRenderer\Resource\ResourceCollection;
use Symfony\Component\HtmlRenderer\Text\InitialLetter;
use Symfony\Component\HtmlRenderer\Text\LineBreaks;
use Symfony\Component\HtmlRenderer\Text\TextRun;
use Symfony\Component\HtmlRenderer\Text\TextSelection;
use Symfony\Component\HtmlRenderer\Vector\Geometry;

/**
 * @internal
 */
final class LayoutEngine implements BlockFlowHostInterface
{
    /** @var array{key: string, epoch: self, fragment: Fragment, bars: array<array-key, array{bool, bool}>}|null */
    private ?array $retainedFlow = null;
    /** @var array<string, array<string, string>> */
    private array $flowOffsets = [];

    /** The witness of the flows of a layout that retains them: only such a layout loads it */
    private ?FlowWitness $flowWitness;
    private LayoutUnits $units;
    private BlockFlowLayout $blockFlowLayout;
    private LineAlignment $lineAlignment;
    private LineBreaker $lineBreaker;
    private PaintGeometry $paintGeometry;
    /** The layouts of multi-column, flex and grid containers, tables and anchored layers, made for the first that a pass meets: a page without any does not load them */
    private ?MulticolLayout $multicolLayout = null;
    private ?FlexLayout $flexLayout = null;
    private ?AnchorLayout $anchorLayout = null;
    private ?GridLayout $gridLayout = null;
    /** The placements of boxes placed several times in one pass, shared by the engine and its formatting contexts */
    private PlacementMemo $placementMemo;
    private ?TableLayout $tableLayout = null;

    /** The properties that can give an inline box an edge in the inline axis */
    private const INLINE_EDGE_PROPERTIES = [
        'padding' => true,
        'padding-left' => true,
        'padding-right' => true,
        'margin' => true,
        'margin-left' => true,
        'margin-right' => true,
        'border' => true,
        'border-width' => true,
        'border-style' => true,
        'border-left' => true,
        'border-right' => true,
        'border-left-width' => true,
        'border-right-width' => true,
        'border-left-style' => true,
        'border-right-style' => true,
    ];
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
        'line-break' => true,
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
    // Whether the anchor pass is laying out a layer again, whose nested positioned boxes the previous layers placed already
    private bool $anchorRelayout = false;
    // Whether the layer laid out again leaves the subtrees of the anchored boxes nested in it to their own layers, see positionAnchored()
    private bool $deferNestedLayers = false;
    /** @var \WeakMap<Fragment, true>|null The anchored boxes placed without their subtrees */
    private ?\WeakMap $deferredLayers = null;
    private int $deferredCount = 0;
    /** @var \WeakMap<Fragment, array<string, string>>|null The styles of the positioned boxes placed in the anchor pass, as their widths resolved them */
    private ?\WeakMap $positionedStyles = null;
    /** @var \SplObjectStorage<\Dom\Element, null> The elements anchor layers are placed from or against */
    private \SplObjectStorage $anchorNodes;
    /** @var \WeakMap<Fragment, bool>|null */
    private static ?\WeakMap $stickyHolders = null;
    private LayoutBudget $budget;
    private Box $rootBox;
    private bool $quirks = false;
    /** The height that the body fills in quirks mode, once the root is placed */
    private ?float $quirkyRoom = null;
    /** @var \WeakMap<Box, TextRun>|null */
    private ?\WeakMap $sourceRuns = null;
    /** @var \WeakMap<Box, array{font: FontStyle, ink: Rect, advance: float, ascent: float, logicalHeight: float}>|null */
    private ?\WeakMap $initialLetters = null;
    /** @var \WeakMap<Box, array{FontStyle, ?float, array{float, float, bool}|null}>|null The widths of the first and last words of inline boxes, for the minimum width */
    private ?\WeakMap $minimumEdges = null;
    private \WeakMap $marginCache;
    /** @var \WeakMap<Fragment, list<array{side: string, bounds: Rect, initial-letter?: true, shape?: FloatShapeGeometry, shape-gap?: float, shape-quantize?: \Closure(float): float}>> Newly generated exclusions in the containing formatting context. */
    private \WeakMap $escapingFloats;
    /** @var \WeakMap<Fragment, MarginStrut> Used non-through margin boundaries, consumed by the containing flow. */
    private \WeakMap $clearanceMargins;
    /** @var \WeakMap<Fragment, float> How far the content of a fragment was lowered to center it, before rounding */
    private \WeakMap $centeredOffsets;
    /** @var \WeakMap<Box, array{height?: float, padding?: array{float, float, float, float}, usedHeight?: float, style?: array<string, string>, horizontal?: float, vertical?: float, minimumOuterWidth?: float, minimumOuterHeight?: float, minimumContentWidth?: float, preferredContentWidth?: float}> */
    private \WeakMap $fieldsetBoxes;
    /** @var \WeakMap<Box, list<Box>>|null */
    private ?\WeakMap $plaintextParagraphs = null;
    private \SplObjectStorage $positionedBoxes;
    private \WeakMap $anchorSources;
    /** Moves fragments on the lines of inline boxes, writing to the maps of the pass */
    private ?LineTranslation $lineTranslation = null;
    /** @var \WeakMap<Box, array{0: list<Box>|null, 1?: list<Box>}>|null */
    private ?\WeakMap $preservedParts = null;
    /** @var \WeakMap<Box, bool>|null */
    private ?\WeakMap $uniformNowrap = null;
    /** @var \WeakMap<Box, array{bool, bool}>|null */
    private ?\WeakMap $measureInputs = null;
    /** @var array{string, string}|null The overflow of the viewport along x and y, or null when no root box scrolls it */
    private ?array $viewportOverflow = null;
    private ?int $viewportKey = null;
    /** The initial containing block: the viewport less the gutters of its scrollbars */
    private Rect $viewportPort;
    /** The flow fragment of the root while it is positioned as the scroller of the viewport */
    private ?Fragment $viewportFlow = null;
    /** @var \WeakMap<Box, Box>|null The boxes whose overflow went to the viewport, with visible overflow, by box they replace */
    private ?\WeakMap $propagatedBoxes = null;
    /** Whether the pass may stop early for the vertical scrollbar of the viewport */
    private bool $viewportGuess = false;
    /** Whether the boxes of the block flow being placed reach the scrollable overflow of the viewport */
    private bool $viewportFlowArmed = false;
    /** Whether the box placeBox() places next is an in-flow child of such a flow */
    private bool $viewportChildArmed = false;

    /** @var \SplObjectStorage<\Dom\Element, list<\Dom\Element>>|null */
    private ?\SplObjectStorage $readingFlows = null;

    /** @var \WeakMap<Box, Fragment>|null */
    private ?\WeakMap $inlineContinuations = null;
    /**
     * @var array<string, \WeakMap<Box, float|false>>|null The intrinsic widths of boxes by their inputs, false for tables whose columns do not decide them:
     *                                                     one map of floats per inputs, as the parts of nested inline boxes cut at every word are many
     */
    private ?array $intrinsicWidths = null;
    /** The last placements of unchanged blocks, tables, flex and grid containers and their inputs, kept from one layout to the next */
    private ?\WeakMap $placementReuse = null;
    private ?PlacementReuse $placements = null;
    /** The reused placements that hold tables, which the pass that reused them did not lay out */
    private int $reusedTables = 0;
    /** What boxes alone decide about their placement: that of the placements kept, or that of this layout alone */
    private PlacementReuse $boxFacts;
    /** @var \WeakMap<Fragment, true> The fragments of reused or reusable placements of this layout */
    private \WeakMap $placementRoots;
    /** @var \WeakMap<Box, float>|null */
    private ?\WeakMap $inlineAdvances = null;
    /** @var \WeakMap<Box, array{float, float, bool, 3?: float}>|null */
    private ?\WeakMap $inlineIndents = null;
    /** The kerning of the lines of the flows of a layout */
    private ?LineKerning $lineKerning = null;
    /** Where the parts of the texts of a layout are in their data */
    private ?TextPartIndex $textParts = null;

    public function __construct(
        private readonly TextMeasurerInterface $textMeasurer,
        private readonly ?LayoutMetricsInterface $layoutMetrics = null,
        array $colors = [],
        private readonly string $preferredColorScheme = 'light',
        private readonly ?HyphenatorInterface $hyphenator = null,
        ?\Closure $colorLookup = null,
        private readonly ?ResourceCollection $resources = null,
        bool $retainFlow = false,
        private readonly bool $allowUnitlessLengths = false,
        private readonly float $resolution = 1.0,
        private readonly bool $forcedColors = false,
    ) {
        $this->units = new LayoutUnits($textMeasurer, $layoutMetrics, $colors, $colorLookup, $allowUnitlessLengths);
        $this->budget = new LayoutBudget();
        $this->collaborators();
        $this->anchorNodes = new \SplObjectStorage();
        $this->flowWitness = $retainFlow ? new FlowWitness() : null;
        $this->viewportPort = new Rect(0.0, 0.0, 0.0, 0.0);
    }

    public function layout(Box $box, float $width, float $height): Fragment
    {
        if (!is_finite($width) || !is_finite($height) || $width < 0 || $height < 0) {
            throw new InvalidArgumentException('The viewport must have finite non-negative dimensions.');
        }

        $this->inlineContinuations = $this->inlineAdvances = $this->inlineIndents = $this->intrinsicWidths = $this->lineKerning = $this->textParts = null;
        $this->lineAlignment->reset(isset($box->style['-renderer-quirks']));
        $this->quirks = 'quirks' === ($box->style['-renderer-quirks'] ?? null);
        $this->quirkyRoom = null;
        $this->uniformNowrap = $this->measureInputs = null;
        $this->readingFlows = null;
        $witness = $this->flowWitness?->witness($box, $width, $height);
        $previous = $this->retainedFlow;
        $this->retainedFlow = null;
        if (null !== $witness && null !== $previous && $previous['key'] === $witness['key']) {
            $used = clone $previous['epoch'];
            $used->flowOffsets = $witness['offsets'];
            // Placement roots hold no scroll container, so their positions do not depend on the scroll offsets
            $used->placements = $this->placements;
            $root = $used->positionRoot($previous['fragment']);
            if ($used->requiredBars === $previous['bars']) {
                $this->retainedFlow = $previous;
                $this->readingFlows = $used->readingFlows;

                return $root;
            }
        }

        unset($previous, $used, $root);

        $this->lineBreaker->reset();
        $this->hasPickers = false;
        $this->hasAnchors = false;
        $this->anchorNodes = new \SplObjectStorage();
        $document = $box->node instanceof \Dom\Document ? $box->node : $box->node?->ownerDocument;
        $this->budget->reset(\strlen($document?->documentElement->textContent ?? ''), $document?->getElementsByTagName('*')->length ?? 0);
        $box = $this->propagateViewportOverflow($box);
        $this->rootBox = $box;
        $this->sourceRuns = null;
        $this->initialLetters = null;
        $this->minimumEdges = null;
        $this->marginCache = new \WeakMap();
        $this->escapingFloats = new \WeakMap();
        $this->clearanceMargins = new \WeakMap();
        $this->centeredOffsets = new \WeakMap();
        $this->fieldsetBoxes = new \WeakMap();
        $this->units->startLayout($width, $height, $box->style);
        $this->placementReuse = null;
        if (null !== $this->placements) {
            $this->placements->begin([$width, $height, get_object_vars($this->units->rootFont)]);
            $this->placementReuse = $this->placements->placements;
            // The collapsed margins of a box depend on its subtree, its width and its font, so kept boxes keep them
            $this->marginCache = $this->placements->margins;
        }
        // Boxes do not change, so unchanged ones keep the answer
        $this->boxFacts = $this->placements ?? new PlacementReuse();
        $this->placementRoots = new \WeakMap();
        $this->units->resetCaches();
        $this->plaintextParagraphs = null;
        $this->preservedParts = null;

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

        $this->viewportKey = null;
        if (null !== $this->layoutMetrics) {
            $this->scanScrollbars($box, []);
            if (null !== $this->viewportOverflow) {
                // The viewport takes the scrollbar width, gutter and direction (the side of its bar) of the root element
                $this->viewportKey = $this->registerScrollbars($box, 'viewport', ['overflow-x' => $this->viewportOverflow[0], 'overflow-y' => $this->viewportOverflow[1]] + array_intersect_key($box->style, ['scrollbar-width' => true, 'scrollbar-gutter' => true, 'direction' => true]));
            }
        }
        $state = new ScrollbarState();
        $this->scrollbarGuesses = [];
        while (true) {
            $this->intrinsicWidths = null;
            $this->fieldsetBoxes = new \WeakMap();
            $this->positionedBoxes = new \SplObjectStorage();
            $this->anchorSources = new \WeakMap();
            // Scrollbars change from one pass to the next, so each places its boxes anew
            $this->placementMemo->reset();
            $this->budget->beginPass();
            $this->gridLayout?->reset();
            $this->tableLayout?->reset();
            $reusedTables = $this->reusedTables;
            $this->requiredBars = [];
            foreach ($this->scrollbars as $key => $policy) {
                $this->requiredBars[$key] = ['scroll' === $policy['overflow-x'] && $policy['horizontal'] > 0, 'scroll' === $policy['overflow-y'] && $policy['vertical'] > 0];
            }
            $insets = $this->scrollbarInsets($this->viewportKey);
            $this->viewportPort = new Rect($insets[3], $insets[0], max(0.0, $width - $insets[1] - $insets[3]), max(0.0, $height - $insets[0] - $insets[2]));
            $this->guessing = true;
            $this->viewportGuess = null !== $this->viewportKey && $this->guessesScrollbar($this->viewportKey);
            $this->viewportChildArmed = $this->viewportGuess;
            $this->viewportFlowArmed = false;
            try {
                $flow = $this->place($box, $this->viewportPort->x, $this->viewportPort->y, $this->viewportPort->width, $this->viewportPort->height, []);
            } catch (ScrollbarGuess $guess) {
                // The pass needs the scrollbar: the next one has it, and the settled state still decides whether it stays
                $this->scrollbars[$guess->key]['y'] = true;
                continue;
            } finally {
                $this->guessing = $this->viewportGuess = $this->viewportChildArmed = $this->viewportFlowArmed = false;
            }
            // Each container stops at most one pass, so only the passes placed whole count
            $state->begin(\count($this->scrollbars));
            $retainable = null !== $witness && 0 === \count($this->positionedBoxes) && 0 === \count($this->fieldsetBoxes) && 0 === ($this->gridLayout?->subgridCount() ?? 0) && [0, 0] === ($this->tableLayout?->tableCounts() ?? [0, 0]) && $reusedTables === $this->reusedTables && !$this->hasPickers && !$this->hasAnchors;
            $epoch = $retainable && $this->flowWitness?->flowSize($flow, $this->placementReuse, $this->placementRoots) ? clone $this : null;
            $root = $this->positionRoot($flow);
            if ($state->settle($this->scrollbars, $this->requiredBars)) {
                if ($retainable && null === $epoch && null !== $this->placements) {
                    // A flow too large to retain keeps no placements either
                    $this->placements->forget();
                }
                if (null !== $epoch) {
                    $this->retainedFlow = ['key' => $witness['key'], 'epoch' => $epoch, 'fragment' => $flow, 'bars' => $this->requiredBars];
                }

                if (!$this->hasPickers && !$this->hasAnchors) {
                    return $root;
                }
                $placements = $this->budget->placements;
                if (null !== $layered = $this->anchorLayout()->anchorLayers($this, $root, $this->viewportPort, $this->anchorNodes, true)) {
                    return $layered;
                }
                // The pass would have read a subtree it left to a layer that did not lay it out again: it starts over with them
                $this->budget->placements = $placements;

                return $this->anchorLayout()->anchorLayers($this, $root, $this->viewportPort, $this->anchorNodes, false);
            }
            unset($flow, $epoch, $root);
        }
    }

    /**
     * Gives the viewport the overflow of the root or body box, which then uses visible, and returns the root box to lay out.
     *
     * The box that gave its overflow is replaced by a copy kept for as long as it lives, so that its placement stays reusable.
     */
    private function propagateViewportOverflow(Box $root): Box
    {
        $this->viewportOverflow = null;
        if (!$root->node instanceof \Dom\Element || $root->node !== $root->node->ownerDocument->documentElement || null !== $root->pseudoElement || null !== $root->topLayer || \in_array($root->display, ['none', 'contents'], true)) {
            return $root;
        }
        $bodyIndex = null;
        if (null !== $body = ComputedValues::viewportBody($root->node)) {
            foreach ($root->children as $index => $child) {
                if ($child->node === $body && null === $child->pseudoElement) {
                    $bodyIndex = $index;
                    break;
                }
            }
        }
        [$x, $y, $fromBody] = ComputedValues::viewportOverflow($root->style, null === $bodyIndex ? null : $root->children[$bodyIndex]->style);
        $this->viewportOverflow = [$x, $y];
        $source = $fromBody ? $root->children[$bodyIndex] : $root;
        if ('visible' === ComputedValues::overflowAxis($source->style, false) && 'visible' === ComputedValues::overflowAxis($source->style, true)) {
            return $root;
        }
        $this->propagatedBoxes ??= new \WeakMap();
        $visible = $this->propagatedBoxes[$source] ??= $source->with(['overflow-x' => 'visible', 'overflow-y' => 'visible'] + array_diff_key($source->style, ['overflow' => true, 'overflow-x' => true, 'overflow-y' => true]));
        if (!$fromBody) {
            return $visible;
        }
        $children = $root->children;
        $children[$bodyIndex] = $visible;

        return $root->with(children: $children);
    }

    /**
     * Positions the flow of the root, which scrolls the viewport.
     */
    private function positionRoot(Fragment $flow): Fragment
    {
        $this->viewportFlow = null === $this->viewportOverflow ? null : $flow;
        try {
            return $this->positionFragment($flow, $this->viewportPort);
        } finally {
            $this->viewportFlow = null;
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
        // Only a layout that retains its flow has a witness to share
        if (null !== $placements && null !== $this->flowWitness) {
            $this->flowWitness = $placements->witness ??= $this->flowWitness;
        }
    }

    public function __clone()
    {
        $this->retainedFlow = null;
        $this->guessing = false;
        $this->placementReuse = null;
        $this->placements = null;
        $this->inlineContinuations = $this->inlineAdvances = $this->inlineIndents = $this->intrinsicWidths = $this->lineKerning = $this->textParts = null;
        $this->units = clone $this->units;
        $this->budget = clone $this->budget;
        $this->collaborators();
        $this->markerGutters = clone $this->markerGutters;
        $this->markerNodes = clone $this->markerNodes;
        $this->scrollKeys = clone $this->scrollKeys;
        $this->boxOrigins = clone $this->boxOrigins;
        $this->paintOrdinals = clone $this->paintOrdinals;
        $this->marginCache = clone $this->marginCache;
        $this->escapingFloats = clone $this->escapingFloats;
        $this->clearanceMargins = clone $this->clearanceMargins;
        $this->centeredOffsets = clone $this->centeredOffsets;
        $this->fieldsetBoxes = clone $this->fieldsetBoxes;
        $this->positionedBoxes = clone $this->positionedBoxes;
        $this->anchorSources = clone $this->anchorSources;
        $this->sourceRuns = null;
        $this->minimumEdges = null;
        $this->deferredLayers = null;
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

        return new Fragment($source, $root->bounds, $used, null, [], null, null, $this->paintGeometry->backgrounds($used, $root->bounds, $this->units->font($style, []), $canvas), null, null, null, null, null, null, null, null, null, null, null, null, null, $root->paintOrder);
    }

    public function isPositioned(Fragment $fragment): bool
    {
        return isset($this->positionedBoxes[$fragment]);
    }

    public function boxOrigin(Box $box): Box
    {
        return $this->boxOrigins[$box] ?? $box;
    }

    public function anchorSource(Fragment $fragment): ?array
    {
        return $this->anchorSources[$fragment] ?? null;
    }

    public function isDeferredLayer(Fragment $fragment): bool
    {
        return isset($this->deferredLayers[$fragment]);
    }

    public function deferredLayerCount(): int
    {
        return $this->deferredCount;
    }

    /**
     * The work the last layout counted, and what it may still do.
     */
    public function budget(): LayoutBudget
    {
        return $this->budget;
    }

    public function keepAnchorSource(Fragment $from, Fragment $to): void
    {
        if (isset($this->anchorSources[$from])) {
            $this->anchorSources[$to] = $this->anchorSources[$from];
        }
    }

    public function positionAnchored(Box $box, array $inherited, Rect $bounds, array $layer, ?Rect $reference, bool $deferNested = false): Fragment
    {
        $placeholder = new Fragment($box->node, $bounds);
        $this->positionedBoxes[$placeholder] = [$box, $inherited];
        $relayout = $this->anchorRelayout;
        $defer = $this->deferNestedLayers;
        $this->anchorRelayout = true;
        $this->deferNestedLayers = $deferNested;

        try {
            $result = $this->position($placeholder, $layer['containing'], null, $layer['matrix'], $layer['fixed-containing'], $reference);
        } finally {
            unset($this->positionedBoxes[$placeholder]);
            $this->anchorRelayout = $relayout;
            $this->deferNestedLayers = $defer;
        }
        $this->anchorSources[$result] = $layer['source'];

        return $result;
    }

    /** @param list<array{side: string, bounds: Rect, initial-letter?: true, shape?: FloatShapeGeometry, shape-gap?: float, shape-quantize?: \Closure(float): float}> $floats */
    public function place(Box $box, float $x, float $y, float $availableWidth, float $availableHeight, array $inherited, ?float $forcedWidth = null, array $floats = [], ?float $forcedHeight = null, ?float $containingWidth = null, float $inlineAdvance = 0.0, ?float $edgePercentageBase = null): Fragment
    {
        return $this->placeReusing($box, $x, $y, $availableWidth, $availableHeight, $inherited, $forcedWidth, $floats, $forcedHeight, $containingWidth, $inlineAdvance, $edgePercentageBase, false, false);
    }

    /**
     * @param list<array{side: string, bounds: Rect, initial-letter?: true, shape?: FloatShapeGeometry, shape-gap?: float, shape-quantize?: \Closure(float): float}> $floats
     * @param bool                                                                                                                                                   $indefiniteHeight Whether the containing block of the box in block flow has an automatic height
     */
    private function placeReusing(Box $box, float $x, float $y, float $availableWidth, float $availableHeight, array $inherited, ?float $forcedWidth, array $floats, ?float $forcedHeight, ?float $containingWidth, float $inlineAdvance, ?float $edgePercentageBase, bool $inFlow, bool $indefiniteHeight): Fragment
    {
        // State hints describe their own element, so children do not inherit them
        $inherited = BoxBuilder::withoutStateHints($inherited);
        // A table cell is a copy of its box sized by its columns, placed at the origin of the table
        $cell = 'table-cell' === $box->display;
        if (
            null === $this->placementReuse
            || $floats
            || null !== $forcedWidth && !$cell
            || null !== $forcedHeight
            || 0.0 !== $inlineAdvance
            || $this->lineAlignment->collectsLines()
            || !\in_array($box->display, ['block', 'table', 'flex', 'grid'], true) && !$cell
            || null !== $box->pseudoElement
            || !$box->node instanceof \Dom\Element
            || $box === $this->rootBox
            || isset($this->inlineContinuations[$box])
            || isset($this->fieldsetBoxes[$box])
            || isset($this->boxOrigins[$box]) && !$cell
        ) {
            return $this->placeBox($box, $x, $y, $availableWidth, $availableHeight, $inherited, $forcedWidth, $floats, $forcedHeight, $containingWidth, $inlineAdvance, $edgePercentageBase, $inFlow, $indefiniteHeight);
        }
        // A cell also has the borders its neighbours leave it when they collapse
        $origin = $this->boxOrigins[$box] ?? $box;
        $parameters = [$x, $y, $availableWidth, $availableHeight, $inherited, $containingWidth, $edgePercentageBase, $indefiniteHeight, $inFlow, $this->paintOrdinals[$origin] ?? null, $forcedWidth, $cell ? $this->tableLayout?->collapsedBorders($origin) : null];
        $placements = $this->placementReuse[$box->node] ?? [];
        // Placements are not moved: geometry computed at another position can differ in its last bits
        foreach ($placements as [$previous, $previousParameters, $previousFragment, $centeredOffset]) {
            if ($previousParameters === $parameters && $this->samePlacement($previous, $box)) {
                $this->placementRoots[$previousFragment] = true;
                // Where its content was centered, for a container that stretches it; those of its descendants served its own layout
                if (0.0 !== $centeredOffset) {
                    $this->centeredOffsets[$previousFragment] = $centeredOffset;
                }
                // The structures of tables only serve their own layout, but a layout with tables keeps no flow (see layout())
                $this->reusedTables += (int) $this->holdsTables($box);

                return $previousFragment;
            }
        }
        $effects = $this->placementEffects();
        $fragment = $this->placeBox($box, $x, $y, $availableWidth, $availableHeight, $inherited, $forcedWidth, $floats, $forcedHeight, $containingWidth, $inlineAdvance, $edgePercentageBase, $inFlow, $indefiniteHeight);
        if ($effects === $this->placementEffects() && $this->reusablePlacement($box)) {
            // Scrollbars lay a scroll container out once more with less room: keep the other placement of the same content
            $other = array_find($placements, fn (array $placement): bool => $this->samePlacement($placement[0], $box));
            $placement = [$box, $parameters, $fragment, $this->centeredOffsets[$fragment] ?? 0.0];
            $this->placementReuse[$box->node] = null === $other ? [$placement] : [$placement, $other];
            $this->placementRoots[$fragment] = true;
        } else {
            unset($this->placementReuse[$box->node]);
        }

        return $fragment;
    }

    /**
     * @param array<string, string> $style
     */
    public function floatFormattingRoot(Box $box, array $style, FontStyle $font, float $width): bool
    {
        return \in_array($box->display, ['flow-root', 'inline-block', 'flex', 'inline-flex', 'grid', 'inline-grid', 'table', 'inline-table', 'table-cell', 'table-caption'], true)
            || Box::isAbsolutelyPositioned($style) || null !== $box->topLayer
            || 'none' !== ($style['float'] ?? 'none') || Containment::layout($style)
            || \in_array(ComputedValues::overflowAxis($style, false), ['hidden', 'scroll', 'auto'], true)
            || \in_array(ComputedValues::overflowAxis($style, true), ['hidden', 'scroll', 'auto'], true)
            || (isset($style['columns']) || isset($style['column-count']) || isset($style['column-width'])) && null !== $this->multicolLayout()->columnSpecification($style, $width, $font);
    }

    /**
     * Whether a box is whitespace between blocks, which collapses away.
     */
    public static function marginWhitespace(Box $box): bool
    {
        return 'inline' === $box->display && ($box->node instanceof \Dom\Text || null === $box->node) && null !== $box->text && '' === trim($box->text) && !\in_array($box->style['white-space'] ?? 'normal', ['pre', 'pre-wrap', 'break-spaces'], true);
    }

    /**
     * The widths of the first and last words of an inline box in its min-content size, edges included, and whether
     * it is one word: what the words of the boxes around it that no opportunity breaks from it add to.
     *
     * @return array{float, float, bool}|null
     */
    private function minimumEdges(Box $box, FontStyle $font, ?float $base): ?array
    {
        $minimumEdges = $this->minimumEdges ??= new \WeakMap();
        if (null !== $known = $minimumEdges[$box] ?? null) {
            // Fonts past the cache of the units come as new equal objects
            if ($base === $known[1] && ($font === $known[0] || $font == $known[0])) {
                return $known[2];
            }
        }

        return ($minimumEdges[$box] = [$font, $base, $this->measureMinimumEdges($box, $font, $base)])[2];
    }

    /**
     * @return array{float, float, bool}|null
     */
    private function measureMinimumEdges(Box $box, FontStyle $font, ?float $base): ?array
    {
        if ('inline' !== $box->display || null !== $box->replacedContent || null !== $box->image || 'none' !== ($box->style['float'] ?? 'none') || \in_array($box->style['white-space'] ?? 'normal', ['pre', 'pre-wrap', 'break-spaces'], true)) {
            return null;
        }
        $text = $box->text ?? ($box->node instanceof \Dom\Text ? $box->node->textContent : null);
        if (null !== $text) {
            $text = LineBreaker::preparedWhitespace($text, $box->style);
            if ('' === $text || str_contains($text, "\u{00AD}") || str_contains($text, "\n") || isset($box->style['text-indent']) || isset($box->style['-renderer-paragraph-direction'])) {
                return null;
            }
            $nowrap = 'nowrap' === ($box->style['white-space'] ?? 'normal');
            $measurement = null;
            $words = $nowrap ? [$text] : $this->lineBreaker->breakTokens($text, $font, $box->style['word-break'] ?? 'normal', $measurement, 'anywhere' === ($box->style['overflow-wrap'] ?? '') ? 'anywhere' : ($box->style['line-break'] ?? 'auto'));
            if (!$words) {
                return null;
            }
            $last = $words[\count($words) - 1];
            // A word that a dictionary hyphenates breaks in the word it joins, which the hyphenator would need whole
            if (!$nowrap && null !== $this->hyphenator && 'auto' === ($box->style['hyphens'] ?? 'manual') && (str_contains($this->lineBreaker->hyphenate($words[0], $box, $box->style), "\u{00AD}") || str_contains($this->lineBreaker->hyphenate($last, $box, $box->style), "\u{00AD}"))) {
                return null;
            }
            $first = $this->units->measureText(rtrim($words[0], ' '), $font)->width;
            $whole = 1 === \count($words) && !str_ends_with($last, ' ');

            return [$first, $whole ? $first : $this->units->measureText(rtrim($last, ' '), $font)->width, $whole];
        }
        $startEdge = $endEdge = 0.0;
        if (array_intersect_key($box->style, self::INLINE_EDGE_PROPERTIES)) {
            $reference = $base ?? 0.0;
            $padding = $this->padding($box, $box->style, $reference, $font);
            $border = $this->outerBorders($box, $box->style, $reference, $font);
            $margin = $this->units->edges($box->style, 'margin', $reference, $font);
            [$start, $end] = 'rtl' === $font->direction ? [1, 3] : [3, 1];
            $startEdge = $padding[$start] + $border[$start] + $margin[$start];
            $endEdge = $padding[$end] + $border[$end] + $margin[$end];
        }
        $lead = $run = null;
        $previous = null;
        foreach ($box->children as $child) {
            if (null !== $child->topLayer || Box::isAbsolutelyPositioned($child->style) || 'none' === $child->display) {
                continue;
            }
            $edges = $this->minimumEdges($child, $this->childFont($child, $font), $base);
            if (null === $edges) {
                return null;
            }
            if (null === $previous) {
                $run = $edges[0];
            } elseif (InlineFormatting::joins($previous, $child)) {
                $run += $edges[0];
            } else {
                $lead ??= $run;
                $run = $edges[1];
                $previous = $child;
                continue;
            }
            if (!$edges[2]) {
                $lead ??= $run;
                $run = $edges[1];
            }
            $previous = $child;
        }
        if (null === $run) {
            return null;
        }
        if (null === $lead) {
            return [$startEdge + $run + $endEdge, $startEdge + $run + $endEdge, true];
        }

        return [$startEdge + $lead, $run + $endEdge, false];
    }

    public function minimumWidth(Box $box, FontStyle $font, ?array &$paragraphMeasurement = null, float $inlineAdvance = 0.0, ?float $inlineBase = null, ?array &$indentMinimum = null): float
    {
        if (null !== $known = $this->knownIntrinsicWidth($box, $font, true)) {
            return $known;
        }
        if (null !== $inlineBase && !$this->inlineDecoration($box, $box->style)) {
            $inlineBase = null;
        }
        if ('ruby-pair' === $box->display) {
            return $this->intrinsicWidth($box, $font);
        }
        if (null !== $contained = $this->units->containedSize($box->style, false, $this->units->viewportWidth, $font)) {
            return $contained;
        }
        if ($box->replacedContent instanceof FragmentableContentInterface && (\in_array($box->style['white-space'] ?? 'normal', ['nowrap', 'pre'], true) || 'anywhere' !== ($box->style['overflow-wrap'] ?? '') && 'break-all' !== ($box->style['word-break'] ?? 'normal'))) {
            return $this->intrinsicWidth($box, $font);
        }
        if (null !== $box->replacedContent) {
            return null !== $box->replacedContent->getIntrinsicSize()->aspectRatio ? min($box->replacedContent->getIntrinsicSize()->minimumWidth, $this->imageIntrinsicWidth($box, $font, $box->replacedContent)) : $box->replacedContent->getIntrinsicSize()->minimumWidth;
        }
        if (null !== $box->image) {
            return $this->imageIntrinsicWidth($box, $font, $box->image);
        }
        if (null !== $tableWidth = $this->tableIntrinsicWidth($box, $font, true)) {
            return $tableWidth;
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
                $font = LineBreaker::paragraphFont($font, $box->style['-renderer-paragraph-direction']);
            }
            $text = LineBreaker::preparedWhitespace($text, $box->style);
            if (\in_array($box->style['white-space'] ?? 'normal', ['nowrap', 'pre'], true)) {
                $tabs = 'pre' === ($box->style['white-space'] ?? '') && str_contains($text, "\t") ? $this->lineBreaker->tabSize($box->style, $font) : null;
                $paragraphs = explode("\n", $text);

                return max(0.0, ...array_map(function (string $line, int $index) use ($font, $tabs, $inlineAdvance, $box, &$indentMinimum): float {
                    if ('plaintext' === ($box->style['unicode-bidi'] ?? 'normal')) {
                        $font = LineBreaker::paragraphFont($font, LanguageDirection::firstStrong([$line]) ?? 'ltr');
                    }

                    $offset = null !== $indentMinimum && ($indentMinimum[2] || $indentMinimum[1]) ? $indentMinimum[0] : 0.0;
                    if (null !== $indentMinimum) {
                        $indentMinimum[2] = false;
                    }

                    return $offset + (null === $tabs ? $this->units->measureText($line, $font)->width : $this->lineBreaker->tabWidth($line, $font, $tabs, 0 === $index ? $inlineAdvance : 0.0, $this->budget->inlineFragments));
                }, $paragraphs, array_keys($paragraphs)));
            }
            $width = 0.0;
            foreach (LineBreaker::paragraphs($text, $box->style['white-space'] ?? 'normal') as $paragraphIndex => $paragraph) {
                if ($paragraphIndex > 0 && null !== $indentMinimum) {
                    $indentMinimum[2] = $indentMinimum[1];
                }
                if ('plaintext' === ($box->style['unicode-bidi'] ?? 'normal')) {
                    $font = LineBreaker::paragraphFont($font, LanguageDirection::firstStrong([$paragraph]) ?? 'ltr');
                }
                // overflow-wrap: anywhere opportunities count in the min-content size, break-word ones do not
                $words = $this->lineBreaker->breakTokens($paragraph, $font, $box->style['word-break'] ?? 'normal', $paragraphMeasurement, 'anywhere' === ($box->style['overflow-wrap'] ?? '') ? 'anywhere' : ($box->style['line-break'] ?? 'auto'));
                // Spaces that do not hang count in the width of what they end
                $hanging = 'break-spaces' !== ($box->style['white-space'] ?? 'normal');
                foreach ($hanging ? $words : LineBreaks::breakSpaces($words) as $word) {
                    $hyphenated = $this->lineBreaker->hyphenate($word, $box, $box->style);
                    $parts = explode("\u{00AD}", $hyphenated);
                    $allowed = \count($parts) > 1 ? $this->lineBreaker->atomicBreaks($hyphenated, $font) : null;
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
                        $width = max($width, $offset + $this->units->measureText(($hanging ? rtrim($piece) : $piece).($index < \count($parts) - 1 ? LineBreaker::hyphenCharacter($box->style) : ''), $font)->width);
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
        // The text that no opportunity breaks between inline boxes, as "a<b>b</b>", is one word of the minimum
        $joinable = !str_contains($box->display, 'flex') && !str_contains($box->display, 'grid') && !str_contains($box->display, 'ruby') && \in_array($box->style['white-space'] ?? 'normal', ['normal', 'pre-line'], true);
        $previous = $previousFont = $run = null;
        $kerns = $joinable && $this->textMeasurer instanceof RunContextTextMeasurerInterface;
        foreach ('plaintext' === ($box->style['unicode-bidi'] ?? 'normal') ? $this->plaintextChildren($box) : $box->children as $child) {
            if (isset($box->style['text-indent'])) {
                $child = $this->indentFlexBox($child, $box->style);
            }
            if (self::outsideMarker($box, $child)) {
                continue;
            }
            // Out of flow, a box adds nothing to the minimum, as to the maximum
            if (null !== $child->topLayer || Box::isAbsolutelyPositioned($child->style)) {
                continue;
            }
            if ('none' !== $child->display) {
                ++$flexItems;
                $childFont = $this->childFont($child, $font);
                if (null !== $previous && 'none' === ($child->style['float'] ?? 'none') && InlineFormatting::joins($previous, $child) && null !== $run ??= $this->minimumEdges($previous, $previousFont, $base)[1] ?? null) {
                    if (null !== $edges = $this->minimumEdges($child, $childFont, $base)) {
                        // Like Chrome, the word takes the advances of its texts in the run they continue
                        $run += $kerns ? $this->wordKerning($previous, $previousFont, $child, $childFont) : 0.0;
                        $width = max($width, $run + $edges[0]);
                        $run = $edges[2] ? $run + $edges[0] : $edges[1];
                    } else {
                        $run = null;
                    }
                } else {
                    $run = null;
                }
                $previous = $joinable && 'inline' === $child->display && 'none' === ($child->style['float'] ?? 'none') ? $child : null;
                $previousFont = $childFont;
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
            $width += ($flexItems - 1) * FlexGeometry::gap($this->units, $box->style, true, $base ?? 0.0, $font, false);
        }

        return $width;
    }

    /** @param (\Closure(Fragment): Fragment)|null $childTransform */
    public function translate(Fragment $fragment, float $x, float $y, ?\Closure $childTransform = null): Fragment
    {
        $bounds = $fragment->bounds;
        $translated = new Fragment(
            $fragment->node,
            new Rect($bounds->x + $x, $bounds->y + $y, $bounds->width, $bounds->height),
            $fragment->style,
            $fragment->text,
            array_map(
                $childTransform ?? fn (Fragment $child): Fragment => $this->translate($child, $x, $y),
                $fragment->children,
            ),
            $fragment->image,
            null === $fragment->transform ? null : Transform::moved($fragment->transform, $x, $y),
            $fragment->backgrounds,
            $fragment->run,
            $fragment->pseudoElement,
            $fragment->topLayer,
            $fragment->scroll?->moved($x, $y),
            $fragment->borderImage,
            $fragment->anchor,
            $fragment->content,
            $fragment->surfaceBackground,
            $fragment->outline,
            $fragment->shadows,
            $fragment->fieldset,
            $fragment->clip,
            $fragment->mask,
            $fragment->paintOrder,
        );
        if (isset($this->positionedBoxes[$fragment])) {
            $this->positionedBoxes[$translated] = $this->positionedBoxes[$fragment];
        }
        if (isset($this->anchorSources[$fragment])) {
            $this->anchorSources[$translated] = $this->anchorSources[$fragment];
        }
        if (isset($this->centeredOffsets[$fragment])) {
            $this->centeredOffsets[$translated] = $this->centeredOffsets[$fragment];
        }
        if (isset($this->deferredLayers[$fragment])) {
            $this->deferredLayers[$translated] = true;
        }

        return $translated;
    }

    public function translateOnInlineLine(Fragment $fragment, float $x, float $y): Fragment
    {
        $translation = $this->lineTranslation;
        if (null === $translation || !$translation->writesTo($this->positionedBoxes, $this->anchorSources, $this->centeredOffsets, $this->placementMemo)) {
            $translation = $this->lineTranslation = new LineTranslation($this->positionedBoxes, $this->anchorSources, $this->centeredOffsets, $this->placementMemo);
        }

        return $translation->translate($fragment, $x, $y);
    }

    public function inlineOuterWidth(Box $box, float $width, FontStyle $font, float $inlineAdvance = 0.0): float
    {
        if (null !== $continuation = $this->inlineContinuations[$box] ?? null) {
            $advance = $this->inlineAdvances[$box] ?? $continuation->bounds->width;

            return isset($box->style['margin-left']) ? $advance + (float) $box->style['margin-left'] + (float) $box->style['margin-right'] : $advance;
        }
        $measurement = null;
        $margin = $this->units->edges($box->style, 'margin', $width, $font);
        $padding = $this->padding($box, $box->style, $width, $font);
        $border = $this->outerBorders($box, $box->style, $width, $font);
        $chrome = $padding[1] + $padding[3] + $border[1] + $border[3];
        $available = max(0.0, $width - $margin[1] - $margin[3] - $chrome);
        $intrinsic = $this->intrinsicKeywordWidth($box, $font, $box->style['width'] ?? 'auto', $available, $width, $chrome);
        $specified = $this->units->length($box->style['width'] ?? 'auto', $width, $font, 'width') ?? $this->autoAspectRatioWidth($box, $box->style, $font, $width);
        if (null === $specified && null === $intrinsic && null !== $box->image && isset($box->style['-renderer-ratio-only']) && 'auto' === ($box->style['height'] ?? 'auto')) {
            // An image of an aspect ratio alone is as wide as its containing block, see usedWidth()
            $specified = $available + (LayoutUnits::includesChrome($box->style, 'width') ? $chrome : 0.0);
        }
        $borderWidth = null !== $intrinsic
            ? $intrinsic + $chrome
            : (
                null !== $specified
                    ? $specified + (LayoutUnits::includesChrome($box->style, 'width') ? 0.0 : $chrome)
                    : $this->intrinsicWidth(
                        $box,
                        $font,
                        $measurement,
                        $inlineAdvance
                        + $padding['rtl' === $font->direction ? 1 : 3]
                        + $border['rtl' === $font->direction ? 1 : 3],
                        $box->children && $this->inlineDecoration($box, $box->style) ? $width : null,
                    ) + $chrome
            );

        return $this->units->constrain($borderWidth, $box->style, 'width', $width, $font, $chrome) + $margin[1] + $margin[3];
    }

    public function intrinsicWidth(Box $box, FontStyle $font, ?array &$paragraphMeasurement = null, float $inlineAdvance = 0.0, ?float $inlineBase = null): float
    {
        if (null !== $box->text || $box->node instanceof \Dom\Text) {
            if (null === $box->text) {
                $this->intrinsicWidths = null;
            }

            return $this->measuredIntrinsicWidth($box, $font, $paragraphMeasurement, $inlineAdvance, $inlineBase);
        }
        if (null === $fontKey = $this->units->fontKey($font)) {
            return $this->measuredIntrinsicWidth($box, $font, $paragraphMeasurement, $inlineAdvance, $inlineBase);
        }
        $keyAdvance = $inlineAdvance;
        $keyBase = $inlineBase;
        if (0.0 !== $inlineAdvance || null !== $inlineBase) {
            [$tabbed, $relative] = $this->measureInputs($box);
            $keyAdvance = $tabbed ? $inlineAdvance : 0.0;
            $keyBase = $relative && $this->inlineDecoration($box, $box->style) ? $inlineBase : null;
        }
        $key = serialize([$fontKey, pack('d', $keyAdvance), null === $keyBase ? null : pack('d', $keyBase)]);
        $widths = $this->intrinsicWidths[$key] ??= new \WeakMap();
        // Only tables store false, under keys of their own
        if (\is_float($known = $widths[$box] ?? null)) {
            return $known;
        }
        $width = $this->measuredIntrinsicWidth($box, $font, $paragraphMeasurement, $inlineAdvance, $inlineBase);
        if ($widths === ($this->intrinsicWidths[$key] ?? null)) {
            $widths[$box] = $width;
        }

        return $width;
    }

    /**
     * The border widths a box adds to its content: those that fall outside a table with collapsed borders.
     *
     * @param array<string, string> $style
     *
     * @return array{float, float, float, float}
     */
    public function outerBorders(Box $box, array $style, float $base, FontStyle $font): array
    {
        if (('table' === $box->display || 'inline-table' === $box->display) && 'collapse' === ($style['border-collapse'] ?? 'separate')) {
            $this->tableLayout()->collapsedTable($this, $box, array_replace($style, self::fontProperties($font)), $this->units->viewportWidth, $font);
            if (null !== $collapsed = $this->tableLayout?->collapsedBorders($this->boxOrigins[$box] ?? $box)) {
                return $collapsed;
            }
        }

        return $this->units->borders($style, $base, $font);
    }

    public function intrinsicChildContribution(Box $child, FontStyle $font, ?float $base, bool $minimum, float $inlineAdvance = 0.0, ?float $edgeBase = null, ?float $inlineBase = null, ?float $inflexibleBasis = null, ?array &$indentMinimum = null): float
    {
        $style = $child->style;
        $reference = $base ?? 0.0;
        $padding = $this->padding($child, $style, $edgeBase ?? $reference, $font);
        $border = $this->outerBorders($child, $style, $edgeBase ?? $reference, $font);
        $margin = $this->units->edges($style, 'margin', $edgeBase ?? $reference, $font);
        $chrome = $padding[1] + $padding[3] + $border[1] + $border[3];
        $value = $style['width'] ?? 'auto';
        $specified = null === $base && str_contains($value, '%') ? null : $this->units->length($value, $reference, $font, 'width');
        // The width an aspect ratio gives already holds the min-content width of the content: measuring it again at
        // each level of nested inline blocks would take time exponential in their depth
        $ratioWidth = null === $specified ? $this->autoAspectRatioWidth($child, $style, $font, $edgeBase ?? $reference) : null;
        $specified ??= $ratioWidth;
        $measurement = null;
        if (\in_array($child->display, ['inline', 'ruby'], true)) {
            $edge = 'rtl' === $font->direction ? 1 : 3;
            $inlineAdvance += $padding[$edge] + $border[$edge];
        }
        $natural = null !== $ratioWidth ? 0.0 : ($minimum ? $this->minimumWidth($child, $font, $measurement, $inlineAdvance, $inlineBase, $indentMinimum) : $this->intrinsicWidth($child, $font, $measurement, $inlineAdvance, $inlineBase));
        $outer = null === $specified ? $natural + $chrome : $specified + (LayoutUnits::includesChrome($style, 'width') ? 0.0 : $chrome);
        if (null !== $inflexibleBasis) {
            $outer = max($outer, $inflexibleBasis + (LayoutUnits::includesChrome($style, 'flex-basis') ? 0.0 : $chrome));
        }
        if (null === $base) {
            foreach (['min-width', 'max-width'] as $property) {
                if (str_contains($style[$property] ?? '', '%')) {
                    unset($style[$property]);
                }
            }
        }

        return $this->units->constrain($outer, $style, 'width', $reference, $font, $chrome) + $margin[1] + $margin[3];
    }

    public function trimBoundary(Box $box, bool $end, string $whiteSpace = 'normal'): Box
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
            // The closure holds itself: release it without the cycle collector
            $remember = null;
        }

        return $copy;
    }

    public function measuredBoundary(Box $box, bool $end, string $whiteSpace = 'normal'): Box
    {
        if (isset($this->inlineContinuations[$box])) {
            return $box;
        }

        return $this->sharedBoundary($box, $end, $whiteSpace);
    }

    /**
     * The copy of trimBoundary() shared by the measurements of a pass, with the copies of the boxes nested in it.
     */
    private function sharedBoundary(Box $box, bool $end, string $whiteSpace): Box
    {
        return $this->placementMemo->copy($box, ($end ? 'end ' : 'start ').$whiteSpace, function () use ($box, $end, $whiteSpace): Box {
            $copy = InlineFormatting::trimBoundary($box, $end, $whiteSpace, fn (Box $child, string $childWhiteSpace): Box => $this->sharedBoundary($child, $end, $childWhiteSpace));
            if (null !== $this->layoutMetrics && $copy !== $box) {
                // As trimBoundary(): the copies nested in it are remembered when they are made, and the boxes it keeps as they are
                $remember = function (Box $source, Box $copy) use (&$remember): void {
                    $this->copiedBox($source, $copy);
                    foreach ($copy->children as $index => $child) {
                        if ($child === $source->children[$index]) {
                            $remember($child, $child);
                        }
                    }
                };
                $remember($box, $copy);
                // The closure holds itself: release it without the cycle collector
                $remember = null;
            }

            return $copy;
        });
    }

    public function stretchedChildren(Box $box, Fragment $fragment, float $height): array
    {
        if ($height <= $fragment->bounds->height || !self::centersContent($box)) {
            return $fragment->children;
        }
        // The label goes where centering in the stretched height puts it, rounded once from where it was laid out
        $lowered = $this->centeredOffsets[$fragment] ?? 0.0;

        return $this->lowered($fragment->children, $this->rounded($lowered + ($height - $fragment->bounds->height) / 2) - $this->rounded($lowered));
    }

    /**
     * Whether a box centers its content in the block axis when it is taller than its content, as buttons do, and the
     * single-line fields of the HTML user agent style sheet, like Chrome's, but not a file chooser or a color well.
     */
    private static function centersContent(Box $box): bool
    {
        return (self::isButton($box) || isset($box->style['--html-field-character']) && null === $box->pseudoElement && null === $box->replacedContent && $box->node instanceof \Dom\Element && 'input' === $box->node->localName && Namespaces::HTML === $box->node->namespaceURI
            && ControlState::isTextControl($box->node, $type = strtolower($box->node->getAttribute('type') ?? 'text')) && !\in_array($type, ['color', 'file'], true)) && 'horizontal-tb' === ($box->style['writing-mode'] ?? 'horizontal-tb') && !\in_array($box->display, ['flex', 'inline-flex', 'grid', 'inline-grid', 'table', 'inline-table'], true);
    }

    private function rounded(float $length): float
    {
        return $this->layoutMetrics?->constrainLength($length, 'length', true) ?? $length;
    }

    /**
     * @param list<Fragment> $fragments
     *
     * @return list<Fragment>
     */
    private function lowered(array $fragments, float $dy): array
    {
        return 0.0 === $dy ? $fragments : array_map(fn (Fragment $fragment): Fragment => $this->translate($fragment, 0.0, $dy), $fragments);
    }

    public function copiedBox(Box $source, Box $copy): Box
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

    /** @return array{float, float, float, float} */
    public function padding(Box $box, array $style, float $base, FontStyle $font): array
    {
        if (null !== $fieldsetPadding = $this->fieldsetBoxes[$box]['padding'] ?? null) {
            return $fieldsetPadding;
        }
        $padding = $this->units->edges($style, 'padding', $base, $font);
        if (str_contains($box->display, 'list-item')) {
            $gutter = $this->markerGutters[$box] ?? (null !== $box->node ? ($this->markerNodes[$box->node] ?? 0.0) : 0.0);
            $padding['rtl' === ($style['direction'] ?? 'ltr') ? 1 : 3] += $gutter;
        }
        if (isset($style['-renderer-letter-gap-next']) && 0.0 !== $font->letterSpacing && null !== $box->text && '' !== $box->text && str_starts_with($style['writing-mode'] ?? 'horizontal-tb', 'horizontal')) {
            // The spacing a measurer puts between the last character of a part and the first of the next one of its run
            $last = preg_match('/\X\z/u', $box->text, $grapheme) ? $grapheme[0] : null;
            $next = $style['-renderer-letter-gap-next'];
            if (null !== $last) {
                $gap = $this->units->measureText($last.$next, $font)->width - $this->units->measureText($last, $font)->width - $this->units->measureText($next, $font)->width;
                if ($gap > 0.0) {
                    $padding['rtl' === $font->direction ? 3 : 1] += $gap;
                }
            }
        }

        return $padding;
    }

    /** @param list<Box> $boxes */
    public function recordReadingFlow(Box $owner, array $boxes): void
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

    public function indentFlexBox(Box $box, array $parent): Box
    {
        if (!$box->node instanceof \Dom\Text || !\in_array($parent['display'] ?? '', ['flex', 'inline-flex'], true) || !isset($parent['text-indent']) || \in_array($parent['text-indent'], ['0', '0px', '0%'], true)) {
            return $box;
        }
        $style = $box->style;
        $style['text-indent'] = $parent['text-indent'];

        return $this->copiedBox($box, new Box($box->node, 'block', $style, $box->children, $box->text, $box->image, $box->selection, $box->pseudoElement, $box->topLayer, $box->borderImage, $box->anchor, $box->replacedContent, $box->anchorReferences, $box->positionTries, $box->tableSpans));
    }

    public function marginFormattingRoot(Box $box, array $style, FontStyle $font, float $width): bool
    {
        return $box === $this->rootBox || !\in_array($box->display, ['block', 'list-item'], true) || $this->floatFormattingRoot($box, $style, $font, $width);
    }

    public function collapsedMargins(Box $box, float $availableWidth, FontStyle $font, int $depth = 0, bool $independent = false, ?float $forcedWidth = null): array
    {
        $fontKey = $this->units->fontKey($font);
        $key = null === $fontKey ? null : serialize([pack('d', $availableWidth), $fontKey, $independent, null === $forcedWidth ? null : pack('d', $forcedWidth)]);
        $cached = null === $key ? [] : ($this->marginCache[$box] ?? []);
        if (null !== $key && isset($cached[$key])) {
            return $cached[$key];
        }
        $style = $box->style;
        $margin = $this->units->edges($style, 'margin', $availableWidth, $font);
        $top = self::marginStrut($style, 'top', $margin[0]);
        $bottom = self::marginStrut($style, 'bottom', $margin[2]);
        $info = ['margin' => $margin, 'top' => $top, 'bottom' => $bottom, 'through' => false, 'first' => [], 'last' => [], 'clearance-first' => [], 'clearance-top' => $top, 'clearance-bottom' => $bottom];
        if ($independent || $depth >= 64 || $this->marginFormattingRoot($box, $style, $font, $availableWidth)) {
            return $info;
        }
        $padding = $this->padding($box, $style, $availableWidth, $font);
        $border = $this->units->borders($style, $availableWidth, $font);
        $horizontal = $padding[1] + $padding[3] + $border[1] + $border[3];
        $specified = $this->units->length($style['width'] ?? 'auto', $availableWidth, $font, 'width');
        $outerWidth = $forcedWidth ?? (null === $specified ? max(0.0, $availableWidth - $margin[1] - $margin[3]) : max(0.0, $specified + (LayoutUnits::includesChrome($style, 'width') ? 0.0 : $horizontal)));
        if (null === $forcedWidth && null !== $intrinsic = $this->intrinsicKeywordWidth($box, $font, $style['width'] ?? 'auto', max(0.0, $availableWidth - $margin[1] - $margin[3] - $horizontal), $availableWidth, $horizontal)) {
            $outerWidth = $intrinsic + $horizontal;
        }
        $width = max(0.0, $this->units->constrain($outerWidth, $style, 'width', $availableWidth, $font, $horizontal) - $horizontal);
        $inFlow = array_values(array_filter($box->children, fn (Box $child): bool => 'none' !== $child->display && !self::outsideMarker($box, $child) && !self::marginWhitespace($child) && null === $child->topLayer && 'none' === ($child->style['float'] ?? 'none') && !Box::isAbsolutelyPositioned($child->style) && !$this->units->phantomInline($child, $style, $width)));
        $ownText = $box->text ?? ($box->node instanceof \Dom\Text ? $box->node->textContent : '');
        $hasText = null !== $box->replacedContent || null !== $box->image || '' !== trim($ownText) || \in_array($style['white-space'] ?? 'normal', ['pre', 'pre-wrap', 'break-spaces'], true) && '' !== $ownText;
        $minHeight = $this->units->length($style['min-height'] ?? '0', 0.0, $font, 'min-height', true) ?? 0.0;
        $height = $this->units->length($style['height'] ?? 'auto', 0.0, $font, 'height', true);
        // An aspect ratio gives the block a height of its own, unless its width gives it none
        $empty = !$hasText && (null === $height || 0.0 === $height) && 0.0 === $minHeight && 0.0 === $padding[0] + $padding[2] + $border[0] + $border[2]
            && (null !== $height || !isset($style['aspect-ratio']) || null === LayoutUnits::aspectRatio($box) || 0.0 === $this->aspectRatioHeight($box, $style, $font, [], $width + $horizontal, $width, 0.0, 0.0, 0.0));
        $children = [];
        foreach ($inFlow as $child) {
            if (!\in_array($child->display, ['block', 'flow-root', 'list-item', 'flex', 'grid', 'table'], true)) {
                $empty = false;
                $children[] = null;
                continue;
            }
            $childInfo = $this->collapsedMargins($child, $width, $this->childFont($child, $font), $depth + 1);
            $children[] = $childInfo;
            $empty = $empty && $childInfo['through'];
        }
        // Like Chrome, an outside list marker goes on the first line of the item, through whose blocks its margins collapse; it
        // has a line of its own in an item without any
        if ($empty && null !== $marker = array_find($box->children, static fn (Box $child): bool => 'none' !== $child->display && self::outsideMarker($box, $child))) {
            array_unshift($inFlow, $marker);
            array_unshift($children, null);
            $empty = false;
        }
        $quirkyContainer = null;
        if (!$hasText && 0.0 === $padding[0] + $border[0]) {
            $clearancePrefix = null;
            foreach ($inFlow as $index => $child) {
                if (null === $children[$index]) {
                    break;
                }
                if ('none' !== ($child->style['clear'] ?? 'none') && $this->marginClearance($box, $child, $width, $font, null, $clearancePrefix)) {
                    $info['clearance-first'][spl_object_id($child)] = $child;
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
                $childTop = $profile ?? $children[$index]['top'];
                $top = $top->merge(($quirkyContainer ??= $this->quirkyContainer($box)) ? $childTop->withoutQuirks() : $childTop);
                $info['first'][spl_object_id($child)] = $child;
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
                $info['last'][spl_object_id($inFlow[$index])] = $inFlow[$index];
                if (!$children[$index]['through']) {
                    break;
                }
            }
        }
        $info['clearance-bottom'] = $bottom;
        // The margins of a quirky container that collapse through all of it are at its start, where it drops the quirky ones
        if ($empty && ($quirkyContainer ??= $this->quirkyContainer($box))) {
            $bottom = $bottom->withoutQuirks();
        }
        if ($empty) {
            // The top margin before it collapses with the bottom one, which clearance separates, for a box the margins collapse through
            $info['clearance-top'] = $top;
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

    /**
     * Like Chrome in quirks mode, the body and the table cells drop the quirky margins at their start, and at their end
     * those that do not collapse through them.
     */
    public function quirkyContainer(Box $box): bool
    {
        return $this->quirks && null === $box->pseudoElement && ('table-cell' === $box->display || $box->node instanceof \Dom\Element && null !== ($parent = $box->node->parentElement) && $parent === $this->rootBox->node && $box->node === ComputedValues::viewportBody($parent));
    }

    /**
     * A margin, quirky in quirks mode when the box builder marks it so: one of the HTML style sheet that no author sets.
     *
     * @param array<string, string> $style
     */
    private static function marginStrut(array $style, string $side, float $margin): MarginStrut
    {
        return isset($style['-renderer-quirky-margins']) && str_contains($style['-renderer-quirky-margins'], $side) ? MarginStrut::quirky($margin) : MarginStrut::from($margin);
    }

    /**
     * @return array{box: Box, raise: float, exclusion: float, side: string, offset: float, width: float, height: float, align: bool}|null
     */
    public function initialLetterBox(Box $box, FontStyle $bodyFont, array $inherited): ?array
    {
        if (null === $box->text || '' === $box->text || null === $parameters = InitialLetter::parameters($box->style['initial-letter'] ?? 'normal')) {
            return null;
        }
        [$size, $sink] = $parameters;
        $font = $this->units->font($box->style, $inherited);
        $bodyMetrics = $this->units->measureText('H', $bodyFont);
        $cap = $bodyMetrics->capHeight ?? $bodyMetrics->ascent;
        $fontMetrics = $this->units->measureText('H', $font);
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
        if ($this->textMeasurer instanceof InitialLetterTextMeasurerInterface) {
            $usedFont = $this->textMeasurer->fitInitialLetter($font, $height);
        }
        $usedCap = $this->units->measureText('H', $usedFont);
        $usedCap = $usedCap->capHeight ?? $usedCap->ascent;
        $metrics = $this->units->measureText($box->text, $usedFont);
        $ink = $metrics->inkBounds ?? new Rect(0.0, -$metrics->ascent, $metrics->width, $metrics->ascent + $metrics->descent);
        $left = $this->layoutMetrics?->constrainLength($ink->x, 'initial-letter-ink-start', false, $usedFont) ?? $ink->x;
        $right = $this->layoutMetrics?->constrainLength($ink->x + $ink->width, 'initial-letter-ink-end', false, $usedFont) ?? $ink->x + $ink->width;
        $top = $this->layoutMetrics?->constrainLength($ink->y, 'initial-letter-ink-start', true, $usedFont) ?? $ink->y;
        $bottom = $this->layoutMetrics?->constrainLength($ink->y + $ink->height, 'initial-letter-ink-end', true, $usedFont) ?? $ink->y + $ink->height;
        $ink = new Rect($left, $top, max(0.0, $right - $left), max(0.0, $bottom - $top));
        $offset = LineMetrics::textBaseline($bodyFont, $bodyMetrics) - $cap + $usedCap + $ink->y;
        $style = $box->style;
        $floating = \in_array($style['float'] ?? 'none', ['left', 'right'], true);
        $side = $floating ? $style['float'] : ('rtl' === $bodyFont->direction ? 'right' : 'left');
        if ($floating) {
            $offset = 0.0;
        }
        $style['white-space'] = 'nowrap';
        $style['position'] = 'static';
        $copy = $this->copiedBox($box, $box->with($style));
        $this->initialLetters ??= new \WeakMap();
        $this->initialLetters[$copy] = ['font' => $usedFont, 'ink' => $ink, 'advance' => $metrics->width, 'ascent' => $metrics->ascent, 'logicalHeight' => $fontMetrics->ascent + $fontMetrics->descent];

        return ['box' => $copy, 'raise' => $raise, 'exclusion' => $exclusion, 'side' => $side, 'offset' => $offset, 'width' => $ink->width, 'height' => $ink->height, 'align' => !$floating];
    }

    /**
     * @return list<Box>|null
     */
    public function decoratedInlineParts(Box $box, float $width, float $firstRoom, array $inherited, ?\Closure $joined = null, ?array $indent = null, ?float &$moveRoom = null, bool $exact = false, array $floats = [], ?float $lineRoom = null, bool $preceded = false, float $lineHeight = 0.0): ?array
    {
        $moveRoom = null;
        if (null === $edges = $this->decoratedEdges($box, $width, $inherited)) {
            return null;
        }
        // The content before the box takes the same width of the line the floats leave as of the line it was measured on
        if ($floats && null !== $lineRoom) {
            $firstRoom = max(0.0, $firstRoom + FlowGeometry::interval($floats, 0.0, 0.0, $width, $lineHeight)[1] - $lineRoom);
        }
        $closingAttached = $edges[5];
        // The lines after its first are indented as those of the block container are
        $indent = null === $indent ? null : [$indent[1], $indent[2], $indent[3] ?? $indent[0]];
        // The content after the box that joins it goes on the line of its end edges, which a collapsible space ends it before
        $joined = null === $joined || !$closingAttached ? 0.0 : $joined();
        // A digest of the inherited style, the indent and the floats keeps the key short: the memo holds one per box and room
        $inputs = pack('ddd', $width, $joined, $lineHeight).hash('xxh128', serialize([$inherited, $indent, $floats]), true);
        // A box whose first word does not fit the room left would not fit less room either: it is cut at once for the next
        // line, and the boxes nested in it are cut at fewer rooms, not at one more per level around them
        $wrappedRoom = self::wrappedLineRoom($width, $indent);
        if (!$exact && $preceded && $firstRoom !== $wrappedRoom && $firstRoom <= $this->placementMemo->decoratedRecut($box, $inputs)) {
            $firstRoom = $wrappedRoom;
            $moveRoom = $wrappedRoom;
        }
        [$parts, $moves] = $this->placementMemo->decoratedParts($box, pack('d', $firstRoom).($preceded ? '1' : '0').$inputs, function () use ($box, $width, $firstRoom, $inherited, $inputs, $joined, $indent, $edges, $floats, $preceded, $lineHeight): array {
            $moves = false;

            return [$this->cutDecoratedParts($box, $width, $firstRoom, $inherited, $inputs, $joined, $indent, $edges, $moves, $floats, $preceded, $lineHeight), $moves];
        });
        if ($moves && null === $moveRoom) {
            $moveRoom = $firstRoom;
        }

        return $parts;
    }

    public function hyphenatedText(string $text, Box $box): string
    {
        return $this->lineBreaker->hyphenate($text, $box, $box->style);
    }

    public function cutsDecoratedInline(Box $box, float $width, array $inherited): bool
    {
        $nested = $keyed = false;

        return null !== $this->decoratedEdges($box, $width, $inherited) && self::splitsIntoLineParts($box, $nested, $keyed);
    }

    /**
     * The font of an inline box cut into one part per line, its margins, padding and borders, whether it clones them on each
     * line, and whether its end edges stay with its last word, or null for a box that is not cut.
     *
     * @param array<string, string> $inherited
     *
     * @return array{FontStyle, float[], float[], float[], bool, bool}|null
     */
    private function decoratedEdges(Box $box, float $width, array $inherited): ?array
    {
        if (!InlineFormatting::mayDecorate($box->style) && !InlineFormatting::holdsDecorated($box)) {
            return null;
        }
        if ('inline' !== $box->display || isset($box->style['-renderer-decorated-continuation']) || null !== $box->pseudoElement || !$box->children || null !== $box->image || null !== $box->replacedContent || 'horizontal-tb' !== ($box->style['writing-mode'] ?? 'horizontal-tb') || \in_array($inherited['text-align'] ?? 'start', ['-webkit-match-parent', 'match-parent'], true)) {
            return null;
        }
        $font = $this->units->font($box->style, $inherited);
        // Like its padding and borders, the inline margins of the box go on its first and last parts
        $margin = $this->units->edges($box->style, 'margin', $width, $font);
        $clone = 'clone' === strtolower($box->style['box-decoration-break'] ?? $box->style['-webkit-box-decoration-break'] ?? 'slice');
        if ($margin[1] < 0.0 || $margin[3] < 0.0 || $clone && 0.0 !== $margin[1] + $margin[3]) {
            return null;
        }
        $padding = $this->units->edges($box->style, 'padding', $width, $font);
        $border = $this->units->borders(array_replace($box->style, ['-renderer-inline-decoration' => '1']), $width, $font);
        // Like the other decorations, a background image is cut into one part per line; a box without any is not cut, whatever
        // follows it, unless it holds a box that is
        if (0.0 === $padding[1] + $padding[3] + $border[1] + $border[3] + $margin[1] + $margin[3] && !self::hasBackgroundImage($box->style) && !InlineFormatting::holdsDecorated($box)) {
            return null;
        }

        return [$font, $margin, $padding, $border, $clone, !InlineFormatting::hasCollapsibleTrailingSpace($box->children[array_key_last($box->children)], $box->style['white-space'] ?? 'normal')];
    }

    /**
     * The room of a line after a soft wrap, indented as the wrapped lines of the block container are: a negative indent
     * widens it past the container.
     *
     * @param array{float, bool, float}|null $indent
     */
    private static function wrappedLineRoom(float $width, ?array $indent): float
    {
        return max(0.0, $width - ($indent[0] ?? 0.0));
    }

    /**
     * @param float                                                   $joined     The width of the content after the box that it joins
     * @param array{float, bool, float}|null                          $indent     The indent of the wrapped lines, whether each-line indents those after a forced break, and theirs
     * @param array{FontStyle, float[], float[], float[], bool, bool} $edges      The font of the box, its margins, padding and borders, whether it clones them on each line, and whether its end edges stay with its last word
     * @param bool                                                    $moves      Set when the first word of the box does not fit the room of its first line
     * @param bool                                                    $preceded   Whether content precedes the box on its first line
     * @param float                                                   $lineHeight The height of the lines it is cut on beside floats
     *
     * @return list<Box>|null
     */
    private function cutDecoratedParts(Box $box, float $width, float $firstRoom, array $inherited, string $inputs, float $joined, ?array $indent, array $edges, bool &$moves, array $floats, bool $preceded, float $lineHeight): ?array
    {
        [$font, $margin, $padding, $border, $clone, $closingAttached] = $edges;
        $nested = $keyed = false;
        if (!self::splitsIntoLineParts($box, $nested, $keyed)) {
            return null;
        }
        $rtl = 'rtl' === $font->direction;
        $startEdge = $rtl ? 'right' : 'left';
        $endEdge = $rtl ? 'left' : 'right';
        $startIndex = $rtl ? 1 : 3;
        $endIndex = $rtl ? 3 : 1;
        $used = self::borderWidthKeywords($box->style);
        $used['padding-'.$endEdge] = $used['border-'.$endEdge.'-width'] = '0px';
        $used['margin-left'] = $used['margin-right'] = '0px';
        if (!$clone) {
            $used['padding-'.$startEdge] = $used['border-'.$startEdge.'-width'] = '0px';
        }
        $content = $box->children;
        // The end edges of the box, and the content after it that it joins, stay on the line of its last word
        if ($closingAttached && $padding[$endIndex] + $border[$endIndex] + $margin[$endIndex] + $joined > 0) {
            $tail = new Box(null, 'inline', ['-renderer-decorated-continuation' => '1'], [], "\u{2060}");
            $this->inlineContinuations ??= new \WeakMap();
            $this->inlineContinuations[$tail] = new Fragment(null, new Rect(0.0, 0.0, $padding[$endIndex] + $border[$endIndex] + $margin[$endIndex] + $joined, 0.0), ['display' => 'inline-block']);
            $this->intrinsicWidths = null;
            $content[] = $tail;
        }
        // A relatively positioned box is laid out where it is: its parts move by its offset where they are placed
        $relative = 'relative' === ($used['position'] ?? 'static');
        if ($relative) {
            $used['position'] = 'static';
        }
        $virtual = new Box($box->node, 'inline', $used, $content);
        $this->boxOrigins[$virtual] = $this->boxOrigins[$box] ?? $box;
        // Beside floats, the first line starts at their edge and is as narrow as they leave it
        [$lineStart, $lineWidth] = $floats ? FlowGeometry::interval($floats, 0.0, 0.0, $width, $lineHeight) : [0.0, $width];
        $prefix = $lineWidth - $firstRoom + $margin[$startIndex] + ($clone ? 0.0 : $padding[$startIndex] + $border[$startIndex]);
        $this->inlineIndents ??= new \WeakMap();
        $this->inlineIndents[$virtual] = null === $indent ? [$prefix, 0.0, false] : [$prefix, $indent[0], $indent[1], $indent[2]];
        $collect = function (Fragment $root): array {
            $groups = [];
            foreach ($root->children as $child) {
                foreach ($this->inlineFragmentLines($child) as $key => $piece) {
                    $groups[$key][] = $piece;
                }
            }

            return $groups;
        };
        $collectLines = $this->lineAlignment->collectsLines();
        // The images, inline blocks and boxes off the baseline of a line are told apart from the line by its key
        $this->lineAlignment->collectLines($collectLines || $keyed || 0.0 === $font->lineHeight && 'normal' === ($box->style['white-space'] ?? 'normal'));
        try {
            // The parts are cut from start-aligned lines; the line around them aligns them
            $fragment = $this->place($virtual, 0.0, 0.0, $width, $this->units->viewportHeight, array_replace($inherited, ['text-align' => 'start', 'text-align-last' => 'auto']), $width, $floats);
        } finally {
            $this->lineAlignment->collectLines($collectLines);
        }
        $groups = $collect($fragment);
        if (!$groups) {
            return null;
        }
        uksort($groups, static fn (string $a, string $b): int => (float) $a <=> (float) $b);
        // The spaces after a forced break the box ends with collapse, and leave no line of their own
        if ($breakAfter = self::endsWithForcedBreak($box)) {
            while (\count($groups) > 1 && '' === trim(implode('', array_map($this->inlineFragmentText(...), $groups[array_key_last($groups)])), " \t\r\n\f")) {
                array_pop($groups);
            }
        }
        // A first word that does not fit after the content before the box moves the whole box to the next line, also when
        // overflow-wrap would break it, which it does only without the break before the box: the line decides whether it
        // can break there, and cuts the box again for the next line when it does
        if ($preceded && (self::extent($groups[array_key_first($groups)])[2] > $lineStart + $lineWidth + 1 / 64 || self::emergencyBroken($groups[array_key_first($groups)]))) {
            $moves = true;
            if ($firstRoom !== self::wrappedLineRoom($width, $indent)) {
                $this->placementMemo->recutDecorated($box, $inputs, $firstRoom);
            }
        }
        $metrics = $this->units->measureText('', $font);
        $ownerBaseline = LineMetrics::textBaseline($font, $metrics);
        $decorationHeight = $metrics->ascent + $metrics->descent + $padding[0] + $padding[2] + $border[0] + $border[2];
        $parts = [];
        $last = array_key_last($groups);
        // A background image of a sliced box is laid out once, over its parts laid end to end
        $strip = null;
        if (!$clone && \count($groups) > 1 && self::hasBackgroundImage($box->style)) {
            $strip = [];
            foreach ($groups as $key => $children) {
                [$x, , $right] = self::extent($children);
                $strip[$key] = $right - $x + ($key === array_key_first($groups) ? $padding[$startIndex] + $border[$startIndex] : 0.0) + ($key === $last ? $padding[$endIndex] + $border[$endIndex] : 0.0);
            }
        }
        $stripOffset = 0.0;
        $forced = \count($groups) > 1 ? self::forcedBreaksBefore($content, $groups) : [];
        foreach ($groups as $key => $children) {
            if (($this->budget->inlineFragments -= 2) < 0) {
                throw new LengthException('Inline fragmentation exceeds the box count limit.');
            }
            $leftSide = $clone || ($rtl ? $key === $last : !$parts);
            $rightSide = $clone || ($rtl ? !$parts : $key === $last);
            $leftEdge = $leftSide ? $padding[3] + $border[3] : 0.0;
            $rightEdge = $rightSide ? $padding[1] + $border[1] : 0.0;
            [$x, $y, $right, $bottom] = $keyed ? $this->marginExtent($children, $width) : self::extent($children);
            // The vertical edges of the parts of decorated boxes in it overflow the line, as its own do
            if ($nested) {
                [$y, $bottom] = [\INF, -\INF];
                foreach ($children as $child) {
                    $decorated = isset($child->style['-renderer-decoration-before']) && $child->children;
                    $y = min($y, $child->bounds->y + ($decorated ? (float) $child->style['-renderer-decoration-before'] : 0.0));
                    $bottom = max($bottom, $child->bounds->y + $child->bounds->height - ($decorated ? (float) $child->style['-renderer-decoration-after'] : 0.0));
                }
            }
            $baseline = (float) $key;
            $top = $baseline - $metrics->ascent - $padding[0] - $border[0];
            $before = min($y, $baseline - $ownerBaseline) - $top;
            $after = $top + $decorationHeight - max($bottom, $baseline + $font->lineHeight - $ownerBaseline);
            $bounds = new Rect($x - $leftEdge, $top, $right - $x + $leftEdge + $rightEdge, $decorationHeight);
            $style = $fragment->style;
            if ($relative) {
                $style['position'] = 'relative';
            }
            // The break the box ends with follows its last part, which holds one line
            unset($style['-renderer-trailing-break'], $style['-renderer-line-crossed']);
            $style['-renderer-decoration-before'] = \sprintf('%.17H', $before);
            $style['-renderer-decoration-after'] = \sprintf('%.17H', $after);
            $style['padding-left'] = $style['border-left-width'] = '0px';
            $style['padding-right'] = $style['border-right-width'] = '0px';
            $style['margin-left'] = $leftSide && $margin[3] > 0 ? \sprintf('%.17Hpx', $margin[3]) : '0px';
            $style['margin-right'] = $rightSide && $margin[1] > 0 ? \sprintf('%.17Hpx', $margin[1]) : '0px';
            if ($leftEdge > 0) {
                $style['padding-left'] = \sprintf('%.17Hpx', $padding[3]);
                $style['border-left-width'] = \sprintf('%.17Hpx', $border[3]);
            }
            if ($rightEdge > 0) {
                $style['padding-right'] = \sprintf('%.17Hpx', $padding[1]);
                $style['border-right-width'] = \sprintf('%.17Hpx', $border[1]);
            }
            if (null !== $strip) {
                $total = array_sum($strip);
                $style['-renderer-background-slice'] = \sprintf('%.17H %.17H %.17H %.17H %.17H %.17H', $rtl ? $total - $stripOffset - $strip[$key] : $stripOffset, $total, $border[3], $border[1], $padding[3], $padding[1]);
                $stripOffset += $strip[$key];
            }
            $prepared = new Fragment($box->node, $bounds, $style, null, $children, null, null, [], null, null, null, null, null, null, null, null, null, null, null, null, null, $fragment->paintOrder);
            $partStyle = array_replace($style, ['-renderer-decorated-continuation' => '1']);
            $text = implode('', array_map($this->inlineFragmentText(...), $children));
            // A soft hyphen the box ends with still lets the line break after its last part
            if ($key === $last && null !== InlineFormatting::softHyphenEnd($box)) {
                $text .= "\u{00AD}";
            }
            $part = new Box($box->node, 'inline', $partStyle, [], $text);
            $this->inlineContinuations ??= new \WeakMap();
            $this->inlineContinuations[$part] = $prepared;
            $this->intrinsicWidths = null;
            if ($clone && (!$closingAttached || $key !== $last)) {
                $this->inlineAdvances ??= new \WeakMap();
                $this->inlineAdvances[$part] = max(0.0, $bounds->width - $padding[$endIndex] - $border[$endIndex]);
            }
            $this->boxOrigins[$part] = $this->boxOrigins[$box] ?? $box;
            if ($parts && !isset($forced[$key])) {
                // A wrap, which neither ends a line for text-align-last nor indents the next
                $parts[] = new Box(null, 'line-break', ['-renderer-wrap' => '1']);
            }
            // A forced break, which does both; each one more leaves an empty line
            for ($break = $parts ? $forced[$key] ?? 0 : 0; $break > 0; --$break) {
                $parts[] = new Box(null, 'line-break', []);
            }
            $parts[] = $part;
        }
        // A box that ends with a forced break ends its last line, which the line around it continues otherwise
        if ($breakAfter) {
            $parts[] = new Box(null, 'line-break', []);
        }

        return $parts;
    }

    /**
     * The forced breaks of the content of a decorated inline box before each of its lines but the first: the <br>
     * elements between the last leaf of the line before and the first leaf of the line, texts or empty boxes, so that a
     * line without text, as one holding only a <wbr>, ends at its own breaks.
     *
     * @param list<Box>                        $content
     * @param array<array-key, list<Fragment>> $groups  The fragments of each line, in order
     *
     * @return array<array-key, positive-int>
     */
    private static function forcedBreaksBefore(array $content, array $groups): array
    {
        // The leaves and breaks of the content in order
        $leaves = new \SplObjectStorage();
        $breaks = [];
        $order = 0;
        $boxes = array_reverse($content);
        while ($boxes) {
            $box = array_pop($boxes);
            ++$order;
            if ('line-break' === $box->display && $box->node instanceof \Dom\Element) {
                // A break placed on a line, alone too, bounds it as a leaf does
                $breaks[] = $order;
                $leaves[$box->node] = [$order, $order];
            } elseif ($box->node instanceof \Dom\Text || null !== $box->node && !$box->children) {
                $leaves[$box->node] = [$leaves[$box->node][0] ?? $order, $order];
            }
            array_push($boxes, ...array_reverse($box->children));
        }
        if (!$breaks) {
            return [];
        }
        $edge = static function (array $fragments, bool $last) use ($leaves): ?array {
            $stack = $last ? $fragments : array_reverse($fragments);
            while ($stack) {
                $fragment = array_pop($stack);
                if ((null !== $fragment->text || !$fragment->children) && null !== $fragment->node && $leaves->offsetExists($fragment->node)) {
                    return $leaves[$fragment->node];
                }
                array_push($stack, ...($last ? $fragment->children : array_reverse($fragment->children)));
            }

            return null;
        };
        $forced = [];
        $previous = null;
        // The lines and the breaks both go in order: one walk counts the breaks between each two lines
        $next = 0;
        $total = \count($breaks);
        foreach ($groups as $key => $fragments) {
            $first = $edge($fragments, false);
            if (null !== $previous && null !== $first) {
                while ($next < $total && $breaks[$next] < $previous[1]) {
                    ++$next;
                }
                $count = 0;
                while ($next < $total && $breaks[$next] < $first[0]) {
                    ++$next;
                    ++$count;
                }
                if ($count > 0) {
                    $forced[$key] = $count;
                }
            }
            $previous = $edge($fragments, true) ?? $previous;
        }

        return $forced;
    }

    private static function hasBackgroundImage(array $style): bool
    {
        return isset($style['background-image']) && 'none' !== strtolower(trim($style['background-image']));
    }

    /**
     * Whether a word of the fragments was broken where it overflowed its line, as overflow-wrap allows.
     *
     * @param list<Fragment> $fragments
     */
    private static function emergencyBroken(array $fragments): bool
    {
        while ($fragments) {
            $fragment = array_pop($fragments);
            if (isset($fragment->style['-renderer-emergency-break'])) {
                return true;
            }
            array_push($fragments, ...$fragment->children);
        }

        return false;
    }

    /**
     * Whether the content of an inline box ends with a <br> or a preserved newline, after the spaces that collapse.
     */
    private static function endsWithForcedBreak(Box $box): bool
    {
        for ($index = \count($box->children) - 1; $index >= 0; --$index) {
            $child = $box->children[$index];
            if ('line-break' === $child->display) {
                return true;
            }
            $whiteSpace = $child->style['white-space'] ?? 'normal';
            $text = $child->text ?? ($child->node instanceof \Dom\Text ? $child->node->textContent : null);
            if (null !== $text && !$child->children) {
                $preservesBreaks = !\in_array($whiteSpace, ['normal', 'nowrap'], true);
                $trimmed = rtrim($text, $preservesBreaks ? ('pre-line' === $whiteSpace ? " \t\f" : '') : " \t\r\n\f");
                if ('' === $trimmed) {
                    continue;
                }

                return $preservesBreaks && str_ends_with($trimmed, "\n");
            }

            return 'inline' === $child->display && self::endsWithForcedBreak($child);
        }

        return false;
    }

    /**
     * Whether an inline box and the boxes in it are plain enough to cut into one part per line: inline boxes without
     * positioning, effects, or margins of their own below it, images and inline blocks, and boxes aligned off the baseline
     * but not with the top or bottom of the line. $nested tells whether one below it has padding or borders, which it then
     * cuts into parts of its own; $keyed whether the lines of the parts are told apart by their keys, as those of images,
     * inline blocks and boxes off the baseline are.
     */
    private static function splitsIntoLineParts(Box $box, bool &$nested, bool &$keyed): bool
    {
        $stack = [$box];
        while ($stack) {
            $part = array_pop($stack);
            if ('line-break' === $part->display && $part !== $box) {
                continue;
            }
            // An image or an inline block in it is laid out on the line of its part, as a text is
            if (
                $part !== $box
                && (\in_array($part->display, ['inline-block', 'inline-flex', 'inline-grid', 'inline-table'], true) || 'inline' === $part->display && (null !== $part->image || null !== $part->replacedContent))
                && null === $part->topLayer
                && null === $part->anchor
                && 'static' === ($part->style['position'] ?? 'static')
                && 'none' === ($part->style['float'] ?? 'none')
                && !\in_array($part->style['vertical-align'] ?? 'baseline', ['top', 'bottom'], true)
            ) {
                $keyed = true;
                continue;
            }
            $align = $part->style['vertical-align'] ?? 'baseline';
            if (
                'inline' !== $part->display
                || null !== $part->image
                || null !== $part->replacedContent
                || null !== $part->topLayer
                || null !== $part->pseudoElement
                || null !== $part->borderImage
                || null !== $part->anchor
                || !\in_array($part->style['position'] ?? 'static', $part === $box ? ['static', 'relative'] : ['static'], true)
                || 'none' !== ($part->style['float'] ?? 'none')
                || 'none' !== ($part->style['transform'] ?? 'none')
                || 'none' !== ($part->style['filter'] ?? 'none')
                || '1' !== ($part->style['opacity'] ?? '1')
                || 'none' !== ($part->style['box-shadow'] ?? 'none')
                || 'none' !== ($part->style['text-shadow'] ?? 'none')
                || 'none' !== ($part->style['clip-path'] ?? 'none')
                || 'none' !== ($part->style['mask-image'] ?? 'none')
                || 'none' !== ($part->style['contain'] ?? 'none')
                || 'normal' !== ($part->style['container-type'] ?? 'normal')
                || !\in_array(
                    $part->style['white-space'] ?? 'normal',
                    ['normal', 'nowrap', 'pre-line', 'pre', 'pre-wrap', 'break-spaces'],
                    true,
                )
                // The line around the parts aligns them, not the boxes in them aligned with its top or bottom
                || 'baseline' !== $align && ($part === $box || \in_array($align, ['top', 'bottom'], true))
                || isset($part->style['initial-letter'])
                || isset($part->style['-renderer-first-line-root'])
            ) {
                return false;
            }
            $keyed = $keyed || 'baseline' !== $align;
            // An inline box with padding or borders at its sides is cut into parts of its own, which margins keep apart
            if ($part !== $box) {
                // A background image is cut into parts like the sides of the box
                $edges = $sides = self::hasBackgroundImage($part->style);
                foreach ($part->style as $property => $value) {
                    if (preg_match('/^(?:padding|margin|border)(?:-|$)/', $property) && !\in_array($value, ['0', '0px', 'none', 'hidden', 'currentcolor', 'currentColor'], true)) {
                        $edges = true;
                        $sides = $sides || preg_match('/^(?:padding|border)-(?:left|right)(?:-|$)/', $property);
                        if (str_starts_with($property, 'margin')) {
                            return false;
                        }
                    }
                }
                if ($edges && (!$sides || !$part->children || 'horizontal-tb' !== ($part->style['writing-mode'] ?? 'horizontal-tb') || 'clone' === strtolower($part->style['box-decoration-break'] ?? $part->style['-webkit-box-decoration-break'] ?? 'slice'))) {
                    return false;
                }
                $nested = $nested || $edges;
            }
            array_push($stack, ...$part->children);
        }

        return true;
    }

    public function floatShape(array $style, FontStyle $font, Fragment $fragment, Rect $outer, array $margin, array $border, array $padding, float $base, bool $imageBacked): ?FloatShapeGeometry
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
        $grow = max(0.0, $this->units->length($style['shape-margin'] ?? '0', $base, $font, 'shape-margin', false, false) ?? 0.0);

        return FloatShapeGeometry::resolve($shape, $reference, fn (string $value, float $size, bool $vertical): ?float => $this->units->length($value, $size, $font, 'shape-outside', $vertical, false), $grow);
    }

    public function placeInFlow(Box $box, float $x, float $y, float $availableWidth, float $availableHeight, array $inherited, array $floats, float $containingWidth, float $inlineAdvance, bool $indefiniteHeight): array
    {
        $this->viewportChildArmed = $this->viewportFlowArmed;
        $fragment = $this->placeReusing($box, $x, $y, $availableWidth, $availableHeight, $inherited, null, $floats, null, $containingWidth, $inlineAdvance, null, true, $indefiniteHeight);
        $this->viewportChildArmed = false;
        $escapingFloats = $this->escapingFloats[$fragment] ?? null;
        $clearanceMargin = $this->clearanceMargins[$fragment] ?? null;
        unset($this->escapingFloats[$fragment], $this->clearanceMargins[$fragment]);

        return [$fragment, $escapingFloats, $clearanceMargin];
    }

    /**
     * Stops the pass that has no viewport scrollbar when the items of a flex or grid container in the flow of the root reach past the viewport.
     *
     * @param array<string, string> $style
     */
    private function pastViewport(bool $armed, array $style, float $top): ?ViewportGuess
    {
        if (!$armed || !$this->viewportGuess || null === $key = $this->viewportKey) {
            return null;
        }
        if (!self::reachesViewport($style) || !$this->guessesScrollbar($key)) {
            return null;
        }
        $room = $this->viewportPort->y + $this->viewportPort->height - $top;

        return new ViewportGuess(function (float $reached) use ($room, $key): void {
            if ($reached > $room) {
                $this->guessScrollbar($key);
            }
        }, function (bool $armed): void {
            $this->viewportChildArmed = $armed;
        });
    }

    public function guessScrollbar(int $key): never
    {
        $this->scrollbarGuesses[$key] = true;

        throw new ScrollbarGuess($key);
    }

    /**
     * Builds the collaborators on the units of this engine: the state they keep is empty whenever an engine is cloned.
     */
    private function collaborators(): void
    {
        $this->lineBreaker = new LineBreaker($this->units, $this->layoutMetrics, $this->hyphenator, $this->budget);
        $this->paintGeometry = new PaintGeometry($this->units, $this->textMeasurer, $this->layoutMetrics, $this->resources, $this->preferredColorScheme, $this->resolution);
        $this->placementMemo = new PlacementMemo();
        $lineMetrics = new LineMetrics($this->units, $this->layoutMetrics, $this->placementMemo);
        $this->lineAlignment = new LineAlignment($this->units, $lineMetrics, $this->layoutMetrics, $this->textMeasurer, $this->budget, $this->placementMemo);
        $this->blockFlowLayout = new BlockFlowLayout($this->units, $lineMetrics, $this->layoutMetrics, $this->budget, $this->lineAlignment, $this->placementMemo);
        $this->multicolLayout = $this->flexLayout = $this->anchorLayout = $this->gridLayout = $this->tableLayout = null;
    }

    private function multicolLayout(): MulticolLayout
    {
        return $this->multicolLayout ??= new MulticolLayout($this->units, $this->layoutMetrics, $this->preferredColorScheme, $this->placementMemo);
    }

    private function flexLayout(): FlexLayout
    {
        return $this->flexLayout ??= new FlexLayout($this->units, $this->layoutMetrics, $this->placementMemo);
    }

    private function anchorLayout(): AnchorLayout
    {
        return $this->anchorLayout ??= new AnchorLayout($this->layoutMetrics, $this->allowUnitlessLengths);
    }

    private function gridLayout(): GridLayout
    {
        return $this->gridLayout ??= new GridLayout($this->units, $this->layoutMetrics, $this->placementMemo);
    }

    private function tableLayout(): TableLayout
    {
        return $this->tableLayout ??= new TableLayout($this->units, $this->layoutMetrics, $this->preferredColorScheme, $this->budget);
    }

    /** @param list<array{side: string, bounds: Rect, initial-letter?: true, shape?: FloatShapeGeometry, shape-gap?: float, shape-quantize?: \Closure(float): float}> $floats */
    private function placeBox(Box $box, float $x, float $y, float $availableWidth, float $availableHeight, array $inherited, ?float $forcedWidth, array $floats, ?float $forcedHeight, ?float $containingWidth, float $inlineAdvance, ?float $edgePercentageBase, bool $inFlow, bool $indefiniteHeight): Fragment
    {
        // The baseline of an atomic inline in a line, or of a cell, places it: only sized, the stretched items in it would
        // move its baseline. A flex or grid item of an inline display is placed as a block.
        if ($this->placementMemo->isSizing() && ($inFlow && str_starts_with($box->display, 'inline-') || 'table-cell' === $box->display)) {
            return $this->placementMemo->layout(fn (): Fragment => $this->placeBox($box, $x, $y, $availableWidth, $availableHeight, $inherited, $forcedWidth, $floats, $forcedHeight, $containingWidth, $inlineAdvance, $edgePercentageBase, $inFlow, $indefiniteHeight));
        }
        // Only the in-flow children of a block flow placed here can reach the scrollable overflow of the viewport
        $viewportArmed = $this->viewportChildArmed;
        $this->viewportChildArmed = false;
        // The parts of an inline box cut at its lines were laid out with it, and count against the inline fragments
        if (isset($this->inlineContinuations[$box])) {
            $fragment = $this->inlineContinuations[$box];
            // The parts of a decorated box hold their inline margins in px; those of a relatively positioned one move by its
            // offset, against the containing block it is placed in
            $marginLeft = isset($box->style['margin-left']) ? (float) $box->style['margin-left'] : 0.0;
            [$dx, $dy] = [0.0, 0.0];
            if ('relative' === ($fragment->style['position'] ?? 'static')) {
                $style = $fragment->style;
                [$dx, $dy] = $this->relativeOffset($style, $this->units->font($style, $inherited), $containingWidth ?? $availableWidth, $availableHeight);
                $fragment = $fragment->with(style: $style);
            }

            return $this->translate($fragment, $x + $marginLeft + $dx - $fragment->bounds->x, $y + $dy - $fragment->bounds->y);
        }
        if ($box->node instanceof \Dom\Element && --$this->budget->placements < 0) {
            throw new LengthException('Layout exceeded its placement budget.');
        }
        $outerFlowArmed = $this->viewportFlowArmed;
        $this->viewportFlowArmed = false;
        $fieldsetMetrics = $this->fieldsetBoxes[$box] ?? [];
        $forcedHeight ??= $fieldsetMetrics['height'] ?? null;
        [$style, $font, $scrollbarKey] = $this->usedStyle($box, $inherited, $inFlow);
        $lengthWidth = $containingWidth ?? $availableWidth;
        if (($fieldset = $this->isFieldset($box)) || null === $box->replacedContent && \in_array($box->display, ['table', 'inline-table'], true) && array_any($box->children, fn (Box $child): bool => $this->isCaption($child))) {
            // A fieldset whose parent is laid out again at its used height is placed again where it was
            if ($fieldset) {
                $key = 'fieldset '.$x.' '.$y.' '.$availableWidth.' '.$availableHeight.' '.$forcedWidth.' '.$forcedHeight.' '.$lengthWidth.' '.(int) $inFlow;
                $fragment = $this->placementMemo->placement($box, $key, fn (): Fragment => $this->fieldset($box, $style, $x, $y, $availableWidth, $availableHeight, $inherited, $forcedWidth, $forcedHeight, $lengthWidth, $font));
            } else {
                $fragment = $this->captionedTable($box, $style, $x, $y, $availableWidth, $availableHeight, $inherited, $forcedWidth, $forcedHeight, $lengthWidth);
            }
            $this->viewportFlowArmed = $outerFlowArmed;

            return $fragment;
        }
        // A flex or grid item is a formatting root: its margins stay out of its parent's, and it holds its floats
        $item = \in_array($inherited['display'] ?? '', ['flex', 'inline-flex', 'grid', 'inline-grid'], true);
        [$style, $marginInfo, $padding, $borders] = $this->boxEdges($box, $style, $font, $lengthWidth, $edgePercentageBase ?? $lengthWidth, $item, $forcedWidth);
        $margin = $marginInfo['margin'];
        $x += $margin[3];
        $y += $margin[0];
        $boxHorizontal = $padding[1] + $padding[3] + $borders[1] + $borders[3];
        $boxVertical = $padding[0] + $padding[2] + $borders[0] + $borders[2];
        $reserved = $this->scrollbarInsets($scrollbarKey);
        $horizontal = $boxHorizontal + $reserved[1] + $reserved[3];
        $vertical = $boxVertical + $reserved[0] + $reserved[2];
        $paragraphMeasurement = !$box->children && (null !== $box->text || $box->node instanceof \Dom\Text) ? [] : null;
        $offeredWidth = $availableWidth;
        [$width, $specified, $intrinsic, $availableWidth] = $this->usedWidth($box, $style, $font, $forcedWidth, $availableWidth, $availableHeight, $lengthWidth, $inlineAdvance, $paragraphMeasurement, $margin, $horizontal, $boxHorizontal, $fieldsetMetrics);
        $x += $this->blockMarginOffset($box, $style, $font, $inherited, $forcedWidth, $lengthWidth, $availableWidth, $width, $horizontal, $margin);
        if ($reserved[1] + $reserved[3] > max(0.0, $width - $boxHorizontal)) {
            $reserved = self::fittedGutters($reserved, max(0.0, $width - $boxHorizontal));
            $horizontal = $boxHorizontal + $reserved[1] + $reserved[3];
        }
        $innerWidth = max(0.0, $width - $horizontal);
        $innerX = $x + $padding[3] + $borders[3] + $reserved[3];
        $innerY = $y + $padding[0] + $borders[0] + $reserved[0];
        $indent = $this->inlineIndents[$box] ?? (isset($style['text-indent']) ? $this->textIndent($box, $style, $innerWidth, $font, $padding) : null);
        if (\in_array($box->display, ['inline', 'ruby'], true)) {
            $edge = 'rtl' === ($style['direction'] ?? 'ltr') ? 1 : 3;
            $inlineAdvance += $padding[$edge] + $borders[$edge] + $reserved[$edge];
        }
        // A percentage of a containing block of an automatic height behaves as auto, like CSS 2 in standards mode, and
        // so does one of its minimum or maximum height
        if ($indefiniteHeight && !Box::isAbsolutelyPositioned($style)) {
            if (null === $forcedHeight && str_contains($style['height'] ?? '', '%')) {
                $style['height'] = 'auto';
            }
            if (str_contains($style['min-height'] ?? '', '%')) {
                $style['min-height'] = 'auto';
            }
            if (str_contains($style['max-height'] ?? '', '%')) {
                $style['max-height'] = 'none';
            }
        }
        $heightBasis = $forcedHeight ?? $this->units->length($style['height'] ?? 'auto', $availableHeight, $font, 'height', true);
        $usedContentHeight = null === $heightBasis ? null : max(0.0, $heightBasis - (null !== $forcedHeight || LayoutUnits::includesChrome($style, 'height') ? $boxVertical : 0.0) - $reserved[0] - $reserved[2]);
        $ratioHeight = isset($style['aspect-ratio']) && null === $heightBasis && !$fieldsetMetrics ? $this->aspectRatioHeight($box, $style, $font, $inherited, $width, $innerWidth, $availableHeight, $vertical, $boxVertical) : null;
        if (null !== $ratioHeight) {
            $usedContentHeight = max(0.0, $ratioHeight - $vertical);
        }
        $childAvailableHeight = $usedContentHeight ?? $availableHeight;
        $quirkyFill = $this->quirks ? $this->quirkyFill($box, $style, $margin, $availableHeight, null === $heightBasis, $usedContentHeight, $boxVertical) : null;
        $ratioContent = null !== $box->replacedContent?->getIntrinsicSize()->aspectRatio;
        // Content of a natural size without a ratio, like a <video>, sits on the baseline by its bottom margin edge too
        if (null !== $box->image || $ratioContent || $box->replacedContent instanceof BlankContent) {
            $style['-renderer-replaced'] = '1';
        }
        [$children, $contentHeight, $contentLayout, $surfaceBackground, $replacementIndex] = null !== $box->replacedContent || null !== $box->image ? $this->replacedChildren($box, $style, $font, $innerX, $innerY, $innerWidth, $availableHeight, $forcedHeight, $vertical, $boxVertical, $boxHorizontal, $reserved, $ratioContent) : [[], 0.0, null, null, null];
        if (null !== $text = $box->text ?? ($box->node instanceof \Dom\Text ? $box->node->textContent : null)) {
            [$children, $contentHeight, $style] = $this->textChildren($box, $text, $style, $font, $floats, $innerX, $innerY, $innerWidth, $inlineAdvance, $indent, $paragraphMeasurement, $children, $contentHeight);
        }
        if (null !== $box->selection) {
            $children = $this->caretAffinity($children);
        }
        unset($paragraphMeasurement);
        [$boxes, $positioned, $sourcePositions] = $this->childBoxes($box, $style, $font, $inherited, $floats, $specified, $intrinsic, $fieldsetMetrics);
        $activeFloats = $usedClearanceMargin = null;
        $firstMarginSeparated = $centersContent = false;
        if (null !== $contentLayout) {
            // The atomic content leaf participates in ordinary overflow and painting.
        } elseif ('ruby-pair' === $box->display) {
            [$children, $rubyWidth, $contentHeight, $baseline] = $this->rubyPair($boxes, $innerX, $innerY, $style);
            $width = $rubyWidth + $horizontal;
            $style['-renderer-ruby-baseline'] = (string) ($baseline + $padding[0] + $borders[0]);
        } elseif (\in_array($box->display, ['block', 'flow-root', 'list-item'], true) && (isset($style['column-count']) || isset($style['column-width'])) && null !== $columns = $this->multicolLayout()->columnSpecification($style, $innerWidth, $font)) {
            $columnStyle = $style;
            if (null !== $ratioHeight) {
                // Like Chrome, the columns fill the height the aspect ratio gives and overflow into more columns
                $columnStyle['height'] = ($usedContentHeight + $reserved[0] + $reserved[2]).'px';
                $columnStyle['box-sizing'] = 'content-box';
            }
            [$columnChildren, $contentHeight] = $this->multicolLayout()->columns($this, $boxes, $innerX, $innerY, $innerWidth, $availableHeight, $columnStyle, $font, $vertical, $columns, $reserved[0] + $reserved[2]);
            array_push($children, ...$columnChildren);
        } elseif (\in_array($box->display, ['table', 'inline-table'], true)) {
            // Like Chrome, the rows of a table grow to the height it has, or that its aspect ratio gives its border box from
            // its content width
            $tableTarget = null;
            if (null !== $usedContentHeight) {
                $tableTarget = static fn (float $contentWidth): float => $usedContentHeight;
            } elseif ('horizontal-tb' === ($style['writing-mode'] ?? 'horizontal-tb') && null !== $tableRatio = LayoutUnits::aspectRatio($box)) {
                $tableTarget = fn (float $contentWidth): float => max(0.0, $this->units->constrain($contentWidth / $tableRatio, $style, 'height', $availableHeight, $font, $boxVertical) - $vertical);
            }
            // and one whose width its aspect ratio gives spreads its columns over it, as over a width of its own
            $tableBox = $box;
            if (isset($style['aspect-ratio']) && null === $forcedWidth && 'auto' === strtolower(trim($style['width'] ?? 'auto')) && null !== $this->aspectRatioWidth($box, $style, $font, $availableHeight, $containingWidth ?? $availableWidth)) {
                $style['width'] = $width.'px';
                $tableBox = $this->copiedBox($box, $box->with(array_replace($box->style, ['width' => $style['width']])));
            }
            [$tableChildren, $contentHeight, $tableWidth] = $this->tableLayout()->table($this, $tableBox, $innerX, $innerY, $innerWidth, $availableHeight, $style, $font, $tableTarget);
            $placedWidth = $width;
            $width = 'auto' === ($style['width'] ?? 'auto') && null === $forcedWidth ? $tableWidth + $horizontal : max($width, $tableWidth + $horizontal);
            if ($width !== $placedWidth && 0.0 !== $shift = $this->tableMarginOffset($box, $style, $inherited, $margin, $availableWidth, $width) - $this->tableMarginOffset($box, $style, $inherited, $margin, $availableWidth, $placedWidth)) {
                $x += $shift;
                $innerX += $shift;
                $tableChildren = array_map(fn (Fragment $child): Fragment => $this->translate($child, $shift, 0.0), $tableChildren);
            }
            array_push($children, ...$tableChildren);
        } elseif (\in_array($box->display, ['flex', 'inline-flex'], true)) {
            $flex = fn (?float $usedContentHeight, ?ViewportGuess $pastViewport): array => $this->flexLayout()->flex($this, $box, $boxes, $innerX, $innerY, $innerWidth, $usedContentHeight ?? $availableHeight, $style, $font, $vertical, $reserved[0] + $reserved[2], $usedContentHeight, $positioned, $pastViewport);
            [$flexChildren, $contentHeight] = (str_starts_with($style['flex-direction'] ?? 'row', 'column') ? $this->ratioContentLayout($flex, $style, $ratioHeight, $usedContentHeight) : null) ?? $flex($usedContentHeight, $this->pastViewport($viewportArmed, $style, $innerY));
            array_push($children, ...$flexChildren);
        } elseif (\in_array($box->display, ['grid', 'inline-grid'], true)) {
            $autoGridWidth = null === $forcedWidth && 0.0 === $horizontal && self::autoGridWidth($box, $style, $inherited);
            $grid = fn (?float $usedContentHeight, ?ViewportGuess $pastViewport): array => $this->gridLayout()->grid($this, $box, $boxes, $innerX, $innerY, $innerWidth, $usedContentHeight ?? $availableHeight, $style, $font, $vertical, $reserved[0] + $reserved[2], $usedContentHeight, $positioned, $autoGridWidth, $pastViewport);
            [$gridChildren, $contentHeight, $gridWidth] = $this->ratioContentLayout($grid, $style, $ratioHeight, $usedContentHeight) ?? $grid($usedContentHeight, $this->pastViewport($viewportArmed, $style, $innerY));
            array_push($children, ...$gridChildren);
            if (null !== $gridWidth) {
                $width = $gridWidth + $horizontal;
                $innerWidth = $gridWidth;
            }
        } else {
            $flow = new BlockFlowState($style, $children, $contentHeight, $floats, $positioned, $innerX, $innerY, $innerWidth, $box, $font, $indent, $marginInfo, $box === $this->rootBox, $y);
            $flow->holdsFloats = $item;
            $flow->quirkyContainer = $flow->quirkyStart = $this->quirkyContainer($box);
            if ($this->textMeasurer instanceof RunContextTextMeasurerInterface) {
                $flow->kerning = $this->lineKerning();
            }
            $this->viewportFlowArmed = $viewportArmed && $this->viewportGuess && self::reachesViewport($style);
            $this->blockFlow($flow, $boxes, $availableHeight, $childAvailableHeight, $usedContentHeight, $forcedHeight, $scrollbarKey, $padding, $inlineAdvance, $lengthWidth, $sourcePositions);
            [$style, $children, $contentHeight, $positioned, $activeFloats, $firstMarginSeparated, $usedClearanceMargin] = [$flow->style, $flow->children, $flow->contentHeight, $flow->positioned, $flow->activeFloats, $flow->firstMarginSeparated, $flow->usedClearanceMargin];
            $centersContent = self::centersContent($box);
        }
        $this->viewportFlowArmed = $outerFlowArmed;
        if ($marginInfo['through'] && !$firstMarginSeparated) {
            $contentHeight = 0.0;
        }
        // An inline box holding only absolutely positioned boxes, a part of its own of a box that holds them, is empty too
        if ($inFlow && 'inline' === $box->display && array_all($children, static fn (Fragment $child): bool => null !== $child->topLayer || Box::isAbsolutelyPositioned($child->style)) && null === $box->text && null === $box->image && null === $box->replacedContent && '1' !== ($style['-renderer-atomic-inline'] ?? null) && 'none' === ($style['float'] ?? 'none') && !Box::isAbsolutelyPositioned($style)) {
            $contentHeight = $this->emptyInlineHeight($style, $font, $padding[0] + $borders[0], $vertical);
        } elseif ($inFlow && 'inline' === $box->display && $children && null === $box->image && null === $box->replacedContent && '1' !== ($style['-renderer-atomic-inline'] ?? null)) {
            // Like Chrome, the client rects of an inline box span the ascent and descent of its font, not its line height
            $metrics = $this->units->measureText('', $font);
            // Its top moves as that of a text of its font does on the grid of the layout metrics
            $hitTop = LineMetrics::textBaseline($font, $metrics) - $metrics->ascent;
            $style['-renderer-content-area'] = \sprintf('%.17H %.17H %.17H', $metrics->ascent, $metrics->descent, $this->units->textHitTop($hitTop, $font) - $hitTop);
            $style = $this->units->shared($style);
        }
        if (isset($style['interpolate-size']) || isset($style['-renderer-intrinsic-height'])) {
            $style = $this->intrinsicHeightStyle($box, $style, $font, $lengthWidth, $padding[2] + $borders[2], $contentHeight);
        }
        if (isset($style['-renderer-list-box-rows'])) {
            // A list box shows as many rows as its size, of its tallest item, and scrolls through the others
            $shownHeight = $this->listBoxHeight($style, $font, $children);
            $height = $this->usedHeight($box, $style, $font, $shownHeight, $forcedHeight, $availableHeight, $ratioHeight, $vertical, $boxVertical, $fieldsetMetrics, null === $contentLayout);
        } else {
            $height = $this->usedHeight($box, $style, $font, $contentHeight, $forcedHeight, $availableHeight, $ratioHeight, $vertical, $boxVertical, $fieldsetMetrics, null === $contentLayout);
        }
        if (null !== $quirkyFill) {
            // The margins that the clearance the layout gave a child keeps out of the bottom margin of the box no longer shorten it
            if (null !== $usedClearanceMargin) {
                $quirkyFill += $margin[2] - $usedClearanceMargin->value();
            }
            $height = max($height, $quirkyFill);
        }
        if (null !== $replacementIndex) {
            $children[$replacementIndex] = $this->fittedReplacement($box, $style, $font, new Rect($innerX, $innerY, $innerWidth, max(0.0, $height - $vertical)), $availableWidth, $availableHeight, $surfaceBackground);
        }
        // Like Chrome, an inline box that takes all the room it is offered is as wide as its lines, which pass the width
        // they wrap at by a piece that cannot break, on their end side; so is one whose words, measured apart, pass the
        // width they take in one shaped run, which the line around it gives them again: by more than the layout unit that
        // rounds them unless it is of another direction than its line
        if ($inFlow && 'inline' === $box->display && ($availableWidth >= $offeredWidth || $this->textMeasurer instanceof RunContextTextMeasurerInterface) && null === $forcedWidth && null === $box->image && null === $box->replacedContent && '1' !== ($style['-renderer-atomic-inline'] ?? null) && 'auto' === ($style['width'] ?? 'auto')) {
            if ('rtl' !== ($style['-renderer-line-direction'] ?? $style['direction'] ?? 'ltr')) {
                $overflow = self::inlineOverflow($children, $innerX + $innerWidth);
                if ($availableWidth >= $offeredWidth || isset($style['-renderer-line-direction']) || LayoutUnits::overflowsLine($overflow, 0.0)) {
                    $width += $overflow;
                }
            } elseif (($availableWidth >= $offeredWidth || isset($style['-renderer-line-direction'])) && 0.0 !== $overflow = self::inlineOverflow($children, $innerX, true)) {
                // Right to left, they pass its left edge: the line around the box aligns it again, its content starting
                // where the box does
                $children = array_map(fn (Fragment $fragment): Fragment => $this->translate($fragment, $overflow, 0.0), $children);
                $width += $overflow;
            }
        }
        if ($positioned) {
            array_push($children, ...$this->positionedPlaceholders($positioned, $style, $innerX, $innerY, \in_array($box->display, ['flex', 'inline-flex'], true) ? [$innerWidth, max(0.0, $height - $vertical)] : null));
        }
        // The label of an input keeps its line when it is empty; static positions move with the content around them
        // Like Chrome, a single-line field also centers its line when it is shorter than it, which raises the line
        $field = $box->node instanceof \Dom\Element && 'input' === $box->node->localName && !self::isButton($box);
        $centeredOffset = $centersContent ? ($field ? $height - $vertical - max($contentHeight, $font->lineHeight) : max(0.0, $height - $vertical - ($box->node instanceof \Dom\Element && 'input' === $box->node->localName ? max($contentHeight, $font->lineHeight) : $contentHeight))) / 2 : 0.0;
        $children = $this->lowered($children, $this->rounded($centeredOffset));
        if ('relative' === ($style['position'] ?? 'static')) {
            [$dx, $dy] = $this->relativeOffset($style, $font, $lengthWidth, $availableHeight);
            $x += $dx;
            $y += $dy;
            $children = array_map(fn (Fragment $fragment): Fragment => $this->translate($fragment, $dx, $dy), $children);
        }
        if ($box->node instanceof \Dom\Element && 'marquee' === $box->node->localName && Namespaces::HTML === $box->node->namespaceURI && null === $box->pseudoElement && $children) {
            $children = $this->marqueeChildren($box, $box->node, $style, $font, $children, $y + $borders[0] + $padding[0], $innerWidth, max(0.0, $height - $vertical));
        }

        $bounds = new Rect($x, $y, $width, $height);
        $scroll = null !== $scrollbarKey || \in_array(ComputedValues::overflowAxis($style, false), ['auto', 'scroll', 'hidden'], true) || \in_array(ComputedValues::overflowAxis($style, true), ['auto', 'scroll', 'hidden'], true) ? $this->scrollGeometry($scrollbarKey, $bounds, $borders, $padding, $reserved, $contentHeight) : null;

        $fragment = new Fragment($box->node, $bounds, $style, null, $children, null, null, [], null, $box->pseudoElement, $box->topLayer, $scroll, null === $box->borderImage ? null : new BorderImageSource($box->borderImage), $box->anchor, null, $surfaceBackground, null, null, null, null, null, $this->paintOrdinals[$this->boxOrigins[$box] ?? $box] ?? null);
        $this->recordPlacement($fragment, $box, $style, $font, $innerWidth, $usedClearanceMargin, $centeredOffset, null === $activeFloats || $item ? [] : \array_slice($activeFloats, \count($floats)));

        return $fragment;
    }

    /**
     * Like browsers in quirks mode, the root of an automatic height fills the viewport inside its scrollbars and its body of an automatic height
     * fills the content box of the root, both by their border boxes inside their collapsed margins.
     *
     * @param array<string, string>             $style
     * @param array{float, float, float, float} $margin
     *
     * @return float|null The border-box height the box fills at least
     */
    private function quirkyFill(Box $box, array $style, array $margin, float $availableHeight, bool $autoHeight, ?float $usedContentHeight, float $boxVertical): ?float
    {
        $root = $box === $this->rootBox;
        if (null !== $box->pseudoElement || !$box->node instanceof \Dom\Element || 'none' !== ($style['float'] ?? 'none') || Box::isAbsolutelyPositioned($style) || str_starts_with($box->display, 'inline')
            || !$root && (null === $this->quirkyRoom || null === ($parent = $box->node->parentElement) || $parent !== $this->rootBox->node || 'block' !== $this->rootBox->display || $box->node !== ComputedValues::viewportBody($parent))) {
            return null;
        }
        $fill = $autoHeight ? max(0.0, ($root ? $availableHeight : $this->quirkyRoom) - $margin[0] - $margin[2]) : null;
        if ($root) {
            // The body fills the content box of the root, which its own height gives it when it has one
            $this->quirkyRoom = $usedContentHeight ?? max(0.0, $fill - $boxVertical);
        }

        return $fill;
    }

    /**
     * Resolves the margins, paddings and borders of a box, first collapsing the borders of a table that collapses them,
     * and keeps the used paddings and border widths in its style.
     *
     * @param array<string, string> $style
     *
     * @return array{array<string, string>, array<string, mixed>, array{float, float, float, float}, array{float, float, float, float}}
     */
    private function boxEdges(Box $box, array $style, FontStyle $font, float $lengthWidth, float $edgeBase, bool $item, ?float $forcedWidth): array
    {
        if (\in_array($box->display, ['table', 'inline-table'], true) && 'collapse' === ($style['border-collapse'] ?? 'separate')) {
            $this->tableLayout()->collapsedTable($this, $box, $style, $lengthWidth, $font);
        }
        if (null !== $collapsedBorders = $this->tableLayout?->collapsedBorders($this->boxOrigins[$box] ?? $box)) {
            $style['-renderer-collapsed-border'] = '1';
        }
        $marginInfo = $this->collapsedMargins($box, $edgeBase, $font, 0, $item, $forcedWidth);
        $padding = $this->padding($box, $style, $edgeBase, $font);
        $borders = $collapsedBorders ?? $this->units->borders($style, $lengthWidth, $font);

        return [$this->units->shared(self::usedEdges($style, $borders, $padding)), $marginInfo, $padding, $borders];
    }

    /**
     * Keeps the content height of a box that interpolates to its intrinsic size, when its bottom margin cannot collapse
     * through its content, or drops the one its style carries.
     *
     * @param array<string, string> $style
     *
     * @return array<string, string>
     */
    private function intrinsicHeightStyle(Box $box, array $style, FontStyle $font, float $lengthWidth, float $bottomEdge, float $contentHeight): array
    {
        // Unsetting a missing key would still copy a shared style
        if (isset($style['-renderer-intrinsic-height'])) {
            unset($style['-renderer-intrinsic-height']);
        }
        if ('allow-keywords' === ($style['interpolate-size'] ?? '') && ($bottomEdge > 0.0 || $this->marginFormattingRoot($box, $style, $font, $lengthWidth))) {
            $style['-renderer-intrinsic-height'] = \sprintf('%.17H', $contentHeight);
        }

        return $style;
    }

    /**
     * Records what the layout of the parent of a placed box reads from it later: the margin its clearance used, how far
     * its content was centered, and the floats it lets out.
     *
     * @param array<string, string>                                                                                                                                        $style
     * @param array<int, array{side: string, bounds: Rect, initial-letter?: true, shape?: FloatShapeGeometry, shape-gap?: float, shape-quantize?: \Closure(float): float}> $addedFloats
     */
    private function recordPlacement(Fragment $fragment, Box $box, array $style, FontStyle $font, float $innerWidth, ?MarginStrut $usedClearanceMargin, float $centeredOffset, array $addedFloats): void
    {
        if (null !== $usedClearanceMargin) {
            $this->clearanceMargins[$fragment] = $usedClearanceMargin;
        }
        if (0.0 !== $centeredOffset) {
            $this->centeredOffsets[$fragment] = $centeredOffset;
        }
        if ($addedFloats) {
            $this->recordEscapingFloats($fragment, $box, $style, $font, $innerWidth, $addedFloats);
        }
    }

    /**
     * @param array<string, string>                                                                                                                                  $style
     * @param list<array{side: string, bounds: Rect, initial-letter?: true, shape?: FloatShapeGeometry, shape-gap?: float, shape-quantize?: \Closure(float): float}> $floats
     * @param list<Fragment>                                                                                                                                         $children
     *
     * @return array{list<Fragment>, float, array<string, string>}
     */
    private function textChildren(Box $box, string $text, array $style, FontStyle $font, array $floats, float $innerX, float $innerY, float $innerWidth, float $inlineAdvance, ?array $indent, ?array $paragraphMeasurement, array $children, float $contentHeight): array
    {
        if (null !== $initialGlyph = $this->initialLetters[$box] ?? null) {
            $children[] = $this->initialLetterFragment($box, $text, $style, $initialGlyph, $innerX, $innerY);

            return [$children, $initialGlyph['ink']->height, $style];
        }
        $textFont = isset($style['-renderer-paragraph-direction']) && !isset($style['-renderer-paragraph-isolate']) ? LineBreaker::paragraphFont($font, $style['-renderer-paragraph-direction']) : $font;
        $paragraphDirections = 'plaintext' === ($style['unicode-bidi'] ?? 'normal') ? [] : null;
        $text = LineBreaker::preparedWhitespace($text, $box->style);
        $emphasisMark = isset($style['text-emphasis-style']) ? TextEmphasis::mark($style['text-emphasis-style']) : null;
        [$emphasisHeight, $emphasisExtra, $emphasisLeading] = null === $emphasisMark ? [0.0, 0.0, 0.0] : $this->emphasisGeometry($font, $emphasisMark);
        $lineExtent = $font->lineHeight + $emphasisExtra;
        $lineWidth = static fn (int $index): float => FlowGeometry::interval($floats, $innerX, $innerY + $index * $lineExtent, $innerWidth, $lineExtent, true)[1];
        $prepared = $this->lineBreaker->hyphenate(LineBreaker::preparedWhitespace($text, $style), $box, $style);
        if ('1' === ($style['-renderer-collapse-leading-space'] ?? null)) {
            $prepared = ltrim($prepared, 'pre-line' === ($style['white-space'] ?? 'normal') ? " \t\r\f" : " \t\r\n\f");
        }
        $tabs = \in_array($style['white-space'] ?? 'normal', ['pre', 'pre-wrap', 'break-spaces'], true) && str_contains($prepared, "\t") ? $this->lineBreaker->tabSize($style, $font) : null;
        $shadowRun = isset($style['text-shadow']) && 'none' !== strtolower(trim($style['text-shadow']));
        $hasRun =
            isset($this->sourceRuns[$box])
            || null !== $tabs
            || $shadowRun
            || null !== $box->selection
            || null === $box->pseudoElement
                && $box->node instanceof \Dom\Element
                && (
                    'textarea' === $box->node->localName
                    || 'input' === $box->node->localName
                        && !\in_array(
                            strtolower($box->node->getAttribute('type') ?? 'text'),
                            ['checkbox', 'radio', 'range', 'color', 'file', 'hidden', 'button', 'submit', 'reset', 'image'],
                            true,
                        )
                );
        $sourceLines = $hasRun && ($prepared !== $text || str_contains($text, "\u{00AD}")) ? [] : null;
        $lineIndents = null;
        $lines = $this->lineBreaker->lines(
            $prepared,
            $innerWidth,
            $textFont,
            $style['white-space'] ?? 'normal',
            $this->budget->inlineFragments,
            $lineWidth,
            $style['word-break'] ?? 'normal',
            LineBreaker::hyphenCharacter($style),
            $sourceLines,
            \in_array($style['overflow-wrap'] ?? '', ['anywhere', 'break-word'], true),
            $paragraphMeasurement,
            $tabs,
            $inlineAdvance,
            $paragraphDirections,
            $indent,
            $lineIndents,
            $style['line-break'] ?? 'auto',
        );
        $sourceGraphemes = null;
        $mappedCursor = 0;
        $sourceByte = $sourceOffset = 0;
        foreach ($lines as $lineIndex => $line) {
            $lineFont = isset($paragraphDirections[$lineIndex]) ? LineBreaker::paragraphFont($textFont, $paragraphDirections[$lineIndex][0]) : $textFont;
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
            $metrics = $tabLine['metrics'] ?? $this->units->measureText($line, $lineFont);
            if ($shadowRun && null !== $run && null !== $metrics->caretPositions) {
                $run = new TextRun($run->start, $run->end, $run->selection, $run->sourceOffsets, $metrics->caretPositions);
            }

            $lineStyle = $this->textLineStyle($style, $lineFont, $metrics, $lineIndex, null !== $paragraphDirections);
            // A soft hyphen ending the text, or before the collapsible spaces it ends with, shows a hyphen when the line breaks
            // after it, which the line decides: not a line left empty after a hyphen that broke the text there
            if ($lineIndex === \count($lines) - 1 && (0 === $lineIndex || '' !== $line) && str_ends_with(\in_array($style['white-space'] ?? 'normal', ['normal', 'pre-line'], true) ? rtrim($prepared, ' ') : $prepared, "\u{00AD}") && null === $tabLine && !\in_array($style['white-space'] ?? 'normal', ['nowrap', 'pre'], true)) {
                $lineStyle = $this->units->shared($lineStyle + ['-renderer-soft-hyphen' => '1']);
            }
            [$lineX, $lineRoom] = FlowGeometry::interval($floats, $innerX, $innerY + $contentHeight, $innerWidth, $lineFont->lineHeight, true);
            // The lines of a text whose direction its block container does not share align by that of the container
            $lineDirection = null === $paragraphDirections ? $style['-renderer-line-direction'] ?? $lineFont->direction : $lineFont->direction;
            if (null !== $lineIndents) {
                [$lineX, $lineRoom] = FlowGeometry::indentInterval($lineX, $lineRoom, $lineIndents[$lineIndex], $lineDirection);
            }
            $alignment = $style['text-align'] ?? 'start';
            if ($lineIndex === \count($lines) - 1 || ($paragraphDirections[$lineIndex][1] ?? false)) {
                $alignment = $style['text-align-last'] ?? ('justify' === $alignment ? 'start' : $alignment);
            }
            $mode = $style['text-justify'] ?? 'auto';
            if ('justify' === $alignment && 'none' === $mode) {
                $alignment = 'start';
            }
            $lineX += InlineAlignment::offset($lineRoom, $metrics->width, $alignment, $lineDirection);
            $interCharacter = 'inter-character' === $mode || 'auto' === $mode && !str_contains(trim($line), ' ') && LineBreaks::isIdeographic($line);
            $words = 'justify' === $alignment && 'none' !== $mode ? $this->justificationWords($line, $lineFont, $interCharacter) : [];
            $lineStart = \count($children);
            if (null !== $tabLine) {
                array_push($children, ...$this->tabFragments($tabLine, $box, $lineX, $innerY + $contentHeight, $lineStyle, $lineFont, $run));
            } elseif (\count($words) > 1 && $lineRoom > $metrics->width) {
                array_push($children, ...$this->justifiedWordFragments($box, $line, $words, $lineFont, $lineX, $innerY + $contentHeight, $lineRoom, $lineStyle, $run));
            } else {
                $children[] = new Fragment($box->node, new Rect($lineX, $innerY + $contentHeight, $metrics->width, $lineFont->lineHeight), $lineStyle, $line, [], null, null, [], $run, $box->pseudoElement);
            }
            if (null !== $emphasisMark && $emphasisHeight > 0) {
                $parts = array_splice($children, $lineStart);
                array_push($children, ...$this->emphasizeLine($parts, $lineFont, $style, $emphasisMark, $emphasisHeight, $emphasisExtra, $emphasisLeading));
            }
            $contentHeight += $lineFont->lineHeight + $emphasisExtra;
        }
        if (isset($style['-renderer-line-context']) && \count($lines) > 1) {
            $style['-renderer-line-context'] = '1';
            $style['-renderer-line-crossed'] = '1';
        }

        return [$children, $contentHeight, $style];
    }

    /**
     * @param array{float, float, float, float} $reserved
     *
     * @return array{float, float, float, float} The scrollbar gutters with the inline ones scaled down to fit the room
     */
    private static function fittedGutters(array $reserved, float $room): array
    {
        $ratio = $room / ($reserved[1] + $reserved[3]);
        $reserved[1] *= $ratio;
        $reserved[3] *= $ratio;

        return $reserved;
    }

    /**
     * How far the in-flow content of an inline box passes the right of its content box, or its left.
     *
     * @param list<Fragment> $children
     */
    private static function inlineOverflow(array $children, float $end, bool $left = false): float
    {
        $overflow = 0.0;
        foreach ($children as $child) {
            if ('none' === ($child->style['float'] ?? 'none') && !Box::isAbsolutelyPositioned($child->style)) {
                // Where the line put it: a relatively positioned child moved away from there; an atomic one with its
                // margin, like Chrome
                $x = $child->bounds->x - InlineFormatting::relativeX($child);
                $margin = InlineFormatting::atomicInline($child) && str_ends_with($value = $child->style[$left ? 'margin-left' : 'margin-right'] ?? '0', 'px') ? max(0.0, (float) $value) : 0.0;
                $overflow = max($overflow, $left ? $end - $x + $margin : $x + $child->bounds->width + $margin - $end);
            }
        }

        return LayoutUnits::overflows($overflow, 0.0) ? $overflow : 0.0;
    }

    /**
     * @param array<string, string> $style
     * @param array<string, string> $inherited
     *
     * @return array{list<Box>, list<Box>, bool} The children laid out in flow, the positioned ones, and whether positioned children keep their place in flow
     */
    private function childBoxes(Box $box, array $style, FontStyle $font, array $inherited, array $floats, ?float $specified, ?float $intrinsic, array $fieldsetMetrics): array
    {
        $visible = null !== $box->replacedContent ? [] : array_values(array_filter('plaintext' === ($style['unicode-bidi'] ?? 'normal') ? $this->plaintextChildren($box) : $box->children, static fn (Box $child): bool => 'none' !== $child->display));
        $readingFlow = $style['reading-flow'] ?? 'normal';
        if ('source-order' === $readingFlow && (!\in_array($box->display, ['inline', 'ruby'], true) || \in_array($inherited['display'] ?? '', ['flex', 'inline-flex', 'grid', 'inline-grid'], true))) {
            $this->recordReadingFlow($box, $visible);
        }
        $positioned = array_values(array_filter($visible, static fn (Box $child): bool => null !== $child->topLayer || Box::isAbsolutelyPositioned($child->style)));
        $boxes = array_values(array_filter($visible, static fn (Box $child): bool => null === $child->topLayer && !Box::isAbsolutelyPositioned($child->style)));
        $sourcePositions = $positioned && $this->sourcePositioned($box, $style, $font, $visible, $floats, $specified, $intrinsic, $fieldsetMetrics);
        if ($sourcePositions) {
            $boxes = $visible;
        }
        if (!InlineFormatting::inlineBox($box)) {
            $boxes = InlineFormatting::collapseWhitespace($boxes, $this->copiedBox(...), $style['white-space'] ?? 'normal');
        }

        return [$boxes, $positioned, $sourcePositions];
    }

    /**
     * @param array<string, string> $style
     *
     * @return array{float, float} How far a relatively positioned box moves, also kept vertically in its style
     */
    private function relativeOffset(array &$style, FontStyle $font, float $availableWidth, float $availableHeight): array
    {
        $dx = $this->units->length($style['left'] ?? 'auto', $availableWidth, $font, 'left') ?? -($this->units->length($style['right'] ?? '0', $availableWidth, $font, 'right') ?? 0.0);
        $dy = $this->units->length($style['top'] ?? 'auto', $availableHeight, $font, 'top', true) ?? -($this->units->length($style['bottom'] ?? '0', $availableHeight, $font, 'bottom', true) ?? 0.0);
        $style['-renderer-relative-y'] = (string) $dy;
        if (0.0 !== $dx) {
            // and horizontally when it moves: the alignment and the bidirectional reordering of its line work from where
            // the line put it
            $style['-renderer-relative-x'] = (string) $dx;
        }

        return [$dx, $dy];
    }

    /**
     * @param list<Box>                         $boxes
     * @param array{float, float, float, float} $padding
     */
    private function blockFlow(BlockFlowState $flow, array $boxes, float $availableHeight, float $childAvailableHeight, ?float $usedContentHeight, ?float $forcedHeight, ?int $scrollbarKey, array $padding, float $inlineAdvance, float $lengthWidth, bool $sourcePositions): void
    {
        $flowBoxes = null === $flow->indent ? $this->preservedChildren($boxes) : $this->indentBoxes($boxes);
        $guessHeight = $this->scrollbarGuessHeight($flowBoxes, $flow->style, $scrollbarKey, $usedContentHeight, $forcedHeight, $padding);
        $guessPadding = $padding[2];
        if (null === $guessHeight && $this->viewportFlowArmed && $this->guessesScrollbar($this->viewportKey)) {
            // A child placed past the bottom of the viewport is in its scrollable overflow, whatever comes after it
            $guessHeight = $this->viewportPort->y + $this->viewportPort->height - $flow->innerY;
            $scrollbarKey = $this->viewportKey;
            $guessPadding = 0.0;
        }
        $this->blockFlowLayout->layout($this, $flow, $flowBoxes, $availableHeight, $childAvailableHeight, $usedContentHeight, $guessHeight, $scrollbarKey, $guessPadding, $inlineAdvance, $lengthWidth, $sourcePositions);
    }

    /**
     * @param array<string, string>             $style
     * @param array{float, float, float, float} $margin
     *
     * @return array{float, ?float, ?float, float} The border-box width, the specified and intrinsic widths it comes from, and the available width left for shrink-to-fit boxes
     */
    private function usedWidth(Box $box, array $style, FontStyle $font, ?float $forcedWidth, float $availableWidth, float $availableHeight, float $lengthWidth, float $inlineAdvance, ?array &$paragraphMeasurement, array $margin, float $horizontal, float $boxHorizontal, array $fieldsetMetrics): array
    {
        $naturalWidth = null;
        if (null !== $box->replacedContent && 'auto' === strtolower(trim($style['width'] ?? 'auto')) && null === $forcedWidth) {
            $naturalWidth = null !== $box->replacedContent->getIntrinsicSize()->aspectRatio ? $this->imageIntrinsicWidth($box, $font, $box->replacedContent, $availableWidth, $availableHeight) : $box->replacedContent->getIntrinsicSize()->preferredWidth;
        } elseif (null !== $box->image && isset($style['-renderer-ratio-only']) && 'auto' === strtolower(trim($style['width'] ?? 'auto')) && 'auto' === strtolower(trim($style['height'] ?? 'auto')) && null === $forcedWidth) {
            // Without a natural width, an image of an aspect ratio alone is as wide as its containing block, like a block
            $naturalWidth = max(0.0, $lengthWidth - $margin[1] - $margin[3] - (LayoutUnits::includesChrome($style, 'width') ? 0.0 : $boxHorizontal));
        } elseif (null !== $box->image && 'auto' === strtolower(trim($style['width'] ?? 'auto')) && null === $forcedWidth) {
            $naturalWidth = $this->imageIntrinsicWidth($box, $font, $box->image, $availableWidth, $availableHeight) + ('border-box' === ($style['box-sizing'] ?? '') ? $boxHorizontal : 0.0);
        } elseif (\in_array($box->display, ['inline', 'inline-block', 'inline-flex', 'inline-grid', 'inline-table', 'ruby', 'ruby-pair'], true) && 'auto' === strtolower(trim($style['width'] ?? 'auto')) && null === $forcedWidth) {
            $availableWidth = $this->shrinkToFitWidth($box, $style, $font, $paragraphMeasurement, $inlineAdvance, $lengthWidth, $availableWidth, $horizontal, $margin);
        }
        $keyword = $style['width'] ?? 'auto';
        if ('auto' === strtolower(trim($keyword)) && self::fitsAsBlock($box, $style) && \in_array($box->display, ['block', 'flow-root', 'list-item', 'flex', 'grid'], true)) {
            // A form control fits its content, even as a block
            $keyword = 'fit-content';
        }
        $intrinsic = null === $forcedWidth ? $this->intrinsicKeywordWidth($box, $font, $keyword, max(0.0, $availableWidth - $margin[1] - $margin[3] - $horizontal), $lengthWidth, $horizontal) : null;
        if (null !== $intrinsic) {
            $intrinsic = $this->layoutMetrics?->constrainLength($intrinsic + $horizontal, 'width', false) ?? $intrinsic + $horizontal;
        }
        $specified = $forcedWidth ?? $naturalWidth ?? $intrinsic ?? $this->units->length($style['width'] ?? 'auto', $lengthWidth, $font, 'width') ?? $this->aspectRatioWidth($box, $style, $font, $availableHeight, $lengthWidth);
        $naturalReplacedWidth = null !== $box->replacedContent && null !== $naturalWidth;
        $includesChrome = null !== $forcedWidth || null !== $intrinsic || LayoutUnits::includesChrome($style, 'width') && !$naturalReplacedWidth;
        $width = null === $specified ? max(0.0, $availableWidth - $margin[1] - $margin[3]) : max(0.0, $specified + ($includesChrome ? 0.0 : $boxHorizontal));
        $width = $this->units->constrain($width, $fieldsetMetrics['style'] ?? $style, 'width', $lengthWidth, $font, $fieldsetMetrics['horizontal'] ?? $boxHorizontal);

        return [max($width, $fieldsetMetrics['minimumOuterWidth'] ?? 0.0), $specified, $intrinsic, $availableWidth];
    }

    /**
     * How far the margins of an in-flow block move it: margin box metrics, then auto margins and right-to-left containers.
     *
     * @param array<string, string> $style
     * @param array<string, string> $inherited
     */
    private function blockMarginOffset(Box $box, array $style, FontStyle $font, array $inherited, ?float $forcedWidth, float $lengthWidth, float $availableWidth, float $width, float $horizontal, array &$margin): float
    {
        if (null !== $box->topLayer || !\in_array($box->display, ['block', 'flow-root', 'list-item', 'flex', 'grid'], true) || 'none' !== ($style['float'] ?? 'none') || Box::isAbsolutelyPositioned($style) || \in_array($inherited['display'] ?? '', ['flex', 'inline-flex', 'grid', 'inline-grid'], true)) {
            return $this->tableMarginOffset($box, $style, $inherited, $margin, $availableWidth, $width);
        }
        $offset = 0.0;
        if ($this->layoutMetrics instanceof MarginBoxMetricsInterface && null === $forcedWidth) {
            $left = $margin[3];
            $margin = $this->units->marginBox($style, $lengthWidth, $font, $width, $horizontal, $margin);
            $offset = $margin[3] - $left;
        }

        return $offset + $this->inFlowMarginOffset($style, $inherited, $margin, $availableWidth, $width);
    }

    /**
     * How far the auto margins of a block-level table, its right-to-left container or the -webkit- alignment of its
     * container move it; a table of an automatic width is moved again once its columns give it its width. The grid of a
     * table with captions is moved with them.
     *
     * @param array<string, string>             $style
     * @param array<string, string>             $inherited
     * @param array{float, float, float, float} $margin
     */
    private function tableMarginOffset(Box $box, array $style, array $inherited, array $margin, float $availableWidth, float $width): float
    {
        if ('table' !== $box->display || 'table-grid' === $box->pseudoElement || null !== $box->topLayer || 'none' !== ($style['float'] ?? 'none') || Box::isAbsolutelyPositioned($style) || \in_array($inherited['display'] ?? '', ['flex', 'inline-flex', 'grid', 'inline-grid'], true)) {
            return 0.0;
        }

        return $this->inFlowMarginOffset($style, $inherited, $margin, $availableWidth, $width);
    }

    /**
     * @param array<string, string>             $style
     * @param array<string, string>             $inherited
     * @param array{float, float, float, float} $margin
     */
    private function inFlowMarginOffset(array $style, array $inherited, array $margin, float $availableWidth, float $width): float
    {
        if (isset($style['margin']) || isset($style['margin-left']) || isset($style['margin-right']) || 'rtl' === ($inherited['direction'] ?? 'ltr') || str_starts_with($inherited['text-align'] ?? '', '-webkit-')) {
            return $this->autoMarginOffset($style, $margin, $availableWidth - $width, $inherited['direction'] ?? 'ltr', $inherited['text-align'] ?? 'start');
        }

        return 0.0;
    }

    /**
     * Like Chrome, a column flex or a grid container of an aspect ratio is at least as tall as its content unless it has
     * a minimum height or scrolls: laid out at an automatic height first, the layout it keeps when its content passes
     * the height its ratio gives. Null when the ratio height is to be laid out. A row is left at the height of its ratio:
     * the items it stretches take its height.
     *
     * @param \Closure(?float, ?ViewportGuess): array{0: list<Fragment>, 1: float, ...} $layout
     * @param array<string, string>                                                     $style
     *
     * @return array{0: list<Fragment>, 1: float, ...}|null
     */
    private function ratioContentLayout(\Closure $layout, array $style, ?float $ratioHeight, ?float $usedContentHeight): ?array
    {
        if (null === $ratioHeight || null === $usedContentHeight || 'auto' !== strtolower(trim($style['min-height'] ?? 'auto')) || \in_array(ComputedValues::overflowAxis($style, true), ['hidden', 'auto', 'scroll'], true)) {
            return null;
        }
        $natural = $layout(null, null);

        return $natural[1] > $usedContentHeight + 1e-9 ? $natural : null;
    }

    /**
     * The border-box height a block of an automatic height takes from its aspect ratio, if it has one.
     *
     * @param array<string, string> $style
     * @param array<string, string> $inherited
     */
    private function aspectRatioHeight(Box $box, array $style, FontStyle $font, array $inherited, float $width, float $innerWidth, float $availableHeight, float $vertical, float $boxVertical): ?float
    {
        if (
            null !== $box->image
            || null !== $box->replacedContent
            || !LayoutUnits::ratioDisplay($box, $inherited)
            || 'horizontal-tb' !== ($style['writing-mode'] ?? 'horizontal-tb')
            || null === $ratio = $this->imageRatio($box)) {
            return null;
        }
        $ratioHeight = LayoutUnits::borderBoxRatio($style) ? $width / $ratio : $innerWidth / $ratio + $vertical;

        return $this->units->constrain($ratioHeight, $style, 'height', $availableHeight, $font, $boxVertical);
    }

    /**
     * Like Chrome, an inline block of an automatic width and a definite height takes its width from its aspect ratio,
     * between the boxes its box-sizing names. Unless it scrolls or has a minimum width, it is at least as wide as its
     * min-content width. Percentages of its padding are of the width of its containing block, the base.
     *
     * @param array<string, string> $style
     */
    private function aspectRatioWidth(Box $box, array $style, FontStyle $font, float $availableHeight, float $base): ?float
    {
        if (!self::shrinksToRatio($box, $style) || !isset($style['aspect-ratio']) || 'horizontal-tb' !== ($style['writing-mode'] ?? 'horizontal-tb')
            || str_contains($style['height'] ?? '', '%') || null === ($ratio = $this->imageRatio($box)) || null === $height = $this->units->length($style['height'] ?? 'auto', $availableHeight, $font, 'height', true)) {
            return null;
        }
        $width = $height * $ratio;
        if (\in_array($box->display, ['table', 'inline-table'], true)) {
            // Like Chrome, a table takes the ratio of its border box this way: its layout then keeps it at least as wide as
            // its columns
            return $width;
        }
        // With auto, the ratio is that of the content box, inside the border box the height sizes
        if ('border-box' === ($style['box-sizing'] ?? '') && !LayoutUnits::borderBoxRatio($style)) {
            $padding = $this->padding($box, $style, $base, $font);
            $border = $this->outerBorders($box, $style, $base, $font);
            $width = max(0.0, $height - $padding[0] - $padding[2] - $border[0] - $border[2]) * $ratio + $padding[1] + $padding[3] + $border[1] + $border[3];
        }
        if (!$box->children || 'auto' !== strtolower(trim($style['min-width'] ?? 'auto')) || !\in_array($style['overflow-x'] ?? $style['overflow'] ?? 'visible', ['visible', 'clip'], true)) {
            return $width;
        }
        $minimum = $this->minimumWidth($box, $font);
        if (LayoutUnits::includesChrome($style, 'width')) {
            $padding = $this->padding($box, $style, $base, $font);
            $border = $this->outerBorders($box, $style, $base, $font);
            $minimum += $padding[1] + $padding[3] + $border[1] + $border[3];
        }

        return max($width, $minimum);
    }

    /**
     * Whether a box of an automatic width shrinks to fit, so that an aspect ratio gives it its width from its height: an
     * inline block, flex or grid container, a table, or a float.
     *
     * @param array<string, string> $style
     */
    private static function shrinksToRatio(Box $box, array $style): bool
    {
        return \in_array($box->display, ['inline-block', 'inline-flex', 'inline-grid', 'table', 'inline-table'], true)
            || 'none' !== ($style['float'] ?? 'none') && null === $box->image && null === $box->replacedContent && LayoutUnits::ratioDisplay($box);
    }

    /**
     * The width an inline block of an automatic width takes from its aspect ratio, for the lines and the intrinsic
     * widths around it as for its own layout.
     *
     * @param array<string, string> $style
     */
    public function autoAspectRatioWidth(Box $box, array $style, FontStyle $font, float $base): ?float
    {
        if (!self::shrinksToRatio($box, $style) || !isset($style['aspect-ratio']) || 'auto' !== strtolower(trim($style['width'] ?? 'auto'))) {
            return null;
        }

        return $this->aspectRatioWidth($box, $style, $font, 0.0, $base);
    }

    /**
     * Whether a vertical grid of an automatic width without chrome takes the width of its tracks.
     *
     * @param array<string, string> $style
     * @param array<string, string> $inherited
     */
    private static function autoGridWidth(Box $box, array $style, array $inherited): bool
    {
        return \in_array($style['writing-mode'] ?? 'horizontal-tb', ['vertical-rl', 'vertical-lr'], true) && 'auto' === strtolower(trim($style['width'] ?? 'auto'))
            && 'ltr' === ($inherited['direction'] ?? 'ltr') && 'none' === ($style['float'] ?? 'none') && !Box::isAbsolutelyPositioned($style) && null === $box->topLayer
            && !array_any(['min-width', 'max-width'], static fn (string $property): bool => !\in_array(strtolower(trim($style[$property] ?? 'auto')), ['auto', 'none'], true))
            && !array_any(['margin', 'margin-left', 'margin-right'], static fn (string $property): bool => str_contains(strtolower($style[$property] ?? ''), 'auto'));
    }

    /**
     * Like Chrome, an empty inline box is as tall as the glyphs of its font, and only its line height counts in its line.
     *
     * @param array<string, string> $style
     */
    private function emptyInlineHeight(array &$style, FontStyle $font, float $top, float $vertical): float
    {
        $metrics = $this->units->measureText('', $font);
        $contentHeight = $metrics->ascent + $metrics->descent;
        $baseline = $top + $metrics->ascent;
        $style['-renderer-baseline'] = \sprintf('%.17H', $baseline);
        $style['-renderer-decoration-before'] = \sprintf('%.17H', $baseline - LineMetrics::textBaseline($font, $metrics));
        $style['-renderer-decoration-after'] = \sprintf('%.17H', $contentHeight + $vertical - $baseline - $font->lineHeight + LineMetrics::textBaseline($font, $metrics));

        return $contentHeight;
    }

    /**
     * Placeholders that hold the static position of the positioned children until the positioned pass lays them out.
     *
     * @param list<Box|array{Box, Rect}> $positioned
     * @param array<string, string>      $style
     * @param array{float, float}|null   $flexContainer
     *
     * @return list<Fragment>
     */
    private function positionedPlaceholders(array $positioned, array $style, float $innerX, float $innerY, ?array $flexContainer): array
    {
        $placeholders = [];
        foreach ($positioned as $child) {
            if (\is_array($child)) {
                [$child, $point] = $child;
            } else {
                $point = new Rect($innerX, $innerY, 0.0, 0.0);
            }
            $placeholder = new Fragment($child->node, $point, $child->style, null, [], null, null, [], null, $child->pseudoElement, $child->topLayer);
            $this->positionedBoxes[$placeholder] = [$child, $style, $flexContainer];
            $placeholders[] = $placeholder;
        }

        return $placeholders;
    }

    /**
     * Keeps the floats a block that is no formatting root lets out, for the flow around it.
     *
     * @param array<string, string>                                                                                                                                        $style
     * @param array<int, array{side: string, bounds: Rect, initial-letter?: true, shape?: FloatShapeGeometry, shape-gap?: float, shape-quantize?: \Closure(float): float}> $added
     */
    private function recordEscapingFloats(Fragment $fragment, Box $box, array $style, FontStyle $font, float $innerWidth, array $added): void
    {
        if ($box !== $this->rootBox && \in_array($box->display, ['block', 'list-item'], true) && !$this->floatFormattingRoot($box, $style, $font, $innerWidth)) {
            $this->escapingFloats[$fragment] = array_values(array_filter($added, static fn (array $entry): bool => !isset($entry['initial-letter'])));
        }
    }

    /**
     * @param array<string, string>             $style
     * @param array{float, float, float, float} $borders
     * @param array{float, float, float, float} $padding
     *
     * @return array<string, string> The style with the used border widths and paddings
     */
    private static function usedEdges(array $style, array $borders, array $padding): array
    {
        $style = self::borderWidthKeywords($style);
        foreach (['top', 'right', 'bottom', 'left'] as $index => $edge) {
            $style['border-'.$edge.'-width'] = 0.0 === $borders[$index] ? '0px' : \sprintf('%.17Hpx', $borders[$index]);
            $style['padding-'.$edge] = 0.0 === $padding[$index] ? '0px' : \sprintf('%.17Hpx', $padding[$index]);
        }

        return $style;
    }

    /**
     * @param array<string, string>                                                                  $style
     * @param array{font: FontStyle, ink: Rect, advance: float, ascent: float, logicalHeight: float} $initialGlyph
     */
    private function initialLetterFragment(Box $box, string $text, array $style, array $initialGlyph, float $innerX, float $innerY): Fragment
    {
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

        return new Fragment($box->node, new Rect($innerX - $ink->x, $innerY - $ink->y - $initialGlyph['ascent'], $ink->width, $initialGlyph['logicalHeight']), $lineStyle, $text, [], null, null, [], $run, $box->pseudoElement);
    }

    /**
     * @param array<string, string> $style
     *
     * @return array<string, string>
     */
    private function textLineStyle(array $style, FontStyle $lineFont, TextMetrics $metrics, int $lineIndex, bool $paragraphDirections): array
    {
        $lineStyle = array_intersect_key($style, self::TEXT_STYLE_PROPERTIES);
        if ($paragraphDirections || isset($style['-renderer-paragraph-direction'])) {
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
        $lineStyle['-renderer-baseline'] = \sprintf('%.17H', LineMetrics::textBaseline($lineFont, $metrics));
        $hitTop = LineMetrics::textBaseline($lineFont, $metrics) - $metrics->ascent;
        $lineStyle['-renderer-text-hit-top'] = \sprintf('%.17H', $this->units->textHitTop($hitTop, $lineFont));
        $lineStyle['-renderer-text-hit-height'] = \sprintf('%.17H', $metrics->ascent + $metrics->descent);
        $lineStyle['-renderer-text-hit-box-height'] = \sprintf('%.17H', min($lineFont->lineHeight, $metrics->normalLineHeight ?? $lineFont->lineHeight));

        return $this->units->shared($lineStyle);
    }

    /** @return list<string> The parts of a justified line between which its free space goes */
    private function justificationWords(string $line, FontStyle $lineFont, bool $interCharacter): array
    {
        if ($interCharacter) {
            return $this->lineBreaker->emergencyPieces($line, $lineFont);
        }
        $words = preg_split('/ +/', trim($line), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        if (null !== $allowed = $this->lineBreaker->atomicBreaks($line, $lineFont)) {
            $parts = preg_split('/( +)/u', $line, -1, \PREG_SPLIT_DELIM_CAPTURE | \PREG_SPLIT_NO_EMPTY) ?: [];
            $words = array_values(array_filter(LineBreaks::atomicTokens($parts, $allowed), static fn (string $part): bool => '' !== trim($part, ' ')));
        }

        return $words;
    }

    /**
     * @param list<string>          $words
     * @param array<string, string> $lineStyle
     *
     * @return list<Fragment> The words of a justified line, spread over its room
     */
    private function justifiedWordFragments(Box $box, string $line, array $words, FontStyle $lineFont, float $lineX, float $lineY, float $lineRoom, array $lineStyle, ?TextRun $run): array
    {
        // The words of a justified line are where their advances in its item put them
        $widths = array_map(fn (string $word): float => $this->units->measureAdvance($word, $lineFont)->width, $words);
        $gap = ($lineRoom - array_sum($widths)) / (\count($words) - 1);
        $gaps = $this->units->distribute(array_fill(0, \count($words) - 1, $gap), false);
        $fragments = [];
        $wordByte = 0;
        foreach ($words as $index => $word) {
            $wordRun = null;
            if (null !== $run) {
                $wordByte = strpos($line, $word, $wordByte);
                $wordStart = preg_match_all('/\X/u', substr($line, 0, $wordByte)) ?: 0;
                $wordRun = $run->slice($wordStart, preg_match_all('/\X/u', $word) ?: 0);
                $wordByte += \strlen($word);
            }
            $fragments[] = new Fragment($box->node, new Rect($lineX, $lineY, $widths[$index], $lineFont->lineHeight), $lineStyle, $word, [], null, null, [], $wordRun, $box->pseudoElement);
            $lineX += $widths[$index] + ($gaps[$index] ?? 0.0);
        }

        return $fragments;
    }

    /** @return array{list<Fragment>, float, ?ContentLayout, string|array|null, ?int} */
    private function replacedChildren(Box $box, array $style, FontStyle $font, float $innerX, float $innerY, float $innerWidth, float $availableHeight, ?float $forcedHeight, float $vertical, float $boxVertical, float $boxHorizontal, array $reserved, bool $ratioContent): array
    {
        $children = [];
        $contentHeight = 0.0;
        $contentLayout = $surfaceBackground = $replacementIndex = null;
        if (null !== $box->replacedContent) {
            $specifiedContentHeight = $forcedHeight ?? $this->units->length($style['height'] ?? 'auto', $availableHeight, $font, 'height', true);
            $contentRoom = null === $specifiedContentHeight ? max(0.0, $availableHeight - $vertical) : max(0.0, $specifiedContentHeight - (null !== $forcedHeight || 'border-box' === ($style['box-sizing'] ?? '') ? $boxVertical : 0.0) - $reserved[0] - $reserved[2]);
            if (!$ratioContent && null === $specifiedContentHeight) {
                $contentRoom = max($contentRoom, $box->replacedContent->getIntrinsicSize()->height);
            }
            if (null !== $maximumHeight = $this->units->length($style['max-height'] ?? 'none', $availableHeight, $font, 'max-height', true)) {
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
                        $contentRoom = null !== $ratio && LayoutUnits::borderBoxRatio($style) ? max(0.0, ($innerWidth + $boxHorizontal) / $ratio - $boxVertical) : $innerWidth / ($ratio ?? $intrinsic->aspectRatio);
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
                    $contentLayout = new ContentLayout($contentLayout->height, $contentLayout->displayList, $contentLayout->clipToBounds);
                }
                $contentHeight = $contentLayout->height;
                $children[] = new Fragment($box->node, new Rect($innerX, $innerY, $innerWidth, $contentHeight), array_intersect_key($style, array_flip(['forced-color-adjust', 'color', 'visibility', 'pointer-events'])), null, [], null, null, [], null, null, null, null, null, null, $contentLayout);
            }
        }
        if (null !== $box->image) {
            $imageHeight = $this->units->length($style['height'] ?? 'auto', $availableHeight, $font, 'height', true);
            $ratio = $this->imageRatio($box);
            $borderBox = 'border-box' === ($style['box-sizing'] ?? '');
            // Without an aspect ratio, its height is its natural one
            $naturalHeight = null === $ratio && isset($style['-renderer-no-ratio']) ? $this->units->length($box->image->height.'px', $availableHeight, $font, 'height', true) ?? 0.0 : null;
            $contentHeight = null !== $imageHeight ? max(0.0, $imageHeight - ($borderBox ? $boxVertical : 0.0)) : (null !== $ratio && LayoutUnits::borderBoxRatio($style) ? max(0.0, ($innerWidth + $boxHorizontal) / $ratio - $boxVertical) : $naturalHeight ?? $innerWidth / ($ratio ?? $box->image->width / $box->image->height));
            if (null === $imageHeight) {
                $contentHeight = $this->layoutMetrics?->constrainLength($contentHeight, 'height', true) ?? $contentHeight;
            }
            $replacementIndex = \count($children);
            $children[] = new Fragment($box->node, new Rect($innerX, $innerY, $innerWidth, max(0.0, $contentHeight)), array_intersect_key($style, array_flip(['forced-color-adjust', 'color', 'image-rendering'])), null, [], $box->image);
        }

        return [$children, $contentHeight, $contentLayout, $surfaceBackground, $replacementIndex];
    }

    /**
     * @param array<string, string>                                                                                                                                  $style
     * @param list<Box>                                                                                                                                              $visible
     * @param list<array{side: string, bounds: Rect, initial-letter?: true, shape?: FloatShapeGeometry, shape-gap?: float, shape-quantize?: \Closure(float): float}> $floats
     */
    private function sourcePositioned(Box $box, array $style, FontStyle $font, array $visible, array $floats, ?float $specified, ?float $intrinsic, array $fieldsetMetrics): bool
    {
        if (
            !(
                null === $intrinsic
                && \in_array($box->display, ['block', 'flow-root'], true)
                && null === $box->topLayer
                && 'fixed' !== ($style['position'] ?? 'static')
                && !$fieldsetMetrics
                && !isset($style['column-count'])
                && !isset($style['column-width'])
                && 'horizontal-tb' === ($style['writing-mode'] ?? 'horizontal-tb')
                && 'ltr' === ($style['direction'] ?? 'ltr')
                // Isolate, which the dir attribute sets, is normal on a block container
                && \in_array($style['unicode-bidi'] ?? 'normal', ['normal', 'isolate'], true)
                && \in_array($style['text-align'] ?? 'start', ['start', 'left'], true)
                && \in_array($style['text-align-last'] ?? 'auto', ['auto', 'start', 'left'], true)
                && \in_array($style['text-indent'] ?? '0', ['0', '0px'], true)
                && $font->lineHeight > 0
                && !array_any($floats, static fn (array $float): bool => isset($float['shape']))
            )
        ) {
            return false;
        }
        $allowUnitless = $this->allowUnitlessLengths;
        $plainWidth = static fn (string $value): bool => 'auto' === strtolower(trim($value)) || !str_contains($value, '(') && is_finite((float) $value) && (float) $value >= 0 && (PropertySyntax::matches('<length-percentage>', $value) || $allowUnitless && is_numeric($value));
        $transformed = static fn (array $values): bool => array_any(['transform', 'translate', 'rotate', 'scale'], static fn (string $property): bool => 'none' !== ($values[$property] ?? 'none'));
        if (!$plainWidth($style['width'] ?? 'auto') || $transformed($style)) {
            return false;
        }
        foreach ($visible as $child) {
            if ($transformed($child->style) || null !== $child->topLayer) {
                return false;
            }
            if ('absolute' === ($child->style['position'] ?? 'static')) {
                if (
                    !\in_array($child->display, ['inline', 'block'], true)
                    || '1' === ($child->style['-renderer-atomic-inline'] ?? null)
                    || null !== $child->pseudoElement
                    || null !== $child->image
                    || null !== $child->replacedContent
                    || null !== $child->selection
                    || null !== $child->anchor
                    || $child->anchorReferences
                    || $child->positionTries
                    || 'ltr' !== ($child->style['direction'] ?? 'ltr')
                    || !\in_array($child->style['unicode-bidi'] ?? 'normal', ['normal', 'isolate'], true)
                    || !$plainWidth($child->style['width'] ?? 'auto')
                ) {
                    return false;
                }
            } elseif (Box::isAbsolutelyPositioned($child->style) || 'none' !== ($child->style['shape-outside'] ?? 'none')) {
                // A fixed box keeps its viewport origin; a shaped float lets the flow around it change line by line
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, string> $style
     * @param array<string, mixed>  $fieldsetMetrics
     */
    private function usedHeight(Box $box, array $style, FontStyle $font, float &$contentHeight, ?float $forcedHeight, float $availableHeight, ?float $ratioHeight, float $vertical, float $boxVertical, array $fieldsetMetrics, bool $tableContent): float
    {
        $specifiedHeight = $forcedHeight ?? $this->units->length($style['height'] ?? 'auto', $availableHeight, $font, 'height', true);
        if (null === $specifiedHeight && !isset($style['-renderer-list-box-rows']) && null !== $containedHeight = $this->units->containedSize($style, true, $availableHeight, $font)) {
            $contentHeight = $containedHeight;
        } elseif (null === $specifiedHeight && null === $ratioHeight && null === $box->pseudoElement && $box->node instanceof \Dom\Element && Namespaces::HTML === $box->node->namespaceURI && 'input' === $box->node->localName && 'range' === strtolower($box->node->getAttribute('type') ?? 'text') && 'horizontal-tb' === ($style['writing-mode'] ?? 'horizontal-tb')) {
            $contentHeight = max($contentHeight, $this->units->length('16px', $availableHeight, $font, 'height', true) ?? 0.0);
        }
        $height = null === $specifiedHeight ? $contentHeight + $vertical : max(0.0, $specifiedHeight + (null !== $forcedHeight || LayoutUnits::includesChrome($style, 'height') ? 0.0 : $boxVertical));
        if (null !== $ratioHeight) {
            $height = 'auto' === strtolower(trim($style['min-height'] ?? 'auto')) && !\in_array(ComputedValues::overflowAxis($style, true), ['hidden', 'auto', 'scroll'], true) ? max($height, $ratioHeight) : $ratioHeight;
        }
        $height = $this->units->constrain($height, $this->fieldsetBoxes[$box]['style'] ?? $style, 'height', $availableHeight, $font, $fieldsetMetrics['vertical'] ?? $boxVertical);
        $height = max($height, $fieldsetMetrics['minimumOuterHeight'] ?? 0.0);
        $height = $fieldsetMetrics['usedHeight'] ?? $height;
        if ($tableContent && \in_array($box->display, ['table', 'inline-table'], true)) {
            $height = max($height, $contentHeight + $vertical);
        }

        return $height;
    }

    /**
     * The height of the rows of a list box: like Chrome, its size times the border box of its tallest option or group
     * label, or of a default item, its font's height and the extra a stylesheet gives it, when an item is not shown.
     *
     * @param array<string, string> $style
     * @param list<Fragment>        $children
     */
    private function listBoxHeight(array $style, FontStyle $font, array $children): float
    {
        $row = 0.0;
        // Size containment keeps the rows of a list box, of its default item unless it gives the list box its own height
        if (Containment::axes($style)[1]) {
            if (null !== Containment::intrinsicSize($style)[1]) {
                return $this->units->containedSize($style, true, 0.0, $font) ?? 0.0;
            }
            $children = [];
        }
        if ('1' === ($style['-renderer-list-box-default'] ?? null) || !$children) {
            $metrics = $this->units->measureText('', $font);
            $row = $metrics->ascent + $metrics->descent + ($this->units->length($style['--html-list-box-item-extra'] ?? '0px', 0.0, $font, 'height', true) ?? 0.0);
        }
        // The options of a group follow its label
        while (null !== $child = array_shift($children)) {
            if ($child->node instanceof \Dom\Element && 'optgroup' === $child->node->localName && null === $child->pseudoElement) {
                $label = $child->children[0] ?? null;
                $row = max($row, $label?->node === $child->node ? $label->bounds->height : 0.0);
                array_push($children, ...\array_slice($child->children, 1));
            } elseif ($child->node instanceof \Dom\Element && 'option' === $child->node->localName && null === $child->pseudoElement) {
                $row = max($row, $child->bounds->height);
            }
        }

        return (int) $style['-renderer-list-box-rows'] * $row;
    }

    /** @param array<string, string> $style */
    private function fittedReplacement(Box $box, array $style, FontStyle $font, Rect $target, float $availableWidth, float $availableHeight, string|array|null &$surfaceBackground): Fragment
    {
        $contentLayout = null;
        $intrinsic = $box->replacedContent?->getIntrinsicSize();
        $naturalWidth = null !== $intrinsic ? $intrinsic->preferredWidth : ($this->units->length($box->image->width.'px', $availableWidth, $font, 'width') ?? 0.0);
        $naturalHeight = null !== $intrinsic ? $intrinsic->height : ($this->units->length($box->image->height.'px', $availableHeight, $font, 'height', true) ?? 0.0);
        $ratio = null !== $intrinsic ? $intrinsic->aspectRatio : $box->image->width / $box->image->height;
        $fit = $style['object-fit'] ?? 'fill';
        $quantize = null !== $this->layoutMetrics ? fn (array $size): array => [$this->layoutMetrics->constrainLength($size[0], 'image-object-size', false), $this->layoutMetrics->constrainLength($size[1], 'image-object-size', true)] : null;
        [$drawWidth, $drawHeight] = ObjectGeometry::size($target->width, $target->height, $ratio, $fit, $naturalWidth, $naturalHeight, $quantize);
        $positionLength = fn (string $value, bool $axis): ?float => str_contains($value, '%') ? null : $this->units->length($value, $axis ? $target->height : $target->width, $font, 'object-position', $axis);
        $position = GradientParser::position(ValueTokenizer::split($style['object-position'] ?? '50% 50%'), $positionLength) ?? [['percent' => 50.0, 'offset' => 0.0, 'fromEnd' => false], ['percent' => 50.0, 'offset' => 0.0, 'fromEnd' => false]];
        $drawX = BackgroundGeometry::axis($target->x, $target->width, $drawWidth, $position[0], 'no-repeat')['start'];
        $drawY = BackgroundGeometry::axis($target->y, $target->height, $drawHeight, $position[1], 'no-repeat')['start'];
        $drawX = $target->x + ($this->layoutMetrics?->constrainLength($drawX - $target->x, 'object-position', false) ?? $drawX - $target->x);
        $drawY = $target->y + ($this->layoutMetrics?->constrainLength($drawY - $target->y, 'object-position', true) ?? $drawY - $target->y);
        if (null !== $box->replacedContent) {
            $contentLayout = $drawWidth > 0 && $drawHeight > 0 ? $box->replacedContent->layout($drawWidth, $drawHeight) : new ContentLayout(0.0, new DisplayList());
            $surfaceBackground = $contentLayout->background;
            if (null !== $surfaceBackground) {
                $contentLayout = new ContentLayout($contentLayout->height, $contentLayout->displayList, $contentLayout->clipToBounds);
            }
            $drawHeight = $contentLayout->height;
        }
        // The drawn image keeps the font of its box, which places it without measuring another
        $draw = new Fragment($box->node, new Rect($drawX, $drawY, $drawWidth, $drawHeight), array_intersect_key($style, array_flip(['forced-color-adjust', 'color', 'visibility', 'pointer-events', 'image-rendering', 'image-orientation', ...self::FONT_INPUTS])), null, [], $box->image, null, [], null, null, null, null, null, null, $contentLayout);

        return 'fill' === $fit && $drawX === $target->x && $drawY === $target->y && $drawWidth === $target->width && $drawHeight === $target->height ? $draw : new Fragment(null, $target, ['overflow' => 'clip'] + array_intersect_key($style, array_flip(self::FONT_INPUTS)), null, [$draw]);
    }

    /**
     * @param array<string, string> $style
     * @param list<Fragment>        $children
     *
     * @return list<Fragment>
     */
    private function marqueeChildren(Box $box, \Dom\Element $marquee, array &$style, FontStyle $font, array $children, float $origin, float $innerWidth, float $innerHeight): array
    {
        $verticalMotion = \in_array(strtolower($marquee->getAttribute('direction') ?? ''), ['up', 'down'], true);
        $extent = $verticalMotion ? max(0.0, ...array_map(static fn (Fragment $child): float => $child->bounds->y + $child->bounds->height - $origin, $children)) : $this->intrinsicWidth($box, $font);
        [$offset, $running] = Marquee::motion($marquee, $verticalMotion ? $innerHeight : $innerWidth, $extent, (float) ($style['--html-marquee-time'] ?? 0));
        $style['-renderer-marquee-running'] = $running ? '1' : '0';

        return 0.0 === $offset ? $children : array_map(fn (Fragment $child): Fragment => $this->translate($child, $verticalMotion ? 0.0 : $offset, $verticalMotion ? $offset : 0.0), $children);
    }

    /**
     * @param array{float, float, float, float} $borders
     * @param array{float, float, float, float} $padding
     * @param array{float, float, float, float} $reserved
     */
    private function scrollGeometry(?int $scrollbarKey, Rect $bounds, array $borders, array $padding, array $reserved, float $contentHeight): ScrollGeometry
    {
        $policy = null === $scrollbarKey ? ['x' => false, 'y' => false, 'lock-x' => false, 'lock-y' => false] : $this->scrollbars[$scrollbarKey];
        $reserved[2] = min($reserved[2], max(0.0, $bounds->height - ($padding[0] + $padding[2] + $borders[0] + $borders[2])));
        $paddingBox = new Rect($bounds->x + $borders[3], $bounds->y + $borders[0], max(0.0, $bounds->width - $borders[1] - $borders[3]), max(0.0, $bounds->height - $borders[0] - $borders[2]));
        $port = $this->scrollPort($paddingBox, $reserved);
        $content = new Rect($port->x, $port->y, $port->width, max($port->height, $padding[0] + $contentHeight + $padding[2]));

        return new ScrollGeometry($port, $content, 0.0, 0.0, true, true, $reserved, $policy['x'], $policy['y'], $policy['lock-x'] || $policy['lock-y']);
    }

    /**
     * @param array<string, string> $inherited
     *
     * @return array{array<string, string>, FontStyle, ?int}
     */
    private function usedStyle(Box $box, array $inherited, bool $inFlow): array
    {
        $style = array_replace(
            array_intersect_key($inherited, array_flip([
                'forced-color-adjust',
                'caret-color',
                'caret-shape',
                'caret-animation',
                'text-shadow',
                'color',
                'font-family',
                'font-size',
                'font-weight',
                'font-style',
                'font-variant-caps',
                'font-variant-numeric',
                'font-variant-position',
                'letter-spacing',
                'word-spacing',
                'line-height',
                'white-space',
                'visibility',
                'text-emphasis-style',
                'text-emphasis-color',
                'text-emphasis-position',
                'text-decoration',
                'text-decoration-line',
                'text-decoration-style',
                'text-decoration-color',
                'text-decoration-thickness',
                '-webkit-text-fill-color',
                'text-align',
                'text-align-last',
                'text-justify',
                'word-break',
                'line-break',
                'overflow-wrap',
                'hyphens',
                'hyphenate-character',
                'hyphenate-limit-chars',
                'direction',
                '-renderer-line-context',
            ])),
            $box->style,
        );
        $style['display'] = $box->display;
        // Like Chrome, the lines of an inline box align by the direction and the text alignment of its block container, not its own
        unset($style['-renderer-line-direction']);
        if ('inline' === $box->display && null === $box->replacedContent && null === $box->image && '1' !== ($style['-renderer-atomic-inline'] ?? null) && 'none' === ($style['float'] ?? 'none') && !Box::isAbsolutelyPositioned($style)) {
            if (($lineDirection = $inherited['-renderer-line-direction'] ?? $inherited['direction'] ?? 'ltr') !== ($style['direction'] ?? 'ltr')) {
                $style['-renderer-line-direction'] = $lineDirection;
            }
            // Those are inherited: only a box that sets them aligns otherwise
            if (isset($box->style['text-align']) || isset($box->style['text-align-last'])) {
                foreach (['text-align', 'text-align-last'] as $property) {
                    unset($style[$property]);
                    if (isset($inherited[$property])) {
                        $style[$property] = $inherited[$property];
                    }
                }
            }
        }
        if ($inFlow && 'inline' === $box->display && null === $box->replacedContent && null === $box->image && '1' !== ($style['-renderer-atomic-inline'] ?? null) && 'none' === ($style['float'] ?? 'none') && !Box::isAbsolutelyPositioned($style)) {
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
        if (null !== $box->anchor) {
            $this->hasAnchors = true;
            $this->noteAnchorNodes($box);
        }
        $font = $this->units->font($style, $inherited);
        $style['font-size'] = $font->size.'px';
        $style['line-height'] = $font->lineHeight.'px';
        $style['font-style'] = $font->style;
        foreach (['letter-spacing' => $font->letterSpacing, 'word-spacing' => $font->wordSpacing] as $property => $spacing) {
            if (isset($style[$property]) || 0.0 !== $spacing) {
                $style[$property] = $spacing.'px';
            }
        }
        if (!\in_array($style['text-decoration-thickness'] ?? 'auto', ['auto', 'from-font'], true)) {
            $thickness = $this->units->length($style['text-decoration-thickness'], $font->size, $font, 'text-decoration-thickness', true, false);
            $style['text-decoration-thickness'] = null === $thickness ? 'auto' : max(0.0, $thickness).'px';
        }

        return [$style, $font, $scrollbarKey];
    }

    /**
     * @param array<string, string>             $style
     * @param array{float, float, float, float} $margin
     */
    private function shrinkToFitWidth(Box $box, array $style, FontStyle $font, ?array &$paragraphMeasurement, float $inlineAdvance, float $lengthWidth, float $availableWidth, float $horizontal, array $margin): float
    {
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

        return max($minimumWidth + $horizontal + $margin[1] + $margin[3], min($availableWidth, $intrinsicWidth + $horizontal + $margin[1] + $margin[3]));
    }

    /**
     * @param list<Box>                         $boxes
     * @param array<string, string>             $style
     * @param array{float, float, float, float} $padding
     */
    private function scrollbarGuessHeight(array $boxes, array $style, ?int $scrollbarKey, ?float $usedContentHeight, ?float $forcedHeight, array $padding): ?float
    {
        // Without its scrollbar, a scroll container whose children reach past its height lays them out again with it, so the pass stops there
        // A forced height, a minimum height or a flexible one may end up taller than the children, so it is left to the settled state
        if (!$this->guessing || null === $scrollbarKey || null === $usedContentHeight || null !== $forcedHeight
            || !\in_array($style['min-height'] ?? 'auto', ['auto', '0', '0px'], true) || 0.0 !== (float) ($style['flex-grow'] ?? 0)) {
            return null;
        }
        if ($this->guessesScrollbar($scrollbarKey)) {
            // The end padding extends the scrollable overflow past the end of the flow, which a later negative margin may still pull back up,
            // so a child overflows for certain only once it passes the padding too
            // Children holding text are at least as tall as their own line height, so enough of them overflow before any is placed:
            // a sum short of the padding was taken over the whole flow, which then ends past the content height
            if (($this->textHeight($boxes, $style, $usedContentHeight + $padding[2]) ?? 0.0) > $usedContentHeight) {
                $this->scrollbarGuesses[$scrollbarKey] = true;

                throw new ScrollbarGuess($scrollbarKey);
            }

            return $usedContentHeight;
        }

        return null;
    }

    /**
     * Whether a pass may stop early to give a scroll container its automatic vertical scrollbar, which it has not yet.
     */
    private function guessesScrollbar(int $key): bool
    {
        $policy = $this->scrollbars[$key];

        return !isset($this->scrollbarGuesses[$key]) && !$policy['y'] && !$policy['lock-y'] && 'auto' === $policy['overflow-y'] && $policy['vertical'] > 0;
    }

    /**
     * Like Chrome, a button, input, select or textarea does not stretch to the width of its block container, unless a
     * select has its base appearance.
     *
     * @param array<string, string> $style
     */
    private static function fitsAsBlock(Box $box, array $style): bool
    {
        // An image button showing its image is sized as a replaced element, and the box that holds its alternative text
        // is not the box of the control
        return null === $box->pseudoElement && null === $box->replacedContent && null === $box->image && !isset($style['-renderer-image-fallback']) && $box->node instanceof \Dom\Element && Namespaces::HTML === $box->node->namespaceURI
            && \in_array($box->node->localName, ['button', 'input', 'select', 'textarea'], true) && !('select' === $box->node->localName && 'base-select' === strtolower(trim($style['appearance'] ?? 'auto')));
    }

    private static function isButton(Box $box): bool
    {
        return null === $box->pseudoElement && null === $box->replacedContent && $box->node instanceof \Dom\Element && ControlState::isButton($box->node);
    }

    private function isFieldset(Box $box): bool
    {
        return !isset($this->fieldsetBoxes[$box]) && null === $box->pseudoElement && null === $box->replacedContent && $box->node instanceof \Dom\Element && 'fieldset' === $box->node->localName && \in_array($box->display, ['block', 'flow-root', 'inline-block', 'flex', 'inline-flex', 'grid', 'inline-grid'], true);
    }

    /** @return array<string, string> */
    private function fieldsetContentStyle(Box $box): array
    {
        $innerStyle = StyleResolver::inheritedValues($box->style);
        foreach ($box->style as $property => $value) {
            if (
                \in_array(
                    $property,
                    [
                        'align-content',
                        'align-items',
                        'justify-content',
                        'justify-items',
                        'border-radius',
                        'column-count',
                        'column-fill',
                        'column-gap',
                        'column-rule',
                        'column-width',
                        'flex-direction',
                        'flex-wrap',
                        'gap',
                        'row-gap',
                        'overflow',
                        'overflow-x',
                        'overflow-y',
                        'text-overflow',
                        'unicode-bidi',
                        'scrollbar-width',
                        'scrollbar-gutter',
                    ],
                    true,
                )
                || str_starts_with($property, 'padding-')
                || 'padding' === $property
                || str_starts_with($property, 'grid-auto-')
                || str_starts_with($property, 'grid-template-')
                || \in_array($property, ['grid-column-gap', 'grid-row-gap'], true)
                || str_starts_with($property, 'column-rule-')
                || str_starts_with($property, 'border-') && str_ends_with($property, '-radius')
                || str_starts_with($property, 'scroll-') && !str_starts_with($property, 'scroll-margin')
            ) {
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
            if (null === $child->pseudoElement && $child->node instanceof \Dom\Element && 'legend' === $child->node->localName && !\in_array($child->display, ['none', 'contents'], true) && 'none' === ($child->style['float'] ?? 'none') && !Box::isAbsolutelyPositioned($child->style)) {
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
            $legendFont = $this->units->font($legend->style, $box->style);
            $width = max($width, $this->intrinsicChildContribution($legend, $legendFont, $base, $minimum) + $horizontal);
        }

        return max(0.0, $width - $horizontal);
    }

    private function fieldset(Box $box, array $style, float $x, float $y, float $availableWidth, float $availableHeight, array $inherited, ?float $forcedWidth, ?float $forcedHeight, float $lengthWidth, FontStyle $font): Fragment
    {
        $legendIndex = null;
        foreach ($box->children as $index => $child) {
            if (null === $child->pseudoElement && $child->node instanceof \Dom\Element && 'legend' === $child->node->localName && !\in_array($child->display, ['none', 'contents'], true) && 'none' === ($child->style['float'] ?? 'none') && !Box::isAbsolutelyPositioned($child->style)) {
                $legendIndex = $index;
                break;
            }
        }
        $borders = $this->units->borders($style, $lengthWidth, $font);
        $padding = $this->padding($box, $style, $lengthWidth, $font);
        $margin = $this->collapsedMargins($box, $lengthWidth, $font)['margin'];
        $legend = null;
        $extra = 0.0;
        if (null !== $legendIndex) {
            $source = $box->children[$legendIndex];
            $legendBox = $this->copiedBox($source, new Box($source->node, 'inline-block', $source->style, $source->children, $source->text, $source->image, $source->selection, $source->pseudoElement, $source->topLayer, $source->borderImage, $source->anchor, $source->replacedContent, $source->anchorReferences, $source->positionTries, $source->tableSpans));
            $room = max(0.0, ($forcedWidth ?? $this->units->length($style['width'] ?? 'auto', $lengthWidth, $font, 'width') ?? $availableWidth) - $borders[1] - $borders[3] - $padding[1] - $padding[3]);
            $legendFont = $this->units->font($source->style, $style);
            $legendMargin = $this->collapsedMargins($source, $room, $legendFont)['margin'];
            $legend = $this->place($legendBox, $x + $margin[3] + $borders[3] + $padding[3], $y + $margin[0] - $legendMargin[0], $room, $availableHeight, $style);
            $legend = $this->translate($legend, 0.0, max(0.0, ($borders[0] - $legend->bounds->height) / 2));
            $extra = max(0.0, $legend->bounds->height + $legendMargin[2] - $borders[0]);
        }
        $innerStyle = $this->fieldsetContentStyle($box);
        $specifiedHeight = $forcedHeight ?? $this->units->length($style['height'] ?? 'auto', $availableHeight, $font, 'height', true);
        $outerHeight = null;
        if (null !== $specifiedHeight) {
            $vertical = $padding[0] + $padding[2] + $borders[0] + $borders[2];
            $outerHeight = max(0.0, $specifiedHeight + (null !== $forcedHeight || 'border-box' === ($style['box-sizing'] ?? '') ? 0.0 : $vertical));
            $outerHeight = $this->units->constrain($outerHeight, $style, 'height', $availableHeight, $font, $vertical);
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
        $this->fieldsetBoxes[$outer] = [
            'padding' => [$extra, 0.0, 0.0, 0.0],
            'style' => $box->style,
            'horizontal' => $horizontal,
            'vertical' => $vertical,
            'minimumOuterWidth' => $horizontal
                    + (
                        'min-content' === ($box->style['min-width'] ?? $box->style['min-inline-size'] ?? '')
                            ? $minimum
                            : 0.0
                    ),
            'minimumOuterHeight' => $vertical + $extra,
            'minimumContentWidth' => $minimum + $padding[1] + $padding[3],
            'preferredContentWidth' => $preferred + $padding[1] + $padding[3],
        ];
        $specifiedWidth = $forcedWidth ?? $this->units->length($box->style['width'] ?? 'auto', $lengthWidth, $font, 'width');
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

        return new Fragment(
            $fragment->node,
            $fragment->bounds,
            array_replace($fragment->style, [
                'display' => $box->display,
                'padding-top' => $padding[0].'px',
                'padding-right' => $padding[1].'px',
                'padding-bottom' => $padding[2].'px',
                'padding-left' => $padding[3].'px',
            ]),
            $fragment->text,
            $children,
            $fragment->image,
            $fragment->transform,
            $fragment->backgrounds,
            $fragment->run,
            $fragment->pseudoElement,
            $fragment->topLayer,
            $fragment->scroll,
            $fragment->borderImage,
            $fragment->anchor,
            $fragment->content,
            $fragment->surfaceBackground,
            $fragment->outline,
            $fragment->shadows,
            null === $legend ? null : new FieldsetGeometry(max(0.0, ($legend->bounds->height - $borders[0]) / 2), $legend->bounds->x - $fragment->bounds->x, $legend->bounds->width),
            $fragment->clip,
            $fragment->mask,
            $fragment->paintOrder,
        );
    }

    private function rubyPair(array $boxes, float $x, float $y, array $style): array
    {
        $runs = [];
        foreach ($boxes as $box) {
            $font = $this->units->font($box->style, $style);
            $width = $this->inlineOuterWidth($box, $this->units->viewportWidth, $font);
            $runs[] = $this->place($box, 0.0, 0.0, $width, $this->units->viewportHeight, $style, $width);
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

        return [$children, $geometry['width'], $geometry['height'], $geometry['base'][1] + $base->bounds->y + LineMetrics::inlineBaselineOffset($base)];
    }

    private function position(Fragment $fragment, Rect $containing, ?Rect $anchor = null, array $parentMatrix = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0], ?Rect $fixedContaining = null, ?Rect $referenceOverride = null, bool &$pendingSticky = false): Fragment
    {
        if (null === $this->placements || null !== $anchor || null !== $referenceOverride || !isset($this->placementRoots[$fragment])) {
            return $this->positionFragment($fragment, $containing, $anchor, $parentMatrix, $fixedContaining, $referenceOverride, $pendingSticky);
        }
        // A placement that left nested layers without their subtrees is no placement for another pass
        $inputs = [$containing, $parentMatrix, $fixedContaining, $this->deferNestedLayers];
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
        $viewport = null !== $this->viewportFlow && $fragment === $this->viewportFlow;
        $this->viewportFlow = null;
        if ($this->flowOffsets) {
            $fragment = FlowWitness::flowFragment($fragment, $this->flowOffsets);
        }
        $anchorSource = null;
        $deferred = false;
        if (isset($this->positionedBoxes[$fragment])) {
            $deferred = $this->deferNestedLayers && $this->laidOutAgain($this->positionedBoxes[$fragment][0]);
            $fragment = $this->placePositioned($fragment, $containing, $anchor, $fixedContaining, $referenceOverride, $anchorSource);
        }
        $overflowX = ComputedValues::overflowAxis($fragment->style, false);
        $overflowY = ComputedValues::overflowAxis($fragment->style, true);
        if ('static' !== ($fragment->style['position'] ?? 'static') || Containment::fixed($fragment->style)) {
            $containing = $fragment->scroll->port ?? (isset($fragment->style['-renderer-content-area']) && 'inline' === ($fragment->style['display'] ?? null) && !isset($fragment->style['-renderer-decoration-before']) ? self::inlinePaddingBox($fragment) : $fragment->getPaddingBox());
        }
        if (Containment::fixed($fragment->style)) {
            $fixedContaining = $containing;
        }
        $font = $this->units->font($fragment->style, []);
        $transform = Transform::resolve($fragment->style, $fragment->bounds, fn (string $value, bool $vertical): ?float => $this->units->length($value, $vertical ? $fragment->bounds->height : $fragment->bounds->width, $font, 'transform', $vertical));
        $parentMatrix = null !== $fragment->topLayer ? [1.0, 0.0, 0.0, 1.0, 0.0, 0.0] : $parentMatrix;
        $matrix = null === $transform ? $parentMatrix : Geometry::multiply($parentMatrix, $transform);
        $children = [];
        $descendantSticky = false;
        // Without nested layers to defer (no anchored layer being laid out), nothing is deferred: skip the checks
        if ($defer = $this->deferNestedLayers) {
            $scrolls = $viewport || \in_array($overflowX, ['auto', 'scroll', 'hidden'], true) || \in_array($overflowY, ['auto', 'scroll', 'hidden'], true);
            if ($deferred && !$scrolls) {
                // Its layer lays it out again with its subtree, which the anchor pass reads only then: see AnchorLayout
                $children = $fragment->children;
            } elseif ($scrolls) {
                // The overflow of a scroll container is that of its subtree
                $deferred = $this->deferNestedLayers = false;
            } else {
                $deferred = false;
            }
        }
        foreach ($deferred ? [] : $fragment->children as $child) {
            $childSticky = false;
            $numericContent = 'numeric-content' === $child->pseudoElement && null === $child->node && $fragment->node instanceof \Dom\Element && Namespaces::HTML === $fragment->node->namespaceURI && (\in_array($fragment->node->localName, ['progress', 'meter'], true) || 'input' === $fragment->node->localName && 'range' === strtolower($fragment->node->getAttribute('type') ?? 'text'));
            $children[] = $this->position($child, $containing, 'picker' === $child->pseudoElement ? PaintGeometry::transformedBounds($fragment->bounds, $matrix) : null, $matrix, $fixedContaining, $numericContent ? $fragment->getContentBox() : null, $childSticky);
            $descendantSticky = $descendantSticky || $childSticky;
        }
        $this->deferNestedLayers = $defer;
        $pendingSticky = 'sticky' === ($fragment->style['position'] ?? 'static') || $descendantSticky;
        if (null !== $fragment->topLayer || 'fixed' === ($fragment->style['position'] ?? 'static')) {
            $pendingSticky = false;
        }

        $scroll = null;
        $viewportOffset = null;
        if ($viewport) {
            [$scroll, $children, $fragment, $viewportOffset] = $this->viewportScroll($fragment, $children, $descendantSticky);
            $pendingSticky = false;
        } elseif (\in_array($overflowX, ['auto', 'scroll', 'hidden'], true) || \in_array($overflowY, ['auto', 'scroll', 'hidden'], true)) {
            [$scroll, $children] = $this->scrolledChildren($fragment, $children, $overflowX, $overflowY, $descendantSticky);
            // Even a fitting hidden/auto port establishes the nearest sticky boundary.
            $pendingSticky = 'sticky' === ($fragment->style['position'] ?? 'static');
        }
        $borderImage = $fragment->borderImage;
        if (null === $borderImage && 'none' !== ($fragment->style['border-image-source'] ?? 'none')) {
            $sources = $this->paintGeometry->backgrounds(array_replace($fragment->style, ['background-image' => $fragment->style['border-image-source'], 'background-origin' => 'border-box', 'background-size' => '100% 100%', 'background-position' => '0% 0%', 'background-repeat' => 'no-repeat']), $fragment->bounds, $font);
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
        $outline = \in_array($style['outline-style'] ?? 'none', ['none', 'hidden'], true) ? null : $this->outlineGeometry($style, $fragment->bounds, $font);
        if (isset($style['border-radius']) || isset($style['border-top-left-radius']) || isset($style['border-top-right-radius']) || isset($style['border-bottom-right-radius']) || isset($style['border-bottom-left-radius'])) {
            $style = $this->usedRadii($style, $fragment->bounds, $font);
        }

        $shadows = isset($style['box-shadow']) || isset($style['text-shadow']) ? $this->shadowGeometry($style, $font) : null;

        if (str_contains(strtolower($style['filter'] ?? ''), 'drop-shadow(')) {
            $style['filter'] = $this->usedFilter($style, $font);
        }

        $backgroundBox = null === $fragment->fieldset ? $fragment : new Fragment(null, $fragment->fieldset->getBorderBox($fragment->bounds), $fragment->style, null, [], null, null, [], null, null, null, null, null, null, null, null, null, null, null, null, null, $fragment->paintOrder);
        $result = new Fragment(
            $fragment->node,
            $fragment->bounds,
            $style,
            $fragment->text,
            $children,
            $fragment->image,
            $transform,
            $this->paintGeometry->backgrounds($fragment->style, $backgroundBox->bounds, $font, $backgroundBox),
            $fragment->run,
            $fragment->pseudoElement,
            $fragment->topLayer,
            $scroll,
            $borderImage,
            $fragment->anchor,
            $fragment->content,
            $fragment->surfaceBackground,
            $outline,
            $shadows,
            $fragment->fieldset,
            $this->paintGeometry->clip($fragment, $font),
            $this->paintGeometry->mask($fragment, $font),
            $fragment->paintOrder,
        );
        if (null !== $viewportOffset) {
            // The root moves with the content it scrolls, while the viewport and its scrollbars stay
            $result = new Fragment(
                $result->node,
                new Rect(
                    $result->bounds->x - $viewportOffset[0],
                    $result->bounds->y - $viewportOffset[1],
                    $result->bounds->width,
                    $result->bounds->height,
                ),
                $result->style,
                $result->text,
                $result->children,
                $result->image,
                null === $result->transform
                    ? null
                    : Transform::moved($result->transform, -$viewportOffset[0], -$viewportOffset[1]),
                $result->backgrounds,
                $result->run,
                $result->pseudoElement,
                $result->topLayer,
                $result->scroll,
                $result->borderImage,
                $result->anchor,
                $result->content,
                $result->surfaceBackground,
                $result->outline,
                $result->shadows,
                $result->fieldset,
                $result->clip,
                $result->mask,
                $result->paintOrder,
            );
        }
        if (null !== $anchorSource) {
            $this->anchorSources[$result] = $anchorSource;
        }
        if ($deferred) {
            $deferredLayers = $this->deferredLayers ??= new \WeakMap();
            $deferredLayers[$result] = true;
            ++$this->deferredCount;
        }

        return $result;
    }

    /**
     * Makes the root the scroller of the viewport, as the scrolling element of its document: the port is the viewport less
     * its scrollbars, and the root moves with the content.
     *
     * @param list<Fragment> $children
     *
     * @return array{ScrollGeometry, list<Fragment>, Fragment, ?array{float, float}} The scroll geometry of the viewport, the
     *                                                                               children scrolled and stuck, the root with
     *                                                                               the overflow it paints with, and the
     *                                                                               offset it moves by, if any
     */
    private function viewportScroll(Fragment $root, array $children, bool $descendantSticky): array
    {
        // Called only for the root while it scrolls the viewport, which has an overflow then
        [$overflowX, $overflowY] = $this->viewportOverflow ?? ['auto', 'auto'];
        $port = $this->viewportPort;
        $font = $this->units->font($root->style, []);
        $margin = $this->units->edges($root->style, 'margin', $port->width, $font);
        $bounds = $root->bounds;
        $extent = PaintGeometry::union($port, new Rect($bounds->x - $margin[3], $bounds->y - $margin[0], max(0.0, $bounds->width + $margin[1] + $margin[3]), max(0.0, $bounds->height + $margin[0] + $margin[2])));
        $fixed = Containment::fixed($root->style);
        foreach ($children as $child) {
            if ('table-border' !== $child->pseudoElement && null !== $overflow = $this->paintGeometry->overflowBounds($child, $this->placements, $fixed)) {
                $extent = PaintGeometry::union($extent, $overflow);
            }
        }
        $policy = null === $this->viewportKey ? ['x' => false, 'y' => false, 'lock-x' => false, 'lock-y' => false, 'horizontal' => 0.0, 'vertical' => 0.0] : $this->scrollbars[$this->viewportKey];
        $scroll = new ScrollGeometry($port, $extent, (float) ($root->style['--html-scroll-x'] ?? 0), (float) ($root->style['--html-scroll-y'] ?? 0), true, true, $this->scrollbarInsets($this->viewportKey), $policy['x'], $policy['y'], $policy['lock-x'] || $policy['lock-y'], [], 'rtl' === ($root->style['direction'] ?? 'ltr'));
        $scroll = $this->snapScroll($root, $children, $scroll);
        if (null !== $this->viewportKey) {
            $this->requiredBars[$this->viewportKey] = [('scroll' === $overflowX || 'auto' === $overflowX && $scroll->maxX > $scroll->minX) && $policy['horizontal'] > 0, ('scroll' === $overflowY || 'auto' === $overflowY && $scroll->maxY > 0) && $policy['vertical'] > 0];
        }
        if ($scroll->offsetX || $scroll->offsetY) {
            $children = array_map(fn (Fragment $child): Fragment => 'table-border' === $child->pseudoElement ? $child : $this->scrollTranslate($child, -$scroll->offsetX, -$scroll->offsetY, $fixed), $children);
        }
        if ($descendantSticky) {
            $padding = $root->getPaddingBox();
            $content = new Rect(
                $padding->x + (float) ($root->style['padding-left'] ?? 0) - $scroll->offsetX,
                $padding->y + (float) ($root->style['padding-top'] ?? 0) - $scroll->offsetY,
                max(
                    0.0,
                    $padding->width - (float) ($root->style['padding-left'] ?? 0)
                    - (float) ($root->style['padding-right'] ?? 0),
                ),
                max(
                    0.0,
                    $padding->height - (float) ($root->style['padding-top'] ?? 0)
                    - (float) ($root->style['padding-bottom'] ?? 0),
                ),
            );
            $children = array_map(fn (Fragment $child): Fragment => $this->stickyPosition($child, $port, $content, $content->width), $children);
        }
        // A viewport with nothing to scroll paints and clips as if it had no scroller
        if ($scroll->maxX > $scroll->minX || $scroll->maxY > 0 || $scroll->horizontalBar || $scroll->verticalBar) {
            $style = ['overflow-x' => $overflowX, 'overflow-y' => $overflowY] + array_diff_key($root->style, ['overflow' => true]);
            $root = $root->with(style: $style);
        }

        return [$scroll, $children, $root, $scroll->offsetX || $scroll->offsetY ? [$scroll->offsetX, $scroll->offsetY] : null];
    }

    /**
     * Whether the anchor pass lays out a positioned box again in its own layer, whatever the anchors: its insets or sizes
     * are anchor functions, which it replaces.
     */
    private function laidOutAgain(Box $box): bool
    {
        foreach (['top', 'right', 'bottom', 'left'] as $property) {
            if (null !== Anchor::edge($box->style[$property] ?? '')) {
                return true;
            }
        }
        foreach (['width', 'height', 'min-width', 'max-width', 'min-height', 'max-height'] as $property) {
            if (null !== Anchor::sizeFunction(trim($box->style[$property] ?? ''), str_ends_with($property, 'height'))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The padding box of an inline box laid out as one fragment, which contains the boxes positioned in it, as in Chrome:
     * from the top of its content area on its first line to the bottom of that area on its last line, by their baselines.
     */
    private static function inlinePaddingBox(Fragment $fragment): Rect
    {
        [$ascent, $descent, $snap] = array_map(floatval(...), explode(' ', $fragment->style['-renderer-content-area'])) + [2 => 0.0];
        $box = $fragment->getPaddingBox();
        $last = LineMetrics::inlineBaselineOffset($fragment);
        $top = $fragment->bounds->y + (LineMetrics::firstBaselineOffset($fragment) ?? $last) - $ascent + $snap - (float) ($fragment->style['padding-top'] ?? 0);
        $bottom = $fragment->bounds->y + $last + $descent + $snap + (float) ($fragment->style['padding-bottom'] ?? 0);

        return new Rect($box->x, $top, $box->width, $bottom - $top);
    }

    /**
     * Lays out a positioned box against its containing block, at the static position its placeholder fragment holds, noting in $anchorSource the box and inherited style of an anchored one.
     */
    private function placePositioned(Fragment $fragment, Rect $containing, ?Rect $anchor, ?Rect $fixedContaining, ?Rect $referenceOverride, ?array &$anchorSource): Fragment
    {
        [$box, $inherited] = $this->positionedBoxes[$fragment];
        $flexArea = $this->positionedBoxes[$fragment][2] ?? null;
        if (null !== $box->anchor || $box->anchorReferences || array_any($box->style, static fn (string $value): bool => str_contains($value, 'anchor(') || str_contains($value, 'anchor-size('))) {
            $anchorSource = [$box, $inherited];
            $this->hasAnchors = true;
            $this->noteAnchorNodes($box);
        }
        $reference = $referenceOverride ?? ('picker' === $box->pseudoElement && null !== $anchor ? $anchor : (null !== $box->topLayer ? $this->viewportPort : ('fixed' === ($box->style['position'] ?? '') ? ($fixedContaining ?? $this->viewportPort) : $containing)));
        $font = $this->units->font($box->style, $inherited);
        $style = $box->style;
        if (null !== $box->topLayer) {
            $style['position'] = 'fixed';
        }
        $left = $this->units->length($style['left'] ?? 'auto', $reference->width, $font, 'left');
        $right = $this->units->length($style['right'] ?? 'auto', $reference->width, $font, 'right');
        $top = $this->units->length($style['top'] ?? 'auto', $reference->height, $font, 'top', true);
        $bottom = $this->units->length($style['bottom'] ?? 'auto', $reference->height, $font, 'bottom', true);
        $source = $box;
        $layout = function () use ($source, &$style, $font, $inherited, $reference, $left, $right, $top, $bottom): Fragment {
            $forcedWidth = $this->positionedWidth($source, $style, $font, $inherited, $reference, $left, $right);
            $insetHeight = LayoutUnits::stretchable($style, 'height') && null !== $top && null !== $bottom ? max(0.0, $reference->height - $top - $bottom) : null;
            // Like Chrome, the insets stretch the margin box
            $forcedHeight = null === $insetHeight ? null : max(0.0, $insetHeight - array_sum(array_intersect_key($this->units->edges($style, 'margin', $reference->width, $font), [0 => true, 2 => true])));
            if (isset($style['aspect-ratio']) && null !== $sized = $this->positionedRatioSize($source, $style, $font, $reference, $left, $right, $insetHeight)) {
                [$forcedWidth, $forcedHeight] = $sized;
            }
            $display = null !== $source->topLayer ? match ($source->display) {
                'inline', 'inline-block' => 'block',
                'inline-flex' => 'flex',
                'inline-grid' => 'grid',
                'inline-table' => 'table',
                default => $source->display,
            } : $source->display;
            $box = $this->copiedBox($source, new Box($source->node, $display, $style, $source->children, $source->text, $source->image, $source->selection, $source->pseudoElement, $source->topLayer, $source->borderImage, $source->anchor, $source->replacedContent, $source->anchorReferences, $source->positionTries, $source->tableSpans));

            return $this->place($box, 0.0, 0.0, $reference->width, $reference->height, $inherited, $forcedWidth, [], $forcedHeight);
        };
        if ($this->anchorRelayout) {
            // Each anchored layer laid out again lays out the positioned boxes nested in it: those the previous layers
            // placed at the same sizes, under the same parent, take that placement, at the origin as each is, and the
            // style their width resolved
            $positionedStyles = $this->positionedStyles ??= new \WeakMap();
            $placed = $this->placementMemo->placement($source, 'positioned '.serialize([$reference->width, $reference->height, $inherited]), static function () use ($layout, &$style, $positionedStyles): Fragment {
                $placed = $layout();
                $positionedStyles[$placed] = $style;

                return $placed;
            });
            $style = $positionedStyles[$placed];
        } else {
            $placed = $layout();
        }
        $x = null !== $left ? $reference->x + $left : (null !== $right ? $reference->x + $reference->width - $right - $placed->bounds->width : (null !== $box->topLayer ? 0.0 : $fragment->bounds->x));
        $y = null !== $top ? $reference->y + $top : (null !== $bottom ? $reference->y + $reference->height - $bottom - $placed->bounds->height : (null !== $box->topLayer ? 0.0 : $fragment->bounds->y));
        $margin = $this->units->edges($style, 'margin', $reference->width, $font);
        if (null !== $flexArea && null === $box->topLayer) {
            [$staticX, $staticY] = $this->absoluteFlexPosition($flexArea, $placed->bounds, $inherited, $style, $margin);
            if (null === $left && null === $right) {
                $x += $staticX;
            }
            if (null === $top && null === $bottom) {
                $y += $staticY;
            }
        }
        [$x, $y] = $this->autoMarginShift($style, $margin, $x, $y, [$left, $right, $top, $bottom], $reference, $placed->bounds);

        return $this->translate($placed, $x, $y);
    }

    /**
     * Like Chrome, a positioned box of an aspect ratio and an automatic width takes its width from its height, the
     * specified one or the one its insets give it, unless an automatic height and both horizontal insets give it a
     * width. Its height then follows its width, as in flow, at least as tall as its content. Null for another box.
     *
     * @param array<string, string> $style
     *
     * @return array{float, null}|null The border-box width, and no forced height
     */
    private function positionedRatioSize(Box $box, array $style, FontStyle $font, Rect $reference, ?float $left, ?float $right, ?float $insetHeight): ?array
    {
        if (null !== $box->image || null !== $box->replacedContent || 'auto' !== strtolower(trim($style['width'] ?? 'auto')) || 'horizontal-tb' !== ($style['writing-mode'] ?? 'horizontal-tb')
            || !LayoutUnits::ratioDisplay($box, null, true) || null === $ratio = LayoutUnits::aspectRatio($box)) {
            return null;
        }
        $margin = $this->units->edges($style, 'margin', $reference->width, $font);
        $height = $this->units->length($style['height'] ?? 'auto', $reference->height, $font, 'height', true);
        if (null === $height && null !== $left && null !== $right) {
            return [max(0.0, $reference->width - $left - $right - $margin[1] - $margin[3]), null];
        }
        if (null === $height && null === $insetHeight) {
            return null;
        }
        $padding = $this->padding($box, $style, $reference->width, $font);
        $borders = $this->units->borders($style, $reference->width, $font);
        $horizontal = $padding[1] + $padding[3] + $borders[1] + $borders[3];
        $vertical = $padding[0] + $padding[2] + $borders[0] + $borders[2];
        $outerHeight = null !== $height ? $height + (LayoutUnits::includesChrome($style, 'height') ? 0.0 : $vertical) : max(0.0, $insetHeight - $margin[0] - $margin[2]);
        $width = LayoutUnits::borderBoxRatio($style) ? $outerHeight * $ratio : max(0.0, $outerHeight - $vertical) * $ratio + $horizontal;
        if ($box->children && 'auto' === strtolower(trim($style['min-width'] ?? 'auto')) && \in_array(ComputedValues::overflowAxis($style, false), ['visible', 'clip'], true)) {
            $width = max($width, $this->minimumWidth($box, $font) + $horizontal);
        }

        return [$this->units->constrain($width, $style, 'width', $reference->width, $font, $horizontal), null];
    }

    /**
     * The width a positioned box of an intrinsic or automatic width takes, if not its specified one.
     *
     * @param array<string, string> $style
     * @param array<string, string> $inherited
     */
    private function positionedWidth(Box $box, array &$style, FontStyle $font, array $inherited, Rect $reference, ?float $left, ?float $right): ?float
    {
        $forcedWidth = null;
        if (preg_match('/^(?:(?:-webkit-|-moz-)?(?:min-content|max-content|fit-content)|fit-content\()/i', $style['width'] ?? 'auto')) {
            $margin = $this->units->edges($style, 'margin', $reference->width, $font);
            $padding = $this->padding($box, $style, $reference->width, $font);
            $borders = $this->units->borders($style, $reference->width, $font);
            $chrome = $padding[1] + $padding[3] + $borders[1] + $borders[3];
            $available = max(0.0, $reference->width - ($left ?? 0.0) - ($right ?? 0.0) - $margin[1] - $margin[3] - $chrome);
            if (null !== $intrinsic = $this->intrinsicKeywordWidth($box, $font, $style['width'], $available, $reference->width, $chrome)) {
                $forcedWidth = $this->layoutMetrics?->constrainLength($intrinsic + $chrome, 'width', false) ?? $intrinsic + $chrome;
            }
        }
        if (null === $box->replacedContent && (!isset($style['width']) || 'auto' === $style['width'])) {
            $margin = $this->units->edges($style, 'margin', $reference->width, $font);
            // An image of an aspect ratio alone fills its containing block, see usedWidth()
            if (null !== $left && null !== $right || isset($style['-renderer-ratio-only']) && 'auto' === ($style['height'] ?? 'auto')) {
                $forcedWidth = max(0.0, $reference->width - ($left ?? 0.0) - ($right ?? 0.0) - $margin[1] - $margin[3]);
            } else {
                $padding = $this->padding($box, $style, $reference->width, $font);
                $borders = $this->units->borders($style, $reference->width, $font);
                $chrome = $padding[1] + $padding[3] + $borders[1] + $borders[3];
                $available = max(0.0, $reference->width - ($left ?? 0.0) - ($right ?? 0.0) - $margin[1] - $margin[3]);
                $forcedWidth = min(max($this->minimumWidth($box, $font) + $chrome, $available), $this->intrinsicWidth($box, $font) + $chrome);
            }
        } elseif (null === $box->replacedContent && null !== $left && null !== $right && LayoutUnits::stretchable($style, 'width')) {
            // Like Chrome, its insets stretch a control of a natural width
            $margin = $this->units->edges($style, 'margin', $reference->width, $font);
            $forcedWidth = max(0.0, $reference->width - $left - $right - $margin[1] - $margin[3]);
        }
        if ('picker' === $box->pseudoElement) {
            $this->hasPickers = true;
            $this->noteAnchorNodes($box);
            if ('100%' === ($style['min-width'] ?? '')) {
                $style['min-width'] = min($reference->width, $this->units->viewportWidth).'px';
            }
            $padding = $this->padding($box, $style, $reference->width, $font);
            $borders = $this->units->borders($style, $reference->width, $font);
            $natural = 0.0;
            foreach ($box->children as $option) {
                $optionFont = $this->units->font($option->style, array_replace($inherited, $style));
                $optionPadding = $this->padding($option, $option->style, $reference->width, $optionFont);
                $optionBorders = $this->units->borders($option->style, $reference->width, $optionFont);
                $natural = max($natural, $this->intrinsicWidth($option, $optionFont) + $optionPadding[1] + $optionPadding[3] + $optionBorders[1] + $optionBorders[3]);
            }
            if (\in_array($style['width'] ?? 'auto', ['auto', 'max-content'], true)) {
                $forcedWidth = min($this->units->viewportWidth, max($reference->width, $natural + $padding[1] + $padding[3] + $borders[1] + $borders[3]));
            }
        }

        return $forcedWidth;
    }

    /**
     * Centers a positioned box with auto margins between its insets, or pushes it to the end. Like Chrome, a box
     * taller than the room between its insets overflows them equally, and centering truncates to a layout unit.
     *
     * @param array<string, string>                 $style
     * @param array{float, float, float, float}     $margin
     * @param array{?float, ?float, ?float, ?float} $insets
     *
     * @return array{float, float}
     */
    private function autoMarginShift(array $style, array $margin, float $x, float $y, array $insets, Rect $reference, Rect $placed): array
    {
        [$left, $right, $top, $bottom] = $insets;
        foreach ([['left', 'right', $left, $right, $reference->width, $placed->width, 3, 1], ['top', 'bottom', $top, $bottom, $reference->height, $placed->height, 0, 2]] as $axis => [$start, $end, $before, $after, $room, $size, $startIndex, $endIndex]) {
            $autoStart = 'auto' === ($style['margin-'.$start] ?? $style['margin'] ?? '0');
            $autoEnd = 'auto' === ($style['margin-'.$end] ?? $style['margin'] ?? '0');
            if (null !== $before && null !== $after && $autoStart) {
                $free = $room - $before - $after - $size - $margin[$startIndex] - $margin[$endIndex];
                $shift = $autoEnd ? $this->units->half(1 === $axis ? $free : max(0.0, $free)) : max(0.0, $free);
                0 === $axis ? $x += $shift : $y += $shift;
            }
        }

        return [$x, $y];
    }

    /** @param array<string, string> $style */
    private function outlineGeometry(array $style, Rect $bounds, FontStyle $font): OutlineGeometry
    {
        $value = $style['outline-width'] ?? 'medium';
        $value = Length::LINE_WIDTHS[strtolower(trim($value))] ?? $value;
        $widthX = max(0.0, $this->units->length($value, $bounds->width, $font, 'outline-width', false) ?? 0.0);
        $offsetX = $this->units->length($style['outline-offset'] ?? '0', $bounds->width, $font, 'outline-offset', false) ?? 0.0;
        $widthY = max(0.0, $this->units->length($value, $bounds->height, $font, 'outline-width', true) ?? 0.0);
        $offsetY = $this->units->length($style['outline-offset'] ?? '0', $bounds->height, $font, 'outline-offset', true) ?? 0.0;

        return new OutlineGeometry($widthX, $widthY, $offsetX, $offsetY);
    }

    /**
     * @param array<string, string> $style
     *
     * @return array<string, string> The style with each corner radius resolved, scaled down so adjacent radii fit their side
     */
    private function usedRadii(array $style, Rect $bounds, FontStyle $font): array
    {
        $radii = [];
        foreach (['top-left', 'top-right', 'bottom-right', 'bottom-left'] as $corner) {
            $property = 'border-'.$corner.'-radius';
            $value = $style[$property] ?? DeclarationExpander::parentValue($style, $property) ?? '0';
            $values = ValueTokenizer::split(implode(' ', Selector::splitTopLevel($value, '/')));
            $radii[] = [max(0.0, $this->units->length($values[0] ?? '0', $bounds->width, $font, $property) ?? 0.0), max(0.0, $this->units->length($values[1] ?? $values[0] ?? '0', $bounds->height, $font, $property, true) ?? 0.0)];
        }
        $factor = 1.0;
        foreach ([[$bounds->width, $radii[0][0] + $radii[1][0]], [$bounds->width, $radii[3][0] + $radii[2][0]], [$bounds->height, $radii[0][1] + $radii[3][1]], [$bounds->height, $radii[1][1] + $radii[2][1]]] as [$extent, $sum]) {
            if ($sum > 0) {
                $factor = min($factor, $extent / $sum);
            }
        }
        foreach (['top-left', 'top-right', 'bottom-right', 'bottom-left'] as $index => $corner) {
            $style['border-'.$corner.'-radius'] = $radii[$index][0] * $factor.'px '.$radii[$index][1] * $factor.'px';
        }

        return $style;
    }

    /** @param array<string, string> $style */
    private function shadowGeometry(array $style, FontStyle $font): ?ShadowGeometry
    {
        $shadowLayers = [[], []];
        foreach (['box-shadow', 'text-shadow'] as $kind => $property) {
            $length = fn (string $value, bool $vertical = false): ?float => $this->units->length($value, 0.0, $font, $property, $vertical, false);
            $layers = ShadowParser::parse($style[$property] ?? 'none', static fn (string $value, bool $positive): bool => (!is_numeric($value) || 0.0 === (float) $value) && null !== ($n = $length($value)) && (!$positive || Length::isMath($value) || $n >= 0), static fn (string $value): bool => \is_array(ColorValue::parse(CurrentColor::replace($value, $style['color'] ?? 'black'))), 1 === $kind);
            foreach ($layers ?? [] as $layer) {
                $shadowLayers[$kind][] = ['x' => $length($layer['x']), 'y' => $length($layer['y'], true), 'blur' => max(0.0, $length($layer['blur'])), 'spread' => $length($layer['spread']), 'color' => $layer['color'] ?? 'currentColor', 'inset' => $layer['inset']] + (null === $layer['color'] ? ['color-omitted' => true] : []);
            }
        }

        return $shadowLayers[0] || $shadowLayers[1] ? new ShadowGeometry(...$shadowLayers) : null;
    }

    /**
     * @param array<string, string> $style
     *
     * @return string The filter with its drop shadows and amounts resolved
     */
    private function usedFilter(array $style, FontStyle $font): string
    {
        $length = fn (string $value, bool $vertical): ?float => (!$this->allowUnitlessLengths && is_numeric($value) && 0.0 !== (float) $value) || str_contains($value, '%') ? null : $this->units->length($value, 0.0, $font, 'filter', $vertical, false);
        $effects = Filter::effects($style['filter'], $length, $style['color'] ?? 'black');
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

        return $parts ? implode(' ', $parts) : 'none';
    }

    /**
     * @param list<Fragment> $children
     *
     * @return array{ScrollGeometry, list<Fragment>} The scroll geometry of a scroll container, and its children scrolled and stuck
     */
    private function scrolledChildren(Fragment $fragment, array $children, string $overflowX, string $overflowY, bool $descendantSticky): array
    {
        $scrollX = \in_array($overflowX, ['auto', 'scroll', 'hidden'], true);
        $scrollY = \in_array($overflowY, ['auto', 'scroll', 'hidden'], true);
        $port = $fragment->scroll->port ?? $fragment->getPaddingBox();
        $extent = null === $fragment->scroll ? $port : PaintGeometry::union($port, $fragment->scroll->content);
        foreach ($children as $child) {
            if ('table-border' === $child->pseudoElement) {
                continue;
            }
            if (null !== $overflow = $this->paintGeometry->overflowBounds($child, $this->placements, Containment::fixed($fragment->style))) {
                $extent = PaintGeometry::union($extent, $overflow);
            }
        }
        $scroll = new ScrollGeometry(
            $port,
            $extent,
            $scrollX ? (float) ($fragment->style['--html-scroll-x'] ?? 0) : 0.0,
            $scrollY ? (float) ($fragment->style['--html-scroll-y'] ?? 0) : 0.0,
            $scrollX,
            $scrollY,
            $fragment->scroll->reserved ?? [0.0, 0.0, 0.0, 0.0],
            $fragment->scroll->horizontalBar ?? false,
            $fragment->scroll->verticalBar ?? false,
            $fragment->scroll->cycleResolved ?? false,
            [],
            'rtl' === ($fragment->style['direction'] ?? 'ltr'),
        );
        $scroll = $this->snapScroll($fragment, $children, $scroll);
        if (isset($fragment->style['-renderer-scrollbar-key'])) {
            $key = (int) $fragment->style['-renderer-scrollbar-key'];
            $policy = $this->scrollbars[$key];
            $this->requiredBars[$key] = [('scroll' === $overflowX || 'auto' === $overflowX && $scroll->maxX > $scroll->minX) && $policy['horizontal'] > 0, ('scroll' === $overflowY || 'auto' === $overflowY && $scroll->maxY > 0) && $policy['vertical'] > 0];
        }
        if ($scroll->offsetX || $scroll->offsetY) {
            $fixed = Containment::fixed($fragment->style);
            $children = array_map(fn (Fragment $child): Fragment => 'table-border' === $child->pseudoElement ? $child : $this->scrollTranslate($child, -$scroll->offsetX, -$scroll->offsetY, $fixed), $children);
        }
        if ($descendantSticky) {
            $content = new Rect($scroll->content->x - $scroll->offsetX, $scroll->content->y - $scroll->offsetY, $scroll->content->width, $scroll->content->height);
            $children = array_map(fn (Fragment $child): Fragment => $this->stickyPosition($child, $scroll->port, $content, $fragment->getContentBox()->width), $children);
        }

        return [$scroll, $children];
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
            $fragments[$index] = new Fragment(
                $fragment->node,
                $fragment->bounds,
                $fragment->style,
                $fragment->text,
                $fragment->children,
                $fragment->image,
                $fragment->transform,
                $fragment->backgrounds,
                new TextRun($run->start, $run->end, $selection, $run->sourceOffsets, $run->caretPositions),
                $fragment->pseudoElement,
                $fragment->topLayer,
                $fragment->scroll,
                $fragment->borderImage,
                $fragment->anchor,
                $fragment->content,
                $fragment->surfaceBackground,
                $fragment->outline,
                $fragment->shadows,
                $fragment->fieldset,
                $fragment->clip,
                $fragment->mask,
                $fragment->paintOrder,
            );
        }

        return $fragments;
    }

    private function scrollTranslate(Fragment $fragment, float $x, float $y, bool $localFixed = false): Fragment
    {
        // Anchors read the copies of their sources while laying out, so a page with them copies at once
        if (!$this->hasAnchors && !$this->hasPickers && !\count($this->anchorSources)) {
            return LazyTranslation::translate($fragment, $x, $y, $localFixed);
        }
        if (!LazyTranslation::moves($fragment, $localFixed)) {
            return $fragment;
        }
        $result = LazyTranslation::create($fragment, $x, $y, $localFixed, $this->scrollTranslate(...));
        LazyTranslation::build($result);
        if (isset($this->anchorSources[$fragment])) {
            $this->anchorSources[$result] = $this->anchorSources[$fragment];
        }

        return $result;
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
                if ('none' !== $before->display && null === $before->topLayer && !Box::isAbsolutelyPositioned($before->style) && \in_array($side, ['left', 'right'], true) && ('both' === $clear || $clear === $side)) {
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
                if ('none' === $before->display || null !== $before->topLayer || Box::isAbsolutelyPositioned($before->style)) {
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
                $beforeFont = $this->units->font($before->style, [
                    'font-family' => $parentFont->family,
                    'font-size' => \sprintf('%.17Hpx', $parentFont->size),
                    'line-height' => \sprintf('%.17Hpx', $parentFont->lineHeight),
                    'font-weight' => \sprintf('%.17H', $parentFont->weight),
                    'direction' => $parentFont->direction,
                    'font-style' => $parentFont->style,
                    'font-variant-caps' => $parentFont->variantCaps,
                    'font-variant-numeric' => $parentFont->variantNumeric,
                    'font-variant-position' => $parentFont->variantPosition,
                    'letter-spacing' => \sprintf('%.17Hpx', $parentFont->letterSpacing),
                    'word-spacing' => \sprintf('%.17Hpx', $parentFont->wordSpacing),
                ]);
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

    private function isCaption(Box $box): bool
    {
        return 'table-caption' === $box->display;
    }

    private function captionedTable(Box $box, array $style, float $x, float $y, float $availableWidth, float $availableHeight, array $inherited, ?float $forcedWidth, ?float $forcedHeight, float $lengthWidth): Fragment
    {
        $font = $this->units->font($style, $inherited);
        $margin = $this->units->edges($style, 'margin', $lengthWidth, $font);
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
            $captionFont = $this->units->font($child->style, $style);
            $padding = $this->padding($child, $child->style, $lengthWidth, $captionFont);
            $border = $this->units->borders($child->style, $lengthWidth, $captionFont);
            $captionMargin = $this->units->edges($child->style, 'margin', $lengthWidth, $captionFont);
            $minimum = max($minimum, $this->minimumWidth($child, $captionFont) + $padding[1] + $padding[3] + $border[1] + $border[3] + $captionMargin[1] + $captionMargin[3]);
            'bottom' === ($child->style['caption-side'] ?? $style['caption-side'] ?? 'top') ? $bottom[] = $child : $top[] = $child;
        }
        $gridStyle = array_replace($style, [
            'overflow' => 'visible',
            'overflow-x' => 'visible',
            'overflow-y' => 'visible',
            'scrollbar-gutter' => 'auto',
            'margin' => '0',
            'margin-top' => '0',
            'margin-right' => '0',
            'margin-bottom' => '0',
            'margin-left' => '0',
            'position' => 'static',
            'float' => 'none',
            'transform' => 'none',
            'translate' => 'none',
            'rotate' => 'none',
            'scale' => 'none',
            'opacity' => '1',
            'z-index' => 'auto',
        ]);
        unset($gridStyle['-renderer-scrollbar-key']);
        $gridStyle = array_diff_key($gridStyle, array_flip(BoxBuilder::SCROLL_HINTS));
        $gridBox = $this->copiedBox($box, new Box($box->node, $box->display, $gridStyle, $gridChildren, $box->text, $box->image, $box->selection, 'table-grid', null, $box->borderImage));
        $room = max(0.0, $availableWidth - $margin[1] - $margin[3]);
        $grid = $this->place($gridBox, 0.0, 0.0, $room, $availableHeight, $inherited, $forcedWidth, [], $forcedHeight, $lengthWidth);
        if ($grid->bounds->width < $minimum) {
            $padding = $this->padding($gridBox, $gridStyle, $lengthWidth, $font);
            // Collapsed borders add only their outer halves
            $border = $this->outerBorders($gridBox, $gridStyle, $lengthWidth, $font);
            $chrome = $padding[1] + $padding[3] + $border[1] + $border[3];
            $specified = max(0.0, $minimum - ('border-box' === ($gridStyle['box-sizing'] ?? '') ? 0.0 : $chrome));
            $gridStyle['width'] = $gridStyle['min-width'] = $specified.'px';
            $gridBox = $this->copiedBox($box, new Box($box->node, $box->display, $gridStyle, $gridChildren, $box->text, $box->image, $box->selection, 'table-grid', null, $box->borderImage));
            $grid = $this->place($gridBox, 0.0, 0.0, $room, $availableHeight, $inherited, null, [], $forcedHeight, $lengthWidth);
        }
        $x += $margin[3] + $this->tableMarginOffset($box, $style, $inherited, $margin, $availableWidth, $grid->bounds->width);
        $y += $margin[0];
        $offset = 0.0;
        $children = [];
        foreach ([$top, $bottom] as $side => $captions) {
            if (1 === $side) {
                $children[] = $this->translate($grid, $x, $y + $offset);
                $offset += $grid->bounds->height;
            }
            foreach ($captions as $caption) {
                $captionFont = $this->units->font($caption->style, $style);
                $captionMargin = $this->units->edges($caption->style, 'margin', $grid->bounds->width, $captionFont);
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

    private function intrinsicKeywordWidth(Box $box, FontStyle $font, string $value, float $available, float $base, float $chrome = 0.0): ?float
    {
        if (false === stripos($value, 'content')) {
            return null;
        }
        $value = strtolower(trim($value));
        if ('min-content' === $value) {
            return $this->minimumWidth($box, $font);
        }
        if ('max-content' === $value) {
            return $this->intrinsicWidth($box, $font);
        }
        if (preg_match('/^fit-content\((.+)\)$/s', $value, $match)) {
            $available = $this->units->length($match[1], $base, $font, 'width');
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
        return LayoutUnits::aspectRatio($box);
    }

    /** Intrinsic contributions are content-box sizes; percentages need a definite containing axis. */
    private function imageIntrinsicWidth(Box $box, FontStyle $font, ImageResource|ReplacedContentInterface $content, ?float $baseWidth = null, ?float $baseHeight = null): float
    {
        $style = $box->style;
        $intrinsic = null;
        if ($content instanceof ImageResource) {
            $naturalWidth = $content->width;
            $naturalRatio = isset($style['-renderer-no-ratio']) ? null : $content->width / $content->height;
        } else {
            $intrinsic = $content->getIntrinsicSize();
            $naturalWidth = $intrinsic->preferredWidth;
            $naturalRatio = $intrinsic->aspectRatio;
        }
        $padding = $this->padding($box, $style, $baseWidth ?? $this->units->viewportWidth, $font);
        $border = $this->units->borders($style, $baseWidth ?? $this->units->viewportWidth, $font);
        $horizontal = $padding[1] + $padding[3] + $border[1] + $border[3];
        $vertical = $padding[0] + $padding[2] + $border[0] + $border[2];
        $borderBox = 'border-box' === ($style['box-sizing'] ?? '');
        $widthValue = $style['width'] ?? 'auto';
        $width = null === $baseWidth && str_contains($widthValue, '%') ? null : $this->units->length($widthValue, $baseWidth ?? $this->units->viewportWidth, $font, 'width');
        if (null !== $width) {
            return max(0.0, $width - ($borderBox ? $horizontal : 0.0));
        }
        $heightValue = $style['height'] ?? 'auto';
        $height = null === $baseHeight && str_contains($heightValue, '%') ? null : $this->units->length($heightValue, $baseHeight ?? $this->units->viewportHeight, $font, 'height', true);
        $ratio = $this->imageRatio($box);
        $heightStyle = $style;
        if (null === $baseHeight) {
            foreach (['min-height', 'max-height'] as $property) {
                if (str_contains($heightStyle[$property] ?? '', '%')) {
                    unset($heightStyle[$property]);
                }
            }
        }
        if (null === $height && isset($style['-renderer-ratio-only'])) {
            // Its min-content and max-content widths are 0
            return 0.0;
        }
        if (null === $height) {
            $naturalWidth = null !== $intrinsic ? $naturalWidth : ($this->units->length($naturalWidth.'px', $baseWidth ?? $this->units->viewportWidth, $font, 'width') ?? 0.0);
            if (\in_array($heightStyle['min-height'] ?? 'auto', ['auto', '0', '0px'], true) && \in_array($heightStyle['max-height'] ?? 'none', ['none', 'auto'], true)) {
                return $naturalWidth;
            }
            if (null !== $ratio && $borderBox) {
                $borderHeight = ($naturalWidth + $horizontal) / $ratio;
            } else {
                $naturalHeight = null !== $intrinsic && null === $ratio ? $intrinsic->height : (null === ($ratio ?? $naturalRatio) ? $this->units->length($content->height.'px', $baseHeight ?? $this->units->viewportHeight, $font, 'height', true) ?? 0.0 : $naturalWidth / ($ratio ?? $naturalRatio));
                $naturalHeight = $this->layoutMetrics?->constrainLength($naturalHeight, 'height', true) ?? $naturalHeight;
                $borderHeight = $naturalHeight + $vertical;
            }
            $bounded = $this->units->constrain($borderHeight, $heightStyle, 'height', $baseHeight ?? $this->units->viewportHeight, $font, $vertical);
            if ($bounded === $borderHeight) {
                return $naturalWidth;
            }
            $borderHeight = $bounded;
        } else {
            $borderHeight = $this->units->constrain($height + ($borderBox ? 0.0 : $vertical), $heightStyle, 'height', $baseHeight ?? $this->units->viewportHeight, $font, $vertical);
        }
        if (null === $intrinsic && null === ($ratio ?? $naturalRatio)) {
            // Without an aspect ratio, its height leaves its natural width
            return $this->units->length($naturalWidth.'px', $baseWidth ?? $this->units->viewportWidth, $font, 'width') ?? 0.0;
        }
        $width = null !== $ratio && $borderBox ? max(0.0, $borderHeight * $ratio - $horizontal) : max(0.0, $borderHeight - $vertical) * ($ratio ?? $naturalRatio);

        return $this->layoutMetrics?->constrainLength($width, 'width', false) ?? $width;
    }

    private function measuredIntrinsicWidth(Box $box, FontStyle $font, ?array &$paragraphMeasurement, float $inlineAdvance, ?float $inlineBase): float
    {
        if (null !== $known = $this->knownIntrinsicWidth($box, $font, false)) {
            return $known;
        }
        if (null !== $inlineBase && !$this->inlineDecoration($box, $box->style)) {
            $inlineBase = null;
        }
        if (null !== $contained = $this->units->containedSize($box->style, false, $this->units->viewportWidth, $font)) {
            return $contained;
        }
        if (null !== $box->replacedContent) {
            return null !== $box->replacedContent->getIntrinsicSize()->aspectRatio ? $this->imageIntrinsicWidth($box, $font, $box->replacedContent) : $box->replacedContent->getIntrinsicSize()->preferredWidth;
        }
        if (null !== $box->image) {
            return $this->imageIntrinsicWidth($box, $font, $box->image);
        }
        if (null !== $tableWidth = $this->tableIntrinsicWidth($box, $font, false)) {
            return $tableWidth;
        }
        $indent = isset($box->style['text-indent']) ? $this->textIndent($box, $box->style, 0.0, $font) : null;
        $text = $box->text ?? ($box->node instanceof \Dom\Text ? $box->node->textContent : null);
        if (null !== $text) {
            return $this->textIntrinsicWidth($box, $text, $font, $paragraphMeasurement, $inlineAdvance, $indent);
        }
        $width = $inline = 0.0;
        $indentFirst = true;
        $hasInline = false;
        $flexItems = 0;
        $base = $inlineBase ?? $this->intrinsicContentBase($box, $font);
        $blockFlow = \in_array($box->display, ['block', 'flow-root', 'list-item', 'inline', 'inline-block', 'table-cell', 'table-caption'], true);
        $inlineBox = InlineFormatting::inlineBox($box);
        $children = 'plaintext' === ($box->style['unicode-bidi'] ?? 'normal') ? $this->plaintextChildren($box) : $box->children;
        if ($blockFlow) {
            $children = $this->preservedChildren($children);
        }
        // A space after a space collapses across inline boundaries, out-of-flow boxes and floats, as in the lines
        if ($blockFlow && !$inlineBox) {
            $children = InlineFormatting::collapseWhitespace($children, $this->copiedBox(...), $box->style['white-space'] ?? 'normal');
        }
        // Like Chrome, the texts of a line that continue one shaped run take their advances in it
        $kerning = $this->textMeasurer instanceof RunContextTextMeasurerInterface && $blockFlow && !$inlineBox ? $this->intrinsicKerning($children, $font) : null;
        $segment = 0;
        $floatItems = $this->onlyFloats($box, $children) ? [] : null;
        $mixed = null;
        $mixedChecked = null !== $floatItems;
        $mixedPrefixSafe = true;
        $mixedPrefixInline = $mixedPrefixWidth = 0.0;
        $position = -1;
        $rowFlex = \in_array($box->display, ['flex', 'inline-flex'], true) && !str_starts_with($box->style['flex-direction'] ?? 'row', 'column');
        $horizontal = 'horizontal-tb' === ($box->style['writing-mode'] ?? 'horizontal-tb');
        // A column flex container is as wide as its widest item, a grid as its columns
        $columnFlex = $horizontal && !$rowFlex && \in_array($box->display, ['flex', 'inline-flex'], true) && 'nowrap' === ($box->style['flex-wrap'] ?? 'nowrap');
        $gridItems = $horizontal && \in_array($box->display, ['grid', 'inline-grid'], true) ? [] : null;
        $lineItems = [];
        foreach ($children as $child) {
            ++$position;
            if (isset($box->style['text-indent'])) {
                $child = $this->indentFlexBox($child, $box->style);
            }
            if ($blockFlow && 'line-break' === $child->display) {
                $width = max($width, $inline + ($kerning[$segment++] ?? 0.0) - $this->trailingSpaceWidth($lineItems, $box->style['white-space'] ?? 'normal', $base, $inlineAdvance, $inlineBase));
                $lineItems = [];
                $inline = 0.0;
                $hasInline = false;
                $indentFirst = false;
                continue;
            }
            if (self::outsideMarker($box, $child)) {
                continue;
            }
            if ('none' === $child->display || null !== $child->topLayer || Box::isAbsolutelyPositioned($child->style)) {
                continue;
            }
            if (null === $floatItems && !$mixedChecked && \in_array($child->style['float'] ?? 'none', ['left', 'right'], true)) {
                $mixedChecked = true;
                if ($mixedPrefixSafe && null !== $mixed = $this->mixedFloatFacts($box, $children, $position, $font)) {
                    $mixedPrefixInline = $inline;
                    $mixedPrefixWidth = $width;
                }
            }
            ++$flexItems;
            $childFont = $this->childFont($child, $font);
            $inflexibleBasis = $rowFlex && 'horizontal-tb' === ($box->style['writing-mode'] ?? 'horizontal-tb') ? $this->inflexibleBasis($child, $childFont, $base) : null;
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
            if ('ruby-pair' === $box->display || $columnFlex) {
                $width = max($width, $outer);
                continue;
            }
            if (null !== $gridItems) {
                $gridItems[] = [$child, $outer];
            }
            if (!$blockFlow || \in_array($child->display, ['inline', 'inline-block', 'inline-flex', 'inline-grid', 'inline-table', 'ruby', 'ruby-pair'], true) || \in_array($child->style['float'] ?? 'none', ['left', 'right'], true)) {
                if (!$hasInline && null !== $indent && 'none' === ($child->style['float'] ?? 'none')) {
                    $inline += $indent[$indentFirst || $indent[2] ? 0 : 1];
                    $hasInline = true;
                }
                if ($blockFlow) {
                    $lineItems[] = [$child, $childFont, $outer, $inline];
                }
                $inline += $outer;
            } else {
                $width = max($width, $inline + ($kerning[$segment++] ?? 0.0) - $this->trailingSpaceWidth($lineItems, $box->style['white-space'] ?? 'normal', $base, $inlineAdvance, $inlineBase), $outer);
                $lineItems = [];
                $inline = 0.0;
                $hasInline = false;
                $indentFirst = false;
            }
        }
        $floatWidth = null === $floatItems ? null : $this->floatItemsWidth($floatItems);
        if (null !== $mixed && $mixedPrefixSafe && ($mixedPrefixInline > 0.0 || array_any($mixed, static fn (array $item): bool => 'inline' === $item[0] && $item[2] > 0.0)) && null !== $preferred = $this->mixedFloatWidth($mixed, $mixedPrefixInline, $mixedPrefixWidth)) {
            return $preferred;
        }
        if ($gridItems && null !== $gridWidth = $this->gridLayout()->maxContentWidth($this, $box, $gridItems, $box->style, $font)) {
            return $gridWidth;
        }
        if ($rowFlex && $flexItems > 1) {
            $inline += ($flexItems - 1) * FlexGeometry::gap($this->units, $box->style, true, $base ?? 0.0, $font, false);
        }

        // Like Chrome, a line of a block ends without the spaces that collapse at its end, which an inline box leaves to the line it is on
        $inline += $kerning[$segment] ?? 0.0;
        if (!$inlineBox) {
            $inline -= $this->trailingSpaceWidth($lineItems, $box->style['white-space'] ?? 'normal', $base, $inlineAdvance, $inlineBase);
        }

        return $floatWidth ?? max($width, $inline);
    }

    /**
     * How much the texts of each line of the max-content width of a block container change in the runs that they
     * continue, as InlineKerning gives them on its lines: the lines are those its forced breaks and blocks end, and
     * null when a forced break inside an inline box or a preserved newline cuts one.
     *
     * @param list<Box> $children
     *
     * @return list<float>|null
     */
    private function intrinsicKerning(array $children, FontStyle $font): ?array
    {
        $leaves = [];
        $segment = 0;
        foreach ($children as $child) {
            if ('line-break' === $child->display) {
                $leaves[] = null;
                ++$segment;
            } elseif (!\in_array($child->display, ['inline', 'inline-block', 'inline-flex', 'inline-grid', 'inline-table', 'ruby', 'ruby-pair'], true) && 'none' === ($child->style['float'] ?? 'none') && 'none' !== $child->display && null === $child->topLayer && !Box::isAbsolutelyPositioned($child->style) && 'marker' !== $child->pseudoElement) {
                $leaves[] = null;
                ++$segment;
            } elseif (!$this->kerningLeaves($child, $this->childFont($child, $font), [], $segment, $leaves)) {
                return null;
            }
        }
        $count = \count($leaves);
        $joined = [];
        for ($index = 1; $index < $count; ++$index) {
            if (null !== $leaves[$index - 1] && null !== $leaves[$index] && $leaves[$index - 1][2] === $leaves[$index][2] && $this->continuesRun($leaves[$index - 1][3], $leaves[$index][3])) {
                $joined[$index] = true;
            }
        }
        $kerning = [];
        foreach ($joined ? $leaves : [] as $index => $leaf) {
            if (null === $leaf || !isset($joined[$index]) && !isset($joined[$index + 1])) {
                continue;
            }
            $previous = isset($joined[$index]) && preg_match('/\X$/u', $leaves[$index - 1][0], $match) ? $match[0] : '';
            $next = isset($joined[$index + 1]) && preg_match('/^\X/u', $leaves[$index + 1][0], $match) ? $match[0] : '';
            if (null === $delta = $this->units->runKerning($previous, $leaf[0], $next, $leaf[1])) {
                return null;
            }
            $kerning[$leaf[4]] = ($kerning[$leaf[4]] ?? 0.0) + $delta;
        }

        return $kerning;
    }

    /**
     * Lists the texts of an inline-level box in order, with their font, its key, the inline boxes around them and their
     * line, and null for what ends a run; false when a forced break or a preserved newline cuts the line.
     *
     * @param list<array{Box, bool, bool}>                                                                                         $path
     * @param list<array{string, FontStyle, int|string, list<array{Box, bool, bool}>, int, \Dom\Node|null, bool, bool, bool}|null> $leaves
     */
    private function kerningLeaves(Box $box, FontStyle $font, array $path, int $segment, array &$leaves): bool
    {
        if (null === $item = $this->kerningItem($box, $font)) {
            return true;
        }
        if ('break' === $item[0]) {
            return false;
        }
        if ('text' === $item[0]) {
            if (null !== $leaf = $item[1]) {
                $leaf[3] = null === $item[2] ? $path : [...$path, $item[2]];
                $leaf[4] = $segment;
            }
            $leaves[] = $leaf;

            return true;
        }
        $path[] = $item[1];
        foreach ($item[2] as [$child, $childFont]) {
            if (!$this->kerningLeaves($child, $childFont, $path, $segment, $leaves)) {
                return false;
            }
        }

        return true;
    }

    /**
     * What an inline-level box gives the shaped runs of its line, null when nothing: its text, with its font, the key of
     * its font, its node and whether it starts, ends and cuts the data of its node at a space, or null for what ends a
     * run, with the box around it when that is generated; a forced break or a preserved newline; or the boxes it holds,
     * with their fonts, inside the edges of an inline box.
     *
     * @return array{'text', array{string, FontStyle, int|string, list<array{Box, bool, bool}>, int, \Dom\Node|null, bool, bool, bool}|null, array{Box, bool, bool}|null}|array{'break'}|array{'box', array{Box, bool, bool}, list<array{Box, FontStyle}>}|null
     */
    private function kerningItem(Box $box, FontStyle $font): ?array
    {
        if ('none' === $box->display || 'marker' === $box->pseudoElement && 'inside' !== ($box->style['list-style-position'] ?? 'outside')) {
            return null;
        }
        if ('line-break' === $box->display) {
            return ['break'];
        }
        // A part of a decorated box cut into lines holds the texts laid out in it, as one when it holds a single text;
        // its end edges, which a word joiner stands for, end the run
        $node = $box->node;
        if (null !== $continuation = $this->inlineContinuations[$box] ?? null) {
            if (null === $node || 1 !== \count($continuation->children) || !$continuation->children[0]->node instanceof \Dom\Text) {
                return ['text', null, null];
            }
            $node = $continuation->children[0]->node;
        }
        if (null !== $box->text || $box->node instanceof \Dom\Text) {
            // The text of a generated box is inside its edges, as in its own inline box
            $entry = $box->node instanceof \Dom\Text ? null : $this->kerningBox($box, $font);
            $text = LineBreaker::preparedWhitespace($box->text ?? $box->node->textContent, $box->style);
            if (!\in_array($box->style['white-space'] ?? 'normal', ['normal', 'nowrap'], true)) {
                return str_contains($text, "\n") ? ['break'] : ['text', null, $entry];
            }
            if ('1' === ($box->style['-renderer-collapse-leading-space'] ?? null)) {
                $text = ltrim($text, " \t\r\n\f");
            }
            $font = LineBreaker::paragraphFont($font, 'ltr');
            if ('' === $text) {
                return null;
            }
            // A text that a soft hyphen may break is not kerned across its edges
            if ($box->children || 0.0 !== $font->letterSpacing || str_contains($text, "\t") || str_contains($text, "\u{00AD}") || $node instanceof \Dom\Text && str_contains($node->data, "\u{00AD}") || preg_match('/[\p{Hebrew}\p{Arabic}\p{Syriac}\p{Thaana}\p{Nko}\p{Samaritan}\p{Mandaic}\x{200F}\x{202B}\x{202E}\x{2067}]/u', $text) || null === $key = $this->units->fontKey($font)) {
                return ['text', null, $entry];
            }

            return ['text', [$text, $font, $key, [], 0, $node, ...($node instanceof \Dom\Text && null !== $box->text ? ($this->textParts ??= new TextPartIndex())->edges($node, $text, '1' === ($box->style['-renderer-collapse-leading-space'] ?? null)) : [true, true, true])], $entry];
        }
        if ('inline' !== $box->display || null !== $box->image || null !== $box->replacedContent || '1' === ($box->style['-renderer-atomic-inline'] ?? null) || 'none' !== ($box->style['float'] ?? 'none') || null !== $box->topLayer || Box::isAbsolutelyPositioned($box->style) || isset($this->inlineContinuations[$box])) {
            return ['text', null, null];
        }

        return ['box', $this->kerningBox($box, $font), array_map(fn (Box $child): array => [$child, $this->childFont($child, $font)], $box->children)];
    }

    /**
     * The kerning of the lines of a flow, as the max-content width counts it.
     */
    private function lineKerning(): LineKerning
    {
        return $this->lineKerning ??= new LineKerning($this->kerningItem(...), fn (Box $box, array $inherited): FontStyle => $this->units->font($box->style, $inherited), $this->units->runKerning(...));
    }

    /**
     * How much the words that two joined inline boxes end and start change in the shaped run they continue, when nothing
     * ends it between them.
     */
    private function wordKerning(Box $before, FontStyle $beforeFont, Box $after, FontStyle $afterFont): float
    {
        if (null === $texts = $this->lineKerning()->across($before, $beforeFont, $after, $afterFont)) {
            return 0.0;
        }
        [$first, $second] = $texts;
        $end = substr($first[0], (int) strrpos(' '.$first[0], ' '));
        $start = strstr($second[0].' ', ' ', true);
        if ('' === $end || '' === $start || !preg_match('/\X$/u', $end, $last) || !preg_match('/^\X/u', $start, $next)) {
            return 0.0;
        }

        return ($this->units->runKerning('', $end, $next[0], $first[1]) ?? 0.0) + ($this->units->runKerning($last[0], $start, '', $second[1]) ?? 0.0);
    }

    /**
     * An inline box around texts, and whether its start and its end side end the runs through them: an edge, margin,
     * border or padding, or a shift off the baseline.
     *
     * @return array{Box, bool, bool}
     */
    private function kerningBox(Box $box, FontStyle $font): array
    {
        if ('baseline' !== ($box->style['vertical-align'] ?? 'baseline') || isset($box->style['-renderer-baseline-shift'])) {
            return [$box, true, true];
        }
        $margin = $this->units->edges($box->style, 'margin', 0.0, $font);
        $padding = $this->units->edges($box->style, 'padding', 0.0, $font);
        $borders = $this->units->borders($box->style, 0.0, $font);
        $left = 0.0 !== $margin[3] + $padding[3] + $borders[3];
        $right = 0.0 !== $margin[1] + $padding[1] + $borders[1];

        return 'rtl' === ($box->style['direction'] ?? 'ltr') ? [$box, $right, $left] : [$box, $left, $right];
    }

    /**
     * Whether nothing ends a run between two texts: no edge of the inline boxes that the first closes and the second
     * opens, which keep them on one baseline.
     *
     * @param list<array{Box, bool, bool}> $first
     * @param list<array{Box, bool, bool}> $second
     */
    private function continuesRun(array $first, array $second): bool
    {
        $common = 0;
        while (isset($first[$common], $second[$common]) && $first[$common][0] === $second[$common][0]) {
            ++$common;
        }
        // The end sides of the boxes the first text closes, the start sides of those the second opens
        for ($index = \count($first) - 1; $index >= $common; --$index) {
            if ($first[$index][2]) {
                return false;
            }
        }
        for ($index = \count($second) - 1; $index >= $common; --$index) {
            if ($second[$index][1]) {
                return false;
            }
        }

        return true;
    }

    /**
     * The width of the collapsible spaces a line of inline content ends with, which Chrome removes before a forced
     * break and at the end of the block, as it lays the line out.
     *
     * @param list<array{Box, FontStyle, float, float}> $items The inline-level children on the line, their fonts, outer widths and the advance before them
     */
    private function trailingSpaceWidth(array $items, string $whiteSpace, ?float $base, float $inlineAdvance, ?float $inlineBase): float
    {
        $width = 0.0;
        for ($index = \count($items) - 1; $index >= 0; --$index) {
            [$child, $childFont, $outer, $before] = $items[$index];
            // Floats and empty inline boxes are no content that keeps the spaces before them
            if ('none' !== ($child->style['float'] ?? 'none') || 0.0 === $outer && 'inline' === $child->display && null === $child->image && null === $child->replacedContent && '' === ($child->text ?? '')) {
                continue;
            }
            if (InlineFormatting::collapsibleWhitespace($child, $whiteSpace)) {
                $width += $outer;
                continue;
            }
            if ('inline' === $child->display && InlineFormatting::hasCollapsibleTrailingSpace($child, $whiteSpace)) {
                $width += $outer - $this->intrinsicChildContribution($this->measuredBoundary($child, true, $whiteSpace), $childFont, $base, false, $inlineAdvance + $before, null, $inlineBase);
            }
            break;
        }

        return max(0.0, $width);
    }

    /**
     * The intrinsic width of the boxes sized apart from their content: option labels, inline continuations and fieldsets.
     */
    private function knownIntrinsicWidth(Box $box, FontStyle $font, bool $minimum): ?float
    {
        if (isset($box->style['-renderer-option-labels'])) {
            return $this->optionLabelsWidth($box, $font);
        }
        if (null !== $continuation = $this->inlineContinuations[$box] ?? null) {
            return $continuation->bounds->width;
        }
        if (null !== $fieldsetWidth = $this->fieldsetBoxes[$box][$minimum ? 'minimumContentWidth' : 'preferredContentWidth'] ?? null) {
            return $fieldsetWidth;
        }

        return $this->isFieldset($box) ? $this->fieldsetIntrinsic($box, $font, $minimum) : null;
    }

    private function childFont(Box $child, FontStyle $font): FontStyle
    {
        return $this->units->font($child->style, self::fontProperties($font));
    }

    /**
     * The inherited font properties of a resolved font.
     *
     * @return array<string, string>
     */
    private static function fontProperties(FontStyle $font): array
    {
        return [
            'font-family' => $font->family,
            'font-size' => $font->size.'px',
            'line-height' => $font->lineHeight.'px',
            'font-weight' => (string) $font->weight,
            'direction' => $font->direction,
            'font-style' => $font->style,
            'font-variant-caps' => $font->variantCaps,
            'font-variant-numeric' => $font->variantNumeric,
            'font-variant-position' => $font->variantPosition,
            'letter-spacing' => $font->letterSpacing.'px',
            'word-spacing' => $font->wordSpacing.'px',
        ];
    }

    /**
     * The intrinsic content width of a table from its columns, like browsers, instead of the sum of its cells: at least
     * the minimum width of its captions. Null for other boxes and for tables whose columns do not decide it.
     */
    private function tableIntrinsicWidth(Box $box, FontStyle $font, bool $minimum): ?float
    {
        if (!\in_array($box->display, ['table', 'inline-table'], true)) {
            return null;
        }
        // The columns of a table are sized from the minimum widths of its cells, which hold those of the tables in them:
        // measured once per font, nested tables cost one measurement per level, not one per level of each ancestor
        $key = null === ($fontKey = $this->units->fontKey($font)) ? null : serialize([$fontKey, $minimum]);
        $widths = null === $key ? null : $this->intrinsicWidths[$key] ??= new \WeakMap();
        if (null !== $known = $widths[$box] ?? null) {
            return false === $known ? null : $known;
        }
        $width = $this->measuredTableWidth($box, $font, $minimum);
        if (null !== $widths && $widths === ($this->intrinsicWidths[$key] ?? null)) {
            $widths[$box] = $width ?? false;
        }

        return $width;
    }

    private function measuredTableWidth(Box $box, FontStyle $font, bool $minimum): ?float
    {
        if (null === $width = $this->tableLayout()->intrinsicWidth($this, $box, array_replace($box->style, self::fontProperties($font)), $font, $minimum)) {
            return null;
        }
        $chrome = null;
        foreach ($box->children as $child) {
            if ('table-caption' === $child->display) {
                // Like Chrome, captions are as wide as the border box of the table
                if (null === $chrome) {
                    $padding = $this->padding($box, $box->style, 0.0, $font);
                    $border = $this->outerBorders($box, $box->style, 0.0, $font);
                    $chrome = $padding[1] + $padding[3] + $border[1] + $border[3];
                }
                $captionFont = $this->childFont($child, $font);
                $width = max($width, $this->intrinsicChildContribution($child, $captionFont, null, true) - $chrome);
            }
        }

        return $width;
    }

    /** @param array{float, float, bool}|null $indent */
    private function textIntrinsicWidth(Box $box, string $text, FontStyle $font, ?array &$paragraphMeasurement, float $inlineAdvance, ?array $indent): float
    {
        if (isset($box->style['-renderer-paragraph-direction']) && !isset($box->style['-renderer-paragraph-isolate'])) {
            $font = LineBreaker::paragraphFont($font, $box->style['-renderer-paragraph-direction']);
        }
        $text = LineBreaker::preparedWhitespace($text, $box->style);
        if ('1' === ($box->style['-renderer-collapse-leading-space'] ?? null)) {
            $text = ltrim($text, 'pre-line' === ($box->style['white-space'] ?? 'normal') ? " \t\r\f" : " \t\r\n\f");
        }
        $paragraphs = LineBreaker::paragraphs(str_replace("\u{00AD}", '', $text), $box->style['white-space'] ?? 'normal');

        $tabs = \in_array($box->style['white-space'] ?? 'normal', ['pre', 'pre-wrap', 'break-spaces'], true) && str_contains($text, "\t") ? $this->lineBreaker->tabSize($box->style, $font) : null;

        return max(0.0, ...array_map(function (string $paragraph, int $index) use ($font, &$paragraphMeasurement, $tabs, $inlineAdvance, $box, $indent): float {
            if ('plaintext' === ($box->style['unicode-bidi'] ?? 'normal')) {
                $font = LineBreaker::paragraphFont($font, LanguageDirection::firstStrong([$paragraph]) ?? 'ltr');
            }

            $offset = null === $indent ? 0.0 : $indent[0 === $index || $indent[2] ? 0 : 1];

            return $offset + (null === $tabs ? $this->lineBreaker->paragraphMetrics($paragraph, $font, $paragraphMeasurement)->width : $this->lineBreaker->tabWidth($paragraph, $font, $tabs, 0 === $index ? $inlineAdvance : 0.0, $this->budget->inlineFragments));
        }, $paragraphs, array_keys($paragraphs)));
    }

    /**
     * Whether the in-flow children of a horizontal block are only floats of fixed sizes, which then size it side by side.
     *
     * @param list<Box> $children
     */
    private function onlyFloats(Box $box, array $children): bool
    {
        return \in_array($box->display, ['block', 'flow-root', 'list-item', 'inline-block'], true) && 'horizontal-tb' === ($box->style['writing-mode'] ?? 'horizontal-tb') && array_all($children, static function (Box $child): bool {
            if ('none' === $child->display || null !== $child->topLayer || Box::isAbsolutelyPositioned($child->style)) {
                return true;
            }
            if (!\in_array($child->style['float'] ?? 'none', ['left', 'right'], true) || 'horizontal-tb' !== ($child->style['writing-mode'] ?? 'horizontal-tb')) {
                return false;
            }

            return self::fixedInlineGeometry($child->style);
        });
    }

    /**
     * Whether the margins, paddings and widths of a style resolve without a percentage, a function or a negative value.
     *
     * @param array<string, string> $style
     */
    private static function fixedInlineGeometry(array $style): bool
    {
        foreach (array_intersect_key($style, LayoutUnits::GEOMETRY_INPUTS['margin'] + LayoutUnits::GEOMETRY_INPUTS['padding'] + ['width' => true, 'min-width' => true, 'max-width' => true]) as $value) {
            foreach (ValueTokenizer::split($value) as $token) {
                if (str_contains($token, '%') || str_contains($token, '(') || str_starts_with($token, '-')) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Describes the children from $position on of a block mixing floats and inline content, if they can be sized as bands.
     *
     * @param list<Box> $children
     *
     * @return array<int, array{string, string, float, FontStyle, Box}>|null The role, clear value, outer width, font and box of each child
     */
    private function mixedFloatFacts(Box $box, array $children, int $position, FontStyle $font): ?array
    {
        if (!\in_array($box->display, ['block', 'flow-root', 'list-item', 'inline-block'], true) || 'horizontal-tb' !== ($box->style['writing-mode'] ?? 'horizontal-tb') || isset($box->style['text-indent']) || self::holdsReferences($box->style)) {
            return null;
        }
        $facts = [];
        $sides = 0;
        $inlineSeen = $hasMixedBand = false;
        $partPosition = -1;
        foreach ($children as $index => $part) {
            ++$partPosition;
            if (null !== \ReflectionReference::fromArrayElement($children, $index)) {
                return null;
            }
            if (\array_key_exists('position', $part->style) && null !== \ReflectionReference::fromArrayElement($part->style, 'position')) {
                return null;
            }
            if ('none' === $part->display || null !== $part->topLayer || Box::isAbsolutelyPositioned($part->style)) {
                continue;
            }
            $side = $part->style['float'] ?? 'none';
            $clear = $part->style['clear'] ?? 'none';
            $bits = match ($clear) {
                'left' => 1, 'right' => 2, 'both' => 3, default => 0,
            };
            $role = \in_array($side, ['left', 'right'], true) ? $side : (\in_array($part->display, ['inline', 'inline-block', 'inline-flex', 'inline-grid', 'inline-table', 'ruby', 'ruby-pair'], true) ? 'inline' : 'break');
            if (!$this->mixedFloatPart($part, $role)) {
                return null;
            }
            if (\in_array($role, ['left', 'right'], true)) {
                if ($bits & $sides && ($inlineSeen || 3 === $sides && 3 !== $bits)) {
                    return null;
                }
                $sides &= ~$bits;
                $bit = 'left' === $role ? 1 : 2;
                if ($inlineSeen && $sides & $bit) {
                    return null;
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

        return $hasMixedBand ? $facts : null;
    }

    /**
     * Whether a child of a block mixing floats and inline content, with its inline descendants, has a geometry the bands can size.
     */
    private function mixedFloatPart(Box $part, string $role): bool
    {
        $pending = [$part];
        while ($pending) {
            $check = array_pop($pending);
            if (self::holdsReferences($check->style) || 'horizontal-tb' !== ($check->style['writing-mode'] ?? 'horizontal-tb') || 'none' !== ($check->style['shape-outside'] ?? 'none') || isset($check->style['text-indent']) || !self::fixedInlineGeometry($check->style)) {
                return false;
            }
            if ('inline' !== $role) {
                continue;
            }
            if (null !== $check->replacedContent || null !== $check->image || !\in_array($check->display, ['inline', 'none'], true) || 'none' !== ($check->style['float'] ?? 'none') || !\in_array($check->style['white-space'] ?? 'normal', ['normal', 'nowrap'], true) || null !== $check->text && str_contains($check->text, "\t")) {
                return false;
            }
            foreach ($check->children as $key => $nested) {
                if (null !== \ReflectionReference::fromArrayElement($check->children, $key)) {
                    return false;
                }
                $pending[] = $nested;
            }
        }

        return true;
    }

    private static function holdsReferences(array $values): bool
    {
        foreach ($values as $key => $value) {
            if (null !== \ReflectionReference::fromArrayElement($values, $key)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The flex basis of a row flex item that cannot shrink below it, if it has one.
     */
    private function inflexibleBasis(Box $child, FontStyle $childFont, ?float $base): ?float
    {
        $shrink = max(0.0, (float) ($child->style['flex-shrink'] ?? 1));
        $basis = $child->style['flex-basis'] ?? 'auto';
        $basis = 'auto' === $basis ? ($child->style['width'] ?? 'auto') : $basis;

        return 0.0 === $shrink && !str_contains($basis, '%') ? $this->units->length($basis, $base ?? 0.0, $childFont, 'flex-basis') : null;
    }

    /**
     * The preferred width of a block holding only floats, placed side by side until cleared.
     *
     * @param list<array{Box, FontStyle, float}> $floatItems
     */
    private function floatItemsWidth(array $floatItems): ?float
    {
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
            $gap = FlowGeometry::floatGap($child, $childFont, $this->layoutMetrics);
            $floatRuns[$child->style['float']] += $outer + $gap;
            $preferred = $floatRuns['left'] + $floatRuns['right'] - $gap;
            if (!is_finite($preferred)) {
                return null;
            }
            $floatWidth = max($floatWidth, $preferred);
        }

        return $floatWidth;
    }

    /**
     * The preferred width of a block mixing floats and inline content, as its widest band.
     *
     * @param array<int, array{string, string, float, FontStyle, Box}> $mixed
     */
    private function mixedFloatWidth(array $mixed, float $prefixInline, float $prefixWidth): ?float
    {
        $runs = ['left' => 0.0, 'right' => 0.0];
        $line = $prefixInline;
        $preferred = $prefixWidth;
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
            $gap = FlowGeometry::floatGap($child, $childFont, $this->layoutMetrics);
            $runs[$role] += $outer + $gap;
            $candidate = $line + $runs['left'] + $runs['right'] - ($line > 0.0 ? 0.0 : $gap);
            if (!is_finite($candidate)) {
                return null;
            }
            $preferred = max($preferred, $candidate);
        }

        return $preferred;
    }

    private function intrinsicContentBase(Box $box, FontStyle $font): ?float
    {
        $style = $box->style;
        foreach (['width', 'min-width', 'max-width'] as $property) {
            if (str_contains($style[$property] ?? '', '%')) {
                return null;
            }
        }
        if (null === $width = $this->units->length($style['width'] ?? 'auto', $this->units->viewportWidth, $font, 'width')) {
            return null;
        }
        if ('border-box' === ($style['box-sizing'] ?? '')) {
            foreach (['padding', 'padding-left', 'padding-right'] as $property) {
                if (str_contains($style[$property] ?? '', '%')) {
                    return null;
                }
            }
        }
        $padding = $this->padding($box, $style, $this->units->viewportWidth, $font);
        $border = $this->units->borders($style, $this->units->viewportWidth, $font);
        $chrome = $padding[1] + $padding[3] + $border[1] + $border[3];
        $outer = $width + (LayoutUnits::includesChrome($style, 'width') ? 0.0 : $chrome);

        return max(0.0, $this->units->constrain($outer, $style, 'width', $this->units->viewportWidth, $font, $chrome) - $chrome);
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
        if (null === $this->layoutMetrics || \in_array($box->display, ['inline', 'ruby', 'ruby-base', 'ruby-text', 'ruby-pair', 'none'], true)) {
            return null;
        }

        return $this->registerScrollbars($this->boxOrigins[$box] ?? $box, $box->pseudoElement ?? '', $style);
    }

    /**
     * Gives a scroll container, by the box that owns it and its role there, the key of its scrollbar policy.
     *
     * @param array<string, string> $style
     */
    private function registerScrollbars(Box $owner, string $role, array $style): ?int
    {
        if (null === $this->layoutMetrics || 'none' === ($style['scrollbar-width'] ?? 'auto')) {
            return null;
        }
        $x = ComputedValues::overflowAxis($style, false);
        $y = ComputedValues::overflowAxis($style, true);
        $stable = str_contains($style['scrollbar-gutter'] ?? 'auto', 'stable') && \in_array($y, ['auto', 'scroll', 'hidden'], true);
        if (!\in_array($x, ['auto', 'scroll'], true) && !\in_array($y, ['auto', 'scroll'], true) && !$stable) {
            return null;
        }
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
        $this->scrollbars[$key] = [
            'overflow-x' => $x,
            'overflow-y' => $y,
            'stable' => $stable,
            'both' => $stable && str_contains($style['scrollbar-gutter'], 'both-edges'),
            'rtl' => 'rtl' === ($style['direction'] ?? 'ltr'),
            'thin' => $thin,
            'horizontal' => $horizontal,
            'vertical' => $vertical,
            'x' => 'scroll' === $x && $horizontal > 0,
            'y' => 'scroll' === $y && $vertical > 0,
            'lock-x' => false,
            'lock-y' => false,
        ];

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
                        $width = max($width, $this->intrinsicWidth($marker, $this->units->font($marker->style, $style)));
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
        // The closure holds itself: release it without the cycle collector
        $walk = null;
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

    private function snapScroll(Fragment $owner, array $children, ScrollGeometry $scroll): ScrollGeometry
    {
        if ('none' === ($owner->style['scroll-snap-type'] ?? 'none') && !isset($owner->style['--html-scroll-progress'])) {
            return $scroll;
        }
        $offsets = [$scroll->offsetX, $scroll->offsetY];
        $snapped = [];
        foreach ([false, true] as $vertical) {
            $maximum = $vertical ? $scroll->maxY : $scroll->maxX;
            $minimum = $vertical ? 0.0 : $scroll->minX;
            $mode = ScrollSnapGeometry::mode($owner->style['scroll-snap-type'] ?? 'none', $vertical);
            if (!$mode || $maximum <= $minimum) {
                if (isset($owner->style['--html-scroll-progress'])) {
                    $offsets[$vertical ? 1 : 0] = $this->smoothScrollOffset($owner->style, $vertical, $offsets[$vertical ? 1 : 0], $maximum, $minimum);
                }
                continue;
            }
            $extent = $vertical ? $scroll->port->height : $scroll->port->width;
            $origin = $vertical ? $scroll->port->y : $scroll->port->x;
            $font = $this->units->font($owner->style, []);
            $padding = $this->units->edges($owner->style, 'scroll-padding', $extent, $font);
            [$beforeIndex, $afterIndex] = $vertical ? [0, 2] : [3, 1];
            $points = [];
            $collect = function (array $fragments) use (&$collect, &$points, $vertical, $maximum, $minimum, $scroll, $extent, $origin, $padding, $beforeIndex, $afterIndex): void {
                foreach ($fragments as $fragment) {
                    if (null !== $fragment->pseudoElement) {
                        continue;
                    }
                    $alignment = ScrollSnapGeometry::alignment($fragment->style['scroll-snap-align'] ?? 'none', $vertical);
                    // The inline start of a right-to-left box is its right edge
                    if (!$vertical && $scroll->rightToLeft && \in_array($alignment, ['start', 'end'], true)) {
                        $alignment = 'start' === $alignment ? 'end' : 'start';
                    }
                    if ($fragment->node instanceof \Dom\Element && null !== $alignment) {
                        $margin = $this->units->edges($fragment->style, 'scroll-margin', $extent, $this->units->font($fragment->style, []));
                        $start = ($vertical ? $fragment->bounds->y : $fragment->bounds->x) - $origin;
                        $size = $vertical ? $fragment->bounds->height : $fragment->bounds->width;
                        $position = ScrollSnapGeometry::position($alignment, $start, $size, $margin[$beforeIndex], $margin[$afterIndex], $padding[$beforeIndex], $padding[$afterIndex], $extent, $maximum, $minimum);
                        $position = $this->layoutMetrics?->constrainLength($position, 'scroll-snap-position', $vertical) ?? $position;
                        $points[] = [max($minimum, min($maximum, $position)), 'always' === ($fragment->style['scroll-snap-stop'] ?? 'normal'), $fragment->node];
                    }
                    if (null === $fragment->scroll) {
                        $collect($fragment->children);
                    }
                }
            };
            $collect($children);
            // The closure holds itself: release it without the cycle collector
            $collect = null;
            $proximity = 'proximity' === $mode ? ($this->layoutMetrics?->constrainLength($extent / 3, 'scroll-snap-proximity', $vertical) ?? $extent / 3) : null;
            $previous = $owner->style[$vertical ? '--html-scroll-snap-y' : '--html-scroll-snap-x'] ?? null;
            $offset = ScrollSnapGeometry::select(array_map(static fn (array $point): array => [$point[0], $point[1]], $points), $offsets[$vertical ? 1 : 0], null === $previous ? null : (float) $previous, $proximity);
            if (isset($owner->style['--html-scroll-progress'])) {
                $offset = $this->smoothScrollOffset($owner->style, $vertical, $offset, $maximum, $minimum);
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

        return new ScrollGeometry($scroll->port, $scroll->content, $offsets[0], $offsets[1], $scroll->horizontal, $scroll->vertical, $scroll->reserved, $scroll->horizontalBar, $scroll->verticalBar, $scroll->cycleResolved, $snapped, $scroll->rightToLeft);
    }

    private function preparePaintOrder(Box $root): void
    {
        $this->paintOrdinals = new \WeakMap();
        $ordinal = 0;
        $this->numberPaintOrder($root, $ordinal);
    }

    /**
     * A method rather than a closure calling itself: such a closure holds itself, and the engine with it, until cycles are collected.
     */
    private function numberPaintOrder(Box $box, int &$ordinal): void
    {
        if (isset($this->paintOrdinals[$box])) {
            return;
        }
        $this->paintOrdinals[$box] = $ordinal++;
        $children = $box->children;
        if (\in_array($box->display, ['flex', 'inline-flex', 'grid', 'inline-grid'], true)) {
            usort($children, static fn (Box $first, Box $second): int => (Box::isAbsolutelyPositioned($first->style) ? 0 : (int) ($first->style['order'] ?? 0)) <=> (Box::isAbsolutelyPositioned($second->style) ? 0 : (int) ($second->style['order'] ?? 0)));
        }
        foreach ($children as $child) {
            $this->numberPaintOrder($child, $ordinal);
        }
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
        $align = LayoutUnits::selfAlignment($style, $parent, false);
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
        foreach ($this->lineBreaker->tabParts($text, $this->budget->inlineFragments, true) as $part) {
            $tab = "\t" === $part;
            $metrics = $tab ? null : $this->units->measureText($part, $font);
            $width = $tab ? LineBreaker::tabAdvance($advance, $tabs) : $metrics->width;
            $length = $tab ? 1 : LineBreaks::graphemeCount($part);
            if (null !== $metrics) {
                $ascent = max($ascent, $metrics->ascent);
                $descent = max($descent, $metrics->descent);
                $normal ??= $metrics->normalLineHeight;
                $baseline = max($baseline, LineMetrics::textBaseline($font, $metrics));
                $providerBaseline = $providerBaseline || null !== $metrics->lineBaseline;
            }
            $parts[] = ['text' => $tab ? ' ' : $part, 'width' => $width, 'offset' => $offset, 'length' => $length, 'metrics' => $metrics, 'tab' => $tab];
            $advance += $width;
            $offset += $length;
        }
        if (0.0 === $ascent + $descent) {
            $metrics = $this->units->measureText('', $font);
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
            $this->preservedParts[$box] = [InlineFormatting::splitPreserved($box, $this->budget->inlineFragments, $this->preservedTextPart(...))];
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
                    $box = $this->copiedBox($box, $box->with(array_replace($box->style, ['-renderer-preserved-breaks' => '1', 'white-space-collapse' => 'preserve-breaks'])));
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
                if ('none' === $box->display || 'marker' === $box->pseudoElement && 'inside' !== ($box->style['list-style-position'] ?? 'outside') || null !== $box->topLayer || Box::isAbsolutelyPositioned($box->style) || 'none' !== ($box->style['float'] ?? 'none')) {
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
                        $paragraphs[$paragraph][] = LineBreaker::paragraphs(LineBreaker::preparedWhitespace($text, $box->style), $box->style['white-space'] ?? 'normal')[0];
                    }
                }
                $children = $atomic ? $box->children : $prepare($box->children, $isolated || $isolate);
                $copy = $this->copiedBox($box, $box->with(children: $children));
                $owners[$copy] = [$paragraph, !$isolated && !$isolate && !$atomic];
                $prepared[] = $copy;
            }

            return $prepared;
        };
        $boxes = $prepare($boxes);
        // The closure holds itself: release it without the cycle collector
        $prepare = null;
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

            return $this->copiedBox($box, $box->with($style, array_map($apply, $box->children)));
        };

        $boxes = array_map($apply, $boxes);
        // The closure holds itself: release it without the cycle collector
        $apply = null;

        return $boxes;
    }

    private function placementEffects(): array
    {
        return [
            \count($this->positionedBoxes),
            \count($this->escapingFloats),
            \count($this->clearanceMargins),
            \count($this->fieldsetBoxes),
            \count($this->anchorSources),
            $this->gridLayout?->subgridCount() ?? 0,
            $this->placementMemo->keptStretched(),
            \count($this->markerNodes),
            \count($this->readingFlows ?? []),
            \count($this->inlineContinuations ?? []),
            \count($this->inlineAdvances ?? []),
            \count($this->inlineIndents ?? []),
            \count($this->initialLetters ?? []),
            \count($this->sourceRuns ?? []),
            \count($this->plaintextParagraphs ?? []),
            \count($this->preservedParts ?? []),
            \count($this->uniformNowrap ?? []),
            $this->scrollbars,
            $this->requiredBars,
            $this->hasPickers,
            $this->hasAnchors,
        ];
    }

    private function samePlacement(Box $previous, Box $box): bool
    {
        if ($previous === $box) {
            return $this->placeableShape($box);
        }
        if ($previous->node !== $box->node || $previous->display !== $box->display || $previous->text !== $box->text || $previous->pseudoElement !== $box->pseudoElement || $previous->style !== $box->style || \count($previous->children) !== \count($box->children) || $box->hasUnretainableParts()) {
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
     * Notes the elements an anchored box or a picker is laid out from and against: the anchor pass only visits the
     * fragments of them and of their ancestors. Such boxes are never kept from an earlier layout, so each layout notes them.
     */
    private function noteAnchorNodes(Box $box): void
    {
        foreach ([$box->node, $box->anchor, ...$box->anchorReferences] as $node) {
            if ($node instanceof \Dom\Element) {
                $this->anchorNodes[$node] = null;
            }
        }
    }

    /**
     * Whether a box and its descendants have none of the parts that keep a placement from being reused.
     */
    private function placeableShape(Box $box): bool
    {
        return $this->boxFacts->shapes[$box] ??= !$box->hasUnretainableParts() && array_all($box->children, $this->placeableShape(...));
    }

    private function reusablePlacement(Box $box): bool
    {
        if (null !== $known = $this->boxFacts->reusable[$box] ?? null) {
            return $known;
        }
        $style = $box->style;
        if ($box->hasUnretainableParts()
            || !\in_array($box->display, ['block', 'inline', 'none', 'flex', 'grid', 'inline-block', 'flow-root', 'table', 'table-caption', 'table-row-group', 'table-header-group', 'table-footer-group', 'table-row', 'table-column-group', 'table-column', 'table-cell'], true) || 'static' !== ($style['position'] ?? 'static') || 'none' !== ($style['float'] ?? 'none')
            || 'visible' !== ComputedValues::overflowAxis($style, false) || 'visible' !== ComputedValues::overflowAxis($style, true)) {
            return false;
        }

        return $this->boxFacts->reusable[$box] = array_all($box->children, $this->reusablePlacement(...));
    }

    private function holdsTables(Box $box): bool
    {
        return $this->boxFacts->tables[$box] ??= \in_array($box->display, ['table', 'inline-table'], true) || array_any($box->children, $this->holdsTables(...));
    }

    private function autoMarginOffset(array $style, array $margin, float $room, string $direction, string $textAlign = 'start'): float
    {
        $left = $this->units->autoMargin($style, 'left');
        $right = $this->units->autoMargin($style, 'right');
        $free = $room - $margin[1] - $margin[3];
        if (!is_finite($free)) {
            return 0.0;
        }
        // Without an auto margin, the -webkit- alignments of <center> and of the align attribute place the block, like Chrome
        if (!$left && !$right && $free > 0 && \in_array($textAlign, ['-webkit-left', '-webkit-center', '-webkit-right'], true)) {
            return match ($textAlign) {
                '-webkit-center' => $this->units->distribute([$half = $this->units->half($free), $free - $half], false)[0],
                '-webkit-right' => $free,
                default => 0.0,
            };
        }
        if (!$left && !$right) {
            return 'rtl' === $direction ? $free : 0.0;
        }
        if ($free <= 0) {
            return 'rtl' === $direction ? $free : 0.0;
        }
        if ($left && $right) {
            return $this->units->distribute([$half = $this->units->half($free), $free - $half], false)[0];
        }

        return $left ? $free : 0.0;
    }

    private static function borderWidthKeywords(array $style): array
    {
        foreach (['top', 'right', 'bottom', 'left'] as $edge) {
            $keyword = strtolower($style['border-'.$edge.'-width'] ?? $style['border-width'] ?? '');
            if (isset(Length::LINE_WIDTHS[$keyword])) {
                $style['-renderer-border-'.$edge.'-width-keyword'] = $keyword;
            }
        }

        return $style;
    }

    /**
     * @param non-empty-list<Fragment> $fragments
     *
     * @return array{float, float, float, float} The left, top, right and bottom edges of the fragments together
     */
    private static function extent(array $fragments): array
    {
        $bounds = $fragments[0]->bounds;
        $x = $bounds->x;
        $y = $bounds->y;
        $right = $bounds->x + $bounds->width;
        $bottom = $bounds->y + $bounds->height;
        foreach ($fragments as $fragment) {
            $bounds = $fragment->bounds;
            $x = min($x, $bounds->x);
            $y = min($y, $bounds->y);
            $right = max($right, $bounds->x + $bounds->width);
            $bottom = max($bottom, $bounds->y + $bounds->height);
        }

        return [$x, $y, $right, $bottom];
    }

    /**
     * The extent of fragments on a line, with the margin boxes of the images and inline blocks among them, which lie in
     * its line box.
     *
     * @param non-empty-list<Fragment> $fragments
     *
     * @return array{float, float, float, float}
     */
    private function marginExtent(array $fragments, float $width): array
    {
        [$x, $y, $right, $bottom] = [\INF, \INF, -\INF, -\INF];
        $stack = $fragments;
        while ($stack) {
            $fragment = array_pop($stack);
            $bounds = $fragment->bounds;
            if (null === $fragment->text && null !== $fragment->node && InlineFormatting::atomicInline($fragment)) {
                $margin = $this->units->edges($fragment->style, 'margin', $width, $this->units->font($fragment->style, []));
                $bounds = new Rect($bounds->x - $margin[3], $bounds->y - $margin[0], max(0.0, $bounds->width + $margin[1] + $margin[3]), max(0.0, $bounds->height + $margin[0] + $margin[2]));
            } elseif (null === $fragment->text && $fragment->children && !isset($fragment->style['-renderer-decoration-before'])) {
                array_push($stack, ...$fragment->children);
                continue;
            }
            $x = min($x, $bounds->x);
            $y = min($y, $bounds->y);
            $right = max($right, $bounds->x + $bounds->width);
            $bottom = max($bottom, $bounds->y + $bounds->height);
        }

        return \INF === $x ? self::extent($fragments) : [$x, $y, $right, $bottom];
    }

    private function inlineFragmentText(Fragment $fragment): string
    {
        // Like Chrome, the line breaks around an image or an inline block as around an object replacement character, not
        // as around the text inside it
        if (null === $fragment->text && null !== $fragment->node && InlineFormatting::atomicInline($fragment)) {
            return "\u{FFFC}";
        }

        return $fragment->text ?? implode('', array_map($this->inlineFragmentText(...), $fragment->children));
    }

    private function inlineFragmentLines(Fragment $fragment): array
    {
        if (null !== $fragment->text) {
            $baseline = $fragment->bounds->y + (float) ($fragment->style['-renderer-baseline'] ?? $fragment->bounds->height);

            return [$this->lineAlignment->lineKey($fragment) ?? \sprintf('%.17H', $baseline) => $fragment];
        }
        // An image or an inline block goes on its line whole
        if (null !== $fragment->node && InlineFormatting::atomicInline($fragment) && null !== $key = $this->lineAlignment->lineKey($fragment)) {
            return [$key => $fragment];
        }
        // An empty inline box keeps its place on its line, as in Chrome
        if (!$fragment->children && isset($fragment->style['-renderer-baseline']) && $fragment->node instanceof \Dom\Element) {
            return [$this->lineAlignment->lineKey($fragment) ?? \sprintf('%.17H', $fragment->bounds->y + (float) $fragment->style['-renderer-baseline']) => $fragment];
        }
        // A part of a decorated inline box keeps its edges, on its one line
        if (isset($fragment->style['-renderer-decoration-before'])) {
            foreach ($fragment->children as $child) {
                foreach ($this->inlineFragmentLines($child) as $key => $piece) {
                    return [$key => $fragment];
                }
            }
        }
        $groups = [];
        foreach ($fragment->children as $child) {
            foreach ($this->inlineFragmentLines($child) as $key => $piece) {
                $groups[$key][] = $piece;
            }
        }
        $result = [];
        foreach ($groups as $key => $children) {
            [$x, $y, $right, $bottom] = self::extent($children);
            if (--$this->budget->inlineFragments < 0) {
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
            && !Box::isAbsolutelyPositioned($style) && 'none' === ($style['float'] ?? 'none');
    }

    private function stickyPosition(Fragment $fragment, Rect $port, Rect $containing, float $marginWidth): Fragment
    {
        // A subtree without sticky boxes comes back as it is: asking the source of a copy leaves the copy unbuilt
        if (!self::holdsSticky(LazyTranslation::origin($fragment)) || null !== $fragment->topLayer || 'fixed' === ($fragment->style['position'] ?? 'static')) {
            return $fragment;
        }
        $source = $fragment;
        if ('sticky' === ($fragment->style['position'] ?? 'static')) {
            $font = $this->units->font($fragment->style, []);
            $margin = $this->units->edges($fragment->style, 'margin', $marginWidth, $font);
            $bounds = $fragment->bounds;
            $offsets = [0.0, 0.0];
            $stuck = [];
            $mode = $fragment->style['writing-mode'] ?? 'horizontal-tb';
            $direction = $fragment->style['direction'] ?? 'ltr';
            $starts = [LogicalProperties::physical('inset-inline-start', $mode, $direction), LogicalProperties::physical('inset-block-start', $mode, $direction)];
            foreach ([['left', 'right', $bounds->x, $bounds->width, $port->x, $port->width, $containing->x, $containing->width, 3, 1], ['top', 'bottom', $bounds->y, $bounds->height, $port->y, $port->height, $containing->y, $containing->height, 0, 2]] as $axis => [$start, $end, $position, $size, $portStart, $extent, $limitStart, $limitExtent, $before, $after]) {
                $insetStart = $this->units->length($fragment->style[$start] ?? 'auto', $extent, $font, $start, 1 === $axis);
                $insetEnd = $this->units->length($fragment->style[$end] ?? 'auto', $extent, $font, $end, 1 === $axis);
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
                $fragment = $fragment->with(style: $style);
            }
        }
        $children = $fragment->children;
        if (null === $fragment->scroll) {
            $content = \in_array($fragment->style['display'] ?? 'block', ['table-row', 'table-row-group', 'table-header-group', 'table-footer-group'], true) ? $containing : $fragment->getContentBox();
            $children = array_map(fn (Fragment $child): Fragment => $this->stickyPosition($child, $port, $content, $content->width), $children);
        }

        $result = $children === $fragment->children ? $fragment : $fragment->with(children: $children);
        if ($result !== $source && isset($this->anchorSources[$source])) {
            $this->anchorSources[$result] = $this->anchorSources[$source];
        }

        return $result;
    }

    /**
     * Whether a box in flow lays its children out where they reach the scrollable overflow of the viewport: it neither
     * clips, moves nor takes them out of the flow.
     *
     * @param array<string, string> $style
     */
    private static function reachesViewport(array $style): bool
    {
        return \in_array($style['position'] ?? 'static', ['static', 'relative'], true) && 'none' === ($style['float'] ?? 'none')
            && 'visible' === ComputedValues::overflowAxis($style, false) && 'visible' === ComputedValues::overflowAxis($style, true)
            && 'none' === ($style['transform'] ?? 'none') && 'none' === ($style['translate'] ?? 'none') && 'none' === ($style['rotate'] ?? 'none') && 'none' === ($style['scale'] ?? 'none') && 'none' === ($style['contain'] ?? 'none');
    }

    private static function holdsSticky(Fragment $fragment): bool
    {
        self::$stickyHolders ??= new \WeakMap();

        return self::$stickyHolders[$fragment] ??= 'sticky' === ($fragment->style['position'] ?? 'static') || array_any($fragment->children, static fn (Fragment $child): bool => self::holdsSticky(LazyTranslation::origin($child)));
    }

    /** @return array{bool, bool} */
    private function measureInputs(Box $box): array
    {
        if (null !== $inputs = $this->measureInputs[$box] ?? null) {
            return $inputs;
        }
        $text = $box->text ?? ($box->node instanceof \Dom\Text ? $box->node->textContent : null);
        $tabbed = null !== $text && str_contains($text, "\t");
        // The percentages of what only paints the box, as those of its background, leave the width it measures alone
        $relative = str_contains(implode("\0", $box->style), '%') && array_any($box->style, static fn (string $value, string $property): bool => str_contains($value, '%') && !self::paintsOnly($property));
        foreach ($box->children as $child) {
            if ($tabbed && $relative) {
                break;
            }
            [$childTabbed, $childRelative] = $this->measureInputs($child);
            $tabbed = $tabbed || $childTabbed;
            $relative = $relative || $childRelative;
        }
        $this->measureInputs ??= new \WeakMap();

        // Literal pairs are shared, as the parts of nested inline boxes cut at every word are many
        return $this->measureInputs[$box] = $tabbed ? ($relative ? [true, true] : [true, false]) : ($relative ? [false, true] : [false, false]);
    }

    /**
     * Whether a property only changes how the box paints, not its size.
     */
    private static function paintsOnly(string $property): bool
    {
        return str_starts_with($property, 'background-') || str_starts_with($property, 'mask-') || str_ends_with($property, '-radius') || \in_array($property, ['transform-origin', 'perspective-origin', 'object-position'], true);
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
        $uniformNowrap = $this->uniformNowrap ??= new \WeakMap();
        if (null !== $box->image || null !== $box->replacedContent || 'nowrap' !== ($box->style['white-space'] ?? 'normal') || 'horizontal-tb' !== ($box->style['writing-mode'] ?? 'horizontal-tb') || 'plaintext' === ($box->style['unicode-bidi'] ?? 'normal') || 'auto' !== ($box->style['column-count'] ?? 'auto') || 'auto' !== ($box->style['column-width'] ?? 'auto')) {
            return $uniformNowrap[$box] = false;
        }
        $wordBreaks = false;
        $texts = true;
        foreach ($box->children as $index => $child) {
            if (null !== \ReflectionReference::fromArrayElement($box->children, $index)) {
                return $uniformNowrap[$box] = false;
            }
            foreach (['position', 'float', 'list-style-position'] as $property) {
                if (\array_key_exists($property, $child->style) && null !== \ReflectionReference::fromArrayElement($child->style, $property)) {
                    return $uniformNowrap[$box] = false;
                }
            }
            if ('none' === $child->display || null !== $child->topLayer || Box::isAbsolutelyPositioned($child->style) || self::outsideMarker($box, $child)) {
                continue;
            }
            // Like Chrome, a <wbr> breaks the lines whatever the white-space, at any depth: the content is no longer one word
            if ('none' !== ($child->style['float'] ?? 'none') || InlineFormatting::wordBreak($child->node, $child->pseudoElement) || 'line-break' !== $child->display && !$this->uniformNowrapInline($child, false)) {
                return $uniformNowrap[$box] = false;
            }
        }

        return $uniformNowrap[$box] = true;
    }

    private function scrollInsetHints(array $style, string $property, float $width, float $height, FontStyle $font): array
    {
        $active = false;
        foreach (array_intersect_key(LayoutUnits::GEOMETRY_INPUTS[$property], $style) as $name => $_) {
            foreach (ValueTokenizer::split($style[$name]) as $value) {
                if ('auto' !== strtolower($value) && !preg_match('/^[+-]?(?:0+(?:\.0*)?|\.0+)(?:e[+-]?\d+)?[a-z%]*$/iD', $value)) {
                    $active = true;
                    break 2;
                }
            }
        }
        if (!$active) {
            return $style;
        }
        $horizontal = $this->units->edges($style, $property, $width, $font);
        $vertical = $width === $height ? $horizontal : $this->units->edges($style, $property, $height, $font);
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
        $grow = max(0.0, $this->units->length($style['shape-margin'] ?? '0', $base, $font, 'shape-margin', false, false) ?? 0.0);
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
        if (!is_finite($work) || $samplingWork < 0 || $work > $this->budget->imageShapeWork) {
            return null;
        }
        $this->budget->imageShapeWork -= $work;
        $threshold = DeclarationExpander::opacity($style['shape-image-threshold'] ?? '0') ?? 0.0;
        $threshold = is_nan($threshold) ? 0.0 : max(0.0, min(1.0, $threshold));
        if (null === $alpha = ImageAlpha::fromImage($resource, $threshold, $device['sampling'] ?? null)) {
            return null;
        }
        $width = $device['size'][0] ?? $resource->width;
        $height = $device['size'][1] ?? $resource->height;
        $left = $content->x;
        $top = $content->y;
        $clip = null;
        if (null === $device && $imageBacked) {
            [$width, $height] = ObjectGeometry::size($content->width, $content->height, $resource->width / $resource->height, $style['object-fit'] ?? 'fill', $resource->width, $resource->height);
            $position = GradientParser::position(ValueTokenizer::split($style['object-position'] ?? '50% 50%'), fn (string $value, bool $axis): ?float => str_contains($value, '%') ? null : $this->units->length($value, $axis ? $content->height : $content->width, $font, 'object-position', $axis));
            $position ??= [['percent' => 50.0, 'offset' => 0.0, 'fromEnd' => false], ['percent' => 50.0, 'offset' => 0.0, 'fromEnd' => false]];
            $left = BackgroundGeometry::axis($content->x, $content->width, $width, $position[0], 'no-repeat')['start'];
            $top = BackgroundGeometry::axis($content->y, $content->height, $height, $position[1], 'no-repeat')['start'];
            $clip = $content;
        }
        if ($width <= 0 || $height <= 0) {
            return null;
        }

        return FloatShapeGeometry::image($alpha, new Rect($left, $top, $width, $height), $grow, $device['padding'] ?? null, $clip);
    }

    private function smoothScrollOffset(array $style, bool $vertical, float $destination, float $maximum, float $minimum = 0.0): float
    {
        $from = max($minimum, min($maximum, (float) ($style[$vertical ? '--html-scroll-from-y' : '--html-scroll-from-x'] ?? $destination)));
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
        $value = $this->units->length($parsed[0], $base, $font, 'text-indent');
        if (null === $value || 0.0 === $value) {
            return null;
        }
        [$first, $others] = $parsed[1] ? [0.0, $value] : [$value, 0.0];
        $start = min($first, $others) + $padding['rtl' === ($style['direction'] ?? 'ltr') ? 1 : 3];
        $shift = null === $this->layoutMetrics ? 0.0 : $this->layoutMetrics->constrainLength($start, 'text-indent-start', false, $font) - $start;

        return [$first + $shift, $others + $shift, $parsed[2]];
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

            return $style === $box->style && $children === $box->children ? $box : $this->copiedBox($box, $box->with($style, $children));
        };
        $result = [];
        $preservedParts = $this->preservedParts ??= new \WeakMap();
        foreach ($boxes as $source) {
            if (null === $parts = $preservedParts[$source][1] ?? null) {
                $parts = [];
                foreach ($this->preservedChildren([$prepare($source)]) as $box) {
                    array_push($parts, ...(InlineFormatting::split($box, false, $this->budget->inlineFragments) ?? [$box]));
                }
                $entry = $preservedParts[$source] ?? [null];
                $entry[1] = $parts;
                $preservedParts[$source] = $entry;
            }
            array_push($result, ...$parts);
        }
        // The closure holds itself: release it without the cycle collector
        $prepare = null;

        return $result;
    }

    private function rubyEmphasis(Fragment $fragment, bool $under, float $offset): array
    {
        if ('text-emphasis' === $fragment->pseudoElement) {
            $markUnder = \in_array('under', ValueTokenizer::split(strtolower($fragment->style['text-emphasis-position'] ?? 'over')), true);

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

        return [$fragment->with(children: $children), $extent];
    }

    private function emphasisGeometry(FontStyle $font, string $mark): array
    {
        $markFont = new FontStyle($font->family, $font->size / 2, $font->size / 2, $font->weight, $font->direction, $font->style, 0.0, 0.0, $font->variantCaps, $font->variantNumeric, $font->variantPosition);
        $markMetrics = $this->units->measureText($mark, $markFont);
        $height = $markMetrics->ascent + $markMetrics->descent;
        $height = $this->layoutMetrics?->constrainLength($height, 'text-emphasis-height', true, $font) ?? $height;
        $metrics = $this->units->measureText('', $font);
        $leading = ($font->lineHeight - $metrics->ascent - $metrics->descent) / 2;

        return [$height, max(0.0, $height - $leading), $leading];
    }

    private function emphasizeLine(array $parts, FontStyle $font, array $style, string $mark, float $height, float $extra, float $leading): array
    {
        $under = \in_array('under', ValueTokenizer::split(strtolower($style['text-emphasis-position'] ?? 'over')), true);
        $result = [];
        foreach ($parts as $part) {
            if (null === $part->text || '' === $part->text) {
                $result[] = $part;
                continue;
            }
            $markStyle = array_replace($part->style, ['font-size' => ($font->size / 2).'px', 'line-height' => $height.'px', 'letter-spacing' => '0', 'word-spacing' => '0', 'text-decoration' => 'none', 'text-decoration-line' => 'none', '-webkit-text-fill-color' => 'currentColor']);
            $color = $style['text-emphasis-color'] ?? 'currentColor';
            $markStyle['color'] = 'currentcolor' === strtolower(trim($color)) ? ($part->style['color'] ?? 'black') : $color;
            $markFont = $this->units->font($markStyle, []);
            $markMetrics = $this->units->measureText($mark, $markFont);
            $markStyle['-renderer-baseline'] = (string) LineMetrics::textBaseline($markFont, $markMetrics);
            $sourceCount = preg_match_all('/\X/u', $part->text);
            if ($sourceCount > min($this->budget->inlineFragments, LayoutBudget::RUN)) {
                throw new LengthException('Text emphasis exceeds the inline fragment limit.');
            }
            preg_match_all('/\X/u', $part->text, $matches);
            $metrics = $this->textMeasurer instanceof TextRunMeasurerInterface ? $this->textMeasurer->measureRun($part->text, $font) : $this->units->measureText($part->text, $font);
            $clusters = $metrics->glyphClusters;
            if (null === $clusters) {
                $positions = $metrics->caretPositions;
                $prefix = '';
                $previous = 'rtl' === $font->direction ? $metrics->width : 0.0;
                $clusters = [];
                foreach ($matches[0] as $index => $grapheme) {
                    $prefix .= $grapheme;
                    $advance = (float) ($positions[$index + 1] ?? ('rtl' === $font->direction ? $metrics->width - $this->units->measureText($prefix, $font)->width : $this->units->measureText($prefix, $font)->width));
                    $start = (float) ($positions[$index] ?? $previous);
                    $clusters[] = ['start' => $index, 'end' => $index + 1, 'bounds' => new Rect(min($start, $advance), 0.0, abs($advance - $start), $part->bounds->height)];
                    $previous = $advance;
                }
            }
            if (\count($clusters) > min($this->budget->inlineFragments, LayoutBudget::RUN)) {
                throw new LengthException('Text emphasis exceeds the inline fragment limit.');
            }
            $marks = [];
            foreach ($clusters as $cluster) {
                if ($cluster['end'] > \count($matches[0])) {
                    throw new InvalidArgumentException('A glyph cluster exceeds its source text.');
                }
                $grapheme = implode('', \array_slice($matches[0], $cluster['start'], $cluster['end'] - $cluster['start']));
                $bounds = $cluster['bounds'];
                if ($bounds->width > 0 && TextEmphasis::receivesMark($grapheme)) {
                    $x = $part->bounds->x + $bounds->x + ($bounds->width - $markMetrics->width) / 2;
                    $y = $part->bounds->y + ($under ? $part->bounds->height - $leading : $extra + $leading - $height);
                    --$this->budget->inlineFragments;
                    $marks[] = new Fragment($part->node, new Rect($x, $y, $markMetrics->width, $height), $markStyle, $mark, [], null, null, [], null, 'text-emphasis', null, null, null, null, null, null, null, null, null, null, null, $part->paintOrder);
                }
            }
            $base = $under ? $part : $this->translate($part, 0.0, $extra);
            $result[] = new Fragment(null, new Rect($part->bounds->x, $part->bounds->y, $part->bounds->width, $part->bounds->height + $extra), ['display' => 'inline'], null, [...$marks, $base]);
        }

        return $result;
    }

    private function optionLabelsWidth(Box $box, FontStyle $font): float
    {
        $style = $box->style;
        unset($style['-renderer-option-labels']);
        $style['white-space'] = 'pre';

        // The indentation of an option of a group is shaped apart from its label, as Chrome shapes words: no kerning joins them
        $width = max(0.0, ...array_map(fn (string $label): float => array_sum(array_map(fn (string $part): float => $this->intrinsicWidth(new Box(null, 'inline', $style, [], $part), $font), preg_split('/^( +)/', $label, 2, \PREG_SPLIT_DELIM_CAPTURE | \PREG_SPLIT_NO_EMPTY) ?: [])), [$box->text ?? '', ...json_decode($box->style['-renderer-option-labels'], true, 2, \JSON_THROW_ON_ERROR)]));

        // A user agent stylesheet may round it up to whole pixels, as Chrome does
        return 'ceil' === ($style['--html-option-label-width'] ?? null) ? ceil($width) : $width;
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
                $height += self::holdsText($box->children) ? max(0.0, $this->units->font($style, $inherited)->lineHeight) : 0.0;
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

    /** Whether a child of a list item is its marker outside its lines, which, like Chrome, keeps none of them */
    private static function outsideMarker(Box $box, Box $child): bool
    {
        return str_contains($box->display, 'list-item') && 'marker' === $child->pseudoElement && 'inside' !== ($child->style['list-style-position'] ?? $box->style['list-style-position'] ?? 'outside');
    }

    /** Whether a box takes no room in the lines or the blocks of its flow: floats, absolutely positioned boxes, boxes in the top layer and list markers */
    private static function outOfLines(Box $box): bool
    {
        return 'marker' === $box->pseudoElement || null !== $box->topLayer || 'none' !== ($box->style['float'] ?? 'none') || Box::isAbsolutelyPositioned($box->style);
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
