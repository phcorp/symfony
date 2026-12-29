<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Css;

use Symfony\Component\HtmlRenderer\Animation\Animation;
use Symfony\Component\HtmlRenderer\Animation\ScrollTimeline;
use Symfony\Component\HtmlRenderer\Animation\SizeInterpolation;
use Symfony\Component\HtmlRenderer\Animation\Timeline;
use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\Html\Details;
use Symfony\Component\HtmlRenderer\Html\DocumentMode;
use Symfony\Component\HtmlRenderer\Html\Namespaces;
use Symfony\Component\HtmlRenderer\Html\ScrollControls;
use Symfony\Component\HtmlRenderer\Layout\ContainerMap;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\Resource\ResourceCollection;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;
use Symfony\Component\HtmlRenderer\Resource\UrlResolver;
use Symfony\Component\HtmlRenderer\Vector\SvgStyle;

/**
 * Associates cascaded CSS values with native document elements.
 *
 * @internal
 */
final class StyleResolver
{
    private \SplObjectStorage $pseudoStyles;
    private \SplObjectStorage $pseudoDeclaredStyles;
    private \SplObjectStorage $cascadeRecords;
    // Metadata owns its winner-map snapshot keys for the prepared/computed stage lifetime.
    private \SplObjectStorage $userAgentWinners;
    private \SplObjectStorage $explicitWinners;
    private ?CounterStyles $counterStyles = null;
    private ?string $stylesheetHash = null;
    /** What the active rules use, as RULE_* flags */
    private int $ruleFeatures = 0;
    /** What the rules of the source style sheet use, as RULE_* flags */
    private int $sourceFeatures = 0;
    /** Whether the document of the last resolution uses container query length units */
    private bool $containerUnits = false;
    private bool $hasResourceBases = false;
    private ?ParsedStylesheet $sourceStylesheet = null;
    private ?ParsedStylesheet $activeStylesheet = null;
    private ?PreparedCascade $preparedCascade = null;

    /** @var \WeakMap<CssRule, bool>|null */
    private ?\WeakMap $htmlNamespaceRules = null;
    /** The inputs and the computed style of each element, kept from one computation to the next */
    private ?\WeakMap $computedStyleReuse = null;
    /** @var array<string, array{list<CssRule>, array, array, array, array, array, int, list<CssRule>}> Parsed user agent style sheets, by source */
    private static array $userAgentStylesheets = [];
    private ?array $computedStyleReuseScope = null;
    private ?\WeakReference $reuseLifetime = null;
    private TypographyResolver $typography;
    private ComputedLengths $lengths;
    private CascadeCollector $cascade;
    private QueryEvaluator $queries;
    private ElementValueResolver $elementValues;
    private ColorResolver $colors;
    private AnimationValues $animationValues;
    private \Closure $isColor;
    private string $preferredScheme;

    // What rules use, found once per style sheet: the checks run several times per frame
    private const RULE_CONTAINER_UNITS = 1;
    private const RULE_CONTAINER_QUERIES = 2;
    private const RULE_SCROLL_CONTROLS = 4;
    private const RULE_GENERATED_CONTENT = 8;
    /** The selectors of the HTML user agent rules that only match elements in the HTML namespace */
    private const HTML_NAMESPACE_SELECTORS = ['a[href]', 'area[href]', 'dl', 'dt', 'dd'];

    /** The initial value of each side of the shorthands of DeclarationExpander::SIDE_SHORTHANDS */
    private const INITIAL_SIDES = ['margin' => '0', 'padding' => '0', 'inset' => 'auto', 'border-width' => 'medium', 'border-style' => 'none', 'border-color' => 'currentcolor', 'border-radius' => '0'];
    private const INHERITED = [
        'color',
        'color-scheme',
        '-webkit-text-fill-color',
        'font',
        'font-family',
        'font-size',
        'font-style',
        'font-weight',
        'line-height',
        'letter-spacing',
        'word-spacing',
        'text-align',
        'text-align-last',
        'text-justify',
        'word-break',
        'overflow-wrap',
        'text-transform',
        'white-space',
        'white-space-collapse',
        'text-wrap-mode',
        'visibility',
        'direction',
        'writing-mode',
        'list-style-type',
        'list-style-position',
        'list-style-image',
        'quotes',
        'ruby-position',
        'ruby-align',
        'scrollbar-color',
        'image-orientation',
        'image-rendering',
        'text-indent',
        'pointer-events',
        'cursor',
        'caret-color',
        'caret-shape',
        'caret-animation',
        'accent-color',
        'font-variant',
        'font-variant-caps',
        'font-variant-position',
        'font-variant-numeric',
        'line-break',
        'word-wrap',
        'hyphens',
        'hyphenate-character',
        'hyphenate-limit-chars',
        'forced-color-adjust',
        'text-autospace',
        'interpolate-size',
        'text-wrap',
        'text-wrap-style',
        'tab-size',
        'empty-cells',
        'border-collapse',
        'border-spacing',
        'caption-side',
        'orphans',
        'widows',
        'text-emphasis',
        'text-emphasis-style',
        'text-emphasis-color',
        'text-emphasis-position',
        'text-shadow',
        'interactivity',
        // The inherited SVG properties, listed here so that a page without SVG does not load SvgStyle
        'fill', 'stroke', 'stroke-width', 'fill-opacity', 'stroke-opacity', 'fill-rule', 'stroke-dasharray', 'stroke-dashoffset', 'stroke-linecap', 'stroke-linejoin', 'stroke-miterlimit', 'marker-start', 'marker-mid', 'marker-end', 'paint-order', 'clip-rule', 'text-anchor',
    ];

    public function __construct(
        private readonly ResourceLoader|ResourceCollection $resources = new ResourceLoader(),
        private readonly FontStyle $defaultFont = new FontStyle(),
        private readonly TextMeasurerInterface $textMeasurer = new MonospaceTextMeasurer(),
        private readonly array $mediaFeatures = [],
        private readonly ?string $userAgentStylesheet = null,
        private readonly array $colorAliases = [],
        private readonly ?\Closure $colorLookup = null,
        private readonly ?\Closure $valueResolver = null,
        private readonly ?LayoutMetricsInterface $layoutMetrics = null,
        private readonly bool $allowUnitlessLengths = false,
    ) {
        $this->preferredScheme = 'dark' === ($this->mediaFeatures['prefers-color-scheme'] ?? 'light') ? 'dark' : 'light';
        $this->colors = new ColorResolver($this->colorAliases, $this->colorLookup, $this->preferredScheme);
        $this->isColor = $this->colors->isColor(...);
        $this->typography = new TypographyResolver($this->defaultFont, $this->textMeasurer, $this->layoutMetrics);
        $this->lengths = new ComputedLengths($this->typography, $this->colors, $this->allowUnitlessLengths, $this->layoutMetrics);
        $this->animationValues = new AnimationValues($this->typography, $this->colors, $this->defaultFont);
        $this->queries = new QueryEvaluator($this->mediaFeatures, $this->typography);
        $this->elementValues = new ElementValueResolver($this->queries, $this->mediaFeatures, $this->isColor, $this->allowUnitlessLengths, $this->valueResolver);
        $this->cascade = new CascadeCollector($this->queries, new ElementStateProjector($this->defaultFont->direction), $this->isColor, $this->allowUnitlessLengths, null !== $this->colorLookup);
    }

    /**
     * @param list<array{\Dom\Element, array}> $states
     *
     * @return \SplObjectStorage<\Dom\Element, array<string, string>>
     */
    public function resolve(\Dom\Document $document, float $width, float $height, array $states = [], ?Timeline $timeline = null, float $time = 0, ?ContainerMap $containerMap = null, ?ParsedStylesheet $parsedStylesheet = null, ?\SplObjectStorage $identities = null, array $treeDepths = [], ?\SplObjectStorage $styleParents = null, bool $prepare = false): \SplObjectStorage
    {
        $this->preparedCascade = null;
        $this->hasResourceBases = !\in_array(UrlResolver::baseOf($identities[$document] ?? $document), ['', 'about:blank'], true);
        // Like browsers, the HTML user agent style sheet of a document in quirks mode has the quirks rules
        $quirks = ($source = $identities[$document] ?? $document) instanceof \Dom\HTMLDocument && DocumentMode::isQuirks($source) ? HtmlUserAgent::QUIRKS : '';
        if (null === $parsedStylesheet) {
            $sheets = [];
            $bytes = 0;
            foreach ($document->querySelectorAll('style, link') as $element) {
                if ('style' === $element->localName) {
                    $sheet = $element->textContent;
                } elseif (!$element->hasAttribute('disabled') && \in_array('stylesheet', preg_split('/\s+/', strtolower($element->getAttribute('rel') ?? '')), true)) {
                    $sheet = $this->resources->load(UrlResolver::resolve($element->getAttribute('href') ?? '', UrlResolver::baseOf($identities[$element] ?? $element))) ?? '';
                } else {
                    continue;
                }
                if ($bytes + \strlen($sheet) > 8 * 1024 * 1024) {
                    break;
                }
                if ($element->hasAttribute('media') && '' !== trim($element->getAttribute('media'))) {
                    $sheet = '@media '.$element->getAttribute('media').'{'.$sheet.'}';
                }
                $bytes += \strlen($sheet);
                $scope = null;
                if ('style' === $element->localName && false !== stripos($sheet, '@scope')) {
                    $scope = ':root';
                    $segments = [];
                    for ($ancestor = $element->parentElement; null !== $ancestor?->parentElement; $ancestor = $ancestor->parentElement) {
                        $position = 1;
                        for ($sibling = $ancestor->previousElementSibling; null !== $sibling; $sibling = $sibling->previousElementSibling) {
                            ++$position;
                        }
                        array_unshift($segments, ':nth-child('.$position.')');
                    }
                    if ($segments) {
                        $scope .= ' > '.implode(' > ', $segments);
                    }
                }
                $tree = $treeDepths ? (int) ($element->getAttribute(Selector::TREE_ATTRIBUTE) ?? 0) : null;
                $base = 'link' === $element->localName ? UrlResolver::resolve($element->getAttribute('href') ?? '', UrlResolver::baseOf($identities[$element] ?? $element)) : UrlResolver::baseOf($identities[$element] ?? $element);
                $sheets[] = [$sheet, $scope, $tree, null === $tree ? 0 : ($treeDepths[$tree] ?? 0), $base];
            }
            $userAgent = $this->userAgentStylesheet ?? HtmlUserAgent::DOCUMENT.$quirks;
            $hash = hash('xxh128', $userAgent."\0".serialize($sheets));
            if ($hash !== $this->stylesheetHash) {
                $loader = new class($this->resources) implements StylesheetLoaderInterface {
                    public function __construct(private readonly ResourceLoader|ResourceCollection $resources)
                    {
                    }

                    public function load(string $href): string
                    {
                        return $this->resources->load($href) ?? throw new InvalidArgumentException('The stylesheet could not be loaded.');
                    }
                };
                [$rules, $registered, $keyframes, $functions, $counterStyles, $positionTries, $features, $htmlNamespaceRules] = self::userAgentStylesheet($loader, HtmlUserAgent::BASELINE.$userAgent, $this->allowUnitlessLengths);
                if (null === $this->userAgentStylesheet) {
                    $this->addHtmlNamespaceRules($htmlNamespaceRules);
                }
                $userAgentRules = \count($rules);
                $parser = new CssParser($loader, null, false, $this->allowUnitlessLengths);
                foreach ($sheets as [$sheet, $scope, $tree, $depth, $base]) {
                    foreach ($parser->parse($sheet, [], $scope, $base) as $rule) {
                        $selector = $rule->selector;
                        if (null !== $tree) {
                            try {
                                $selector = Selector::parse(Selector::inTree($selector->source, $tree));
                            } catch (InvalidArgumentException) {
                                continue;
                            }
                        }
                        $rules[] = new CssRule($selector, $rule->declarations, $rule->media, $rule->order, $rule->layer, $rule->userAgent, $rule->containers, $rule->scoped, $rule->starting, $depth);
                    }
                }
                $registered = array_replace($registered, $parser->takeRegisteredProperties());
                $keyframes = array_replace($keyframes, $parser->takeKeyframes());
                $functions = array_replace($functions, $parser->takeFunctions());
                $counterStyles = array_replace($counterStyles, $parser->takeCounterStyles());
                $positionTries = array_replace($positionTries, $parser->takePositionTries());
                $this->sourceStylesheet = new ParsedStylesheet($rules, $registered, $keyframes, $counterStyles, $functions, $positionTries);
                $this->sourceFeatures = $features | self::ruleFeatures(\array_slice($rules, $userAgentRules));
                $this->stylesheetHash = $hash;
            }
            $parsedStylesheet = $this->sourceStylesheet;
        }
        $rules = $parsedStylesheet->rules;
        $defaultFeatures = 0;
        // Internal explicit-profile bundles own their compiled user-agent origins.
        if (null === $this->userAgentStylesheet && $parsedStylesheet !== $this->sourceStylesheet) {
            [$defaults, , , , , , $defaultFeatures, $htmlNamespaceRules] = self::userAgentStylesheet(null, HtmlUserAgent::BASELINE.HtmlUserAgent::DOCUMENT.$quirks, false);
            $this->addHtmlNamespaceRules($htmlNamespaceRules);
            $rules = [...$defaults, ...$rules];
        }
        if ($this->activeStylesheet !== $parsedStylesheet) {
            $this->ruleFeatures = $parsedStylesheet === $this->sourceStylesheet ? $this->sourceFeatures : $defaultFeatures | self::ruleFeatures($parsedStylesheet->rules);
            $this->elementValues->setFunctions($parsedStylesheet->functions);
            $this->counterStyles = null;
            $this->activeStylesheet = $parsedStylesheet;
        }
        $this->colors->reset();
        $this->containerUnits = 0 !== ($this->ruleFeatures & self::RULE_CONTAINER_UNITS) || null !== $document->querySelector('[style*="cq" i]');
        $stage = $this->cascade->collect($document, $width, $height, $parsedStylesheet, $rules, $this->htmlNamespaceRules, $states, $this->hasScrollControls(), $containerMap, $identities, $styleParents);
        if ($this->cascade->hasResourceBases()) {
            $this->hasResourceBases = true;
        }
        $canPrepare = $prepare && null === $containerMap && !$this->hasContainerQueries() && !$this->hasScrollControls();
        $result = $this->compute($stage, $timeline, $time, $canPrepare, $containerMap);
        if ($canPrepare && !($timeline?->hasScrollAnimations() ?? false) && !($timeline?->hasLayoutTransitions() ?? false)) {
            $this->preparedCascade = $stage;
        }

        return $result;
    }

