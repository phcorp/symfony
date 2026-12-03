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
use Symfony\Component\HtmlRenderer\Form\ConstraintValidator;
use Symfony\Component\HtmlRenderer\Form\ControlState;
use Symfony\Component\HtmlRenderer\Html\ScrollControls;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\Resource\ResourceCollection;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;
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
    private array $expansionDefaults = [];
    private array $expansions = [];
    private array $expansionProperties = [];
    private array $resolvedColors = [];
    private array $initialColors = [];
    private CounterStyles $counterStyles;
    private ?string $stylesheetHash = null;
    private array $rules = [];
    private bool $hasResourceBases = false;
    private ?ParsedStylesheet $sourceStylesheet = null;
    private ?ParsedStylesheet $activeStylesheet = null;
    private ?PreparedCascade $preparedCascade = null;
    private array $functions = [];

    /** @var list<CssRule>|null */
    private ?array $defaultUserAgentRules = null;
    /** @var \WeakMap<CssRule, bool>|null */
    private ?\WeakMap $htmlNamespaceRules = null;
    /** The inputs and the computed style of each element, kept from one computation to the next */
    private ?\WeakMap $computedStyleReuse = null;
    /** @var \WeakMap<CssRule, array<string, list<array>>> The prepared declarations of rules, by selector and role */
    private \WeakMap $preparedRules;
    /** @var array<string, list<array{array, array<string, array{array, ?array, ?array}>, list<list<array>>}>> The winners the last resolution shared, by matched rules */
    private array $sharedGroups = [];
    /** @var array<string, array{list<CssRule>, array, array, array, array, array}> Parsed user agent style sheets, by source */
    private static array $userAgentStylesheets = [];
    // The tags, classes and ids each selector needs only depend on its text, so they are kept from frame to frame
    private SelectorRequirements $requirements;
    private ?array $computedStyleReuseScope = null;
    private ?\WeakReference $reuseLifetime = null;
    private int $siblingReads = 0;
    private int $attributeReads = 0;

    private const INHERITED = ['color', 'color-scheme', '-webkit-text-fill-color', 'font', 'font-family', 'font-size', 'font-style', 'font-weight', 'line-height', 'letter-spacing', 'word-spacing', 'text-align', 'text-align-last', 'text-justify', 'word-break', 'overflow-wrap', 'text-transform', 'white-space', 'white-space-collapse', 'text-wrap-mode', 'visibility', 'direction', 'writing-mode', 'list-style-type', 'list-style-position', 'list-style-image', 'quotes', 'ruby-position', 'ruby-align', 'scrollbar-color', 'image-orientation', 'image-rendering', 'text-indent', 'pointer-events', 'cursor', 'caret-color', 'caret-shape', 'caret-animation', 'accent-color', 'font-variant', 'font-variant-caps', 'font-variant-position', 'font-variant-numeric', 'line-break', 'word-wrap', 'hyphens', 'hyphenate-character', 'hyphenate-limit-chars', 'forced-color-adjust', 'text-autospace', 'interpolate-size', 'text-wrap', 'text-wrap-style', 'tab-size', 'empty-cells', 'orphans', 'widows', 'text-emphasis', 'text-emphasis-style', 'text-emphasis-color', 'text-emphasis-position', 'text-shadow', 'interactivity', ...SvgStyle::INHERITED];

    public function __construct(private readonly ResourceLoader|ResourceCollection $resources = new ResourceLoader(), private readonly FontStyle $defaultFont = new FontStyle(), private readonly TextMeasurerInterface $textMeasurer = new MonospaceTextMeasurer(), private readonly array $mediaFeatures = [], private readonly ?string $userAgentStylesheet = null, private readonly array $colorAliases = [], private readonly ?\Closure $colorLookup = null, private readonly ?\Closure $valueResolver = null, private readonly ?LayoutMetricsInterface $layoutMetrics = null, private readonly bool $allowUnitlessLengths = false)
    {
        $this->preparedRules = new \WeakMap();
        $this->requirements = new SelectorRequirements();
    }

    /**
     * @param list<array{\Dom\Element, array}> $states
     *
     * @return \SplObjectStorage<\Dom\Element, array<string, string>>
     */
    public function resolve(\Dom\Document $document, float $width, float $height, array $states = [], ?Timeline $timeline = null, float $time = 0, ?\SplObjectStorage $containerMap = null, ?ParsedStylesheet $parsedStylesheet = null, ?\SplObjectStorage $identities = null, array $treeDepths = [], ?\SplObjectStorage $styleParents = null, bool $prepare = false): \SplObjectStorage
    {
        $this->preparedCascade = null;
        $this->hasResourceBases = !\in_array(\Symfony\Component\HtmlRenderer\Resource\UrlResolver::baseOf($identities[$document] ?? $document), ['', 'about:blank'], true);
        if (null === $parsedStylesheet) {
            $sheets = [];
            $bytes = 0;
            foreach ($document->querySelectorAll('style, link') as $element) {
                if ('style' === $element->localName) {
                    $sheet = $element->textContent;
                } elseif (!$element->hasAttribute('disabled') && \in_array('stylesheet', preg_split('/\s+/', strtolower($element->getAttribute('rel') ?? '')), true)) {
                    $sheet = $this->resources->load(\Symfony\Component\HtmlRenderer\Resource\UrlResolver::resolve($element->getAttribute('href') ?? '', \Symfony\Component\HtmlRenderer\Resource\UrlResolver::baseOf($identities[$element] ?? $element))) ?? '';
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
                $base = 'link' === $element->localName ? \Symfony\Component\HtmlRenderer\Resource\UrlResolver::resolve($element->getAttribute('href') ?? '', \Symfony\Component\HtmlRenderer\Resource\UrlResolver::baseOf($identities[$element] ?? $element)) : \Symfony\Component\HtmlRenderer\Resource\UrlResolver::baseOf($identities[$element] ?? $element);
                $sheets[] = [$sheet, $scope, $tree, null === $tree ? 0 : ($treeDepths[$tree] ?? 0), $base];
            }
            $hash = hash('xxh128', ($this->userAgentStylesheet ?? HtmlUserAgent::DOCUMENT)."\0".serialize($sheets));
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
                [$parsedRules, $registered, $keyframes, $functions, $counterStyles, $positionTries] = self::userAgentStylesheet($loader, HtmlUserAgent::BASELINE.($this->userAgentStylesheet ?? HtmlUserAgent::DOCUMENT), $this->allowUnitlessLengths);
                $rules = array_map($this->userAgentRule(...), $parsedRules);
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
                $this->stylesheetHash = $hash;
            }
            $parsedStylesheet = $this->sourceStylesheet;
        }
        $rules = $parsedStylesheet->rules;
        // Internal explicit-profile bundles own their compiled user-agent origins.
        if (null === $this->userAgentStylesheet && $parsedStylesheet !== $this->sourceStylesheet) {
            $defaults = $this->defaultUserAgentRules ??= array_map($this->userAgentRule(...), self::userAgentStylesheet(null, HtmlUserAgent::BASELINE.HtmlUserAgent::DOCUMENT, false)[0]);
            $rules = [...$defaults, ...$rules];
        }
        if ($this->activeStylesheet !== $parsedStylesheet) {
            $this->rules = $rules;
            $this->functions = $parsedStylesheet->functions;
            $this->counterStyles = new CounterStyles();
            $this->counterStyles->add($parsedStylesheet->counterStyles);
            $this->activeStylesheet = $parsedStylesheet;
        }
        $registered = $parsedStylesheet->registered;
        $keyframes = $parsedStylesheet->keyframes;
        $this->userAgentWinners = new \SplObjectStorage();
        $this->explicitWinners = new \SplObjectStorage();
        $this->expansionDefaults = [];
        // Whether a value is a color can change with the host colors, and prepared declarations depend on it
        if (null !== $this->colorLookup) {
            $this->preparedRules = new \WeakMap();
        }
        $this->expansions = [];
        $this->expansionProperties = [];
        $this->resolvedColors = [];
        $this->initialColors = [];
        $winners = new \WeakMap();
        $pseudoWinners = [];
        $matchedRules = new \WeakMap();
        $startingRules = [];
        $startingElements = new \WeakMap();
        $mirror = clone $document;
        $mixedNamespaces = $document instanceof \Dom\HTMLDocument && $document->getElementsByTagNameNS('http://www.w3.org/2000/svg', '*')->length > 0;
        $originals = iterator_to_array($document->querySelectorAll('*'));
        $mirrors = iterator_to_array($mirror->querySelectorAll('*'));
        $owners = new \WeakMap();
        $elementStates = new \WeakMap();
        foreach ($states as [$element, $state]) {
            $elementStates[$element] = $state;
        }
        foreach ($states as [$element, $state]) {
            foreach (['focus' => 'focus-within', 'hover' => 'hover'] as $source => $propagated) {
                if (!\in_array($source, $state, true) || 'hover' === $source && 'area' === $element->localName && 'http://www.w3.org/1999/xhtml' === $element->namespaceURI) {
                    continue;
                }
                for ($ancestor = $element; null !== $ancestor; $ancestor = $ancestor->parentElement) {
                    $ancestorState = $elementStates[$ancestor] ?? [];
                    $ancestorState[] = $propagated;
                    $elementStates[$ancestor] = $ancestorState;
                }
            }
        }
        $visuals = new \SplObjectStorage();
        if (null !== $identities) {
            foreach ($originals as $element) {
                $visuals[$identities[$element] ?? $element] = $element;
            }
        }
        $nativeRadios = ControlState::radioGroups(array_map(static fn (\Dom\Element $element): \Dom\Element => $identities[$element] ?? $element, iterator_to_array($document->querySelectorAll('input'))), static fn (\Dom\Element $element): bool => ($elementStates[$visuals[$element] ?? $element] ?? [])['checked'] ?? $element->hasAttribute('checked'));
        $radioValidity = new \SplObjectStorage();
        $radioIndeterminate = new \SplObjectStorage();
        foreach ($nativeRadios as $group) {
            foreach ($group['elements'] as $element) {
                $visual = $visuals[$element] ?? $element;
                $groupChecked = ($elementStates[$visual] ?? [])['radio-group-checked'] ?? $group['checked'];
                $radioValidity[$visual] = !$group['required'] || $groupChecked;
                $radioIndeterminate[$visual] = !$groupChecked;
            }
        }
        $defaultButtons = \Symfony\Component\HtmlRenderer\Form\Submission::defaultButtons(array_map(static fn (\Dom\Element $element): \Dom\Element => $identities[$element] ?? $element, iterator_to_array($document->querySelectorAll('button, input'))));
        $invalidContainers = new \WeakMap();
        $languages = new \WeakMap();
        $hasScrollControls = $this->hasScrollControls();
        foreach ($mirrors as $index => $element) {
            $original = $originals[$index];
            $owners[$element] = $original;
            if ($mixedNamespaces) {
                $element->removeAttribute(Selector::HTML_ATTRIBUTE);
                if ('http://www.w3.org/1999/xhtml' === $element->namespaceURI) {
                    $element->setAttribute(Selector::HTML_ATTRIBUTE, '');
                }
            }
            $attributes = [];
            foreach ($original->attributes as $attribute) {
                $attributes[$attribute->name] = $attribute->value;
            }
            [$parentLanguage, $parentDirection] = null !== $original->parentElement ? ($languages[$original->parentElement] ?? ['', $this->defaultFont->direction]) : ['', $this->defaultFont->direction];
            [$language, $direction] = \Symfony\Component\HtmlRenderer\Html\LanguageDirection::resolve($attributes, $parentLanguage, $parentDirection, 'auto' === strtolower(trim($attributes['dir'] ?? '')) ? (($elementStates[$original] ?? [])['value'] ?? (\in_array($original->localName, ['input', 'textarea'], true) ? \Symfony\Component\HtmlRenderer\Form\ControlValue::initial($original) : $original->textContent)) : null);
            $languages[$original] = [$language, $direction];
            $element->removeAttribute(Selector::LANG_ATTRIBUTE);
            $element->removeAttribute(Selector::DIR_ATTRIBUTE);
            foreach (\Symfony\Component\HtmlRenderer\Html\LanguageDirection::attributes($language, $direction) as $name => $value) {
                $element->setAttribute($name, $value);
            }

            if (isset(($elementStates[$original] ?? [])['class-list'])) {
                $classes = ($elementStates[$original] ?? [])['class-list'];
                if (!$classes && !$original->hasAttribute('class')) {
                    $element->removeAttribute('class');
                } else {
                    $element->setAttribute('class', implode(' ', $classes));
                }
            }
            $state = array_filter($elementStates[$original] ?? [], static fn ($key) => \is_int($key), \ARRAY_FILTER_USE_KEY);
            if ((($elementStates[$original] ?? [])['picker-open'] ?? false) || ('http://www.w3.org/1999/xhtml' === $original->namespaceURI && \in_array($original->localName, ['details', 'dialog'], true) && $original->hasAttribute('open'))) {
                $state[] = 'open';
            }
            $disabled = ControlState::isDisabled($original);
            if ($radioIndeterminate[$original] ?? false) {
                $state[] = 'indeterminate';
            }
            if ('meter' === $original->localName) {
                $state[] = \Symfony\Component\HtmlRenderer\Form\NumericControl::meter($original)['region'];
            } elseif ('progress' === $original->localName && \Symfony\Component\HtmlRenderer\Form\NumericControl::progress($original)['indeterminate']) {
                $state[] = 'indeterminate';
            }

            if ('http://www.w3.org/1999/xhtml' === $original->namespaceURI && \in_array($original->localName, ['button', 'input', 'select', 'textarea', 'fieldset', 'option', 'optgroup'], true)) {
                $state[] = $disabled ? 'disabled' : 'enabled';
            }
            if (null !== $containerMap && isset($containerMap[$original]) && $hasScrollControls) {
                $container = $containerMap[$original];
                $containerStyle = $container['style'] ?? null;
                if (null === $containerStyle || \in_array($containerStyle['overflow-x'] ?? $containerStyle['overflow'] ?? 'visible', ['auto', 'scroll'], true) || \in_array($containerStyle['overflow-y'] ?? $containerStyle['overflow'] ?? 'visible', ['auto', 'scroll'], true)) {
                    foreach (['up' => 'top', 'down' => 'bottom', 'left' => 'left', 'right' => 'right'] as $direction => $side) {
                        if (!\in_array($side, $container['scroll']['scrollable'] ?? [], true)) {
                            $state[] = 'scroll-button-'.$direction.'-disabled';
                        }
                    }
                }
            }
            if (null !== $containerMap && (($containerMap[$original] ?? [])['scroll']['target-current'] ?? false)) {
                $state[] = 'target-current';
            }
            $control = \in_array($element->localName, ['input', 'textarea', 'select'], true);
            $type = strtolower($element->getAttribute('type') ?? 'text');
            $textControl = 'textarea' === $element->localName || 'input' === $element->localName && \in_array($type, ['text', 'search', 'tel', 'url', 'email', 'password', 'number', 'date', 'time', 'datetime-local', 'month', 'week'], true);
            $readOnly = $textControl && $element->hasAttribute('readonly');
            $state[] = $textControl && !$disabled && !$readOnly ? 'read-write' : 'read-only';
            if ($control) {
                $state[] = $element->hasAttribute('required') ? 'required' : 'optional';
                $value = ($elementStates[$original] ?? [])['value'] ?? \Symfony\Component\HtmlRenderer\Form\ControlValue::initial($original);
                if ($element->hasAttribute('placeholder') && '' === $value && \Symfony\Component\HtmlRenderer\Form\ControlValue::supportsPlaceholder($element)) {
                    $state[] = 'placeholder-shown';
                }
                if (!$disabled && !$readOnly && !('input' === $element->localName && \in_array($type, ['hidden', 'button', 'submit', 'reset', 'image'], true))) {
                    [$valid, $inRange] = ConstraintValidator::control($original, $value, ($elementStates[$original] ?? [])['checked'] ?? $original->hasAttribute('checked'), ($elementStates[$original] ?? [])['selected-values'] ?? null, $radioValidity[$original] ?? null);
                    $state[] = $valid ? 'valid' : 'invalid';
                    if (($elementStates[$original] ?? [])['user-interacted'] ?? false) {
                        $state[] = $valid ? 'user-valid' : 'user-invalid';
                    }
                    if (!$valid) {
                        if (null !== $nativeOwner = ControlState::formOwner($identities[$original] ?? $original)) {
                            if (null !== $owner = $visuals[$nativeOwner] ?? (null === $identities ? $nativeOwner : null)) {
                                $invalidContainers[$owner] = true;
                            }
                        }
                        for ($ancestor = ($identities[$original] ?? $original)->parentElement; null !== $ancestor; $ancestor = $ancestor->parentElement) {
                            if ('fieldset' === $ancestor->localName && null !== $visual = $visuals[$ancestor] ?? (null === $identities ? $ancestor : null)) {
                                $invalidContainers[$visual] = true;
                            }
                        }
                    }
                    if (null !== $inRange) {
                        $state[] = $inRange ? 'in-range' : 'out-of-range';
                    }
                }
            }
            if ('http://www.w3.org/1999/xhtml' === $element->namespaceURI && ('option' === $element->localName || 'input' === $element->localName && \in_array($type, ['checkbox', 'radio'], true)) && (($elementStates[$original] ?? [])['checked'] ?? ('option' === $element->localName ? $element->hasAttribute('selected') : $element->hasAttribute('checked')))) {
                $state[] = 'checked';
            }
            $native = $identities[$original] ?? $original;
            $defaultButton = \in_array($element->localName, ['button', 'input'], true) && \Symfony\Component\HtmlRenderer\Form\Submission::isSubmitButton($native) && null !== ($owner = ControlState::formOwner($native)) && ($defaultButtons['buttons'][spl_object_id($owner)] ?? null) === $native;
            if ($defaultButton || 'input' === $element->localName && \in_array($type, ['checkbox', 'radio'], true) && $element->hasAttribute('checked') || 'option' === $element->localName && $element->hasAttribute('selected')) {
                $state[] = 'default';
            }
            $element->setAttribute(Selector::STATE_ATTRIBUTE, implode(' ', $state));
        }
        foreach ($mirrors as $index => $element) {
            if (\in_array($element->localName, ['form', 'fieldset'], true)) {
                $state = $element->getAttribute(Selector::STATE_ATTRIBUTE) ?? '';
                $element->setAttribute(Selector::STATE_ATTRIBUTE, $state.' '.(isset($invalidContainers[$originals[$index]]) ? 'invalid' : 'valid'));
            }
        }
        foreach ($document->querySelectorAll('meta[name]') as $meta) {
            if ('color-scheme' === strtolower($meta->getAttribute('name')) && ColorScheme::valid($content = $meta->getAttribute('content') ?? '')) {
                $this->apply($winners, $document->documentElement, new Declaration('color-scheme', trim($content)), 0, -2);
                break;
            }
        }
        foreach ($originals as $element) {
            $attributes = [];
            foreach ($element->attributes as $attribute) {
                $attributes[$attribute->name] = $attribute->value;
            }
            foreach (SvgStyle::presentation($element) as $index => $declaration) {
                $this->apply($winners, $element, $declaration, 0, -1, CssRule::UNLAYERED, null, false, $index);
            }
            $hints = \Symfony\Component\HtmlRenderer\Html\PresentationalHints::declarations($element->localName, $attributes).';'.(($elementStates[$element] ?? [])['presentation-style'] ?? '');
            foreach (DeclarationParser::parse($hints) as $index => $declaration) {
                $this->apply($winners, $element, $declaration, 0, -1, CssRule::UNLAYERED, null, false, $index);
            }
        }
        $requirements = $this->requirements;
        $documentNames = SelectorRequirements::names($mirror);
        // Each element gets the declarations of its rules in rule order, after its presentational hints
        /** @var \WeakMap<\Dom\Element, list<int>> $applied */
        $applied = new \WeakMap();
        $applications = [];
        $emptyTextNormalized = false;
        foreach ($rules as $order => $rule) {
            if (!$this->matchesMedia($rule->media, $width, $height)) {
                continue;
            }
            $documentSelector = $rule->selector->forDocument();
            $roles = 'scroll-button(*)' === $documentSelector->pseudoElement ? ['scroll-button(up)', 'scroll-button(down)', 'scroll-button(left)', 'scroll-button(right)'] : [$documentSelector->pseudoElement];
            foreach ($roles as $role) {
                $selector = 'scroll-button(*)' === $documentSelector->pseudoElement ? $documentSelector->forScrollButton(substr($role, 14, -1)) : $documentSelector;
                $nativeSelector = !$document instanceof \Dom\HTMLDocument ? $selector->forSvg() : ($mixedNamespaces ? $selector->forMixedDocument() : $selector->forHtml());
                if (!$requirements->mayMatch($nativeSelector, $documentNames)) {
                    continue;
                }
                // Native matching counts zero-length text children as content for :empty.
                if (!$emptyTextNormalized && false !== stripos($nativeSelector, ':empty') && null !== ValueTokenizer::findOutsideStrings($nativeSelector, '/:empty(?![\\w-])/i')) {
                    foreach ($mirrors as $candidate) {
                        for ($child = $candidate->firstChild; null !== $child; $child = $next) {
                            $next = $child->nextSibling;
                            if ($child instanceof \Dom\Text && '' === $child->data) {
                                $candidate->removeChild($child);
                            }
                        }
                    }
                    $emptyTextNormalized = true;
                }
                try {
                    $elements = iterator_to_array(Selector::queryAll($mirror, $nativeSelector), false);
                } catch (\DOMException) {
                    continue;
                }
                if (isset($this->htmlNamespaceRules[$rule])) {
                    $elements = array_filter($elements, static fn (\Dom\Element $element): bool => 'http://www.w3.org/1999/xhtml' === $element->namespaceURI);
                }
                if ($rule->containers) {
                    $elements = array_filter($elements, fn (\Dom\Element $element): bool => $this->matchesContainers($owners[$element], $rule->containers, $containerMap, $width, $height));
                }
                if (!$elements) {
                    continue;
                }
                if ($rule->starting) {
                    if (null === $selector->pseudoElement) {
                        $startingRules[$order] = [$rule, $selector, $elements];
                        foreach ($elements as $element) {
                            $owner = $owners[$element];
                            $startingElements[$owner] ??= [];
                            $startingElements[$owner][$order] = $order;
                        }
                    }
                    continue;
                }
                // The declarations of a rule are prepared once, so the next resolution shares them and what they give
                $preparedKey = $selector->specificity.'/'.$rule->order.'/'.$rule->layer.'/'.$rule->context.'/'.$rule->scoped.'/'.$rule->userAgent.'/'.$role;
                if (null === $prepared = $this->preparedRules[$rule][$preparedKey] ?? null) {
                    $prepared = [];
                    foreach ($rule->declarations as $declarationIndex => $declaration) {
                        foreach ($this->expand($declaration) as $expanded) {
                            $prepared[] = $this->declarationWinner($expanded, $selector->specificity, $rule->order, $rule->layer, $declaration->property, $rule->userAgent, $declarationIndex, $rule->scoped, $rule->context, $declaration->value, $declaration->baseUrl);
                        }
                    }
                    $this->preparedRules[$rule] ??= [];
                    $this->preparedRules[$rule][$preparedKey] = $prepared;
                } elseif (array_any($rule->declarations, static fn (Declaration $declaration): bool => null !== $declaration->baseUrl)) {
                    $this->hasResourceBases = true;
                }
                $application = \count($applications);
                $applications[] = [$role, $prepared, $order.'/'.$role];
                foreach ($elements as $element) {
                    $owner = $owners[$element];
                    $matchedRules[$owner] ??= [];
                    $matchedRules[$owner][$order] = $order;
                    $applied[$owner] ??= [];
                    $applied[$owner][] = $application;
                }
            }
        }
        $this->applyMatchedRules($applied, $applications, $winners, $pseudoWinners);
        foreach ($states as [$element, $state]) {
            foreach ($state['user-agent-styles'] ?? [] as $role => $declarations) {
                if (\array_key_exists('-renderer-control-preferred-width', $declarations)) {
                    unset($declarations['-renderer-control-preferred-width']);
                }
                if (!$declarations) {
                    continue;
                }
                $target = '' === $role ? $winners : ($pseudoWinners[$role] ??= new \WeakMap());
                $index = 0;
                foreach ($declarations as $property => $value) {
                    $this->apply($target, $element, new Declaration($property, $value), \PHP_INT_MAX - 1, \PHP_INT_MAX, CssRule::UNLAYERED, null, true, $index++);
                }
            }
        }
        $startingWinners = null;
        if ($startingRules) {
            $startingWinners = clone $winners;
            foreach ([$this->userAgentWinners, $this->explicitWinners] as $metadata) {
                $winnerMetadata = $metadata[$winners] ?? null;
                if (null !== $winnerMetadata) {
                    $metadata[$startingWinners] = clone $winnerMetadata;
                }
            }
            foreach ($startingRules as [$rule, $selector, $elements]) {
                foreach ($rule->declarations as $declarationIndex => $declaration) {
                    foreach ($this->expand($declaration) as $expanded) {
                        foreach ($elements as $element) {
                            $this->apply($startingWinners, $owners[$element], $expanded, $selector->specificity, $rule->order, $rule->layer, $declaration->property, $rule->userAgent, $declarationIndex, $rule->scoped, $rule->context, $declaration->value, $declaration->baseUrl);
                        }
                    }
                }
            }
        }
        $normalWinners = $winners;
        $styleElements = $originals;
        if (null !== $styleParents) {
            foreach ($styleParents as $element) {
                $parent = $styleParents[$element];
                if ($element->ownerDocument !== $document || $element->isConnected || !$parent instanceof \Dom\Element || $parent->ownerDocument !== $document) {
                    throw new InvalidArgumentException('Detached style targets and their parents must belong to the rendered document.');
                }
                $styleElements[] = $element;
            }
        }
        foreach ($styleElements as $element) {
            foreach (($elementStates[$element]['inline-declarations'] ?? DeclarationParser::parse($element->getAttribute('style') ?? '')) as $declarationIndex => $declaration) {
                $this->apply($normalWinners, $element, $declaration, \PHP_INT_MAX, \PHP_INT_MAX, CssRule::UNLAYERED, null, false, $declarationIndex);
                if (isset($startingElements[$element])) {
                    $this->apply($startingWinners, $element, $declaration, \PHP_INT_MAX, \PHP_INT_MAX, CssRule::UNLAYERED, null, false, $declarationIndex);
                }
            }
        }
        $stage = new PreparedCascade($document, $width, $height, $parsedStylesheet, $styleElements, $elementStates, $normalWinners, $startingWinners, $startingElements, $matchedRules, $pseudoWinners, $this->userAgentWinners, $this->explicitWinners, $identities, $styleParents);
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

    private function compute(PreparedCascade $stage, ?Timeline $timeline, float $time, bool $cloneWinners, ?\SplObjectStorage $containers = null): \SplObjectStorage
    {
        $document = $stage->document;
        $width = $stage->width;
        $height = $stage->height;
        $registered = $stage->stylesheet->registered;
        $keyframes = $stage->stylesheet->keyframes;
        $hasCustomKeyframes = null !== $timeline && array_any($keyframes, static fn (array $frames): bool => array_any($frames, static fn (array $frame): bool => array_any(array_keys($frame[1]), static fn (string $property): bool => str_starts_with($property, '--'))));
        $styleElements = $stage->elements;
        $elementStates = $stage->states;
        $startingElements = $stage->startingElements;
        $matchedRules = $stage->matchedRules;
        $pseudoWinners = $stage->pseudoWinners;
        $identities = $stage->identities;
        $styleParents = $stage->styleParents;
        $normalWinners = $cloneWinners ? clone $stage->winners : $stage->winners;
        $startingWinners = $cloneWinners && null !== $stage->startingWinners ? clone $stage->startingWinners : $stage->startingWinners;
        $this->userAgentWinners = $cloneWinners ? clone $stage->userAgentWinners : $stage->userAgentWinners;
        $this->explicitWinners = $cloneWinners ? clone $stage->explicitWinners : $stage->explicitWinners;
        if ($cloneWinners) {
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
        $sharedRecords = [];
        $sharingMisses = 0;
        $this->pseudoStyles = new \SplObjectStorage();
        $this->pseudoDeclaredStyles = new \SplObjectStorage();
        $this->cascadeRecords = new \SplObjectStorage();
        $result = new \SplObjectStorage();
        $lineHeightMultipliers = new \SplObjectStorage();
        $renderedElements = new \SplObjectStorage();
        $siblingPositions = new \SplObjectStorage();
        $lastInactiveTarget = null;
        $lastPrincipalNormalization = null;
        $lastNormalQuery = null;
        $inheritedLengths = null;
        $reuseScope = null !== $this->reuseLifetime && null === $containers && null === $identities && null === $styleParents && null === $this->colorLookup && null === $this->valueResolver ? [$this->reuseLifetime, \WeakReference::create($document), $stage->stylesheet, $width, $height, $this->hasResourceBases ? \Symfony\Component\HtmlRenderer\Resource\UrlResolver::baseOf($document) : null, null === $timeline, $hasCustomKeyframes] : null;
        if (null === $reuseScope || $reuseScope !== $this->computedStyleReuseScope) {
            $this->computedStyleReuse = null === $reuseScope ? null : new \WeakMap();
            $this->computedStyleReuseScope = $reuseScope;
        }
        $reuse = $this->computedStyleReuse;
        $sharing = [];
        foreach ($styleElements as $element) {
            $startingRecord = null;
            $isStarting = isset($startingElements[$element]);
            $winners = $isStarting ? $startingWinners : $normalWinners;
            $siblingReads = $this->siblingReads;
            $attributeReads = $this->attributeReads;
            $reuseKey = null === $reuse || $isStarting ? null : $this->reuseKey($element, $winners, $pseudoWinners, $result, $renderedElements, $lineHeightMultipliers, $document, $elementStates, $matchedRules, null !== $timeline);
            if (null !== $reuseKey && null !== ($reused = $reuse[$element] ?? null) && $reused[0] === $reuseKey && $reused[2] === $timeline?->getState($element)) {
                [$values, $record, $multiplier, $rendered, $physicalWinners, $pseudos, $declared] = $reused[1];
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

                continue;
            }
            $shareKey = null;
            if (null !== $reuseKey && null === $timeline?->getState($element)) {
                $shareKey = $reuseKey;
                $shareKey[2] = array_values(array_filter($reuseKey[2], static fn (array $attribute): bool => null === $attribute[0] && \in_array($attribute[1], ['dir', 'size', 'hidden', 'multiple', 'open'], true)));
                foreach ($sharing as [$candidateKey, $outputs, $state]) {
                    if ($candidateKey !== $shareKey) {
                        continue;
                    }
                    [$values, $record, $multiplier, $rendered, $physicalWinners, $pseudos, $declared] = $outputs;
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
                    $timeline?->adoptState($element, $state);
                    $reuse[$element] = [$reuseKey, $outputs, $state];

                    continue 2;
                }
            }
            while (true) {
                $parent = $styleParents[$element] ?? $element->parentElement;
                if (isset($styleParents[$element]) && !isset($result[$parent])) {
                    throw new InvalidArgumentException('A detached style target requires its parent to be computed first.');
                }
                $inherited = null !== $parent ? ($result[$parent] ?? []) : [];
                $inheritedOverrides = [];
                if (null !== $parent && 'details' === $parent->localName && $element !== \Symfony\Component\HtmlRenderer\Html\Details::summary($parent)) {
                    $inheritedOverrides = self::inheritedValues($this->getPseudoDeclaredStyle($parent, 'details-content'));
                    $inherited = array_replace($inherited, $inheritedOverrides);
                }
                $values = self::inheritedValues($inherited, $registered);
                if (isset($values['text-indent'])) {
                    $values['text-indent'] = $this->inheritedLength($parent, 'text-indent', $values['text-indent'], $inherited, $width, $height, $inheritedLengths);
                }
                $inheritedProperties = null === $timeline ? [] : array_fill_keys(array_keys(self::inheritedValues($inherited)), true);
                if (null !== $timeline) {
                    foreach ($registered as $property => [$inherits]) {
                        if (!$inherits) {
                            unset($inheritedProperties[$property]);
                        }
                    }
                }
                $scheme = 'dark' === ($this->mediaFeatures['prefers-color-scheme'] ?? 'light') ? 'dark' : 'light';
                $values['color'] ??= 'CanvasText';
                $values['direction'] ??= $this->defaultFont->direction;
                [, $values['direction']] = \Symfony\Component\HtmlRenderer\Html\LanguageDirection::resolve(['dir' => $element->getAttribute('dir') ?? ''], '', $values['direction'], 'auto' === strtolower(trim($element->getAttribute('dir') ?? '')) ? (($elementStates[$element] ?? [])['value'] ?? (\in_array($element->localName, ['input', 'textarea'], true) ? \Symfony\Component\HtmlRenderer\Form\ControlValue::initial($element) : $element->textContent)) : null);
                $tag = strtolower($element->localName);
                if ('rt' === $tag) {
                    $values['font-size'] = '50%';
                }
                $values['list-style-type'] ??= 'disc';
                $values['list-style-position'] ??= 'outside';
                if ('ol' === $tag) {
                    $values['list-style-type'] = 'decimal';
                } elseif (\in_array($tag, ['ul', 'menu'], true)) {
                    $level = 0;
                    for ($ancestor = $element->parentElement; null !== $ancestor; $ancestor = $ancestor->parentElement) {
                        if (\in_array($ancestor->localName, ['ol', 'ul', 'menu'], true)) {
                            ++$level;
                        }
                    }
                    $values['list-style-type'] = 0 === $level ? 'disc' : (1 === $level ? 'circle' : 'square');
                } elseif ('summary' === $tag) {
                    $values['list-style-type'] = 'details' === $element->parentElement?->localName && $element->parentElement->hasAttribute('open') ? 'disclosure-open' : 'disclosure-closed';
                }
                $values['display'] = match (true) {
                    \in_array($tag, ['option', 'optgroup'], true) && null !== ($select = $element->closest('select')) && ($select->hasAttribute('multiple') || (int) ($select->getAttribute('size') ?? '0') > 1 || (($elementStates[$select] ?? [])['picker-open'] ?? false)) && !$element->hasAttribute('hidden') => 'block',
                    $element->hasAttribute('hidden'), \in_array($tag, ['head', 'style', 'script', 'link', 'meta', 'title', 'template', 'datalist', 'option', 'optgroup', 'rp'], true) => 'none',
                    \in_array($tag, ['html', 'body', 'div', 'p', 'section', 'article', 'aside', 'header', 'footer', 'main', 'nav', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'form', 'fieldset', 'pre', 'blockquote', 'details', 'figure', 'figcaption', 'hr', 'address'], true) => 'block',
                    'http://www.w3.org/1999/xhtml' === $element->namespaceURI && \in_array($tag, ['dl', 'dt', 'dd', 'menu', 'search', 'hgroup'], true) => 'block',
                    'dialog' === $tag => $element->hasAttribute('open') ? 'block' : 'none',
                    'li' === $tag => 'list-item',
                    'summary' === $tag => 'details' === $element->parentElement?->localName && $element === \Symfony\Component\HtmlRenderer\Html\Details::summary($element->parentElement) ? 'list-item' : 'block',
                    'table' === $tag => 'table',
                    'caption' === $tag => 'table-caption',
                    'col' === $tag => 'table-column',
                    'colgroup' === $tag => 'table-column-group',
                    'ruby' === $tag => 'ruby',
                    'rb' === $tag => 'ruby-base',
                    'rt' === $tag => 'ruby-text',
                    'rtc' === $tag => 'ruby-text-container',
                    'tr' === $tag => 'table-row',
                    'thead' === $tag => 'table-header-group',
                    'tbody' === $tag => 'table-row-group',
                    'tfoot' === $tag => 'table-footer-group',
                    \in_array($tag, ['td', 'th'], true) => 'table-cell',
                    \in_array($tag, ['input', 'textarea', 'button', 'select', 'progress', 'meter', 'svg', 'canvas', 'video', 'marquee'], true) => 'inline-block',
                    default => 'inline',
                };
                $defaultDisplay = $values['display'];
                $own = $winners[$element] ?? [];
                if (isset($own['all'])) {
                    $own = self::resetWinners($own, array_map(static fn (array $winner) => $winner[0], $this->userAgentWinners[$winners][$element] ?? []) + ['display' => $defaultDisplay]);
                    $winners[$element] = $own;
                }
                $cascaded = array_map(static fn (array $winner) => $winner[0], $winners[$element] ?? []);
                foreach ($inheritedOverrides as $property => $value) {
                    if (!isset($cascaded[$property]) || \in_array($cascaded[$property], ['inherit', 'unset'], true)) {
                        $cascaded[$property] = $value;
                    }
                }
                $animationCascaded = $cascaded;
                foreach ($winners[$element] ?? [] as $property => [$value, $rank]) {
                    if (\in_array($value, ['revert', 'revert-layer'], true)) {
                        $userAgent = array_map(static fn (array $winner) => $winner[0], $this->userAgentWinners[$winners][$element] ?? []) + ['display' => $defaultDisplay];
                        $value = CssWideKeywords::resolve($value, $property, !$rank[0] ? (bool) $rank[1] : !(bool) $rank[1], $userAgent, self::INHERITED);
                    }
                    if (null !== $timeline) {
                        $animationCascaded[$property] = $value;
                        unset($inheritedProperties[$property]);
                    }
                    if ('inherit' === $value && \in_array($property, ['overflow-inline', 'overflow-block'], true)) {
                        $values[$property] = $value;
                    } elseif ('inherit' === $value || 'unset' === $value && (str_starts_with($property, '--') || \in_array($property, self::INHERITED, true))) {
                        if (isset($inherited[$property])) {
                            $values[$property] = $this->inheritedLength($parent, $property, $inherited[$property], $inherited, $width, $height, $inheritedLengths);
                            if (null !== $timeline) {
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
                        }
                    } else {
                        $values[$property] = $value;
                    }
                }
                $variableInputs = null !== $timeline && ($hasCustomKeyframes && (isset($values['animation']) || isset($values['animation-name'])) || (isset($values['transition']) || isset($values['transition-property'])) && array_any(array_keys($values), static fn (string $property): bool => str_starts_with($property, '--'))) ? $values : null;
                $plainPreparation = self::hasPlainPreparation($values, $registered, $winners[$element] ?? []);
                if ($plainPreparation) {
                    $resolvedValues = $values;
                    $invalidRegistered = [];
                } else {
                    [$values, $resolvedValues, $invalidRegistered] = $this->resolveRegisteredValues($values, $registered, $inherited);
                }
                $attributes = [];
                foreach ($element->attributes as $attribute) {
                    $attributes[$attribute->name] = $attribute->value;
                }
                if (!$plainPreparation) {
                    $resolvedValues = $this->resolveElementValues($resolvedValues, $width, $height, $element, $parent, $attributes, $siblingPositions);

                    foreach ($values as $property => $value) {
                        $resolved = $resolvedValues[$property] ?? null;
                        $source = ($winners[$element] ?? [])[$property][2] ?? $property;
                        if (null !== $resolved && isset(($winners[$element] ?? [])[$property]) && ($resolvedValues[$source] ?? null) !== (($winners[$element] ?? [])[$property][3] ?? null)) {
                            $resolved = DeclarationExpander::resolvedValue($property, $source, $resolvedValues[$source] ?? $resolved, fn (string $value): bool => \is_array($this->parseColor($value)), $this->allowUnitlessLengths, self::svgUnitlessNumbers($element, ($winners[$element] ?? [])[$property] ?? null));
                            if ('writing-mode' === $property) {
                                $resolved = $this->resolvedWritingMode($resolved, $winners, $element, $inherited);
                            }
                        }
                        if (null === $resolved) {
                            if (isset($inherited[$property]) && \in_array($property, self::INHERITED, true)) {
                                $values[$property] = $inherited[$property];
                                if (null !== $timeline) {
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
                $logicalValues = null !== $variableInputs ? $values : null;
                $logicalWinners = null !== $variableInputs ? ($winners[$element] ?? []) : [];
                [$values, $physicalWinners] = self::physicalValues($values, $winners[$element] ?? [], $inherited);
                $winners[$element] = $physicalWinners;
                if (isset($values['white-space-collapse']) || isset($values['text-wrap-mode'])) {
                    $used = $values;
                    unset($used['white-space']);
                    $values['white-space'] = WhiteSpace::resolve($used);
                }
                $values = self::computedDisplay($values, $element);
                $rendered = 'none' !== ($values['display'] ?? 'inline') && (null === $parent || ($renderedElements[$parent] ?? true));
                if (null !== $parent && 'details' === $parent->localName && !$parent->hasAttribute('open') && $element !== \Symfony\Component\HtmlRenderer\Html\Details::summary($parent)) {
                    $rendered = false;
                }
                $renderedElements[$element] = $rendered;
                $scheme = ColorScheme::used($values['color-scheme'] ?? 'normal', 'dark' === ($this->mediaFeatures['prefers-color-scheme'] ?? 'light') ? 'dark' : 'light');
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
                $values = $this->fontSizeValues(self::computedOpacity(self::computedFlexFactors($values)), (float) ($inherited['font-size'] ?? $this->defaultFont->size));
                $values = $this->colors($values, $inherited, $scheme);
                $fontWeightInjected = null !== $timeline && !isset($values['font-weight']);
                $fontWeightChanged = false;
                if (null !== $timeline) {
                    $values['font-weight'] = self::computedFontWeight($values['font-weight'] ?? (string) $this->defaultFont->weight, (float) ($inherited['font-weight'] ?? $this->defaultFont->weight));
                }
                $hasShadows = isset($values['box-shadow']) && 'none' !== strtolower(trim($values['box-shadow'])) || isset($values['text-shadow']) && 'none' !== strtolower(trim($values['text-shadow']));
                if ($hasShadows || $this->prepareDropShadow($values) || isset($values['clip']) && 'auto' !== strtolower(trim($values['clip']))) {
                    [$shadowStyle] = $this->normalizeTypography($values, $inherited, $result[$document->documentElement] ?? null, ($winners[$element] ?? [])['line-height'][0] ?? null, null !== $parent ? ($lineHeightMultipliers[$parent] ?? null) : null, $width, $height, $lastNormalQuery);
                    $values = $this->shadowValues($values, $shadowStyle, $result[$document->documentElement] ?? $shadowStyle, $scheme, $width, $height);
                    $values = $this->clipValues($values, $shadowStyle, $result[$document->documentElement] ?? $shadowStyle, $width, $height);
                }
                if ($isStarting) {
                    $startingAnimationValues = $values;
                }
                if (!$isStarting && null !== $timeline && (!$rendered || 'reduce' === ($this->mediaFeatures['prefers-reduced-motion'] ?? 'no-preference'))) {
                    $timeline->forget($identities[$element] ?? $element);
                } elseif (!$isStarting && null !== $timeline) {
                    $important = [];
                    foreach ($winners[$element] ?? [] as $property => [, $rank]) {
                        if ($rank[0]) {
                            $important[] = $property;
                        }
                    }
                    $values = $timeline->apply($identities[$element] ?? $element, $values, $this->keyframeValues($keyframes, $values, $scheme, $registered, $inherited), $time, $important, $startingRecord['animation-values'] ?? [], null === $containers ? null : fn (Animation $definition): ?float => ScrollTimeline::fraction($element, $definition, $values, $result, $containers, $styleParents, fn (string $value, bool $vertical, float $reference, array $style): ?float => $this->mediaLength($value, $width, $height, $this->queryFont($style), $this->queryFont($result[$element->ownerDocument->documentElement] ?? []), $vertical, $reference), fn (float $viewport, bool $vertical): float => $this->layoutMetrics?->constrainLength($viewport, 'view-timeline-viewport', $vertical) ?? $viewport), null === $containers ? null : fn (string $property, string $from, string $to, array $style): array => SizeInterpolation::ends($from, $to, 'allow-keywords' === ($style['interpolate-size'] ?? ''), ($containers[$element] ?? [])['intrinsic-height'] ?? null, fn (string $value): ?float => $this->mediaLength($value, $width, $height, $this->queryFont(($containers[$element] ?? [])['style'] ?? $style), $this->queryFont($result[$element->ownerDocument->documentElement] ?? []), true, ($containers[$parent] ?? [])['height'] ?? $height), 'px', $this->layoutMetrics?->resolveUnit(1, 'px', true, 1) ?? 1.0));
                    $dependent = [];
                    if (null !== $variableInputs) {
                        $applied = array_fill_keys($timeline->getAppliedProperties($identities[$element] ?? $element), true);
                        $custom = array_filter($applied, static fn (string $property): bool => str_starts_with($property, '--'), \ARRAY_FILTER_USE_KEY);
                        if ($custom) {
                            $resolvedValues = array_replace($resolvedValues, array_intersect_key($values, $custom));
                            $resolvedSemantic = array_replace($resolvedSemantic, array_intersect_key($values, $custom));
                            $inputs = array_replace($variableInputs, array_intersect_key($values, $custom));
                            [, $scope, $invalidVariables] = $this->resolveRegisteredValues($inputs, $registered, $inherited);
                            $invalidRegistered = array_replace($invalidRegistered, $invalidVariables);
                            $scope = $this->resolveElementValues($scope, $width, $height, $element, $parent, $attributes, $siblingPositions);
                            $dependent = CustomProperties::dependents($inputs, $scope, $custom);
                            foreach ($dependent as $property => $_) {
                                if (isset($applied[$property])) {
                                    continue;
                                }
                                try {
                                    if (!isset($scope[$property])) {
                                        throw new InvalidArgumentException('An animated custom property made this value invalid.');
                                    }
                                    $resolved = $this->resolveElementValue($scope[$property], $scope, $width, $height, $element, $parent, $attributes, $siblingPositions);
                                    $source = ($winners[$element] ?? [])[$property][2] ?? $property;
                                    $sourceValue = $scope[$source] ?? $resolved;
                                    $resolved = DeclarationExpander::resolvedValue($property, $source, $sourceValue, fn (string $value): bool => \is_array($this->parseColor($value)), $this->allowUnitlessLengths, self::svgUnitlessNumbers($element, ($winners[$element] ?? [])[$property] ?? null));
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
                                [$candidate, $physicalWinners] = self::physicalValues($candidate, $logicalWinners, $inherited);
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
                    $appliedColors = array_fill_keys($timeline->getAppliedProperties($identities[$element] ?? $element), true);
                    $fontWeightChanged = isset($appliedColors['font-weight']) || isset($dependent['font-weight']);
                    if (isset($appliedColors['color']) || isset($dependent['color'])) {
                        foreach ($resolvedSemantic as $property => $value) {
                            if (!isset($appliedColors[$property]) && str_ends_with($property, '-color') && preg_match('/\\bcurrentcolor\\b/i', $value)) {
                                $values[$property] = $value;
                            }
                        }
                    }
                    $scheme = ColorScheme::used($values['color-scheme'] ?? 'normal', 'dark' === ($this->mediaFeatures['prefers-color-scheme'] ?? 'light') ? 'dark' : 'light');
                    $values = $this->colors($values, $inherited, $scheme);
                }
                if (null !== $timeline) {
                    $values = self::computedFlexFactors($values);
                }
                // Reuse fully resolved normalization inputs within this computation.
                // User callbacks and per-element Timeline effects have already run.
                $values = $this->resolveUrls($values, $winners[$element] ?? [], $identities[$element] ?? $element);
                if ($fontWeightInjected && !$fontWeightChanged) {
                    unset($values['font-weight']);
                }
                $values = self::computedTextJustify(self::computedOverflow(self::computedOpacity($values, true)));
                $values = self::computedDisplay($values, $element);
                $normalizationInput = [$values, $inherited, $result[$document->documentElement] ?? null, ($winners[$element] ?? [])['line-height'][0] ?? null, null !== $parent ? ($lineHeightMultipliers[$parent] ?? null) : null];
                if (null !== $lastPrincipalNormalization && $lastPrincipalNormalization[0] === $normalizationInput) {
                    [$values, $fontSize, $rootSize, $normalLineHeight, $line, $multiplier, $preferredNormal] = $lastPrincipalNormalization[1];
                    if (null !== $multiplier) {
                        $lineHeightMultipliers[$element] = $multiplier;
                    }
                } else {
                    [$values, $fontSize, $rootSize, $normalLineHeight, $line, $multiplier, $preferredNormal] = $this->normalizeTypography($values, $inherited, $result[$document->documentElement] ?? null, ($winners[$element] ?? [])['line-height'][0] ?? null, null !== $parent ? ($lineHeightMultipliers[$parent] ?? null) : null, $width, $height, $lastNormalQuery);
                    if (null !== $multiplier) {
                        $lineHeightMultipliers[$element] = $multiplier;
                    }
                    $lastPrincipalNormalization = [$normalizationInput, [$values, $fontSize, $rootSize, $normalLineHeight, $line, $lineHeightMultipliers[$element] ?? null, $preferredNormal]];
                }
                if ($hasShadows || $this->prepareDropShadow($values) || isset($values['clip']) && 'auto' !== strtolower(trim($values['clip']))) {
                    // Relative own paint lengths follow the final animated font; inherited values
                    // already contain their parent's canonical computed lengths and scheme.
                    $appliedShadows = null !== $timeline && !$isStarting ? array_fill_keys($timeline->getAppliedProperties($identities[$element] ?? $element), true) : [];
                    foreach (['box-shadow', 'text-shadow', 'clip', 'filter'] as $property) {
                        if (!isset($appliedShadows[$property]) && isset($resolvedSemantic[$property])) {
                            $values[$property] = $resolvedSemantic[$property];
                        }
                    }
                    $values = $this->shadowValues($values, $values, $result[$document->documentElement] ?? $values, $scheme, $width, $height);
                    $values = $this->clipValues($values, $values, $result[$document->documentElement] ?? $values, $width, $height);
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
                $declarations = $this->declarationRecords($winners, $element, $resolvedValues, $invalidRegistered);
                $record = ['computed' => $values, 'resolved' => $resolvedSemantic, 'cascaded' => $cascaded, 'specified' => $specified, 'declarations' => $declarations, 'matched-rules' => array_values($matchedRules[$element] ?? [])];
                if ($preferredNormal) {
                    $record['normal-line-height'] = true;
                }
                if (!$isStarting && null !== $timeline) {
                    $record['animated'] = $this->animatedProperties($timeline->getAppliedProperties($identities[$element] ?? $element), null !== $parent ? ($this->cascadeRecords[$parent]['animated'] ?? []) : [], $animationCascaded, $declarations, $inheritedProperties, $resolvedValues, isset($lineHeightMultipliers[$element]));
                    if ($timeline->hasScrollAnimation($identities[$element] ?? $element)) {
                        $record['scroll-driven'] = true;
                    }
                }
                if ($isStarting) {
                    $startingRecord = $record;
                    $startingRecord['animation-values'] = $startingAnimationValues;
                    $winners = $normalWinners;
                    $isStarting = false;
                    unset($lineHeightMultipliers[$element], $renderedElements[$element]);
                    continue;
                }
                if (null !== $startingRecord) {
                    $record['starting-style'] = $startingRecord;
                    $record['starting-rules'] = array_values($startingElements[$element]);
                }
                $this->cascadeRecords[$element] = $record;
                $result[$element] = $values;
                $pseudos = [];
                $pseudoRecords = [];
                foreach ($pseudoWinners as $name => $pseudoMap) {
                    if (!isset($pseudoMap[$element])) {
                        continue;
                    }
                    $pseudo = self::inheritedValues($values, $registered);
                    if (isset($pseudo['text-indent'])) {
                        $pseudo['text-indent'] = $this->inheritedLength($element, 'text-indent', $pseudo['text-indent'], $values, $width, $height, $inheritedLengths);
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
                        $pseudoOwn = self::resetWinners($pseudoOwn, array_map(static fn (array $winner) => $winner[0], $this->userAgentWinners[$pseudoMap][$element] ?? []));
                    }
                    foreach ($pseudoOwn as $property => [$value, $rank]) {
                        if (\in_array($value, ['revert', 'revert-layer'], true)) {
                            $userAgent = array_map(static fn (array $winner) => $winner[0], $this->userAgentWinners[$pseudoMap][$element] ?? []);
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
                                $pseudo[$property] = $this->inheritedLength($element, $property, $values[$property], $values, $width, $height, $inheritedLengths);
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
                            }
                        } else {
                            $pseudo[$property] = $value;
                        }
                    }
                    $resolvedPseudo = CustomProperties::resolve($pseudo);
                    foreach ($pseudo as $property => $value) {
                        $resolved = $resolvedPseudo[$property] ?? null;
                        if (null !== $resolved) {
                            try {
                                $resolved = $this->resolveValue($resolved, $resolvedPseudo, $width, $height);
                            } catch (InvalidArgumentException) {
                                $resolved = null;
                            }
                        }
                        $source = $pseudoMap[$element][$property][2] ?? $property;
                        if (null !== $resolved && isset($pseudoMap[$element][$property]) && ($resolvedPseudo[$source] ?? null) !== ($pseudoMap[$element][$property][3] ?? null)) {
                            $resolved = DeclarationExpander::resolvedValue($property, $source, $resolvedPseudo[$source] ?? $resolved, fn (string $value): bool => \is_array($this->parseColor($value)), $this->allowUnitlessLengths, self::svgUnitlessNumbers($element, ($pseudoMap[$element] ?? [])[$property] ?? null));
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
                    [$pseudo] = self::physicalValues($pseudo, $pseudoMap[$element], $values);
                    if (isset($pseudo['white-space-collapse']) || isset($pseudo['text-wrap-mode'])) {
                        $used = $pseudo;
                        unset($used['white-space']);
                        $pseudo['white-space'] = WhiteSpace::resolve($used);
                    }
                    $pseudo = $this->resolveUrls($pseudo, $pseudoMap[$element] ?? [], $identities[$element] ?? $element);
                    $pseudo = self::computedDisplay($pseudo);
                    $pseudoSemantic = $pseudo;
                    $pseudo = $this->fontSizeValues(self::computedOpacity(self::computedFlexFactors($pseudo)), (float) $values['font-size']);
                    $inactiveTargetInput = null;
                    if ('target-text' === $name && !\in_array($name, ($elementStates[$element] ?? [])['active-pseudo-elements'] ?? [], true) && empty($record['animated'])
                        && !array_diff(array_keys($pseudoMap[$element]), ['color', 'background-color'])
                        && !array_any($pseudoMap[$element], static fn (array $winner): bool => $winner[4] ?? false)) {
                        $inactiveTargetInput = [$pseudo, $resolvedPseudo, $pseudoInherited, $values, $pseudoMap[$element], $fontSize, $rootSize, $normalLineHeight, $lineHeightMultipliers[$element] ?? null];
                        if (null !== $lastInactiveTarget && $lastInactiveTarget[0] === $inactiveTargetInput) {
                            $pseudos[$name] = $lastInactiveTarget[1];
                            $pseudoRecords[$name] = $lastInactiveTarget[2];
                            $timeline?->forget($identities[$element] ?? $element, $name);
                            continue;
                        }
                    }

                    $pseudoScheme = ColorScheme::used($pseudo['color-scheme'] ?? 'normal', 'dark' === ($this->mediaFeatures['prefers-color-scheme'] ?? 'light') ? 'dark' : 'light');
                    $pseudo = $this->colors($pseudo, $values, $pseudoScheme);
                    $pseudoFontWeightInjected = null !== $timeline && !isset($pseudo['font-weight']);
                    $pseudoFontWeightChanged = false;
                    if (null !== $timeline) {
                        $pseudo['font-weight'] = self::computedFontWeight($pseudo['font-weight'] ?? $values['font-weight'], (float) $values['font-weight']);
                    }
                    $pseudoHasShadows = isset($pseudo['box-shadow']) && 'none' !== strtolower(trim($pseudo['box-shadow'])) || isset($pseudo['text-shadow']) && 'none' !== strtolower(trim($pseudo['text-shadow']));
                    if ($pseudoHasShadows || $this->prepareDropShadow($pseudo) || isset($pseudo['clip']) && 'auto' !== strtolower(trim($pseudo['clip']))) {
                        [$shadowStyle] = $this->normalizePseudoTypography($pseudo, $values, $result[$document->documentElement] ?? null, $pseudoMap[$element]['line-height'][0] ?? null, $lineHeightMultipliers[$element] ?? null, $fontSize, $rootSize, $normalLineHeight, $width, $height, $lastNormalQuery);
                        $pseudo = $this->shadowValues($pseudo, $shadowStyle, $result[$document->documentElement] ?? $values, $pseudoScheme, $width, $height);
                        $pseudo = $this->clipValues($pseudo, $shadowStyle, $result[$document->documentElement] ?? $values, $width, $height);
                    }
                    if (null !== $timeline) {
                        $identity = $identities[$element] ?? $element;
                        $generated = !\in_array($name, ['before', 'after', 'scroll-marker'], true) && !str_starts_with($name, 'scroll-button(') || !\in_array(strtolower(trim($pseudo['content'] ?? 'none')), ['none', 'normal'], true);
                        if ('marker' === $name && !str_contains($values['display'], 'list-item')) {
                            $generated = false;
                        }
                        if ('target-text' === $name && !\in_array($name, ($elementStates[$element] ?? [])['active-pseudo-elements'] ?? [], true)) {
                            $generated = false;
                        }
                        if ('scroll-marker-group' === $name && !ScrollControls::hostsMarkerGroup($values)) {
                            $generated = false;
                        } elseif ('scroll-marker' === $name) {
                            $group = $styleParents[$element] ?? $element->parentElement;
                            $generated = $generated && null !== $group && isset($result[$group]) && ScrollControls::hostsMarkerGroup($result[$group]);
                        }
                        if (!$rendered || !$generated || 'reduce' === ($this->mediaFeatures['prefers-reduced-motion'] ?? 'no-preference')) {
                            $timeline->forget($identity, $name);
                        } else {
                            $important = [];
                            foreach ($pseudoMap[$element] as $property => [, $rank]) {
                                if ($rank[0]) {
                                    $important[] = $property;
                                }
                            }
                            $pseudo = $timeline->apply($identity, $pseudo, $this->keyframeValues($keyframes, $pseudo, $pseudoScheme, $registered, $values), $time, $important, [], null === $containers ? null : static fn (Animation $definition): ?float => ScrollTimeline::fraction($element, $definition, $pseudo, $result, $containers, $styleParents), null, $name);
                            $applied = array_fill_keys($timeline->getAppliedProperties($identity, $name), true);
                            $pseudoFontWeightChanged = isset($applied['font-weight']);
                            if (isset($applied['color'])) {
                                foreach ($pseudoSemantic as $property => $value) {
                                    if (!isset($applied[$property]) && str_ends_with($property, '-color') && preg_match('/\\bcurrentcolor\\b/i', $value)) {
                                        $pseudo[$property] = $value;
                                    }
                                }
                            }
                            $pseudo = $this->colors($pseudo, $values, $pseudoScheme);
                        }
                    }
                    if (null !== $timeline) {
                        $pseudo = self::computedFlexFactors($pseudo);
                    }
                    if ($pseudoFontWeightInjected && !$pseudoFontWeightChanged) {
                        unset($pseudo['font-weight']);
                    }
                    $pseudo = self::computedTextJustify(self::computedOverflow(self::computedOpacity($pseudo, true)));
                    [$pseudo, $pseudoFontSize, $pseudoLine, $preferredPseudoNormal] = $this->normalizePseudoTypography($pseudo, $values, $result[$document->documentElement] ?? null, $pseudoMap[$element]['line-height'][0] ?? null, $lineHeightMultipliers[$element] ?? null, $fontSize, $rootSize, $normalLineHeight, $width, $height, $lastNormalQuery);
                    if ($pseudoHasShadows || $this->prepareDropShadow($pseudo) || isset($pseudo['clip']) && 'auto' !== strtolower(trim($pseudo['clip']))) {
                        $appliedShadows = null !== $timeline ? array_fill_keys($timeline->getAppliedProperties($identities[$element] ?? $element, $name), true) : [];
                        foreach (['box-shadow', 'text-shadow', 'clip', 'filter'] as $property) {
                            if (!isset($appliedShadows[$property]) && isset($pseudoSemantic[$property])) {
                                $pseudo[$property] = $pseudoSemantic[$property];
                            }
                        }
                        $pseudo = $this->shadowValues($pseudo, $pseudo, $result[$document->documentElement] ?? $values, $pseudoScheme, $width, $height);
                        $pseudo = $this->clipValues($pseudo, $pseudo, $result[$document->documentElement] ?? $values, $width, $height);
                    }
                    $pseudo = $this->resolveUrls($pseudo, $pseudoMap[$element] ?? [], $identities[$element] ?? $element);
                    $pseudos[$name] = $pseudo;
                    $pseudoRecords[$name] = [
                        'computed' => $pseudo,
                        'resolved' => $pseudoSemantic,
                        'cascaded' => array_map(static fn (array $winner): string => $winner[0], $pseudoMap[$element]),
                        'specified' => array_fill_keys(array_keys($pseudoMap[$element]), true),
                        'declarations' => $this->declarationRecords($pseudoMap, $element, $resolvedPseudo),
                    ];
                    if ($preferredPseudoNormal) {
                        $pseudoRecords[$name]['normal-line-height'] = true;
                    }
                    if (null !== $timeline) {
                        $pseudoRecords[$name]['animated'] = $this->animatedProperties($timeline->getAppliedProperties($identities[$element] ?? $element, $name), $record['animated'] ?? [], $pseudoRecords[$name]['cascaded'], $pseudoRecords[$name]['declarations'], $pseudoInherited, $resolvedPseudo, 'normal' === $pseudoLine || is_numeric($pseudoLine));
                    }
                    if (null !== $inactiveTargetInput) {
                        $lastInactiveTarget = [$inactiveTargetInput, $pseudo, $pseudoRecords[$name]];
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
                }
                $timeline?->retainPseudoElements($identities[$element] ?? $element, array_keys($pseudos));
                if ($pseudos) {
                    $this->pseudoStyles[$element] = $pseudos;
                    $record = $this->cascadeRecords[$element];
                    $record['pseudos'] = $pseudoRecords;
                    $this->cascadeRecords[$element] = $record;
                }
                if (null !== $sharedRecords) {
                    $record = [$this->cascadeRecords[$element], $pseudos];
                    $shared = null;
                    foreach ($sharedRecords as $candidate) {
                        if ($candidate === $record) {
                            $shared = $candidate;
                            break;
                        }
                    }
                    if (null !== $shared) {
                        $this->cascadeRecords[$element] = $shared[0];
                        $result[$element] = $shared[0]['computed'];
                        if ($pseudos) {
                            $this->pseudoStyles[$element] = $shared[1];
                        }
                    } else {
                        $cells = 1024;
                        $bytes = 32768;
                        if (self::shareableRecord($record, $cells, $bytes)) {
                            if (\count($sharedRecords) < 16) {
                                $sharedRecords[] = $record;
                                ++$sharingMisses;
                            }
                        } else {
                            ++$sharingMisses;
                        }
                    }
                    if ($sharingMisses >= 16) {
                        $sharedRecords = null;
                    }
                }
                if (null !== $reuseKey && $siblingReads === $this->siblingReads && null === $variableInputs && !($timeline?->isLively($element) ?? false)) {
                    $reuse[$element] = [$reuseKey, [$result[$element], $this->cascadeRecords[$element], $lineHeightMultipliers[$element] ?? null, $renderedElements[$element], $winners[$element], $this->pseudoStyles[$element] ?? [], $this->pseudoDeclaredStyles[$element] ?? null], $timeline?->getState($element)];
                    if (null !== $shareKey && $attributeReads === $this->attributeReads) {
                        // Siblings that differ only by attributes the style does not read get the same style
                        array_unshift($sharing, [$shareKey, $reuse[$element][1], $reuse[$element][2]]);
                        array_splice($sharing, 8);
                    }
                } elseif (null !== $reuse) {
                    unset($reuse[$element]);
                }
                break;
            }
        }

        return $result;
    }

    /**
     * Lists what the computed style of an element depends on, or returns null when it also depends on other parts of the document.
     *
     * The root element is always computed again: it measures the normal line height of the document.
     */
    private function reuseKey(\Dom\Element $element, \WeakMap $winners, array $pseudoWinners, \SplObjectStorage $result, \SplObjectStorage $renderedElements, \SplObjectStorage $lineHeightMultipliers, \Dom\Document $document, \WeakMap $elementStates, \WeakMap $matchedRules, bool $animated): ?array
    {
        if ($element === $document->documentElement || \in_array($element->localName, ['ul', 'menu', 'option', 'optgroup'], true)) {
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
            null === $parent || !$animated ? null : ($this->cascadeRecords[$parent]['animated'] ?? null),
            null === $document->documentElement ? null : ($result[$document->documentElement] ?? null),
        ];
    }

    public function getPseudoDeclaredStyle(\Dom\Element $element, string $role): array
    {
        return ($this->pseudoDeclaredStyles[$element] ?? [])[$role] ?? [];
    }

    public function getCounterStyles(): CounterStyles
    {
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

    private function resolveRegisteredValues(array $values, array $registered, array $inherited): array
    {
        $resolvedValues = CustomProperties::resolve($values);
        $invalidRegistered = [];
        foreach ($registered as $property => [$inherits, $initial, $syntax]) {
            if (isset($values[$property]) && !PropertySyntax::matches($syntax, $resolvedValues[$property] ?? '', fn (string $color): bool => \is_array($this->parseColor($color)))) {
                $invalidRegistered[$property] = true;
                $fallback = $inherits ? ($inherited[$property] ?? $initial) : $initial;
                if (null === $fallback) {
                    unset($values[$property]);
                } else {
                    $values[$property] = $fallback;
                }
            }
        }
        if ($invalidRegistered) {
            $resolvedValues = CustomProperties::resolve($values);
        }

        return [$values, $resolvedValues, $invalidRegistered];
    }

    private static function physicalValues(array $values, array $winners, array $inherited = []): array
    {
        $values = self::computedWritingMode($values);
        $physicalWinners = $winners;
        $inheritedOverflow = [];
        foreach ($winners as $property => $winner) {
            $physical = LogicalProperties::physical($property, $values['writing-mode'] ?? 'horizontal-tb', $values['direction'] ?? 'ltr');
            if (\in_array($property, ['overflow-inline', 'overflow-block'], true) && 'inherit' === strtolower($values[$property] ?? '')) {
                $inheritedOverflow[$property] = $physical;
            }
            if ($physical !== $property && (!isset($physicalWinners[$physical]) || $winner[1] >= $physicalWinners[$physical][1])) {
                if (isset($values[$property])) {
                    $value = $values[$property];
                    if ('inherit' === strtolower($value) && \in_array($property, ['overflow-inline', 'overflow-block'], true)) {
                        $values[$property] = $value = $inherited[$physical] ?? 'visible';
                    }
                    $values[$physical] = $value;
                } else {
                    unset($values[$physical]);
                }
                $physicalWinners[$physical] = $winner;
            }
        }

        if ($inheritedOverflow) {
            $computed = self::computedOverflow($values);
            foreach ($inheritedOverflow as $logical => $physical) {
                $values[$logical] = $computed[$physical] ?? 'visible';
            }
        }

        return [$values, $physicalWinners];
    }

    private function resolveElementValues(array $scope, float $width, float $height, \Dom\Element $element, ?\Dom\Element $parent, array $attributes, \SplObjectStorage $siblingPositions): array
    {
        foreach ($scope as $property => $resolved) {
            if ('content' === $property) {
                continue;
            }
            try {
                $scope[$property] = $this->resolveElementValue($resolved, $scope, $width, $height, $element, $parent, $attributes, $siblingPositions);
            } catch (InvalidArgumentException) {
                unset($scope[$property]);
            }
        }

        return $scope;
    }

    private function resolveElementValue(string $resolved, array $scope, float $width, float $height, \Dom\Element $element, ?\Dom\Element $parent, array $attributes, \SplObjectStorage $siblingPositions): string
    {
        $resolved = $this->resolveValue($resolved, $scope, $width, $height);
        if (false !== stripos($resolved, 'sibling-')) {
            ++$this->siblingReads;
            if (!isset($siblingPositions[$element])) {
                $siblings = [];
                for ($sibling = $parent->firstElementChild ?? $element; null !== $sibling; $sibling = $sibling->nextElementSibling) {
                    $siblings[] = $sibling;
                }
                foreach ($siblings as $position => $sibling) {
                    $siblingPositions[$sibling] = [$position + 1, \count($siblings)];
                }
            }
            [$index, $count] = $siblingPositions[$element];
            $resolved = ElementFunctions::siblings($resolved, $index, $count);
        }
        if (false !== stripos($resolved, 'attr(')) {
            ++$this->attributeReads;
            $resolved = ElementFunctions::attributes($resolved, $attributes);
        }

        return $resolved;
    }

    private function keyframeValues(array $keyframes, array $values, string $scheme, array $registered, array $inherited): array
    {
        foreach (Animation::listFromDeclarations($values) as $animation) {
            if (!isset($keyframes[$animation->name])) {
                continue;
            }
            foreach ($keyframes[$animation->name] as $index => [$offset, $declarations]) {
                $frame = [];
                foreach ($declarations as $property => $value) {
                    try {
                        $frame[$property] = CustomProperties::substitute($value, $values);
                        if (!str_starts_with($property, '--') && null !== $base = $keyframes[$animation->name][$index][2] ?? null) {
                            $frame[$property] = UrlValue::resolve($frame[$property], $base);
                        }
                        if (isset($registered[$property])) {
                            $syntax = $registered[$property][2];
                            if (!PropertySyntax::matches($syntax, $frame[$property], fn (string $color): bool => \is_array($this->parseColor($color, $scheme)))) {
                                unset($frame[$property]);
                                continue;
                            }
                            if ('<color>' === trim($syntax)) {
                                $frame[$property] = $this->colors(['color' => $frame[$property]], $values, $scheme)['color'];
                            }
                        }
                    } catch (InvalidArgumentException) {
                        continue;
                    }
                }
                $frame = $this->fontSizeValues(self::computedOpacity(self::computedFlexFactors($frame)), (float) ($inherited['font-size'] ?? $this->defaultFont->size));
                if (isset($frame['font-weight'])) {
                    $frame['font-weight'] = self::computedFontWeight($frame['font-weight'], (float) ($inherited['font-weight'] ?? $this->defaultFont->weight));
                }
                $resolved = $this->colors(array_replace(['color' => $values['color']], $frame), $values, $scheme);
                $keyframes[$animation->name][$index] = [$offset, array_intersect_key($resolved, $declarations)];
            }
        }

        return $keyframes;
    }

    private function decorationThickness(array $values, array $root, float $width, float $height): array
    {
        $value = $values['text-decoration-thickness'] ?? 'auto';
        if (!\in_array($value, ['auto', 'from-font'], true)) {
            $font = $this->queryFont($values);
            $length = preg_match('/^(\d*\.?\d+)%$/D', $value, $match) ? (float) $match[1] * $font->size / 100 : $this->mediaLength($value, $width, $height, $font, $this->queryFont($root));
            if (null !== $length && is_finite($length) && $length >= 0) {
                $values['text-decoration-thickness'] = $length.'px';
            }
        }

        return $values;
    }

    private function colors(array $values, array $inherited, string $scheme): array
    {
        $initial = $this->initialColors[$scheme] ??= ColorValue::stringify($this->parseColor('CanvasText', $scheme));
        $values['color'] ??= $initial;
        foreach ($values as $property => $value) {
            if (str_starts_with($property, '--') || 'color' !== $property && !str_ends_with($property, '-color')) {
                continue;
            }
            if ('border-color' === $property && \count($parts = ValueTokenizer::split($value)) > 1) {
                $parts = array_map(fn (string $part): string => $this->colors(['color' => $values['color'], 'border-top-color' => $part], $inherited, $scheme)['border-top-color'], $parts);
                $values[$property] = implode(' ', $parts);
                continue;
            }
            if ('scrollbar-color' === $property) {
                if ('auto' === strtolower(trim($value))) {
                    $values[$property] = 'auto';
                    continue;
                }
                $colors = [];
                foreach (ValueTokenizer::split($value) as $part) {
                    if ('currentcolor' === strtolower(trim($part))) {
                        $colors[] = 'currentcolor';
                    } elseif (\is_array($color = $this->parseColor(CurrentColor::replace($part, $values['color']) ?? $part, $scheme))) {
                        $colors[] = ColorValue::stringify($color);
                    } else {
                        $colors = [];
                        break;
                    }
                }
                $values[$property] = 2 === \count($colors) ? implode(' ', $colors) : ($inherited[$property] ?? 'auto');
                continue;
            }
            $normalized = strtolower(trim($value));
            if ('currentcolor' === $normalized) {
                $values[$property] = 'color' === $property ? ($inherited['color'] ?? $initial) : $values['color'];
                continue;
            }
            $value = CurrentColor::replace($value, 'color' === $property ? ($inherited['color'] ?? $initial) : $values['color']) ?? $value;
            $color = $this->parseColor($value, $scheme);
            if (false === $color) {
                if ('color' === $property) {
                    $values[$property] = $inherited['color'] ?? $initial;
                } elseif (str_starts_with($property, 'border-')) {
                    $values[$property] = $values['color'];
                } else {
                    unset($values[$property]);
                }
            } elseif (\is_array($color) && (null !== $this->colorLookup && self::ordinaryColorName($normalized) && $color != ColorValue::parse($normalized, $scheme) || isset($this->colorAliases[$normalized]) && !self::ordinaryColorName($normalized) || str_contains($value, '(') || isset(ColorValue::SYSTEM_COLORS[$normalized]) || preg_match('/^#(?:[a-f\d]{4}|[a-f\d]{8})$/i', $value))) {
                $values[$property] = ColorValue::stringify($color);
            }
        }

        return $values;
    }

    private static function ordinaryColorName(string $value): bool
    {
        $value = strtolower(trim($value));

        return (bool) preg_match('/^[a-z]+$/D', $value) && !isset(ColorValue::SYSTEM_COLORS[$value]) && \is_array(ColorValue::parse($value));
    }

    private function resolveValue(string $value, array $scope, float $width, float $height): string
    {
        if (!preg_match('/(?:env|if|--[\\w-]+)\\(/i', $value)) {
            return $value;
        }
        if (null !== $this->valueResolver) {
            return ($this->valueResolver)($value, $scope);
        }
        $substitute = fn (string $value, array $scope): string => CustomProperties::substitute($value, $scope, fn (string $value): string => EnvironmentValues::substitute($value, fn (string $name): ?string => $this->mediaFeatures['environment'][$name] ?? null));
        $conditions = function (array $scope) use ($width, $height): \Closure {
            return function (string $test, string $argument) use ($scope, $width, $height): bool {
                try {
                    return match ($test) {
                        'media' => $this->matchesMedia([MediaQuery::parse(str_starts_with($argument, '(') ? $argument : '('.$argument.')')], $width, $height),
                        'supports' => new CssParser(null, null, false, $this->allowUnitlessLengths)->supports(preg_match('/^(?:--[\\w-]+|[a-z-]+)\\s*:/i', $argument) ? '('.$argument.')' : $argument),
                        'style' => ContainerQuery::parse('style('.$argument.')')->matchesStyle($scope),
                        default => false,
                    };
                } catch (InvalidArgumentException) {
                    return false;
                }
            };
        };
        $evaluator = new FunctionEvaluator($this->functions, $substitute, fn (string $type, string $value): bool => PropertySyntax::matches($type, $value, fn (string $color): bool => \is_array($this->parseColor($color))), $conditions);

        return Conditional::resolve($evaluator->resolve($substitute($value, $scope), $scope), $conditions($scope));
    }

    private function parseColor(string $value, ?string $scheme = null): array|false|null
    {
        $scheme ??= 'dark' === ($this->mediaFeatures['prefers-color-scheme'] ?? 'light') ? 'dark' : 'light';
        // Aliases and lookup context stay fixed during this resolution pass; no results survive the next pass.
        $cacheable = \strlen($value) <= 256;
        $key = $cacheable ? $scheme.'\0'.$value : '';
        if ($cacheable && \array_key_exists($key, $this->resolvedColors)) {
            return $this->resolvedColors[$key];
        }
        $value = CurrentColor::replace($value, 'white') ?? $value;

        $resolved = ColorValue::parse($value, $scheme, function (string $alias) use ($scheme): array|false|null {
            if (null !== $this->colorLookup && \is_array($resolved = ($this->colorLookup)($alias, $scheme))) {
                return $resolved;
            }
            if (!isset($this->colorAliases[$alias]) || !isset(ColorValue::SYSTEM_COLORS[$alias]) && \is_array(ColorValue::parse($alias, $scheme))) {
                return null;
            }

            return ColorValue::parse($this->colorAliases[$alias], $scheme, null !== $this->colorLookup ? fn (string $name): array|false|null => ($this->colorLookup)($name, $scheme) : null);
        });
        if ($cacheable && \count($this->resolvedColors) < 1024) {
            $this->resolvedColors[$key] = $resolved;
        }

        return $resolved;
    }

    private static function fontLength(string $value, float $fontSize, float $rootSize, float $width, float $height): ?float
    {
        $resolved = Length::evaluate($value, static fn (string $token): ?float => self::fontPrimitive($token, $fontSize, $rootSize, $width, $height));

        if (null !== $resolved && (is_nan($resolved) || -\INF === $resolved)) {
            return 0.0;
        }

        return null !== $resolved && is_finite($resolved) && $resolved >= 0 ? $resolved : null;
    }

    private static function fontPrimitive(string $value, float $fontSize, float $rootSize, float $width, float $height): ?float
    {
        if (!preg_match('/^([+\-]?(?:\d+\.?\d*|\.\d+)(?:e[+\-]?\d+)?)(px|em|rem|%|pt|pc|in|cm|mm|q|[sld]?v(?:w|h|min|max))?$/i', trim($value), $m)) {
            return null;
        }
        $unit = strtolower($m[2] ?? 'px');
        $size = Length::absolute((float) $m[1], $unit) ?? (float) $m[1] * match ($unit) {
            'em' => $fontSize,
            'rem' => $rootSize,
            '%' => $fontSize / 100,
            'vw', 'svw', 'lvw', 'dvw' => $width / 100,
            'vh', 'svh', 'lvh', 'dvh' => $height / 100,
            'vmin', 'svmin', 'lvmin', 'dvmin' => min($width, $height) / 100,
            'vmax', 'svmax', 'lvmax', 'dvmax' => max($width, $height) / 100,
            default => 1,
        };

        return is_finite($size) && $size >= 0 ? $size : null;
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
                    $baseUrl = \Symfony\Component\HtmlRenderer\Resource\UrlResolver::baseOf($element);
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

    /**
     * Winning declarations retain their source property and order independently of used-value normalization.
     * Absence from declarations means that a computed value comes from inheritance or an initial value.
     *
     * @return array{computed: array<string, string>, resolved: array<string, string>, cascaded: array<string, string>, specified: array<string, true>, declarations: array<string, array{value: string, source: string, source-value: string, expansion: list<string>, implicit: bool, explicit-candidate: array{0: string, ...}|null, priority: list<int|string>, order: array{int, int}, important: bool, origin: string, valid: bool, initial: bool}>, matched-rules?: list<int>, normal-line-height?: true, animated?: array<string, true>, pseudos?: array<string, array>, starting-style?: array, starting-rules?: list<int>, scroll-driven?: bool}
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
        $this->expansionDefaults = [];
        $this->expansions = [];
        $this->expansionProperties = [];
        $this->resolvedColors = [];
        $this->initialColors = [];
    }

    private function animatedProperties(array $applied, array $parent, array $cascaded, array $declarations, array $inheritedProperties, array $resolved, bool $fontDependentLineHeight): array
    {
        $animated = array_fill_keys($applied, true);
        foreach ($parent as $property => $_) {
            $value = strtolower(trim($cascaded[$property] ?? ''));
            if (isset($inheritedProperties[$property]) || 'color' === $property && 'currentcolor' === $value) {
                $animated[$property] = true;
            }
            if ('font-size' === $property && preg_match('/(?:[\d.](?:em|%)\b|%)/i', $cascaded['font-size'] ?? '') && ($declarations['font-size']['valid'] ?? false)) {
                $animated['font-size'] = true;
            }
            if ('font-weight' === $property && \in_array(strtolower($cascaded['font-weight'] ?? ''), ['bolder', 'lighter'], true)) {
                $animated['font-weight'] = true;
            }
        }
        foreach (CustomProperties::dependents($cascaded, $resolved, $animated) as $property => $_) {
            if (isset($animated[$property]) || ($declarations[$property]['valid'] ?? false)) {
                $animated[$property] = true;
            }
        }
        foreach ($cascaded as $property => $value) {
            if (isset($animated['color']) && ($declarations[$property]['valid'] ?? false) && preg_match('/\\bcurrentcolor\\b/i', $resolved[$property] ?? $value)) {
                $animated[$property] = true;
            }
        }
        if ($fontDependentLineHeight && isset($animated['font-size'])) {
            $animated['line-height'] = true;
        }

        return $animated;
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
                'initial' => 'initial' === strtolower(trim($raw)) || 'unset' === strtolower(trim($raw)) && !str_starts_with($property, '--') && !\in_array($property, self::INHERITED, true),
            ];
        }

        return $declarations;
    }

    /** @return list<Declaration> */
    private function expand(Declaration $declaration, bool $allowUnitlessNumbers = false): array
    {
        if ('-renderer-control-preferred-width' === $declaration->property) {
            return [];
        }
        $source = $declaration->property.'\0'.$declaration->value;
        $key = $source.'\0'.(int) $declaration->important.'\0'.(int) $allowUnitlessNumbers;
        if (!isset($this->expansions[$key])) {
            $this->expansions[$key] = DeclarationExpander::expand($declaration, fn (string $value): bool => \is_array($this->parseColor($value)), $this->allowUnitlessLengths, $allowUnitlessNumbers);
            $this->expansionProperties[$source] = array_column($this->expansions[$key], 'property');
        }

        return $this->expansions[$key];
    }

    private function apply(\WeakMap $winners, \Dom\Element $element, Declaration $declaration, int $specificity, int $order, string $layer = CssRule::UNLAYERED, ?string $source = null, bool $userAgent = false, int $declarationIndex = 0, bool $scoped = false, int $context = 0, ?string $sourceValue = null, ?string $baseUrl = null): void
    {
        if (null === $source) {
            $baseUrl ??= $declaration->baseUrl;
            $allowUnitlessNumbers = 'http://www.w3.org/2000/svg' === $element->namespaceURI && !$userAgent && (\PHP_INT_MAX === $specificity || $order < 0 && 0 === $specificity);
            foreach ($this->expand($declaration, $allowUnitlessNumbers) as $expanded) {
                $this->apply($winners, $element, $expanded, $specificity, $order, $layer, $declaration->property, $userAgent, $declarationIndex, $scoped, $context, $declaration->value, $baseUrl);
            }

            return;
        }
        $this->applyWinner($winners, $element, $this->declarationWinner($declaration, $specificity, $order, $layer, $source, $userAgent, $declarationIndex, $scoped, $context, $sourceValue, $baseUrl));
    }

    public function hasScrollControls(): bool
    {
        return array_any($this->rules, static fn (CssRule $rule): bool => null !== $rule->selector->pseudoElement && (str_starts_with($rule->selector->pseudoElement, 'scroll-button(') || 'scroll-marker' === $rule->selector->pseudoElement) && array_any($rule->declarations, static fn (Declaration $declaration): bool => 'content' === $declaration->property && !\in_array(strtolower(trim($declaration->value)), ['none', 'normal'], true)));
    }

    public function hasContainerQueries(): bool
    {
        return array_any($this->rules, static fn (CssRule $rule): bool => [] !== $rule->containers);
    }

    private function matchesContainers(\Dom\Element $element, array $queries, ?\SplObjectStorage $containers, float $viewportWidth, float $viewportHeight): bool
    {
        if (null === $containers) {
            return false;
        }
        foreach ($queries as $query) {
            if (!$query instanceof ContainerQuery) {
                return false;
            }
            if ($query->styles) {
                $style = $this->containerOf($element, $query->name, null, $containers);
                if (null === $style || !$query->matchesStyle($style['style'])) {
                    return false;
                }
            }
            if ($query->scroll) {
                $scroll = $this->containerOf($element, $query->name, 'scroll-state', $containers);
                if (null === $scroll || !$query->matchesScrollState($scroll['scroll'] ?? [])) {
                    return false;
                }
            }
            if (null !== $query->condition) {
                $box = $this->containerOf($element, $query->name, $query->condition->usesBlockAxis() ? 'size' : 'inline-size', $containers);
                $font = $this->queryFont($box['style'] ?? []);
                $rootFont = $this->queryFont(($containers[$element->ownerDocument->documentElement] ?? [])['style'] ?? []);
                if (null === $box || !isset($box['width'], $box['height']) || !is_finite($box['width']) || !is_finite($box['height']) || $box['width'] < 0 || $box['height'] < 0 || !$query->condition->evaluate(fn (string $feature, string $operator, ?string $value): bool => \in_array($feature, ['width', 'height', 'inline-size', 'block-size', 'aspect-ratio', 'orientation'], true) && $this->evaluateMedia($feature, $operator, $value, $box['width'], $box['height'], fn (string $length, bool $vertical): ?float => $this->mediaLength($length, $viewportWidth, $viewportHeight, $font, $rootFont, $vertical, null, false, false)))) {
                    return false;
                }
            }
        }

        return true;
    }

    private function containerOf(\Dom\Element $element, ?string $name, ?string $type, \SplObjectStorage $containers): ?array
    {
        for ($ancestor = $element->parentElement; null !== $ancestor; $ancestor = $ancestor->parentElement) {
            if (!isset($containers[$ancestor])) {
                continue;
            }
            $box = $containers[$ancestor];
            $style = $box['style'] ?? [];
            $types = ContainerQuery::containerTypesOf($style);
            if (null !== $type && !\in_array($type, $types, true) && ('inline-size' !== $type || !\in_array('size', $types, true))) {
                continue;
            }
            if (null === $name || \in_array($name, ContainerQuery::containerNames($style), true)) {
                return $box + ['style' => $style];
            }
        }

        return null;
    }

    /**
     * @internal Whether a media query list, like the media attribute of a <source>, matches; an invalid one does not
     */
    public function matchesMediaQuery(string $query, float $width, float $height): bool
    {
        try {
            return $this->matchesMedia([MediaQuery::parse($query)], $width, $height);
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    private function matchesMedia(array $conditions, float $width, float $height): bool
    {
        foreach ($conditions as $condition) {
            $query = $condition instanceof MediaQuery ? $condition : MediaQuery::parse($condition);
            if (!$query->evaluate(fn (string $feature, string $operator, ?string $value): bool => $this->evaluateMedia($feature, $operator, $value, $width, $height))) {
                return false;
            }
        }

        return true;
    }

    private function evaluateMedia(string $feature, string $operator, ?string $value, float $width, float $height, ?\Closure $lengthResolver = null): bool
    {
        if ('media-type' === $feature) {
            $types = $this->mediaFeatures['type'] ?? 'screen';

            return 'all' === $value || (\is_array($types) ? \in_array($value, $types, true) : $value === $types);
        }
        if (\in_array($feature, ['width', 'inline-size', 'device-width', 'height', 'block-size', 'device-height'], true)) {
            $vertical = \in_array($feature, ['height', 'block-size', 'device-height'], true);
            $actual = $vertical ? $height : $width;

            return MediaQuery::compare($actual, $operator, null !== $value ? (null !== $lengthResolver ? $lengthResolver($value, $vertical) : $this->mediaLength($value, $width, $height, null, null, $vertical, null, false, false)) : null);
        }
        if (\in_array($feature, ['aspect-ratio', 'device-aspect-ratio'], true)) {
            return MediaQuery::compare($height > 0 ? $width / $height : \INF, $operator, null !== $value ? MediaQuery::ratio($value) : null);
        }
        if ('orientation' === $feature) {
            return 'bool' === $operator || $value === ($height > $width ? 'portrait' : 'landscape');
        }
        $features = $this->mediaFeatures + ['prefers-color-scheme' => 'light', 'prefers-reduced-motion' => 'no-preference', 'prefers-contrast' => 'no-preference', 'forced-colors' => 'none', 'hover' => 'none', 'any-hover' => 'none', 'pointer' => 'none', 'any-pointer' => 'none', 'resolution' => 1.0, 'color' => 8, 'color-index' => 0, 'monochrome' => 0, 'grid' => 0, 'scripting' => 'none', 'overflow-block' => 'scroll', 'overflow-inline' => 'scroll'];
        if (!\array_key_exists($feature, $features)) {
            return false;
        }
        $actual = $features[$feature];
        if (\is_array($actual)) {
            return '=' === $operator && isset($actual['value']) && $actual['value'] === $value;
        }
        if (\is_int($actual) || \is_float($actual)) {
            $expected = null === $value ? null : ('resolution' === $feature ? MediaQuery::resolution($value) : (is_numeric($value) ? (float) $value : null));

            return MediaQuery::compare($actual, $operator, $expected);
        }

        return 'bool' === $operator ? !\in_array($actual, ['none', 'no-preference', false, 0, '0'], true) : '=' === $operator && $actual === $value;
    }

    private function clipValues(array $values, array $fontStyle, array $root, float $width, float $height): array
    {
        if (!isset($values['clip']) || 'auto' === strtolower(trim($values['clip']))) {
            return $values;
        }
        $font = $this->queryFont($fontStyle);
        $rootFont = $this->queryFont($root);
        $lengths = [];
        $sides = RectClipParser::parse($values['clip'], function (string $value) use (&$lengths, $width, $height, $font, $rootFont): bool {
            $length = Length::evaluate($value, fn (string $primitive): ?float => $this->mediaLength($primitive, $width, $height, $font, $rootFont, null, null, true), null, 'length');
            if (null !== $length && is_nan($length)) {
                $length = 0.0;
            }
            if (null === $length || !is_finite($length)) {
                return false;
            }
            $lengths[$value] = $length;

            return true;
        });
        if (null === $sides) {
            unset($values['clip']);
        } elseif ($sides) {
            $values['clip'] = 'rect('.implode(', ', array_map(static fn (string $value): string => 'auto' === $value ? 'auto' : \sprintf('%.17H', $lengths[$value]).'px', $sides)).')';
        }

        return $values;
    }

    private function shadowValues(array $values, array $fontStyle, array $root, string $scheme, float $width, float $height): array
    {
        if ($this->prepareDropShadow($values)) {
            $values = $this->filterValues($values, $fontStyle, $root, $scheme, $width, $height);
        }
        foreach (['box-shadow' => false, 'text-shadow' => true] as $property => $text) {
            if (!isset($values[$property])) {
                continue;
            }
            $font = $this->queryFont($fontStyle);
            $rootFont = $this->queryFont($root);
            $length = fn (string $value): ?float => $this->mediaLength($value, $width, $height, $font, $rootFont, null, null, true);
            $layers = ShadowParser::parse($values[$property], fn (string $value, bool $positive): bool => ($this->allowUnitlessLengths || !is_numeric($value) || 0.0 === (float) $value) && null !== ($n = $length($value)) && (!$positive || Length::isMath($value) || $n >= 0), fn (string $value): bool => \is_array($this->parseColor(CurrentColor::replace($value, $fontStyle['color'] ?? 'black'), $scheme)), $text);
            if (null === $layers) {
                unset($values[$property]);
                continue;
            }
            $computed = [];
            foreach ($layers as $layer) {
                $computedLength = function (string $value, bool $blur = false, bool $vertical = false) use ($length): string {
                    $resolved = $length($value);
                    if ($this->allowUnitlessLengths && is_numeric($value)) {
                        $resolved = $this->layoutMetrics?->resolveUnit((float) $value, '', $vertical, $resolved) ?? $resolved;
                    }

                    $resolved = $blur ? max(0.0, $resolved) : $resolved;

                    return \sprintf('%.17H', 0.0 === $resolved ? 0.0 : $resolved).'px';
                };
                $parts = [$computedLength($layer['x']), $computedLength($layer['y'], false, true), $computedLength($layer['blur'], true)];
                if (!$text) {
                    $parts[] = $computedLength($layer['spread']);
                }
                if (null !== $layer['color']) {
                    $origin = ColorValue::atOrigin($layer['color'], $scheme, fn (string $value): array|false|null => $this->parseColor($value, $scheme));
                    if (false === $origin) {
                        unset($values[$property]);
                        continue 2;
                    }
                    $parts[] = $origin;
                }
                if ($layer['inset']) {
                    $parts[] = 'inset';
                }
                $computed[] = implode(' ', $parts);
            }
            $values[$property] = $computed ? implode(', ', $computed) : 'none';
        }

        return $values;
    }

    /**
     * @param array<string, string> $values
     *
     * @return array<string, string>
     */
    private function fontSizeValues(array $values, float $parentSize): array
    {
        if (isset($values['font-size']) && null !== $size = $this->fontSizeKeyword($values['font-size'], $parentSize)) {
            $values['font-size'] = \sprintf('%.17H', $size).'px';
        }

        return $values;
    }

    private function fontSize(string $value, float $parentSize, float $rootSize, float $width, float $height): ?float
    {
        return $this->fontSizeKeyword($value, $parentSize) ?? self::fontLength($value, $parentSize, $rootSize, $width, $height);
    }

    private function fontSizeKeyword(string $value, float $parentSize): ?float
    {
        $keyword = strtolower(trim($value));
        if ('smaller' === $keyword || 'larger' === $keyword) {
            return 'smaller' === $keyword ? $parentSize / 1.2 : $parentSize * 1.2;
        }
        $index = array_search($keyword, ['xx-small', 'x-small', 'small', 'medium', 'large', 'x-large', 'xx-large', 'xxx-large'], true);
        if (false === $index) {
            return null;
        }
        $medium = $this->defaultFont->size;
        $sizes = [
            9 => [9, 9, 9, 9, 11, 14, 18, 27],
            10 => [9, 9, 9, 10, 12, 15, 20, 30],
            11 => [9, 9, 10, 11, 13, 17, 22, 33],
            12 => [9, 9, 10, 12, 14, 18, 24, 36],
            13 => [9, 10, 12, 13, 16, 20, 26, 39],
            14 => [9, 10, 12, 14, 17, 21, 28, 42],
            15 => [9, 10, 13, 15, 18, 23, 30, 45],
            16 => [9, 10, 13, 16, 18, 24, 32, 48],
        ];
        if ($medium >= 9 && $medium <= 16 && floor($medium) === $medium) {
            return (float) $sizes[(int) $medium][$index];
        }

        return $medium * [.6, .75, .89, 1, 1.2, 1.5, 2, 3][$index];
    }

    private function normalizePseudoTypography(array $pseudo, array $values, ?array $root, ?string $declaredPseudoLine, ?string $parentMultiplier, float $fontSize, float $rootSize, float $normalLineHeight, float $width, float $height, ?array &$lastNormalQuery): array
    {
        $pseudo = self::computedWritingMode($pseudo);
        if (isset($pseudo['font-style'])) {
            $pseudo['font-style'] = DeclarationExpander::fontStyle($pseudo['font-style']) ?? $values['font-style'];
        }
        $pseudoFontSize = $this->fontSize($pseudo['font-size'] ?? $values['font-size'], $fontSize, $rootSize, $width, $height) ?? $fontSize;
        $pseudo['font-size'] = $pseudoFontSize.'px';
        $pseudo['font-weight'] = self::computedFontWeight($pseudo['font-weight'] ?? $values['font-weight'], (float) $values['font-weight']);

        $pseudoLine = $pseudo['line-height'] ?? 'normal';

        if ((null === $declaredPseudoLine || \in_array($declaredPseudoLine, ['inherit', 'unset'], true)) && null !== $parentMultiplier) {
            $pseudoLine = $parentMultiplier;
        }
        $preferredPseudoNormal = false;
        $pseudo['line-height'] = ('normal' === $pseudoLine ? $this->normalLineHeight($pseudo, $pseudoFontSize * $normalLineHeight, $preferredPseudoNormal, $lastNormalQuery) : (is_numeric($pseudoLine) ? $pseudoFontSize * max(0, (float) $pseudoLine) : (self::fontLength($pseudoLine, $pseudoFontSize, $rootSize, $width, $height) ?? $pseudoFontSize * $normalLineHeight))).'px';
        $pseudo = $this->textSpacing($pseudo, $values, $root ?? $values, $width, $height);
        $pseudo = $this->decorationThickness($pseudo, $root ?? [], $width, $height);
        $pseudo['display'] = CssParser::display($pseudo['display'] ?? 'inline');

        return [$pseudo, $pseudoFontSize, $pseudoLine, $preferredPseudoNormal];
    }

    private function normalizeTypography(array $values, array $inherited, ?array $root, ?string $declaredLine, ?string $parentMultiplier, float $width, float $height, ?array &$lastNormalQuery): array
    {
        if (isset($values['reading-flow'])) {
            $values['reading-flow'] = strtolower($values['reading-flow']);
        }
        if (isset($values['order'])) {
            $values['order'] = DeclarationExpander::resolvedValue('order', 'order', $values['order']) ?? '0';
        }
        if (isset($values['reading-order'])) {
            $values['reading-order'] = DeclarationExpander::resolvedValue('reading-order', 'reading-order', $values['reading-order']) ?? '0';
        }
        $multiplier = null;
        $values['display'] = str_contains($values['display'] ?? '', 'list-item') ? $values['display'] : CssParser::display($values['display'] ?? 'inline');
        $parentSize = (float) ($inherited['font-size'] ?? $this->defaultFont->size);
        $rootSize = (float) ($root['font-size'] ?? $this->defaultFont->size);
        $fontSize = $this->fontSize($values['font-size'] ?? $this->defaultFont->size.'px', $parentSize, $rootSize, $width, $height) ?? $parentSize;
        $values['font-size'] = $fontSize.'px';
        $values['font-family'] ??= $this->defaultFont->family;
        $values['font-style'] = DeclarationExpander::fontStyle($values['font-style'] ?? $this->defaultFont->style) ?? $this->defaultFont->style;
        foreach (['font-variant-caps' => $this->defaultFont->variantCaps, 'font-variant-numeric' => $this->defaultFont->variantNumeric, 'font-variant-position' => $this->defaultFont->variantPosition] as $property => $default) {
            if ('normal' !== $default) {
                $values[$property] ??= $default;
            }
        }
        $values['font-weight'] = self::computedFontWeight($values['font-weight'] ?? (string) $this->defaultFont->weight, (float) ($inherited['font-weight'] ?? $this->defaultFont->weight));
        $normalLineHeight = $this->defaultFont->size > 0 ? $this->defaultFont->lineHeight / $this->defaultFont->size : 1.2;
        $line = $values['line-height'] ?? 'normal';
        $inheritsLine = \in_array($declaredLine, ['inherit', 'unset'], true) || null === $declaredLine && $line === ($inherited['line-height'] ?? 'normal');
        if ($inheritsLine && null !== $parentMultiplier) {
            $line = $parentMultiplier;
        }
        $preferredNormal = false;
        if ('normal' === $line || is_numeric($line)) {
            $multiplier = $line;
            $values['line-height'] = ('normal' === $line ? $this->normalLineHeight($values, $fontSize * $normalLineHeight, $preferredNormal, $lastNormalQuery) : $fontSize * max(0, (float) $line)).'px';
        } else {
            $values['line-height'] = (self::fontLength($line, $fontSize, $rootSize, $width, $height) ?? $fontSize * $normalLineHeight).'px';
        }
        $values = $this->textSpacing($values, $inherited, $root ?? $values, $width, $height);
        $values = $this->decorationThickness($values, $root ?? [], $width, $height);

        return [$values, $fontSize, $rootSize, $normalLineHeight, $line, $multiplier, $preferredNormal];
    }

    private function textSpacing(array $style, array $inherited, array $root, float $width, float $height): array
    {
        if (!isset($style['letter-spacing']) && !isset($style['word-spacing']) && 0.0 === $this->defaultFont->letterSpacing && 0.0 === $this->defaultFont->wordSpacing) {
            return $style;
        }
        foreach (['letter-spacing' => $this->defaultFont->letterSpacing, 'word-spacing' => $this->defaultFont->wordSpacing] as $property => $default) {
            if (!isset($style[$property]) && 0.0 === $default) {
                continue;
            }
            $value = strtolower(trim($style[$property] ?? $default.'px'));
            if ('normal' === $value || is_numeric($value)) {
                $style[$property] = $value;
                continue;
            }
            $length = $this->mediaLength($value, $width, $height, $this->queryFont($style), $this->queryFont($root), null, null, true);
            $style[$property] = null !== $length ? $length.'px' : ($inherited[$property] ?? 'normal');
        }

        return $style;
    }

    private function normalLineHeight(array $style, float $fallback, bool &$preferred, ?array &$lastQuery): float
    {
        $font = $this->queryFont($style);
        $key = null;
        if (\strlen($font->family) <= 256 && \strlen($font->style) <= 256 && \strlen($font->direction) <= 256 && \strlen($font->variantCaps) <= 256 && \strlen($font->variantNumeric) <= 256 && \strlen($font->variantPosition) <= 256) {
            $key = [$font->family, pack('dddd', $font->size, $font->lineHeight, $font->letterSpacing, $font->wordSpacing), $font->weight, $font->direction, $font->style, $font->variantCaps, $font->variantNumeric, $font->variantPosition];
        }
        if (null !== $key && null !== $lastQuery && $lastQuery[0] === $key) {
            $height = $lastQuery[1];
        } else {
            $height = $this->textMeasurer->measure('', $font)->normalLineHeight;
            // Only the last raw per-font metric survives within this computation.
            $lastQuery = null === $key ? null : [$key, $height];
        }
        $preferred = null !== $height;

        return null === $height ? $fallback : ($this->layoutMetrics?->constrainLength($height, 'computed-normal-line-height', true, $font) ?? $height);
    }

    private function queryFont(array $style): FontStyle
    {
        return new FontStyle($style['font-family'] ?? $this->defaultFont->family, (float) ($style['font-size'] ?? $this->defaultFont->size), (float) ($style['line-height'] ?? $this->defaultFont->lineHeight), (float) ($style['font-weight'] ?? $this->defaultFont->weight), $style['direction'] ?? $this->defaultFont->direction, $style['font-style'] ?? $this->defaultFont->style, 0.0, 0.0, $style['font-variant-caps'] ?? $this->defaultFont->variantCaps, $style['font-variant-numeric'] ?? $this->defaultFont->variantNumeric, $style['font-variant-position'] ?? $this->defaultFont->variantPosition);
    }

    private function mediaLength(string $value, float $width, float $height, ?FontStyle $font = null, ?FontStyle $rootFont = null, ?bool $vertical = null, ?float $reference = null, bool $computedSpacing = false, bool $quantize = true): ?float
    {
        $font ??= $this->queryFont([]);
        $rootFont ??= $this->queryFont([]);
        $math = Length::isMath($value);
        $domain = 1.0;
        if ($math && null !== $vertical && !$computedSpacing && null !== $this->layoutMetrics) {
            $unit = $this->layoutMetrics->resolveUnit(1.0, '', $vertical, 1.0);
            if (is_finite($unit) && $unit > 0.0) {
                $domain = $unit;
            }
        }
        $length = Length::evaluate($value, function (string $token) use ($width, $height, $font, $rootFont, $vertical, $reference, $computedSpacing, $math, $domain): ?float {
            if (!preg_match('/^([+\-]?(?:\d+\.?\d*|\.\d+)(?:e[+\-]?\d+)?)(%|px|em|rem|r?ch|r?ex|r?lh|pt|pc|in|cm|mm|q|[sld]?v(?:w|h|i|b|min|max))?$/i', $token, $m)) {
                return null;
            }
            $unit = strtolower($m[2] ?? '');
            if ($math && '' === $unit) {
                return (float) $m[1];
            }
            if ('%' === $unit && null === $reference) {
                return null;
            }
            $metricsFont = str_starts_with($unit, 'r') ? $rootFont : $font;
            $advance = \in_array($unit, ['ch', 'rch', 'ex', 'rex'], true) ? $this->textMeasurer->measure('0', $metricsFont)->width : 0;
            // Font measurements may use device coordinates; inherited computed spacing uses CSS pixels.
            if ($computedSpacing && \in_array($unit, ['ch', 'rch', 'ex', 'rex'], true)) {
                $advance = $this->layoutMetrics?->constrainLength($advance, 'computed-font-advance', false, $metricsFont) ?? $advance;
            }

            $number = (float) $m[1];
            $resolved = Length::absolute($number, $unit) ?? $number * match (true) {
                '%' === $unit => $reference / 100,
                \in_array($unit, ['ch', 'rch', 'ex', 'rex'], true) => $advance,
                \in_array($unit, ['em', 'rem'], true) => $metricsFont->size,
                \in_array($unit, ['lh', 'rlh'], true) => $metricsFont->lineHeight,
                (bool) preg_match('/^[sld]?v(?:w|i)$/', $unit) => $width / 100,
                (bool) preg_match('/^[sld]?v(?:h|b)$/', $unit) => $height / 100,
                str_ends_with($unit, 'vmin') => min($width, $height) / 100,
                str_ends_with($unit, 'vmax') => max($width, $height) / 100,
                default => 1,
            };

            $converted = null === $vertical ? $resolved : ($this->layoutMetrics?->resolveUnit($number, $unit, $vertical, $resolved) ?? $resolved);

            return 1.0 === $domain ? $converted : $converted / $domain;
        });
        if (null !== $length && 1.0 !== $domain) {
            $length *= $domain;
        }
        if ($quantize && null !== $length && null !== $vertical) {
            $length = $this->layoutMetrics?->constrainLength($length, 'view-timeline-inset', $vertical, $font) ?? $length;
        }

        return null !== $length && is_finite($length) ? $length : null;
    }

    private static function svgUnitlessNumbers(\Dom\Element $element, ?array $winner): bool
    {
        if ('http://www.w3.org/2000/svg' !== $element->namespaceURI || null === $winner) {
            return false;
        }
        $rank = $winner[1];

        return 1 === $rank[2] || 1 === $rank[1] && $rank[7] < 0;
    }

    private static function shareableRecord(array $values, int &$cells, int &$bytes, int $depth = 0): bool
    {
        if ($depth > 8 || \count($values) > $cells) {
            return false;
        }
        foreach ($values as $key => $value) {
            if (--$cells < 0 || null !== \ReflectionReference::fromArrayElement($values, $key)) {
                return false;
            }
            if (\is_string($key) && (\strlen($key) > 256 || ($bytes -= \strlen($key)) < 0)) {
                return false;
            }
            if (\is_array($value)) {
                if (!self::shareableRecord($value, $cells, $bytes, $depth + 1)) {
                    return false;
                }
            } elseif (\is_string($value)) {
                if (\strlen($value) > 4096 || ($bytes -= \strlen($value)) < 0) {
                    return false;
                }
            } elseif (!\is_int($value) && !\is_bool($value) && null !== $value) {
                return false;
            }
        }

        return true;
    }

    private static function resetWinners(array $own, array $userAgent): array
    {
        if (isset($own['all']) && \in_array($keyword = strtolower(trim($own['all'][0])), ['initial', 'inherit', 'unset', 'revert', 'revert-layer'], true)) {
            $reset = $own['all'];
            foreach (CssWideKeywords::affected(array_unique([...array_keys($own), ...self::INHERITED, 'display', 'appearance'])) as $property) {
                if (!isset($own[$property]) || $reset[1] >= $own[$property][1]) {
                    $own[$property] = [CssWideKeywords::resolve($keyword, $property, !$reset[1][0] ? (bool) $reset[1][1] : !(bool) $reset[1][1], $userAgent, self::INHERITED), $reset[1], $property];
                }
            }
            unset($own['all']);
        }

        return $own;
    }

    private function declarationWinner(Declaration $declaration, int $specificity, int $order, string $layer, string $source, bool $userAgent, int $declarationIndex, bool $scoped, int $context, ?string $sourceValue, ?string $baseUrl): array
    {
        $rank = CascadePriority::of($declaration, $specificity, $order, $layer, $userAgent, $declarationIndex, $scoped, $context);
        $sourceValue ??= $declaration->value;
        $defaultsKey = $source.'\0'.$sourceValue;
        $implicit = isset(($this->expansionDefaults[$defaultsKey] ??= DeclarationExpander::implicitDefaults($source, $sourceValue, fn (string $value): bool => \is_array($this->parseColor($value))))[$declaration->property]);
        $winner = [$declaration->value, $rank, $source, $sourceValue, $implicit, $this->expansionProperties[$defaultsKey] ?? [$source]];
        if (null !== $baseUrl) {
            $winner[] = $baseUrl;
            $this->hasResourceBases = true;
        }

        return [$declaration->property, $winner, !$implicit && preg_match('/^border-(?:(?:top|right|bottom|left)-)?(?:width|style|color)$/D', $declaration->property), $userAgent && !$declaration->important];
    }

    /**
     * Elements that match the same rules from the same hints get the same winners: they are computed once and shared,
     * also with the next resolution when the rules bring the same declarations, so unchanged elements keep the same arrays.
     *
     * @param \WeakMap<\Dom\Element, list<int>>         $applied
     * @param list<array{?string, list<array>, string}> $applications
     * @param array<string, \WeakMap>                   $pseudoWinners
     */
    private function applyMatchedRules(\WeakMap $applied, array $applications, \WeakMap $winners, array &$pseudoWinners): void
    {
        $groups = [];
        foreach ($applied as $element => $list) {
            $own = [$winners[$element] ?? null, $this->explicitWinners[$winners][$element] ?? null, $this->userAgentWinners[$winners][$element] ?? null];
            $key = '';
            $declarations = [];
            foreach ($list as $application) {
                $key .= $applications[$application][2].',';
                $declarations[] = $applications[$application][1];
            }
            $shared = null;
            $grouped = false;
            foreach ($groups[$key] ?? [] as [$candidate, $results]) {
                if ($candidate === $own) {
                    $shared = $results;
                    $grouped = true;
                    break;
                }
            }
            foreach ($grouped ? [] : $this->sharedGroups[$key] ?? [] as [$candidate, $results, $previous]) {
                if ($candidate === $own && $previous === $declarations) {
                    $shared = $results;
                    break;
                }
            }
            if (null === $shared) {
                foreach ($list as $application) {
                    [$role, $prepared] = $applications[$application];
                    $target = null === $role ? $winners : ($pseudoWinners[$role] ??= new \WeakMap());
                    foreach ($prepared as $declaration) {
                        $this->applyWinner($target, $element, $declaration);
                    }
                }
                $shared = [];
                foreach (['' => $winners, ...$pseudoWinners] as $role => $target) {
                    if (isset($target[$element])) {
                        $shared[$role] = [$target[$element], $this->explicitWinners[$target][$element] ?? null, $this->userAgentWinners[$target][$element] ?? null];
                    }
                }
            } else {
                foreach ($shared as $role => [$values, $explicit, $defaults]) {
                    $target = '' === $role ? $winners : ($pseudoWinners[$role] ??= new \WeakMap());
                    $target[$element] = $values;
                    if (null !== $explicit) {
                        $metadata = $this->explicitWinners[$target] ??= new \WeakMap();
                        $metadata[$element] = $explicit;
                    }
                    if (null !== $defaults) {
                        $metadata = $this->userAgentWinners[$target] ??= new \WeakMap();
                        $metadata[$element] = $defaults;
                    }
                }
            }
            // Elements with their own hints rarely share them, so few of them are kept to compare with, and always those without
            if (!$grouped && (\count($groups[$key] ?? []) < 8 || [null, null, null] === $own)) {
                $groups[$key][] = [$own, $shared, $declarations];
            }
        }
        $this->sharedGroups = $groups;
    }

    private function applyWinner(\WeakMap $winners, \Dom\Element $element, array $prepared): void
    {
        [$property, $winner, $explicitBorder, $default] = $prepared;
        $rank = $winner[1];
        $winners[$element] ??= [];
        $values = &$winners[$element];
        if ($explicitBorder) {
            $explicitMap = $this->explicitWinners[$winners] ??= new \WeakMap();
            $explicitMap[$element] ??= [];
            $explicit = &$explicitMap[$element];
            if (!isset($explicit[$property]) || $rank >= $explicit[$property][1]) {
                $explicit[$property] = $winner;
            }
        }
        if ($default) {
            $targetDefaults = $this->userAgentWinners[$winners] ??= new \WeakMap();
            $targetDefaults[$element] ??= [];
            $defaults = &$targetDefaults[$element];
            if (!isset($defaults[$property]) || $rank >= $defaults[$property][1]) {
                $defaults[$property] = $winner;
            }
        }
        if (!isset($values[$property]) || $rank >= $values[$property][1]) {
            $values[$property] = $winner;
        }
    }

    private static function computedFontWeight(string $weight, float $parent): string
    {
        $weight = strtolower(trim($weight));
        if (\in_array($weight, ['inherit', 'unset'], true)) {
            return (string) $parent;
        }

        return (string) (\in_array($weight, ['bolder', 'lighter'], true) ? DeclarationExpander::relativeFontWeight($weight, $parent) : DeclarationExpander::fontWeight($weight));
    }

    /**
     * @param array<string, string> $values
     *
     * @return array<string, string>
     */
    private static function computedWritingMode(array $values): array
    {
        if (isset($values['writing-mode']) && 'tb-rl' === strtolower(trim($values['writing-mode']))) {
            $values['writing-mode'] = 'vertical-rl';
        }

        return $values;
    }

    /**
     * @param array<string, string> $values
     *
     * @return array<string, string>
     */
    private static function computedOverflow(array $values): array
    {
        if (!isset($values['overflow-x']) && !isset($values['overflow-y'])) {
            return $values;
        }
        $x = strtolower(trim($values['overflow-x'] ?? 'visible'));
        $y = strtolower(trim($values['overflow-y'] ?? 'visible'));
        $coupled = !\in_array($x, ['visible', 'clip'], true) || !\in_array($y, ['visible', 'clip'], true);
        foreach (['overflow-x' => $x, 'overflow-y' => $y] as $property => $value) {
            if ($coupled || isset($values[$property])) {
                $values[$property] = $coupled ? match ($value) {
                    'visible' => 'auto',
                    default => $value,
                } : $value;
            }
        }

        return $values;
    }

    private static function computedTextJustify(array $values): array
    {
        // A legacy alias, computed like browsers do
        if (isset($values['text-justify']) && 'distribute' === strtolower(trim($values['text-justify']))) {
            $values['text-justify'] = 'inter-character';
        }

        return $values;
    }

    private static function computedDisplay(array $values, ?\Dom\Element $element = null): array
    {
        $display = strtolower(trim($values['display'] ?? ''));
        if ($display !== ($values['display'] ?? '')) {
            $values['display'] = $display;
        }
        if ('contents' === $display && null !== $element && 'http://www.w3.org/1999/xhtml' === $element->namespaceURI && \in_array($element->localName, ['br', 'wbr', 'meter', 'progress', 'canvas', 'embed', 'object', 'audio', 'iframe', 'img', 'video', 'input', 'textarea', 'select'], true)) {
            $values['display'] = 'none';
        }

        return $values;
    }

    private static function computedOpacity(array $values, bool $clamp = false): array
    {
        if (!isset($values['opacity'])) {
            return $values;
        }
        $number = DeclarationExpander::opacity($values['opacity']);
        if (null === $number) {
            unset($values['opacity']);
        } elseif ($clamp && (is_nan($number) || $number < 0 || $number > 1)) {
            $values['opacity'] = is_nan($number) || $number < 0 ? '0' : '1';
        } elseif (is_finite($number) && !is_numeric($values['opacity'])) {
            $values['opacity'] = \sprintf('%.17H', $number);
        }

        return $values;
    }

    /**
     * @param array<string, string> $values
     *
     * @return array<string, string>
     */
    private static function computedFlexFactors(array $values): array
    {
        foreach (['flex-grow', 'flex-shrink'] as $property) {
            if (isset($values[$property]) && is_numeric($values[$property]) && (float) $values[$property] > 3.4028234663852886E38) {
                $values[$property] = '3.4028234663852886e38';
            }
        }

        return $values;
    }

    private function prepareDropShadow(array &$values): bool
    {
        if (!isset($values['filter']) || false === stripos($values['filter'], 'drop-shadow(')) {
            return false;
        }
        if (\strlen($values['filter']) > 65536 || \count(ValueTokenizer::split($values['filter'])) > 128) {
            unset($values['filter']);

            return false;
        }

        return true;
    }

    private function filterValues(array $values, array $fontStyle, array $root, string $scheme, float $width, float $height): array
    {
        if (\strlen($values['filter']) > 65536 || \count($parts = ValueTokenizer::split($values['filter'])) > 128) {
            unset($values['filter']);

            return $values;
        }
        foreach ($parts as &$part) {
            if (!preg_match('/^drop-shadow\(\s*(.*?)\s*\)$/is', $part, $match)) {
                continue;
            }
            $computed = $this->shadowValues(['text-shadow' => $match[1]], $fontStyle, $root, $scheme, $width, $height);
            if (!isset($computed['text-shadow']) || 'none' === $computed['text-shadow'] || 1 !== \count(Selector::splitTopLevel($computed['text-shadow']))) {
                unset($values['filter']);

                return $values;
            }
            $part = 'drop-shadow('.$computed['text-shadow'].')';
        }
        unset($part);
        $values['filter'] = implode(' ', $parts);

        return $values;
    }

    private function userAgentRule(CssRule $rule): CssRule
    {
        $rule = new CssRule($rule->selector, $rule->declarations, $rule->media, $rule->order, $rule->layer, true, $rule->containers, $rule->scoped, $rule->starting, $rule->context);
        if (null === $this->userAgentStylesheet && \in_array($rule->selector->source, ['a[href]', 'area[href]', 'dl', 'dt', 'dd'], true)) {
            $this->htmlNamespaceRules ??= new \WeakMap();
            $this->htmlNamespaceRules[$rule] = true;
        }

        return $rule;
    }

    private function inheritedLength(?\Dom\Element $owner, string $property, string $value, array $origin, float $width, float $height, ?\SplObjectStorage &$inheritedLengths): string
    {
        if (null === $owner || !preg_match('/^(?:(?:scroll-)?(?:margin|padding)-(?:top|right|bottom|left)|width|text-indent)$/D', $property) || \strlen($value) > 65536) {
            return $value;
        }
        $pattern = '/(?<![\\w.%-])([+\\-]?(?:\\d+\\.?\\d*|\\.\\d+)(?:e[+\\-]?\\d+)?)(em|ch|ex|lh)(?![\\w-])/i';
        $at = ValueTokenizer::findOutsideStrings($value, $pattern);
        if (null === $at) {
            return $value;
        }
        $vertical = str_ends_with($property, '-top') || str_ends_with($property, '-bottom') || 'text-indent' === $property && str_starts_with($origin['writing-mode'] ?? '', 'vertical');
        $font = $this->queryFont($origin);
        $facts = [];
        $bytes = \strlen($value);
        $offset = $tokens = 0;
        $basis = null;
        while (null !== $at) {
            if (++$tokens > 2048 || !preg_match($pattern, $value, $match, 0, $at)) {
                return $value;
            }
            $number = (float) $match[1];
            $unit = strtolower($match[2]);
            if ('ex' === $unit) {
                $resolved = $number * $font->size / 2;
                $amount = $this->layoutMetrics?->resolveUnit($number, $unit, $vertical, $resolved) ?? $resolved;
            } else {
                $amount = $this->mediaLength($match[0], $width, $height, $font, $font, $vertical, null, false, false);
            }
            if (null === $amount || !is_finite($amount)) {
                return $value;
            }
            $zero = null;
            if (null === $this->layoutMetrics) {
                $replacement = \sprintf('%.17H', 0.0 === $amount ? 0.0 : $amount).'px';
            } elseif (0.0 === $amount && 0.0 === ($zero = $this->layoutMetrics->resolveUnit(0.0, 'px', $vertical, 0.0))) {
                $replacement = '0px';
            } else {
                $basis ??= $this->layoutMetrics->resolveUnit(1.0, 'px', $vertical, 1.0);
                if (!is_finite($basis) || $basis <= 0.0 || !is_finite($factor = $amount / $basis) || $factor * $basis !== $amount) {
                    return $value;
                }
                $replacement = 'calc('.\sprintf('%.17H', 0.0 === $factor ? 0.0 : $factor).' * 1px)';
            }
            $length = \strlen($match[0]);
            $bytes += \strlen($replacement) - $length;
            $facts[] = [$at, $length, $replacement, pack('d', $amount), null !== $basis ? pack('d', $basis) : null, null !== $zero ? pack('d', $zero) : null];
            $offset = $at + $length;
            $at = ValueTokenizer::findOutsideStrings($value, $pattern, $offset, $offset);
        }
        if ($bytes > 65536) {
            return $value;
        }
        $records = null !== $inheritedLengths ? ($inheritedLengths[$owner] ?? []) : [];
        $record = $records[$property] ?? null;
        if (null !== $record && $record[0] === $value && $record[1] === $facts) {
            return $record[2];
        }
        $parts = [];
        $offset = 0;
        foreach ($facts as [$at, $length, $replacement]) {
            $parts[] = substr($value, $offset, $at - $offset);
            $parts[] = $replacement;
            $offset = $at + $length;
        }
        $parts[] = substr($value, $offset);
        $resolved = implode('', $parts);
        if (null === DeclarationExpander::resolvedValue($property, $property, $resolved, null, $this->allowUnitlessLengths)) {
            return $value;
        }
        $inheritedLengths ??= new \SplObjectStorage();
        $records[$property] = [$value, $facts, $resolved];
        $inheritedLengths[$owner] = $records;

        return $resolved;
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
        $userAgent = array_map(static fn (array $winner) => $winner[0], $this->userAgentWinners[$winners][$element] ?? []);
        $value = CssWideKeywords::resolve($value, 'writing-mode', !$rank[0] ? (bool) $rank[1] : !(bool) $rank[1], $userAgent, self::INHERITED);

        return match ($value) {
            'initial' => 'horizontal-tb',
            'inherit', 'unset', 'revert', 'revert-layer' => $inherited['writing-mode'] ?? null,
            default => $value,
        };
    }

    /**
     * A user agent style sheet without imports parses to the same immutable rules for every document, so the process keeps the last ones used.
     *
     * @return array{list<CssRule>, array, array, array, array, array}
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
        $rules = $parser->parse($stylesheet);
        $parsed = [$rules, $parser->takeRegisteredProperties(), $parser->takeKeyframes(), $parser->takeFunctions(), $parser->takeCounterStyles(), $parser->takePositionTries()];
        if (false === stripos($stylesheet, '@import')) {
            if (\count(self::$userAgentStylesheets) >= 8) {
                array_shift(self::$userAgentStylesheets);
            }
            self::$userAgentStylesheets[$key] = $parsed;
        }

        return $parsed;
    }
}