    /**
     * Reuses the computed styles of elements whose inputs did not change while the lifetime object lives.
     *
     * The text measurements must stay the same during that lifetime.
     *
     * @internal
     */
    public function reuseComputedStyles(?object $lifetime): void
    {
        $this->reuseLifetime = null === $lifetime ? null : \WeakReference::create($lifetime);
    }

    /** @internal */
    public function isPreparedFor(\Dom\Document $document): bool
    {
        if (null === $this->preparedCascade || $this->preparedCascade->document !== $document) {
            return false;
        }
        $index = 0;
        foreach ($document->querySelectorAll('*') as $element) {
            if (($this->preparedCascade->elements[$index++] ?? null) !== $element) {
                return false;
            }
        }

        return $index === \count($this->preparedCascade->elements);
    }

    /** Reuses matching only when the embedding runtime has verified an unchanged document and context. */
    public function resolvePrepared(Timeline $timeline, float $time): \SplObjectStorage
    {
        if (null === $this->preparedCascade) {
            throw new InvalidArgumentException('No unchanged cascade has been prepared.');
        }
        $stage = $this->preparedCascade;
        $this->releaseComputedStyles();

        return $this->compute($stage, $timeline, $time, true);
    }

    /**
     * What the last resolution gave the later stages besides the styles, for a frame that takes those styles again.
     *
     * @internal
     */
    public function getOutputs(): array
    {
        return [$this->cascadeRecords, $this->pseudoStyles, $this->pseudoDeclaredStyles, $this->userAgentWinners, $this->explicitWinners, $this->hasResourceBases, $this->preparedCascade];
    }

    /** @internal */
    public function adoptOutputs(array $outputs): void
    {
        [$this->cascadeRecords, $this->pseudoStyles, $this->pseudoDeclaredStyles, $this->userAgentWinners, $this->explicitWinners, $this->hasResourceBases, $this->preparedCascade] = $outputs;
    }

    public function getPseudoDeclaredStyle(\Dom\Element $element, string $role): array
    {
        return ($this->pseudoDeclaredStyles[$element] ?? [])[$role] ?? [];
    }

    /**
     * Measures a text in the font of a computed style.
     *
     * @param array<string, string> $style
     */
    public function measureText(string $text, array $style): TextMetrics
    {
        return $this->textMeasurer->measure($text, $this->typography->queryFont($style));
    }

    /**
     * Measures the unshaped advance of the glyph of a character in the font of a computed style.
     *
     * @param array<string, string> $style
     */
    public function measureGlyphAdvance(string $character, array $style): float
    {
        return TypographyResolver::glyphAdvance($this->textMeasurer, $character, $this->typography->queryFont($style));
    }

    public function getCounterStyles(): CounterStyles
    {
        // Built for the first counter or list marker that needs them: most pages have none
        if (null === $this->counterStyles) {
            $this->counterStyles = new CounterStyles();
            $this->counterStyles->add($this->activeStylesheet->counterStyles ?? []);
        }

        return $this->counterStyles;
    }

    public function getPositionTries(): array
    {
        return ($this->activeStylesheet ?? $this->sourceStylesheet)->positionTries ?? [];
    }

    public function getPseudoStyle(\Dom\Element $element, string $name): array
    {
        return ($this->pseudoStyles[$element] ?? [])[$name] ?? [];
    }

    /**
     * Winning declarations retain their source property and order independently of used-value normalization.
     * Absence from declarations means that a computed value comes from inheritance or an initial value.
     *
     * @return array{
     *     computed: array<string, string>,
     *     resolved: array<string, string>,
     *     cascaded: array<string, string>,
     *     specified: array<string, true>,
     *     declarations: array<string, array{
     *         value: string,
     *         source: string,
     *         source-value: string,
     *         expansion: list<string>,
     *         implicit: bool,
     *         explicit-candidate: array{0: string, ...}|null,
     *         priority: list<int|string>,
     *         order: array{int, int},
     *         important: bool,
     *         origin: string,
     *         valid: bool,
     *         initial: bool,
     *     }>,
     *     matched-rules?: list<int>,
     *     normal-line-height?: true,
     *     line-height-number?: numeric-string,
     *     animated?: array<string, true>,
     *     pseudos?: array<string, array>,
     *     starting-style?: array,
     *     starting-rules?: list<int>,
     *     scroll-driven?: bool,
     * }
     */
    public function getCascadeRecord(\Dom\Element $element, ?string $pseudoElement = null): array
    {
        if (null !== $pseudoElement) {
            return ($this->cascadeRecords[$element]['pseudos'] ?? [])[$pseudoElement] ?? ['computed' => [], 'resolved' => [], 'cascaded' => [], 'specified' => [], 'declarations' => []];
        }

        return $this->cascadeRecords[$element] ?? ['computed' => [], 'resolved' => [], 'cascaded' => [], 'specified' => [], 'declarations' => []];
    }

    public static function inheritedValues(array $parent, array $registered = []): array
    {
        static $names = null;
        $names ??= array_fill_keys(self::INHERITED, true);
        $values = [];
        foreach ($parent as $property => $value) {
            if (isset($names[$property]) || str_starts_with($property, '--')) {
                $values[$property] = $value;
            }
        }
        foreach ($registered as $property => [$inherits, $initial]) {
            if (!$inherits) {
                unset($values[$property]);
            }
            if (!isset($values[$property]) && null !== $initial) {
                $values[$property] = $initial;
            }
        }

        return $values;
    }

    public function releaseComputedStyles(): void
    {
        $this->cascadeRecords = new \SplObjectStorage();
        $this->pseudoStyles = new \SplObjectStorage();
        $this->pseudoDeclaredStyles = new \SplObjectStorage();
        $this->userAgentWinners = new \SplObjectStorage();
        $this->explicitWinners = new \SplObjectStorage();
        $this->cascade->release();
        $this->colors->reset();
    }

    /**
     * Whether the user agent style sheet is the HTML one that is like Chrome's, not one that replaces it.
     */
    public function hasHtmlUserAgent(): bool
    {
        return null === $this->userAgentStylesheet;
    }

    public function hasScrollControls(): bool
    {
        return 0 !== ($this->ruleFeatures & self::RULE_SCROLL_CONTROLS);
    }

    /**
     * Whether rules give scroll buttons content, and whether they give a ::before or an ::after content: the boxes beside the
     * texts of the lines, asked once per text.
     *
     * @return array{bool, bool}
     */
    public function inlineContentFeatures(): array
    {
        return [0 !== ($this->ruleFeatures & self::RULE_SCROLL_CONTROLS), 0 !== ($this->ruleFeatures & self::RULE_GENERATED_CONTENT)];
    }

    /**
     * Whether the styles depend on the size of containers: through container queries, or container query length units
     * in the document of the last resolution.
     */
    public function hasContainerQueries(): bool
    {
        return $this->containerUnits || 0 !== ($this->ruleFeatures & self::RULE_CONTAINER_QUERIES);
    }

    /**
     * @internal Whether a media query list, like the media attribute of a <source>, matches; an invalid one does not
     */
    public function matchesMediaQuery(string $query, float $width, float $height): bool
    {
        return $this->queries->matchesMediaQuery($query, $width, $height);
    }

    private function compute(PreparedCascade $stage, ?Timeline $timeline, float $time, bool $cloneWinners, ?ContainerMap $containers = null): \SplObjectStorage
    {
        $document = $stage->document;
        $hasCustomKeyframes = null !== $timeline && array_any($stage->stylesheet->keyframes, static fn (array $frames): bool => array_any($frames, static fn (array $frame): bool => array_any(array_keys($frame[1]), static fn (string $property): bool => str_starts_with($property, '--'))));
        $elementStates = $stage->states;
        $startingElements = $stage->startingElements;
        $matchedRules = $stage->matchedRules;
        $pseudoWinners = $stage->pseudoWinners;
        [$normalWinners, $startingWinners] = $this->winnerSnapshots($stage, $cloneWinners);
        $sharedRecords = new RecordSharing();
        $this->pseudoStyles = new \SplObjectStorage();
        $this->pseudoDeclaredStyles = new \SplObjectStorage();
        $this->cascadeRecords = new \SplObjectStorage();
        $run = new StyleComputation($stage, $timeline, $time, $containers, $hasCustomKeyframes);
        $run->containerUnits = $this->containerUnits;
        $result = $run->result;
        $lineHeightMultipliers = $run->lineHeightMultipliers;
        $renderedElements = $run->renderedElements;
        $reuse = $this->computedStyleReuse($stage, $timeline, $hasCustomKeyframes);
        $reusing = null !== $reuse;
        $reuse ??= new \WeakMap();
        $sharing = [];
        foreach ($stage->elements as $element) {
            $isStarting = isset($startingElements[$element]);
            $winners = $isStarting ? $startingWinners : $normalWinners;
            $siblingReads = $this->elementValues->getSiblingReads();
            $attributeReads = $this->elementValues->getAttributeReads();
            $reuseKey = !$reusing || $isStarting ? null : $this->reuseKey($element, $winners, $pseudoWinners, $result, $renderedElements, $lineHeightMultipliers, $run->fontSizeOrigins, $document, $elementStates, $matchedRules, null !== $timeline);
            if (null !== $reuseKey && null !== ($reused = $reuse[$element] ?? null) && $reused[0] === $reuseKey && $reused[2] === $timeline?->getState($element)) {
                $this->restoreOutputs($element, $reused[1], $winners, $renderedElements, $lineHeightMultipliers, $result, $run->fontSizeOrigins);

                continue;
            }
            $shareKey = null;
            // The state of a sibling that animates nothing follows from its style and its last state alone
            $lastState = $timeline?->getState($element);
            if (null !== $reuseKey) {
                $shareKey = $reuseKey;
                $shareKey[2] = array_values(array_filter($reuseKey[2], static fn (array $attribute): bool => null === $attribute[0] && \in_array($attribute[1], ['dir', 'size', 'hidden', 'multiple', 'open', 'type'], true)));
                foreach ($sharing as [$candidateKey, $outputs, $state, $candidateLastState]) {
                    if ($candidateKey !== $shareKey || $candidateLastState !== $lastState) {
                        continue;
                    }
                    $this->restoreOutputs($element, $outputs, $winners, $renderedElements, $lineHeightMultipliers, $result, $run->fontSizeOrigins);
                    $timeline?->adoptState($element, $state);
                    $reuse[$element] = [$reuseKey, $outputs, $state];

                    continue 2;
                }
            }
            $startingRecord = null;
            if ($isStarting) {
                $startingRecord = $this->computeElement($run, $element, $startingWinners, true, null)[1];
                unset($lineHeightMultipliers[$element], $renderedElements[$element]);
            }
            [$values, $record, $variableInputs, $fontSize, $rootSize, $normalLineHeight, $rendered] = $this->computeElement($run, $element, $normalWinners, false, $startingRecord);
            $this->cascadeRecords[$element] = $record;
            $result[$element] = $values;
            $pseudos = $this->computePseudoElements($run, $element, $values, $record, $fontSize, $rootSize, $normalLineHeight, $rendered);
            if (null !== $shared = $sharedRecords->share($this->cascadeRecords[$element], $pseudos)) {
                $this->cascadeRecords[$element] = $shared[0];
                $result[$element] = $shared[0]['computed'];
                if ($pseudos) {
                    $this->pseudoStyles[$element] = $shared[1];
                }
            }
            if (null !== $reuseKey && $siblingReads === $this->elementValues->getSiblingReads() && null === $variableInputs && !($timeline?->isLively($element) ?? false) && !isset($run->containerUnitReaders[$element])) {
                $reuse[$element] = [$reuseKey, [$result[$element], $this->cascadeRecords[$element], $lineHeightMultipliers[$element] ?? null, $renderedElements[$element], $normalWinners[$element], $this->pseudoStyles[$element] ?? [], $this->pseudoDeclaredStyles[$element] ?? null, $run->fontSizeOrigins[$element] ?? null], $timeline?->getState($element)];
                if (null !== $shareKey && $attributeReads === $this->elementValues->getAttributeReads()) {
                    // Siblings that differ only by attributes the style does not read get the same style
                    array_unshift($sharing, [$shareKey, $reuse[$element][1], $reuse[$element][2], $lastState]);
                    array_splice($sharing, 8);
                }
            } elseif ($reusing) {
                unset($reuse[$element]);
            }
        }

        return $result;
    }

    /**
     * Replaces the container query length units of the values an element or one of its pseudo-elements declares with
     * pixels: a frame resolves them with the containers its previous layout gave, which the frame then reads again.
     */
    private function resolveContainerUnits(StyleComputation $run, \Dom\Element $element, array &$values, bool $pseudoElement = false): void
    {
        $vertical = 'horizontal-tb' !== ($values['writing-mode'] ?? 'horizontal-tb');
        foreach ($values as $property => $value) {
            if (str_starts_with($property, '--') || \in_array($property, ['content', 'font-family', 'quotes', 'grid-template-areas'], true) || false === stripos($value, 'cq')) {
                continue;
            }
            if (null !== $resolved = $this->queries->containerLengths($value, $element, $run->containers, $run->stage->width, $run->stage->height, $vertical, $pseudoElement)) {
                $values[$property] = $resolved;
                $readers = $run->containerUnitReaders;
                $readers[$element] = true;
            }
        }
    }

    private function winnerSnapshots(PreparedCascade $stage, bool $clone): array
    {
        $normalWinners = $clone ? clone $stage->winners : $stage->winners;
        $startingWinners = $clone && null !== $stage->startingWinners ? clone $stage->startingWinners : $stage->startingWinners;
        $this->userAgentWinners = $clone ? clone $stage->userAgentWinners : $stage->userAgentWinners;
        $this->explicitWinners = $clone ? clone $stage->explicitWinners : $stage->explicitWinners;
        if ($clone) {
            foreach ([[$stage->winners, $normalWinners], [$stage->startingWinners, $startingWinners]] as [$source, $target]) {
                if (null === $source) {
                    continue;
                }
                foreach ([$this->userAgentWinners, $this->explicitWinners] as $metadata) {
                    if (isset($metadata[$source])) {
                        $metadata[$target] = $metadata[$source];
                    }
                }
            }
        }

        return [$normalWinners, $startingWinners];
    }

    private function computedStyleReuse(PreparedCascade $stage, ?Timeline $timeline, bool $hasCustomKeyframes): ?\WeakMap
    {
        $reuseScope =
            null !== $this->reuseLifetime
            && null === $stage->identities
            && null === $stage->styleParents
            && null === $this->colorLookup
            && null === $this->valueResolver
                ? [
                    $this->reuseLifetime,
                    \WeakReference::create($stage->document),
                    $stage->stylesheet,
                    $stage->width,
                    $stage->height,
                    $this->hasResourceBases ? UrlResolver::baseOf($stage->document) : null,
                    null === $timeline,
                    $hasCustomKeyframes,
                ] : null;
        if (null === $reuseScope || $reuseScope !== $this->computedStyleReuseScope) {
            $this->computedStyleReuse = null === $reuseScope ? null : new \WeakMap();
            $this->computedStyleReuseScope = $reuseScope;
        }

        return $this->computedStyleReuse;
    }

    private function computeElement(StyleComputation $run, \Dom\Element $element, \WeakMap $winners, bool $isStarting, ?array $startingRecord): array
    {
        $stage = $run->stage;
        $timeline = $run->timeline;
        $result = $run->result;
        $lineHeightMultipliers = $run->lineHeightMultipliers;
        $renderedElements = $run->renderedElements;
        $document = $stage->document;
        $width = $stage->width;
        $height = $stage->height;
        $registered = $stage->stylesheet->registered;
        $identities = $stage->identities;
        $parent = $stage->styleParents[$element] ?? $element->parentElement;
        if (isset($stage->styleParents[$element]) && !isset($result[$parent])) {
            throw new InvalidArgumentException('A detached style target requires its parent to be computed first.');
        }
        $inherited = null !== $parent ? ($result[$parent] ?? []) : [];
        $inheritedOverrides = [];
        if (null !== $parent && 'details' === $parent->localName && !Details::isSummary($parent, $element)) {
            $inheritedOverrides = self::inheritedValues($this->getPseudoDeclaredStyle($parent, 'details-content'));
            $inherited = array_replace($inherited, $inheritedOverrides);
        }
        // Siblings inherit from the same parent values
        if ($inherited !== ($run->lastInherited[0] ?? null)) {
            $run->lastInherited = [$inherited, self::inheritedValues($inherited, $registered)];
        }
        $values = $run->lastInherited[1];
        if (isset($values['text-indent'])) {
            $values['text-indent'] = $this->lengths->inheritedLength($parent, 'text-indent', $values['text-indent'], $inherited, $width, $height, $run->inheritedLengths);
        }
        $inheritedProperties = null === $timeline ? [] : array_fill_keys(array_keys(self::inheritedValues($inherited)), true);
        if (null !== $timeline) {
            foreach ($registered as $property => [$inherits]) {
                if (!$inherits) {
                    unset($inheritedProperties[$property]);
                }
            }
        }
        ElementDefaults::apply($values, $element, $stage->states, $this->defaultFont->direction);
        [$cascaded, $animationCascaded] = $this->applyCascadedValues($run, $element, $parent, $winners, $values, $inheritedProperties, $inherited, $inheritedOverrides);
        $variableInputs = null !== $timeline && ($run->hasCustomKeyframes && (isset($values['animation']) || isset($values['animation-name'])) || (isset($values['transition']) || isset($values['transition-property'])) && array_any(array_keys($values), static fn (string $property): bool => str_starts_with($property, '--'))) ? $values : null;
        [$resolvedValues, $invalidRegistered, $attributes] = $this->resolveDeclaredValues($run, $element, $parent, $winners, $values, $inheritedProperties, $inherited);
        if ($run->containerUnits) {
            $this->resolveContainerUnits($run, $element, $values);
        }
        $logicalValues = null !== $variableInputs ? $values : null;
        $logicalWinners = null !== $variableInputs ? ($winners[$element] ?? []) : [];
        [$values, $physicalWinners] = ComputedValues::physical($values, $winners[$element] ?? [], $inherited);
        $winners[$element] = $physicalWinners;
        if (isset($values['white-space-collapse']) || isset($values['text-wrap-mode'])) {
            $used = $values;
            unset($used['white-space']);
            $values['white-space'] = WhiteSpace::resolve($used);
        }
        $values = self::legacyBreakWord($values);
        $values = ComputedValues::display($values, $element);
        $rendered = 'none' !== ($values['display'] ?? 'inline') && (null === $parent || ($renderedElements[$parent] ?? true));
        if (null !== $parent && 'details' === $parent->localName && !$parent->hasAttribute('open') && !Details::isSummary($parent, $element)) {
            $rendered = false;
        }
        $renderedElements[$element] = $rendered;
        $scheme = ColorScheme::used($values['color-scheme'] ?? 'normal', $this->preferredScheme);
        foreach ($cascaded as $property => $value) {
            if (preg_match('/(?:attr|sibling-index|sibling-count)\\(/i', $value)) {
                if (isset($values[$property])) {
                    $cascaded[$property] = $values[$property];
                } else {
                    unset($cascaded[$property]);
                }
            }
        }
        $values = $this->resolveUrls($values, $winners[$element] ?? [], $identities[$element] ?? $element);
        $resolvedSemantic = $values;
        $declaredSize = ($winners[$element] ?? [])['font-size'][0] ?? null;
        $ownSize = !isset($inherited['font-size']) || ($values['font-size'] ?? null) !== $inherited['font-size'] || null !== $declaredSize && !\in_array(strtolower($declaredSize), ['inherit', 'unset'], true);
        $fontSizeOrigins = $run->fontSizeOrigins;
        [$values, $fontSizeOrigins[$element]] = $this->typography->elementFontSize(ComputedValues::opacity(ComputedValues::flexFactors($values)), $inherited, $ownSize, null !== $parent ? ($run->fontSizeOrigins[$parent] ?? null) : null, (float) (($result[$document->documentElement] ?? [])['font-size'] ?? $this->defaultFont->size), $width, $height);
        $values = $this->colors->resolve($values, $inherited, $scheme);
        $fontWeightInjected = null !== $timeline && !isset($values['font-weight']);
        $fontWeightChanged = false;
        if (null !== $timeline) {
            $values['font-weight'] = TypographyResolver::computedFontWeight($values['font-weight'] ?? (string) $this->defaultFont->weight, (float) ($inherited['font-weight'] ?? $this->defaultFont->weight));
        }
        $hasShadows = isset($values['box-shadow']) && 'none' !== strtolower(trim($values['box-shadow'])) || isset($values['text-shadow']) && 'none' !== strtolower(trim($values['text-shadow']));
        if ($hasShadows || $this->lengths->prepareDropShadow($values) || isset($values['clip']) && 'auto' !== strtolower(trim($values['clip']))) {
            [$shadowStyle] = $this->typography->normalizeTypography($values, $inherited, $result[$document->documentElement] ?? null, ($winners[$element] ?? [])['line-height'][0] ?? null, null !== $parent ? ($lineHeightMultipliers[$parent] ?? null) : null, $width, $height, $run->lastNormalQuery);
            $values = $this->lengths->shadowValues($values, $shadowStyle, $result[$document->documentElement] ?? $shadowStyle, $scheme, $width, $height);
            $values = $this->lengths->clipValues($values, $shadowStyle, $result[$document->documentElement] ?? $shadowStyle, $width, $height);
        }
        if ($isStarting) {
            $startingAnimationValues = $values;
        }
        // An element whose display became none still runs the transitions it had: display can transition with allow-discrete
        $leaving = !$rendered && !$isStarting && null !== $timeline && 'none' === ($values['display'] ?? 'inline') && (null === $parent || ($renderedElements[$parent] ?? true)) && null !== $timeline->getState($identities[$element] ?? $element) && !(null !== $parent && 'details' === $parent->localName);
        if (!$isStarting && null !== $timeline && (!$rendered && !$leaving || 'reduce' === ($this->mediaFeatures['prefers-reduced-motion'] ?? 'no-preference'))) {
            $timeline->forget($identities[$element] ?? $element);
        } elseif (!$isStarting && null !== $timeline) {
            $fontWeightChanged = $this->animateElement($run, $element, $parent, $winners, $values, $resolvedValues, $resolvedSemantic, $invalidRegistered, $inheritedProperties, $scheme, $inherited, $variableInputs, $logicalValues, $logicalWinners, $attributes, $startingRecord);
            if ($leaving) {
                $rendered = $renderedElements[$element] = 'none' !== ($values['display'] ?? 'inline');
            }
        }
        if (null !== $timeline) {
            $values = ComputedValues::flexFactors($values);
        }
        // Reuse fully resolved normalization inputs within this computation.
        // User callbacks and per-element Timeline effects have already run.
        $values = $this->resolveUrls($values, $winners[$element] ?? [], $identities[$element] ?? $element);
        if ($fontWeightInjected && !$fontWeightChanged) {
            unset($values['font-weight']);
        }
        if (null === $this->userAgentStylesheet && 'textarea' === $element->localName && Namespaces::HTML === $element->namespaceURI) {
            // Like Chrome, a textarea scrolls also when its overflow is visible
            foreach (['overflow-x', 'overflow-y'] as $axis) {
                if ('visible' === strtolower(trim($values[$axis] ?? 'visible'))) {
                    $values[$axis] = 'auto';
                }
            }
            if (isset($values['overflow'])) {
                $values['overflow'] = $values['overflow-x'] === $values['overflow-y'] ? $values['overflow-x'] : $values['overflow-x'].' '.$values['overflow-y'];
            }
        }
        $values = ComputedValues::borderWidths(ComputedValues::textJustify(ComputedValues::overflow(ComputedValues::opacity($values, true))), ElementDefaults::defaultBorderStyle($element, $values));
        $values = ComputedValues::display($values, $element);
        [$fontSize, $rootSize, $normalLineHeight, $preferredNormal] = $this->normalizeElementTypography($run, $element, $parent, $winners, $values, $inherited);
        if ($hasShadows || $this->lengths->prepareDropShadow($values) || isset($values['clip']) && 'auto' !== strtolower(trim($values['clip']))) {
            // Relative own paint lengths follow the final animated font; inherited values
            // already contain their parent's canonical computed lengths and scheme.
            $appliedShadows = null !== $timeline && !$isStarting ? array_fill_keys($timeline->getAppliedProperties($identities[$element] ?? $element), true) : [];
            foreach (['box-shadow', 'text-shadow', 'clip', 'filter'] as $property) {
                if (!isset($appliedShadows[$property]) && isset($resolvedSemantic[$property])) {
                    $values[$property] = $resolvedSemantic[$property];
                }
            }
            $values = $this->lengths->shadowValues($values, $values, $result[$document->documentElement] ?? $values, $scheme, $width, $height);
            $values = $this->lengths->clipValues($values, $values, $result[$document->documentElement] ?? $values, $width, $height);
        }
        $specified = array_fill_keys(array_keys($inheritedOverrides), true);
        foreach ($winners[$element] ?? [] as $property => [$declaration]) {
            if (null !== $declaration && !\in_array($declaration, ['inherit', 'unset'], true) && (isset($resolvedValues[$property]) || 'initial' === $declaration)) {
                $specified[$property] = true;
            }
        }
        if ('match-parent' === strtolower(trim($values['text-align'] ?? ''))) {
            $values['text-align'] = TextAlignment::parent($inherited);
        }
        // A table does not take the -webkit- alignments of <center> and of the align attribute, like Chrome
        if ('table' === $element->localName && str_starts_with($values['text-align'] ?? '', '-webkit-') && Namespaces::HTML === $element->namespaceURI) {
            $values['text-align'] = 'start';
        }
        $declarations = $this->declarationRecords($winners, $element, $resolvedValues, $invalidRegistered);
        [$values, $resolvedSemantic] = self::sharedStyles($run, '', $values, $resolvedSemantic);
        $record = ['computed' => $values, 'resolved' => $resolvedSemantic, 'cascaded' => $cascaded, 'specified' => $specified, 'declarations' => $declarations, 'matched-rules' => array_values($stage->matchedRules[$element] ?? [])];
        if ($preferredNormal) {
            $record['normal-line-height'] = true;
        } elseif (is_numeric($lineHeightMultipliers[$element] ?? null)) {
            $record['line-height-number'] = (string) $lineHeightMultipliers[$element];
        }
        if (!$isStarting && null !== $timeline) {
            $record['animated'] = $this->animationValues->animatedProperties($timeline->getAppliedProperties($identities[$element] ?? $element), null !== $parent ? ($this->cascadeRecords[$parent]['animated'] ?? []) : [], $animationCascaded, $declarations, $inheritedProperties, $resolvedValues, isset($lineHeightMultipliers[$element]));
            if ($timeline->hasScrollAnimation($identities[$element] ?? $element)) {
                $record['scroll-driven'] = true;
            }
        }
        if ($isStarting) {
            $record['animation-values'] = $startingAnimationValues;
        } elseif (null !== $startingRecord) {
            $record['starting-style'] = $startingRecord;
            $record['starting-rules'] = array_values($stage->startingElements[$element]);
        }

        return [$values, $record, $variableInputs, $fontSize, $rootSize, $normalLineHeight, $rendered];
    }

    private function applyCascadedValues(StyleComputation $run, \Dom\Element $element, ?\Dom\Element $parent, \WeakMap $winners, array &$values, array &$inheritedProperties, array $inherited, array $inheritedOverrides): array
    {
        $animated = null !== $run->timeline;
        $defaultDisplay = $values['display'];
        $own = $winners[$element] ?? [];
        if (isset($own['all'])) {
            $own = self::resetWinners($own, \array_map(static fn (array $winner) => $winner[0], $this->userAgentWinners[$winners][$element] ?? []) + ['display' => $defaultDisplay]);
            $winners[$element] = $own;
        }
        $cascaded = \array_map(static fn (array $winner) => $winner[0], $winners[$element] ?? []);
        foreach ($inheritedOverrides as $property => $value) {
            if (!isset($cascaded[$property]) || \in_array($cascaded[$property], ['inherit', 'unset'], true)) {
                $cascaded[$property] = $value;
            }
        }
        $animationCascaded = $cascaded;
        $initialSides = [];
        foreach ($winners[$element] ?? [] as $property => [$value, $rank]) {
            if (\in_array($value, ['revert', 'revert-layer'], true)) {
                $userAgent = \array_map(static fn (array $winner) => $winner[0], $this->userAgentWinners[$winners][$element] ?? []) + ['display' => $defaultDisplay];
                $value = CssWideKeywords::resolve($value, $property, !$rank[0] ? (bool) $rank[1] : !(bool) $rank[1], $userAgent, self::INHERITED);
            }
            if ($animated) {
                $animationCascaded[$property] = $value;
                unset($inheritedProperties[$property]);
            }
            if ('inherit' === $value && \in_array($property, ['overflow-inline', 'overflow-block'], true)) {
                $values[$property] = $value;
            } elseif ('inherit' === $value || 'unset' === $value && (str_starts_with($property, '--') || \in_array($property, self::INHERITED, true))) {
                if (isset($inherited[$property])) {
                    $values[$property] = $this->lengths->inheritedLength($parent, $property, $inherited[$property], $inherited, $run->stage->width, $run->stage->height, $run->inheritedLengths);
                    if ($animated) {
                        $inheritedProperties[$property] = true;
                    }
                } elseif ('http://www.w3.org/2000/svg' === $element->namespaceURI && null !== ($initial = SvgStyle::initial($property))) {
                    $values[$property] = $initial;
                } else {
                    unset($values[$property]);
                }
            } elseif ('initial' === $value || 'unset' === $value) {
                if (\in_array($property, ['font-style', 'letter-spacing', 'word-spacing', 'font-variant-caps', 'font-variant-numeric', 'font-variant-position'], true)) {
                    $values[$property] = 'normal';
                } elseif ('text-justify' === $property) {
                    $values[$property] = 'auto';
                } elseif ('http://www.w3.org/2000/svg' === $element->namespaceURI && null !== ($initial = SvgStyle::initial($property))) {
                    $values[$property] = $initial;
                } else {
                    unset($values[$property]);
                    if (isset(DeclarationExpander::SIDE_SHORTHANDS[$property])) {
                        $initialSides[] = $property;
                    }
                }
            } else {
                $values[$property] = $value;
            }
        }
        // A side of a shorthand that another declaration gives (one of the user agent style sheet too) takes its initial
        // value: its readers fall back to the shorthand for a side without a value
        foreach ($initialSides as $property) {
            $shorthand = DeclarationExpander::SIDE_SHORTHANDS[$property][0];
            if (isset($values[$shorthand]) && !isset($values[$property])) {
                $values[$property] = self::INITIAL_SIDES[$shorthand];
            }
        }

        return [$cascaded, $animationCascaded];
    }

    private function resolveDeclaredValues(StyleComputation $run, \Dom\Element $element, ?\Dom\Element $parent, \WeakMap $winners, array &$values, array &$inheritedProperties, array $inherited): array
    {
        $registered = $run->stage->stylesheet->registered;
        $plainPreparation = self::hasPlainPreparation($values, $registered, $winners[$element] ?? []);
        if ($plainPreparation) {
            $resolvedValues = $values;
            $invalidRegistered = [];
        } else {
            [$values, $resolvedValues, $invalidRegistered] = $this->elementValues->resolveRegisteredValues($values, $registered, $inherited);
        }
        $attributes = [];
        foreach ($element->attributes as $attribute) {
            $attributes[$attribute->name] = ElementFunctions::masksAttribute($element, $attribute->name) ? '' : $attribute->value;
        }
        if (!$plainPreparation) {
            $resolvedValues = $this->elementValues->resolveElementValues($resolvedValues, $run->stage->width, $run->stage->height, $element, $parent, $attributes, $run->siblingPositions);

            foreach ($values as $property => $value) {
                $resolved = $resolvedValues[$property] ?? null;
                $source = ($winners[$element] ?? [])[$property][2] ?? $property;
                if (null !== $resolved && isset(($winners[$element] ?? [])[$property]) && ($resolvedValues[$source] ?? null) !== (($winners[$element] ?? [])[$property][3] ?? null)) {
                    $resolved = DeclarationExpander::resolvedValue($property, $source, $resolvedValues[$source] ?? $resolved, $this->isColor, $this->allowUnitlessLengths, self::svgUnitlessNumbers($element, ($winners[$element] ?? [])[$property] ?? null));
                    if ('writing-mode' === $property) {
                        $resolved = $this->resolvedWritingMode($resolved, $winners, $element, $inherited);
                    }
                }
                if (null === $resolved) {
                    if (isset($inherited[$property]) && \in_array($property, self::INHERITED, true)) {
                        $values[$property] = $inherited[$property];
                        if (null !== $run->timeline) {
                            $inheritedProperties[$property] = true;
                        }
                    } else {
                        unset($values[$property]);
                    }
                } else {
                    $values[$property] = $resolved;
                }
            }
        }

        return [$resolvedValues, $invalidRegistered, $attributes];
    }

    private function animateElement(StyleComputation $run, \Dom\Element $element, ?\Dom\Element $parent, \WeakMap $winners, array &$values, array &$resolvedValues, array &$resolvedSemantic, array &$invalidRegistered, array &$inheritedProperties, string &$scheme, array $inherited, ?array $variableInputs, ?array $logicalValues, array $logicalWinners, array $attributes, ?array $startingRecord): bool
    {
        $stage = $run->stage;
        $timeline = $run->timeline;
        $result = $run->result;
        $containers = $run->containers;
        $styleParents = $stage->styleParents;
        $width = $stage->width;
        $height = $stage->height;
        $registered = $stage->stylesheet->registered;
        $identity = $stage->identities[$element] ?? $element;
        $values = $timeline->apply(
            $identity,
            $values,
            $this->animationValues->keyframeValues($stage->stylesheet->keyframes, $values, $scheme, $registered, $inherited),
            $run->time,
            AnimationValues::importantProperties($winners[$element] ?? []),
            $startingRecord['animation-values'] ?? [],
            null === $containers ? null : fn (Animation $definition, array $edges): ?array => ScrollTimeline::fraction(
                $element,
                $definition,
                $values,
                $result,
                $containers,
                $styleParents,
                fn (string $value, bool $vertical, float $reference, array $style): ?float => $this->typography->mediaLength(
                    $value,
                    $width,
                    $height,
                    $this->typography->queryFont($style),
                    $this->typography->queryFont($result[$element->ownerDocument->documentElement] ?? []),
                    $vertical,
                    $reference,
                ),
                fn (float $viewport, bool $vertical): float => $this->layoutMetrics?->constrainLength($viewport, 'view-timeline-viewport', $vertical) ?? $viewport,
                $edges,
            ),
            null === $containers ? null : fn (string $property, string $from, string $to, array $style): array => SizeInterpolation::ends(
                $from,
                $to,
                'allow-keywords' === ($style['interpolate-size'] ?? ''),
                ($containers[$element] ?? [])['intrinsic-height'] ?? null,
                fn (string $value): ?float => $this->typography->mediaLength(
                    $value,
                    $width,
                    $height,
                    $this->typography->queryFont(($containers[$element] ?? [])['style'] ?? $style),
                    $this->typography->queryFont($result[$element->ownerDocument->documentElement] ?? []),
                    true,
                    ($containers[$parent] ?? [])['height'] ?? $height,
                ),
                'px',
                $this->layoutMetrics?->resolveUnit(1, 'px', true, 1) ?? 1.0,
            ),
            registered: $registered,
            parent: null === $parent ? null : $stage->identities[$parent] ?? $parent,
            inherited: $inheritedProperties,
        );
        $dependent = [];
        if (null !== $variableInputs) {
            $applied = array_fill_keys($timeline->getAppliedProperties($identity), true);
            $custom = array_filter($applied, static fn (string $property): bool => str_starts_with($property, '--'), \ARRAY_FILTER_USE_KEY);
            if ($custom) {
                $resolvedValues = array_replace($resolvedValues, array_intersect_key($values, $custom));
                $resolvedSemantic = array_replace($resolvedSemantic, array_intersect_key($values, $custom));
                $inputs = array_replace($variableInputs, array_intersect_key($values, $custom));
                [, $scope, $invalidVariables] = $this->elementValues->resolveRegisteredValues($inputs, $registered, $inherited);
                $invalidRegistered = array_replace($invalidRegistered, $invalidVariables);
                $scope = $this->elementValues->resolveElementValues($scope, $width, $height, $element, $parent, $attributes, $run->siblingPositions);
                $dependent = CustomProperties::dependents($inputs, $scope, $custom);
                foreach ($dependent as $property => $_) {
                    if (isset($applied[$property])) {
                        continue;
                    }
                    try {
                        if (!isset($scope[$property])) {
                            throw new InvalidArgumentException('An animated custom property made this value invalid.');
                        }
                        $resolved = $this->elementValues->resolveElementValue($scope[$property], $scope, $width, $height, $element, $parent, $attributes, $run->siblingPositions);
                        $source = ($winners[$element] ?? [])[$property][2] ?? $property;
                        $sourceValue = $scope[$source] ?? $resolved;
                        $resolved = DeclarationExpander::resolvedValue($property, $source, $sourceValue, $this->isColor, $this->allowUnitlessLengths, self::svgUnitlessNumbers($element, ($winners[$element] ?? [])[$property] ?? null));
                        if (null === $resolved) {
                            throw new InvalidArgumentException('An animated custom property made this declaration invalid.');
                        }
                        $values[$property] = $resolvedValues[$property] = $resolvedSemantic[$property] = $resolved;
                    } catch (InvalidArgumentException) {
                        unset($resolvedValues[$property], $resolvedSemantic[$property]);
                        if (isset($inherited[$property]) && \in_array($property, self::INHERITED, true)) {
                            $values[$property] = $inherited[$property];
                            $inheritedProperties[$property] = true;
                        } else {
                            unset($values[$property]);
                        }
                    }
                }
                if (null !== $logicalValues) {
                    $candidate = array_replace($logicalValues, array_intersect_key($values, $dependent + $applied));
                    [$candidate, $physicalWinners] = ComputedValues::physical($candidate, $logicalWinners, $inherited);
                    foreach ($logicalWinners as $property => $_) {
                        $old = LogicalProperties::physical($property, $logicalValues['writing-mode'] ?? 'horizontal-tb', $logicalValues['direction'] ?? 'ltr');
                        $new = LogicalProperties::physical($property, $values['writing-mode'] ?? 'horizontal-tb', $values['direction'] ?? 'ltr');
                        if ($old === $property && $new === $property) {
                            continue;
                        }
                        foreach ([$property, $old, $new] as $physical) {
                            if (!isset($applied[$physical])) {
                                if (isset($candidate[$physical])) {
                                    $values[$physical] = $candidate[$physical];
                                } else {
                                    unset($values[$physical]);
                                }
                            }
                        }
                    }
                    $winners[$element] = $physicalWinners;
                }
            }
        }
        $appliedColors = array_fill_keys($timeline->getAppliedProperties($identity), true);
        $fontWeightChanged = isset($appliedColors['font-weight']) || isset($dependent['font-weight']);
        if (isset($appliedColors['color']) || isset($dependent['color'])) {
            foreach ($resolvedSemantic as $property => $value) {
                if (!isset($appliedColors[$property]) && str_ends_with($property, '-color') && preg_match('/\\bcurrentcolor\\b/i', $value)) {
                    $values[$property] = $value;
                }
            }
        }
        $scheme = ColorScheme::used($values['color-scheme'] ?? 'normal', $this->preferredScheme);
        $values = $this->colors->resolve($values, $inherited, $scheme);

        return $fontWeightChanged;
    }

    private function normalizeElementTypography(StyleComputation $run, \Dom\Element $element, ?\Dom\Element $parent, \WeakMap $winners, array &$values, array $inherited): array
    {
        $root = $run->result[$run->stage->document->documentElement] ?? null;
        $lineHeightMultipliers = $run->lineHeightMultipliers;
        $normalizationInput = [$values, $inherited, $root, ($winners[$element] ?? [])['line-height'][0] ?? null, null !== $parent ? ($lineHeightMultipliers[$parent] ?? null) : null];
        if (null !== $run->lastPrincipalNormalization && $run->lastPrincipalNormalization[0] === $normalizationInput) {
            [$values, $fontSize, $rootSize, $normalLineHeight, $line, $multiplier, $preferredNormal] = $run->lastPrincipalNormalization[1];
            if (null !== $multiplier) {
                $lineHeightMultipliers[$element] = $multiplier;
            }
        } else {
            [$values, $fontSize, $rootSize, $normalLineHeight, $line, $multiplier, $preferredNormal] = $this->typography->normalizeTypography($values, $inherited, $root, ($winners[$element] ?? [])['line-height'][0] ?? null, null !== $parent ? ($lineHeightMultipliers[$parent] ?? null) : null, $run->stage->width, $run->stage->height, $run->lastNormalQuery);
            if (null !== $multiplier) {
                $lineHeightMultipliers[$element] = $multiplier;
            }
            $run->lastPrincipalNormalization = [$normalizationInput, [$values, $fontSize, $rootSize, $normalLineHeight, $line, $lineHeightMultipliers[$element] ?? null, $preferredNormal]];
        }

        return [$fontSize, $rootSize, $normalLineHeight, $preferredNormal];
    }

    private function computePseudoElements(StyleComputation $run, \Dom\Element $element, array $values, array $record, float $fontSize, float $rootSize, float $normalLineHeight, bool $rendered): array
    {
        $pseudos = [];
        $pseudoRecords = [];
        $nested = [];
        $pseudoWinners = $run->stage->pseudoWinners;
        if ($run->logicalButtons ??= array_any(array_keys($pseudoWinners), static fn (string $name): bool => str_starts_with($name, 'scroll-button(') && str_contains($name, ' '))) {
            $pseudoWinners = $this->foldedButtons($run, $element, $values, $pseudoWinners);
        }
        foreach ($pseudoWinners as $name => $pseudoMap) {
            if (!isset($pseudoMap[$element]) || !self::hasPseudoElement($run, $element, $name, $values)) {
                continue;
            }
            if (str_contains($name, '::')) {
                $nested[$name] = $pseudoMap;
                continue;
            }
            [$pseudos[$name], $pseudoRecords[$name]] = $this->computePseudoElement($run, $element, $name, $pseudoMap, $values, $record, $fontSize, $rootSize, $normalLineHeight, $rendered);
        }
        // The ::marker of a ::before or an ::after inherits from it
        foreach ($nested as $name => $pseudoMap) {
            if (null !== $owner = $pseudos[strstr($name, '::', true)] ?? null) {
                [$pseudos[$name], $pseudoRecords[$name]] = $this->computePseudoElement($run, $element, $name, $pseudoMap, $owner, $record, (float) ($owner['font-size'] ?? $fontSize), $rootSize, $normalLineHeight, $rendered);
            }
        }
        $run->timeline?->retainPseudoElements($run->stage->identities[$element] ?? $element, array_keys($pseudos));
        if ($pseudos) {
            $this->pseudoStyles[$element] = $pseudos;
            $record = $this->cascadeRecords[$element];
            $record['pseudos'] = $pseudoRecords;
            $this->cascadeRecords[$element] = $record;
        }

        return $pseudos;
    }

    /**
     * Like Chrome, the rules of a logical scroll button style the button of the direction its side has in the writing
     * mode of the element, as if they named it: their winners fold into those of that button, and they style no other.
     *
     * @param array<string, \WeakMap> $pseudoWinners
     *
     * @return array<string, \WeakMap>
     */
    private function foldedButtons(StyleComputation $run, \Dom\Element $element, array $values, array $pseudoWinners): array
    {
        foreach ($pseudoWinners as $name => $logical) {
            if (!str_starts_with($name, 'scroll-button(') || !str_contains($name, ' ')) {
                continue;
            }
            unset($pseudoWinners[$name]);
            [$direction, $side] = explode(' ', substr($name, 14, -1));
            if (!isset($logical[$element]) || ScrollControls::direction($side, $values) !== $direction) {
                continue;
            }
            $button = 'scroll-button('.$direction.')';
            $physical = $run->stage->pseudoWinners[$button] ?? null;
            $folded = $run->foldedButtons[$button] ??= new \WeakMap();
            $folded[$element] = self::foldedWinners($physical[$element] ?? [], $logical[$element]);
            // The user agent gives the logical buttons no style, and the explicit borders of both fold the same way
            $userAgent = $this->userAgentWinners[$folded] ??= new \WeakMap();
            $userAgent[$element] = null !== $physical ? $this->userAgentWinners[$physical][$element] ?? [] : [];
            $explicit = $this->explicitWinners[$folded] ??= new \WeakMap();
            $explicit[$element] = self::foldedWinners(null !== $physical ? $this->explicitWinners[$physical][$element] ?? [] : [], $this->explicitWinners[$logical][$element] ?? []);
            $pseudoWinners[$button] = $folded;
        }

        return $pseudoWinners;
    }

    /**
     * @param array<string, array> $winners
     * @param array<string, array> $others
     *
     * @return array<string, array>
     */
    private static function foldedWinners(array $winners, array $others): array
    {
        foreach ($others as $property => $winner) {
            if (!isset($winners[$property]) || $winner[1] >= $winners[$property][1]) {
                $winners[$property] = $winner;
            }
        }

        return $winners;
    }

    /**
     * The computed and resolved styles of an element or of a pseudo-element, as the same arrays as equal ones computed just
     * before: siblings, and the ::marker of each element, often compute the same styles, which each record would
     * otherwise hold a copy of.
     *
     * @param array<string, string> $computed
     * @param array<string, string> $resolved
     *
     * @return array{array<string, string>, array<string, string>}
     */
    private static function sharedStyles(StyleComputation $run, string $kind, array $computed, array $resolved): array
    {
        $recent = $run->recentStyles[$kind] ?? [];
        $computed = self::recentStyle($recent, $computed);
        $resolved = $resolved === $computed ? $computed : self::recentStyle($recent, $resolved);
        $run->recentStyles[$kind] = $recent;

        return [$computed, $resolved];
    }

    /**
     * @param list<array<string, string>> $recent
     * @param array<string, string>       $style
     *
     * @return array<string, string>
     */
    private static function recentStyle(array &$recent, array $style): array
    {
        foreach ($recent as $index => $candidate) {
            if ($candidate === $style) {
                if (0 < $index) {
                    array_splice($recent, $index, 1);
                    array_unshift($recent, $candidate);
                }

                return $candidate;
            }
        }
        array_unshift($recent, $style);
        if (\count($recent) > 16) {
            array_pop($recent);
        }

        return $style;
    }

    /**
     * Whether the element can have a pseudo-element that its rules style.
     *
     * A universal rule like the ::placeholder { color: GrayText } of the user agent matches every element, and each
     * style holds every inherited custom property: thousands of elements by the hundreds of custom properties of a
     * framework, for each such pseudo-element, fill gigabytes. ::marker and ::target-text keep a style on every element,
     * for inspection. The reuse key and the sharing key of an element hold what this reads.
     */
    private static function hasPseudoElement(StyleComputation $run, \Dom\Element $element, string $name, array $values): bool
    {
        return match ($name) {
            'placeholder' => \in_array($element->localName, ['input', 'textarea'], true),
            // The swatch wrapper of a color well, whose padding sets its baseline
            '-webkit-color-swatch-wrapper' => 'input' === $element->localName && 'color' === strtolower($element->getAttribute('type') ?? ''),
            'scroll-marker-group' => \in_array($values['scroll-marker-group'] ?? 'none', ['before', 'after'], true),
            // The group of a scroll container gathers the markers of its children
            'scroll-marker' => null !== ($parent = $element->parentElement) && \in_array(($run->result[$parent] ?? [])['scroll-marker-group'] ?? 'none', ['before', 'after'], true),
            // Prefixed pseudo-elements, like ::-webkit-file-upload-button, and those of unsupported contexts generate nothing
            default => !str_starts_with($name, '-') && !\in_array($name, Selector::IGNORED_FUNCTIONAL_PSEUDO_ELEMENTS, true),
        };
    }

    private function computePseudoElement(StyleComputation $run, \Dom\Element $element, string $name, \WeakMap $pseudoMap, array $values, array $record, float $fontSize, float $rootSize, float $normalLineHeight, bool $rendered): array
    {
        $stage = $run->stage;
        $timeline = $run->timeline;
        $result = $run->result;
        $identities = $stage->identities;
        $document = $stage->document;
        $width = $stage->width;
        $height = $stage->height;
        $lineHeightMultipliers = $run->lineHeightMultipliers;
        [$pseudo, $resolvedPseudo, $pseudoInherited] = $this->pseudoDeclaredValues($run, $element, $name, $pseudoMap, $values);
        if ($run->containerUnits) {
            $this->resolveContainerUnits($run, $element, $pseudo, true);
        }
        [$pseudo] = ComputedValues::physical($pseudo, $pseudoMap[$element], $values);
        if (isset($pseudo['white-space-collapse']) || isset($pseudo['text-wrap-mode'])) {
            $used = $pseudo;
            unset($used['white-space']);
            $pseudo['white-space'] = WhiteSpace::resolve($used);
        }
        $pseudo = self::legacyBreakWord($pseudo);
        $pseudo = $this->resolveUrls($pseudo, $pseudoMap[$element] ?? [], $identities[$element] ?? $element);
        $pseudo = ComputedValues::display($pseudo);
        if (str_starts_with($name, 'scroll-button(')) {
            $pseudo['display'] = ScrollControls::display($pseudo['display'] ?? 'inline');
        }
        $pseudoSemantic = $pseudo;
        $declaredSize = $pseudoMap[$element]['font-size'][0] ?? null;
        [$pseudo] = $this->typography->elementFontSize(ComputedValues::opacity(ComputedValues::flexFactors($pseudo)), $values, null !== $declaredSize && !\in_array(strtolower($declaredSize), ['inherit', 'unset'], true), $run->fontSizeOrigins[$element] ?? null, (float) (($result[$document->documentElement] ?? [])['font-size'] ?? $this->defaultFont->size), $width, $height);
        $inactiveTargetInput = null;
        if ('target-text' === $name && !\in_array($name, ($stage->states[$element] ?? [])['active-pseudo-elements'] ?? [], true) && empty($record['animated'])
            && !array_diff(array_keys($pseudoMap[$element]), ['color', 'background-color'])
            && !array_any($pseudoMap[$element], static fn (array $winner): bool => $winner[4] ?? false)) {
            $inactiveTargetInput = [$pseudo, $resolvedPseudo, $pseudoInherited, $values, $pseudoMap[$element], $fontSize, $rootSize, $normalLineHeight, $lineHeightMultipliers[$element] ?? null];
            if (null !== $run->lastInactiveTarget && $run->lastInactiveTarget[0] === $inactiveTargetInput) {
                $timeline?->forget($identities[$element] ?? $element, $name);

                return [$run->lastInactiveTarget[1], $run->lastInactiveTarget[2]];
            }
        }

        $pseudoScheme = ColorScheme::used($pseudo['color-scheme'] ?? 'normal', $this->preferredScheme);
        $pseudo = $this->colors->resolve($pseudo, $values, $pseudoScheme);
        $pseudoFontWeightInjected = null !== $timeline && !isset($pseudo['font-weight']);
        $pseudoFontWeightChanged = false;
        if (null !== $timeline) {
            $pseudo['font-weight'] = TypographyResolver::computedFontWeight($pseudo['font-weight'] ?? $values['font-weight'], (float) $values['font-weight']);
        }
        $pseudoHasShadows = isset($pseudo['box-shadow']) && 'none' !== strtolower(trim($pseudo['box-shadow'])) || isset($pseudo['text-shadow']) && 'none' !== strtolower(trim($pseudo['text-shadow']));
        if ($pseudoHasShadows || $this->lengths->prepareDropShadow($pseudo) || isset($pseudo['clip']) && 'auto' !== strtolower(trim($pseudo['clip']))) {
            [$shadowStyle] = $this->typography->normalizePseudoTypography(ComputedValues::writingMode($pseudo), $values, $result[$document->documentElement] ?? null, $pseudoMap[$element]['line-height'][0] ?? null, $lineHeightMultipliers[$element] ?? null, $fontSize, $rootSize, $normalLineHeight, $width, $height, $run->lastNormalQuery);
            $pseudo = $this->lengths->shadowValues($pseudo, $shadowStyle, $result[$document->documentElement] ?? $values, $pseudoScheme, $width, $height);
            $pseudo = $this->lengths->clipValues($pseudo, $shadowStyle, $result[$document->documentElement] ?? $values, $width, $height);
        }
        if (null !== $timeline) {
            $pseudoFontWeightChanged = $this->animatePseudoElement($run, $element, $name, $pseudoMap, $values, $pseudo, $pseudoSemantic, $pseudoScheme, $rendered);
        }
        if (null !== $timeline) {
            $pseudo = ComputedValues::flexFactors($pseudo);
        }
        if ($pseudoFontWeightInjected && !$pseudoFontWeightChanged) {
            unset($pseudo['font-weight']);
        }
        $pseudo = ComputedValues::textJustify(ComputedValues::overflow(ComputedValues::opacity($pseudo, true)));
        [$pseudo, $pseudoFontSize, $pseudoLine, $preferredPseudoNormal] = $this->typography->normalizePseudoTypography(ComputedValues::writingMode($pseudo), $values, $result[$document->documentElement] ?? null, $pseudoMap[$element]['line-height'][0] ?? null, $lineHeightMultipliers[$element] ?? null, $fontSize, $rootSize, $normalLineHeight, $width, $height, $run->lastNormalQuery);
        if ($pseudoHasShadows || $this->lengths->prepareDropShadow($pseudo) || isset($pseudo['clip']) && 'auto' !== strtolower(trim($pseudo['clip']))) {
            $appliedShadows = null !== $timeline ? array_fill_keys($timeline->getAppliedProperties($identities[$element] ?? $element, $name), true) : [];
            foreach (['box-shadow', 'text-shadow', 'clip', 'filter'] as $property) {
                if (!isset($appliedShadows[$property]) && isset($pseudoSemantic[$property])) {
                    $pseudo[$property] = $pseudoSemantic[$property];
                }
            }
            $pseudo = $this->lengths->shadowValues($pseudo, $pseudo, $result[$document->documentElement] ?? $values, $pseudoScheme, $width, $height);
            $pseudo = $this->lengths->clipValues($pseudo, $pseudo, $result[$document->documentElement] ?? $values, $width, $height);
        }
        $pseudo = $this->resolveUrls($pseudo, $pseudoMap[$element] ?? [], $identities[$element] ?? $element);
        [$pseudo, $pseudoSemantic] = self::sharedStyles($run, $name, $pseudo, $pseudoSemantic);
        $pseudoRecord = [
            'computed' => $pseudo,
            'resolved' => $pseudoSemantic,
            'cascaded' => \array_map(static fn (array $winner): string => $winner[0], $pseudoMap[$element]),
            'specified' => array_fill_keys(array_keys($pseudoMap[$element]), true),
            'declarations' => $this->declarationRecords($pseudoMap, $element, $resolvedPseudo),
        ];
        if ($preferredPseudoNormal) {
            $pseudoRecord['normal-line-height'] = true;
        } elseif (is_numeric($pseudoLine)) {
            $pseudoRecord['line-height-number'] = (string) $pseudoLine;
        }
        if (null !== $timeline) {
            $pseudoRecord['animated'] = $this->animationValues->animatedProperties($timeline->getAppliedProperties($identities[$element] ?? $element, $name), $record['animated'] ?? [], $pseudoRecord['cascaded'], $pseudoRecord['declarations'], $pseudoInherited, $resolvedPseudo, 'normal' === $pseudoLine || is_numeric($pseudoLine));
        }
        if (null !== $inactiveTargetInput) {
            $run->lastInactiveTarget = [$inactiveTargetInput, $pseudo, $pseudoRecord];
        }
        if (str_starts_with($name, 'highlight(') || \in_array($name, ['first-letter', 'first-line', 'before', 'after', 'details-content'], true)) {
            $properties = array_fill_keys(array_keys($pseudoMap[$element]), true);
            if (isset($properties['font-size'])) {
                $properties['line-height'] = true;
            }
            $declared = $this->pseudoDeclaredStyles[$element] ?? [];
            $declared[$name] = array_intersect_key($pseudo, $properties);
            $this->pseudoDeclaredStyles[$element] = $declared;
        }

        return [$pseudo, $pseudoRecord];
    }

    /**
     * The values a pseudo-element declares and inherits, before computation.
     *
     * Elements often give their pseudo-elements the same inherited values and the same declarations, like the ::marker
     * of every element: the values recently resolved for the pseudo-element serve again, unless a value callback must
     * see each one, or the declarations read the user agent winners of the element or the namespace of an SVG element.
     * The values read from the element are those it passes down, and those the declarations inherit. Elements of a few
     * kinds alternate, as the terms, descriptions and code of a reference page: the last ones are kept, not only one.
     */
    private function pseudoDeclaredValues(StyleComputation $run, \Dom\Element $element, string $name, \WeakMap $pseudoMap, array $values): array
    {
        $own = $pseudoMap[$element];
        $inherited = self::inheritedValues($values, $run->stage->stylesheet->registered);
        $input = null === $this->valueResolver && 'http://www.w3.org/2000/svg' !== $element->namespaceURI && !isset($own['all']) && !isset($own['writing-mode'])
            && !array_any($own, static fn (array $winner): bool => \in_array($winner[0], ['revert', 'revert-layer'], true))
            ? [$inherited, $own, array_intersect_key($values, $own)]
            : null;
        if (null === $input) {
            return $this->resolvePseudoDeclaredValues($run, $element, $pseudoMap, $values, $inherited);
        }
        $recent = $run->recentPseudoDeclared[$name] ?? [];
        foreach ($recent as $index => $last) {
            if ($last[0] === $input) {
                if (0 < $index) {
                    array_splice($recent, $index, 1);
                    array_unshift($recent, $last);
                    $run->recentPseudoDeclared[$name] = $recent;
                }

                return $last[1];
            }
        }
        $declared = $this->resolvePseudoDeclaredValues($run, $element, $pseudoMap, $values, $inherited);
        array_unshift($recent, [$input, $declared]);
        if (\count($recent) > 16) {
            array_pop($recent);
        }
        $run->recentPseudoDeclared[$name] = $recent;

        return $declared;
    }

    private function resolvePseudoDeclaredValues(StyleComputation $run, \Dom\Element $element, \WeakMap $pseudoMap, array $values, array $pseudo): array
    {
        $width = $run->stage->width;
        $height = $run->stage->height;
        $registered = $run->stage->stylesheet->registered;
        if (isset($pseudo['text-indent'])) {
            $pseudo['text-indent'] = $this->lengths->inheritedLength($element, 'text-indent', $pseudo['text-indent'], $values, $width, $height, $run->inheritedLengths);
        }
        $pseudoInherited = array_fill_keys(array_keys($pseudo), true);
        foreach ($registered as $property => [$inherits]) {
            if (!$inherits) {
                unset($pseudoInherited[$property]);
            }
        }
        $pseudo['display'] = 'inline';
        $pseudoOwn = $pseudoMap[$element];
        if (isset($pseudoOwn['all'])) {
            $pseudoOwn = self::resetWinners($pseudoOwn, \array_map(static fn (array $winner) => $winner[0], $this->userAgentWinners[$pseudoMap][$element] ?? []));
        }
        $initialSides = [];
        foreach ($pseudoOwn as $property => [$value, $rank]) {
            if (\in_array($value, ['revert', 'revert-layer'], true)) {
                $userAgent = \array_map(static fn (array $winner) => $winner[0], $this->userAgentWinners[$pseudoMap][$element] ?? []);
                $value = CssWideKeywords::resolve($value, $property, !$rank[0] ? (bool) $rank[1] : !(bool) $rank[1], $userAgent, self::INHERITED);
            }
            $inherits = 'inherit' === $value || 'unset' === $value && (str_starts_with($property, '--') || \in_array($property, self::INHERITED, true));
            if (!$inherits) {
                unset($pseudoInherited[$property]);
            }
            if ('inherit' === $value && \in_array($property, ['overflow-inline', 'overflow-block'], true)) {
                $pseudo[$property] = $value;
            } elseif ($inherits) {
                if (isset($values[$property])) {
                    $pseudo[$property] = $this->lengths->inheritedLength($element, $property, $values[$property], $values, $width, $height, $run->inheritedLengths);
                } elseif ('content' === $property) {
                    $pseudo[$property] = 'normal';
                } else {
                    unset($pseudo[$property]);
                }
            } elseif ('initial' === $value || 'unset' === $value) {
                if (\in_array($property, ['content', 'font-style', 'letter-spacing', 'word-spacing', 'font-variant-caps', 'font-variant-numeric', 'font-variant-position'], true)) {
                    $pseudo[$property] = 'normal';
                } elseif ('text-justify' === $property) {
                    $pseudo[$property] = 'auto';
                } else {
                    unset($pseudo[$property]);
                    if (isset(DeclarationExpander::SIDE_SHORTHANDS[$property])) {
                        $initialSides[] = $property;
                    }
                }
            } else {
                $pseudo[$property] = $value;
            }
        }
        foreach ($initialSides as $property) {
            $shorthand = DeclarationExpander::SIDE_SHORTHANDS[$property][0];
            if (isset($pseudo[$shorthand]) && !isset($pseudo[$property])) {
                $pseudo[$property] = self::INITIAL_SIDES[$shorthand];
            }
        }
        $resolvedPseudo = CustomProperties::resolve($pseudo);
        foreach ($pseudo as $property => $value) {
            $resolved = $resolvedPseudo[$property] ?? null;
            if (null !== $resolved) {
                try {
                    $resolved = $this->elementValues->resolveValue($resolved, $resolvedPseudo, $width, $height);
                } catch (InvalidArgumentException) {
                    $resolved = null;
                }
            }
            $source = $pseudoMap[$element][$property][2] ?? $property;
            if (null !== $resolved && isset($pseudoMap[$element][$property]) && ($resolvedPseudo[$source] ?? null) !== ($pseudoMap[$element][$property][3] ?? null)) {
                $resolved = DeclarationExpander::resolvedValue($property, $source, $resolvedPseudo[$source] ?? $resolved, $this->isColor, $this->allowUnitlessLengths, self::svgUnitlessNumbers($element, ($pseudoMap[$element] ?? [])[$property] ?? null));
                if ('writing-mode' === $property) {
                    $resolved = $this->resolvedWritingMode($resolved, $pseudoMap, $element, $values);
                }
            }
            if (null === $resolved) {
                unset($pseudo[$property], $resolvedPseudo[$property]);
            } else {
                $resolvedPseudo[$property] = $resolved;
                $pseudo[$property] = $resolved;
            }
        }

        return [$pseudo, $resolvedPseudo, $pseudoInherited];
    }

    private function animatePseudoElement(StyleComputation $run, \Dom\Element $element, string $name, \WeakMap $pseudoMap, array $values, array &$pseudo, array $pseudoSemantic, string $pseudoScheme, bool $rendered): bool
    {
        $stage = $run->stage;
        $timeline = $run->timeline;
        $result = $run->result;
        $containers = $run->containers;
        $styleParents = $stage->styleParents;
        $identity = $stage->identities[$element] ?? $element;
        $generated = !\in_array($name, ['before', 'after', 'scroll-marker'], true) && !str_starts_with($name, 'scroll-button(') || !\in_array(strtolower(trim($pseudo['content'] ?? 'none')), ['none', 'normal'], true);
        if (('marker' === $name || str_ends_with($name, '::marker')) && !str_contains($values['display'], 'list-item')) {
            $generated = false;
        }
        if ('target-text' === $name && !\in_array($name, ($stage->states[$element] ?? [])['active-pseudo-elements'] ?? [], true)) {
            $generated = false;
        }
        if ('scroll-marker-group' === $name && !ScrollControls::hostsMarkerGroup($values)) {
            $generated = false;
        } elseif ('scroll-marker' === $name) {
            $group = $styleParents[$element] ?? $element->parentElement;
            $generated = $generated && null !== $group && isset($result[$group]) && ScrollControls::hostsMarkerGroup($result[$group]);
        }
        $fontWeightChanged = false;
        if (!$rendered || !$generated || 'reduce' === ($this->mediaFeatures['prefers-reduced-motion'] ?? 'no-preference')) {
            $timeline->forget($identity, $name);
        } else {
            $pseudo = $timeline->apply(
                $identity,
                $pseudo,
                $this->animationValues->keyframeValues(
                    $stage->stylesheet->keyframes,
                    $pseudo,
                    $pseudoScheme,
                    $stage->stylesheet->registered,
                    $values,
                ),
                $run->time,
                AnimationValues::importantProperties($pseudoMap[$element]),
                [],
                null === $containers
                    ? null
                    : static fn (Animation $definition, array $edges): ?array => ScrollTimeline::fraction(
                        $element,
                        $definition,
                        $pseudo,
                        $result,
                        $containers,
                        $styleParents,
                        edges: $edges,
                    ),
                null,
                $name,
                $stage->stylesheet->registered,
            );
            $applied = array_fill_keys($timeline->getAppliedProperties($identity, $name), true);
            $fontWeightChanged = isset($applied['font-weight']);
            if (isset($applied['color'])) {
                foreach ($pseudoSemantic as $property => $value) {
                    if (!isset($applied[$property]) && str_ends_with($property, '-color') && preg_match('/\\bcurrentcolor\\b/i', $value)) {
                        $pseudo[$property] = $value;
                    }
                }
            }
            $pseudo = $this->colors->resolve($pseudo, $values, $pseudoScheme);
        }

        return $fontWeightChanged;
    }

    /**
     * @param \SplObjectStorage<\Dom\Element, int> $fontSizeOrigins
     */
    private function restoreOutputs(\Dom\Element $element, array $outputs, \WeakMap $winners, \SplObjectStorage $renderedElements, \SplObjectStorage $lineHeightMultipliers, \SplObjectStorage $result, \SplObjectStorage $fontSizeOrigins): void
    {
        [$values, $record, $multiplier, $rendered, $physicalWinners, $pseudos, $declared, $fontSizeOrigin] = $outputs;
        if (null !== $fontSizeOrigin) {
            $fontSizeOrigins[$element] = $fontSizeOrigin;
        }
        $winners[$element] = $physicalWinners;
        $renderedElements[$element] = $rendered;
        if (null !== $multiplier) {
            $lineHeightMultipliers[$element] = $multiplier;
        }
        $this->cascadeRecords[$element] = $record;
        $result[$element] = $values;
        if ($pseudos) {
            $this->pseudoStyles[$element] = $pseudos;
        }
        if (null !== $declared) {
            $this->pseudoDeclaredStyles[$element] = $declared;
        }
    }

    /**
     * Lists what the computed style of an element depends on, or returns null when it also depends on other parts of the document.
     *
     * The root element is always computed again: it measures the normal line height of the document.
     *
     * @param \SplObjectStorage<\Dom\Element, int> $fontSizeOrigins
     */
    private function reuseKey(\Dom\Element $element, \WeakMap $winners, array $pseudoWinners, \SplObjectStorage $result, \SplObjectStorage $renderedElements, \SplObjectStorage $lineHeightMultipliers, \SplObjectStorage $fontSizeOrigins, \Dom\Document $document, \WeakMap $elementStates, \WeakMap $matchedRules, bool $animated): ?array
    {
        if ($element === $document->documentElement) {
            return null;
        }
        $parent = $element->parentElement;
        if (null !== $parent && 'details' === $parent->localName) {
            return null;
        }
        $attributes = [];
        foreach ($element->attributes as $attribute) {
            if ('dir' === $attribute->localName && null === $attribute->namespaceURI && 'auto' === strtolower(trim($attribute->value))) {
                return null;
            }
            $attributes[] = [$attribute->namespaceURI, $attribute->name, $attribute->value];
        }
        $pseudos = [];
        foreach ($pseudoWinners as $name => $map) {
            if (isset($map[$element])) {
                $pseudos[$name] = [$map[$element], $this->userAgentWinners[$map][$element] ?? null, $this->explicitWinners[$map][$element] ?? null];
            }
        }

        return [
            $element->localName,
            $element->namespaceURI,
            $attributes,
            $winners[$element] ?? null,
            $this->userAgentWinners[$winners][$element] ?? null,
            $this->explicitWinners[$winners][$element] ?? null,
            $pseudos,
            $elementStates[$element] ?? null,
            $matchedRules[$element] ?? null,
            null === $parent ? null : ($result[$parent] ?? null),
            null === $parent ? null : ($renderedElements[$parent] ?? null),
            null === $parent ? null : ($lineHeightMultipliers[$parent] ?? null),
            null === $parent ? null : ($fontSizeOrigins[$parent] ?? null),
            null === $parent || !$animated ? null : ($this->cascadeRecords[$parent]['animated'] ?? null),
            null === $document->documentElement ? null : ($result[$document->documentElement] ?? null),
            ElementDefaults::context($element, $elementStates),
        ];
    }

    private static function hasPlainPreparation(array $values, array $registered, array $winners): bool
    {
        if ([] !== $registered || \count($values) > 32 || \count($winners) > 32) {
            return false;
        }
        $bytes = 0;
        foreach ($values as $property => $value) {
            if (!\is_string($property) || !\is_string($value) || \strlen($property) > 128 || \strlen($value) > 256 || ($bytes += \strlen($property) + \strlen($value)) > 4096 || str_contains($value, '(') || false !== stripos($value, 'sibling-') || null !== \ReflectionReference::fromArrayElement($values, $property)) {
                return false;
            }
        }
        foreach ($winners as $property => $winner) {
            if (!\is_array($winner)) {
                return false;
            }
            $source = $winner[2] ?? $property;
            if (!\is_string($source) || !isset($values[$source]) || $values[$source] !== ($winner[3] ?? null)) {
                return false;
            }
        }

        return true;
    }

    private function resolveUrls(array $values, array $winners, \Dom\Element $element): array
    {
        if (!$this->hasResourceBases) {
            return $values;
        }
        $baseUrl = null;
        $baseResolved = false;
        foreach ($values as $property => $value) {
            if (str_starts_with($property, '--') || false === stripos($value, 'url(') && false === stripos($value, 'image-set(')) {
                continue;
            }
            $base = $winners[$property][6] ?? null;
            if (null === $base) {
                if (!$baseResolved) {
                    $baseUrl = UrlResolver::baseOf($element);
                    $baseResolved = true;
                }
                $base = $baseUrl;
            }
            if (null !== $base) {
                $values[$property] = UrlValue::resolve($value, $base);
            }
        }

        return $values;
    }

    private function declarationRecords(\WeakMap $winners, \Dom\Element $element, array $resolved, array $invalid = []): array
    {
        $declarations = [];
        foreach ($winners[$element] ?? [] as $property => $winner) {
            [$raw, $rank, $source] = $winner;
            $valid = !isset($invalid[$property]) && (isset($resolved[$property]) || 'initial' === strtolower(trim($raw)));
            $candidate = ($winner[4] ?? false) ? (($this->explicitWinners[$winners][$element] ?? [])[$property] ?? null) : null;
            $declarations[$property] = [
                'value' => $raw,
                'source' => $source,
                'source-value' => $winner[3] ?? $raw,
                'priority' => $rank,
                'expansion' => $winner[5] ?? [$source],
                'implicit' => $winner[4] ?? false,
                'explicit-candidate' => $candidate,
                'order' => [$rank[7], $rank[8]],
                'important' => (bool) $rank[0],
                'origin' => ($rank[0] ? !$rank[1] : $rank[1]) ? 'author' : 'user-agent',
                'valid' => $valid,
                'reverted' => $winner[6] ?? false,
                'initial' => 'initial' === strtolower(trim($raw)) || 'unset' === strtolower(trim($raw)) && !str_starts_with($property, '--') && !\in_array($property, self::INHERITED, true),
            ];
        }

        return $declarations;
    }

    /**
     * The legacy word-break: break-word wraps as overflow-wrap: anywhere, whatever overflow-wrap is.
     */
    private static function legacyBreakWord(array $values): array
    {
        if (isset($values['word-break']) && 'break-word' === strtolower($values['word-break'])) {
            $values['overflow-wrap'] = 'anywhere';
        }

        return $values;
    }

    private static function svgUnitlessNumbers(\Dom\Element $element, ?array $winner): bool
    {
        if ('http://www.w3.org/2000/svg' !== $element->namespaceURI || null === $winner) {
            return false;
        }
        $rank = $winner[1];

        return 1 === $rank[2] || 1 === $rank[1] && $rank[7] < 0;
    }

    private static function resetWinners(array $own, array $userAgent): array
    {
        if (isset($own['all']) && \in_array($keyword = strtolower(trim($own['all'][0])), ['initial', 'inherit', 'unset', 'revert', 'revert-layer'], true)) {
            $reset = $own['all'];
            foreach (CssWideKeywords::affected(array_unique([...array_keys($own), ...self::INHERITED, 'display', 'appearance'])) as $property) {
                if (!isset($own[$property]) || $reset[1] >= $own[$property][1]) {
                    $own[$property] = [CssWideKeywords::resolve($keyword, $property, !$reset[1][0] ? (bool) $reset[1][1] : !(bool) $reset[1][1], $userAgent, self::INHERITED), $reset[1], $property];
                    // An author all: revert gives the user agent's values back, also where it declares none
                    if (\in_array($keyword, ['revert', 'revert-layer'], true)) {
                        $own[$property][6] = true;
                    }
                }
            }
            unset($own['all']);
        }

        return $own;
    }

    /**
     * @param list<CssRule> $rules
     */
    private function addHtmlNamespaceRules(array $rules): void
    {
        foreach ($rules as $rule) {
            $this->htmlNamespaceRules ??= new \WeakMap();
            $this->htmlNamespaceRules[$rule] = true;
        }
    }

    /**
     * Whether rules use container query length units, container queries, or scroll buttons and markers with content.
     *
     * @param list<CssRule> $rules
     *
     * @return int-mask-of<self::RULE_*>
     */
    private static function ruleFeatures(array $rules): int
    {
        $features = 0;
        foreach ($rules as $rule) {
            if ($rule->containers) {
                $features |= self::RULE_CONTAINER_QUERIES;
            }
            $pseudoElement = $rule->selector->pseudoElement;
            // The content of a scroll button or marker, and the box of a ::before or an ::after but the quotes of a <q>
            [$scrollControl, $generated] = null === $pseudoElement ? [false, false] : [str_starts_with($pseudoElement, 'scroll-button(') || 'scroll-marker' === $pseudoElement, ('before' === $pseudoElement || 'after' === $pseudoElement) && !($rule->userAgent && \in_array($rule->selector->source, ['q::before', 'q::after'], true))];
            foreach ($rule->declarations as $declaration) {
                if (false !== stripos($declaration->value, 'cq') && preg_match(QueryEvaluator::CONTAINER_UNITS, $declaration->value)) {
                    $features |= self::RULE_CONTAINER_UNITS;
                }
                if (($scrollControl || $generated) && 0 !== $feature = self::inlineContentFeature($scrollControl, $declaration->property, $declaration->value)) {
                    $features |= $feature;
                }
            }
        }

        return $features;
    }

    /**
     * The feature of a content declaration of a scroll button or marker, or of a ::before or an ::after.
     */
    private static function inlineContentFeature(bool $scrollControl, string $property, string $value): int
    {
        if ('content' !== $property || \in_array(strtolower(trim($value)), ['none', 'normal'], true)) {
            return 0;
        }

        return $scrollControl ? self::RULE_SCROLL_CONTROLS : self::RULE_GENERATED_CONTENT;
    }

    private function resolvedWritingMode(?string $value, \WeakMap $winners, \Dom\Element $element, array $inherited): ?string
    {
        if (null === $value) {
            return $inherited['writing-mode'] ?? null;
        }
        if (!\in_array($value, ['initial', 'inherit', 'unset', 'revert', 'revert-layer'], true)) {
            return $value;
        }
        $rank = $winners[$element]['writing-mode'][1];
        $userAgent = \array_map(static fn (array $winner) => $winner[0], $this->userAgentWinners[$winners][$element] ?? []);
        $value = CssWideKeywords::resolve($value, 'writing-mode', !$rank[0] ? (bool) $rank[1] : !(bool) $rank[1], $userAgent, self::INHERITED);

        return match ($value) {
            'initial' => 'horizontal-tb',
            'inherit', 'unset', 'revert', 'revert-layer' => $inherited['writing-mode'] ?? null,
            default => $value,
        };
    }

    /**
     * A user agent style sheet without imports parses to the same immutable rules for every document, so the process keeps the last ones used,
     * with what they use and those that only match HTML elements.
     *
     * @return array{list<CssRule>, array, array, array, array, array, int, list<CssRule>}
     */
    private static function userAgentStylesheet(?StylesheetLoaderInterface $loader, string $stylesheet, bool $allowUnitlessLengths): array
    {
        $key = ($allowUnitlessLengths ? '1' : '0').hash('xxh128', $stylesheet);
        if (null !== $parsed = self::$userAgentStylesheets[$key] ?? null) {
            // The most recently used style sheets are kept
            unset(self::$userAgentStylesheets[$key]);

            return self::$userAgentStylesheets[$key] = $parsed;
        }
        $parser = new CssParser($loader, null, false, $allowUnitlessLengths);
        $rules = \array_map(static fn (CssRule $rule): CssRule => new CssRule($rule->selector, $rule->declarations, $rule->media, $rule->order, $rule->layer, true, $rule->containers, $rule->scoped, $rule->starting, $rule->context), $parser->parse($stylesheet));
        $htmlNamespaceRules = array_values(array_filter($rules, static fn (CssRule $rule): bool => \in_array($rule->selector->source, self::HTML_NAMESPACE_SELECTORS, true)));
        $parsed = [$rules, $parser->takeRegisteredProperties(), $parser->takeKeyframes(), $parser->takeFunctions(), $parser->takeCounterStyles(), $parser->takePositionTries(), self::ruleFeatures($rules), $htmlNamespaceRules];
        if (false === stripos($stylesheet, '@import')) {
            if (\count(self::$userAgentStylesheets) >= 8) {
                array_shift(self::$userAgentStylesheets);
            }
            self::$userAgentStylesheets[$key] = $parsed;
        }

        return $parsed;
    }
}
