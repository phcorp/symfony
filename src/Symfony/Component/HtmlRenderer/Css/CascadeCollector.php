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

use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Html\Namespaces;
use Symfony\Component\HtmlRenderer\Html\PresentationalHints;
use Symfony\Component\HtmlRenderer\Layout\ContainerMap;
use Symfony\Component\HtmlRenderer\Vector\SvgStyle;

/**
 * @internal
 */
final class CascadeCollector
{
    private \SplObjectStorage $userAgentWinners;
    private \SplObjectStorage $explicitWinners;
    private array $expansionDefaults = [];
    private array $expansions = [];
    private array $expansionProperties = [];
    private bool $resourceBases = false;
    /** @var \WeakMap<CssRule, array<string, list<array>>> The prepared declarations of rules, by selector and role */
    private \WeakMap $preparedRules;
    /** @var array<string, list<array{array, array<string, array{array, ?array, ?array}>, list<list<array>>}>> The winners the last resolution shared, by matched rules */
    private array $sharedGroups = [];
    // The tags, classes and ids each selector needs only depend on its text, so they are kept from frame to frame
    private SelectorRequirements $requirements;
    /** @var array<string, bool> Whether a native selector matches an element from it and its ancestors alone, by selector */
    private array $localSelectors = [];
    /**
     * What the last resolution matched and applied to each element before user-agent and inline styles, with the inputs
     * of that element and its ancestors that matching reads and the rules reading other elements that it matched, for the
     * next resolution in the same scope.
     *
     * @var array{scope: array, keys: \WeakMap<\Dom\Element, string>, signatures: \WeakMap<\Dom\Element, string>, results: \WeakMap<\Dom\Element, array{array<string, array{array, ?array, ?array}>, ?array}>, roles: list<string>, resourceBases: bool}|null
     */
    private ?array $previous = null;

    public function __construct(
        private readonly QueryEvaluator $queries,
        private readonly ElementStateProjector $stateProjector,
        private readonly \Closure $isColor,
        private readonly bool $allowUnitlessLengths = false,
        private readonly bool $variableColors = false,
    ) {
        $this->preparedRules = new \WeakMap();
        $this->requirements = new SelectorRequirements();
        $this->userAgentWinners = new \SplObjectStorage();
        $this->explicitWinners = new \SplObjectStorage();
    }

    /**
     * @param \WeakMap<CssRule, bool>|null     $htmlNamespaceRules
     * @param list<array{\Dom\Element, array}> $states
     */
    public function collect(\Dom\Document $document, float $width, float $height, ParsedStylesheet $parsedStylesheet, array $rules, ?\WeakMap $htmlNamespaceRules, array $states, bool $hasScrollControls, ?ContainerMap $containerMap = null, ?\SplObjectStorage $identities = null, ?\SplObjectStorage $styleParents = null): PreparedCascade
    {
        $this->startResolution();
        $winners = new \WeakMap();
        $pseudoWinners = [];
        $matchedRules = new \WeakMap();
        $startingRules = [];
        $startingElements = new \WeakMap();
        $mirror = clone $document;
        $mixedNamespaces = $document instanceof \Dom\HTMLDocument && $document->getElementsByTagNameNS('http://www.w3.org/2000/svg', '*')->length > 0;
        $originals = iterator_to_array($document->querySelectorAll('*'));
        $mirrors = iterator_to_array($mirror->querySelectorAll('*'));
        [$elementStates, $owners] = $this->stateProjector->project($states, $document, $originals, $mirrors, $mixedNamespaces, $identities, $containerMap, $hasScrollControls);
        [$matching, $active] = $this->matchingRules($document, $mirror, $rules, $width, $height, $mixedNamespaces);
        // Rules that read an element and its ancestors alone match it again only when those changed. The others, which
        // read siblings, descendants, positions or the layout of containers, are queried on the whole document, which costs
        // little next to the rest of the cascade, and an element whose matches among them changed is styled again too
        $scope = $this->incrementalScope($document, $width, $height, $rules, $htmlNamespaceRules, $matching, $active, $mixedNamespaces, $identities, $styleParents);
        $keys = null === $scope ? null : self::elementKeys($originals, $mirrors, $elementStates);
        $emptyTextNormalized = false;
        /** @var array<int, list<\Dom\Element>> $queried */
        $queried = [];
        /** @var \WeakMap<\Dom\Element, string> $signatures */
        $signatures = new \WeakMap();
        if (null !== $keys) {
            foreach ($matching as $entry => [$order, $rule, , $role, $nativeSelector]) {
                if ($rule->containers || !($this->localSelectors[$nativeSelector] ??= self::readsAncestorsOnly($nativeSelector))) {
                    $queried[$entry] = self::query($mirror, $mirrors, $nativeSelector, $emptyTextNormalized) ?? [];
                    if ($rule->containers) {
                        $queried[$entry] = array_values(array_filter($queried[$entry], fn (\Dom\Element $element): bool => $this->queries->matchesContainers($owners[$element], $rule->containers, $containerMap, $width, $height, null !== $rule->selector->pseudoElement)));
                    }
                    foreach ($queried[$entry] as $element) {
                        $owner = $owners[$element];
                        $signatures[$owner] = ($signatures[$owner] ?? '').$order.'/'.$role.',';
                    }
                }
            }
        }
        $changed = null === $keys ? null : $this->changedElements($scope, $originals, $keys, $signatures);
        $changedMirrors = new \WeakMap();
        if (null !== $changed) {
            foreach ($this->previous['roles'] as $role) {
                $pseudoWinners[$role] = new \WeakMap();
            }
            foreach ($changed as $index => $element) {
                $changedMirrors[$mirrors[$index]] = true;
            }
        }
        $this->applyDocumentHints($document, null === $changed ? $originals : $changed, $elementStates, $winners);
        // Each element gets the declarations of its rules in rule order, after its presentational hints
        /** @var \WeakMap<\Dom\Element, list<int>> $applied */
        $applied = new \WeakMap();
        $applications = [];
        /** @var array<string, \WeakMap<\Dom\Element, true>> $buttons The elements of each scroll button that rules which may give it content match */
        $buttons = [];
        foreach ($matching as $entry => [$order, $rule, $selector, $role, $nativeSelector]) {
            $button = null !== $role && str_starts_with($role, 'scroll-button(');
            $styling = $button && self::stylesScrollButtons($rule);
            // A rule of a logical button may give content to the button of its direction
            $buttonRole = $button ? substr($role, 0, strcspn($role, ' )')).')' : null;
            // The style of the scroll buttons of every element applies only to those that other rules match, which come first
            if ($styling && !isset($buttons[$role])) {
                continue;
            }
            if (isset($queried[$entry])) {
                $elements = null === $changed ? $queried[$entry] : array_filter($queried[$entry], static fn (\Dom\Element $element): bool => isset($changedMirrors[$element]));
            } elseif (null !== $changed) {
                $elements = [];
                try {
                    foreach ($changed as $index => $element) {
                        if (Selector::matches($mirrors[$index], $nativeSelector)) {
                            $elements[] = $mirrors[$index];
                        }
                    }
                } catch (\DOMException) {
                    continue;
                }
            } elseif (null === $elements = self::query($mirror, $mirrors, $nativeSelector, $emptyTextNormalized)) {
                continue;
            }
            if (isset($htmlNamespaceRules[$rule])) {
                $elements = array_filter($elements, static fn (\Dom\Element $element): bool => Namespaces::HTML === $element->namespaceURI);
            }
            if ($rule->containers && !isset($queried[$entry])) {
                $elements = array_filter($elements, fn (\Dom\Element $element): bool => $this->queries->matchesContainers($owners[$element], $rule->containers, $containerMap, $width, $height, null !== $rule->selector->pseudoElement));
            }
            if ($button) {
                if ($styling) {
                    $elements = array_filter($elements, static fn (\Dom\Element $element): bool => isset($buttons[$role][$element]));
                } else {
                    $buttons[$buttonRole] ??= new \WeakMap();
                    foreach ($elements as $element) {
                        $buttons[$buttonRole][$element] = true;
                    }
                }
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
            $prepared = $this->preparedDeclarations($rule, $selector, $role);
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
        $this->applyMatchedRules($applied, $applications, $winners, $pseudoWinners, null !== $changed);
        if (null === $keys) {
            $this->previous = null;
        } else {
            $this->keepResults($scope, $originals, $keys, $signatures, $changed, $winners, $pseudoWinners, $matchedRules);
        }
        $this->applyUserAgentStyles($states, $winners, $pseudoWinners);
        $startingWinners = $startingRules ? $this->startingWinners($winners, $startingRules, $owners) : null;
        $normalWinners = $winners;
        $styleElements = null === $styleParents ? $originals : self::withDetachedTargets($originals, $styleParents, $document);
        $this->applyInlineStyles($styleElements, $elementStates, $normalWinners, $startingWinners, $startingElements);

        // Kept results bring their pseudo-elements first: by name, the order does not depend on which elements changed
        ksort($pseudoWinners, \SORT_STRING);

        return new PreparedCascade($document, $width, $height, $parsedStylesheet, $styleElements, $elementStates, $normalWinners, $startingWinners, $startingElements, $matchedRules, $pseudoWinners, $this->userAgentWinners, $this->explicitWinners, $identities, $styleParents);
    }

    /** Forgets the winners and the expansions of the last resolution. */
    private function startResolution(): void
    {
        $this->userAgentWinners = new \SplObjectStorage();
        $this->explicitWinners = new \SplObjectStorage();
        $this->expansionDefaults = [];
        $this->resourceBases = false;
        // Whether a value is a color can change with the host colors, and prepared declarations depend on it
        if ($this->variableColors) {
            $this->preparedRules = new \WeakMap();
        }
        $this->expansions = [];
        $this->expansionProperties = [];
    }

    /**
     * The rules that apply at this size, with the order of each and the active ones among them: each pseudo-element role
     * of a rule gets its own selector, and a rule left out because no element has a name it needs matches none either.
     *
     * @param array<int, CssRule> $rules
     *
     * @return array{list<array{int, CssRule, Selector, ?string, string}>, list<int>}
     */
    private function matchingRules(\Dom\Document $document, \Dom\Document $mirror, array $rules, float $width, float $height, bool $mixedNamespaces): array
    {
        $requirements = $this->requirements;
        $documentNames = SelectorRequirements::names($mirror);
        $matching = [];
        $buttons = [];
        $active = [];
        foreach ($rules as $order => $rule) {
            if (!$this->queries->matchesMedia($rule->media, $width, $height)) {
                continue;
            }
            $active[] = $order;
            $documentSelector = $rule->selector->forDocument();
            $selectors = null !== $documentSelector->pseudoElement && \in_array($documentSelector->pseudoElement, Selector::UNRESOLVED_SCROLL_BUTTONS, true) ? \array_map($documentSelector->forScrollButton(...), ['up', 'down', 'left', 'right']) : [$documentSelector];
            foreach ($selectors as $selector) {
                $role = $selector->pseudoElement;
                $nativeSelector = !$document instanceof \Dom\HTMLDocument ? $selector->forSvg() : ($mixedNamespaces ? $selector->forMixedDocument() : $selector->forHtml());
                if (!$requirements->mayMatch($nativeSelector, $documentNames)) {
                    continue;
                }
                // The style of the scroll buttons of every element comes last, to apply only to those that other rules match
                if (null !== $role && str_starts_with($role, 'scroll-button(') && self::stylesScrollButtons($rule)) {
                    $buttons[] = [$order, $rule, $selector, $role, $nativeSelector];
                } else {
                    $matching[] = [$order, $rule, $selector, $role, $nativeSelector];
                }
            }
        }

        return [[...$matching, ...$buttons], $active];
    }

    /**
     * Whether a rule only styles the scroll buttons that other rules generate: a user agent rule that gives them no content,
     * which only the elements that other rules give buttons take.
     */
    private static function stylesScrollButtons(CssRule $rule): bool
    {
        if (!$rule->userAgent) {
            return false;
        }
        foreach ($rule->declarations as $declaration) {
            if ('content' === $declaration->property) {
                return false;
            }
        }

        return true;
    }

    /**
     * The elements whose inputs, or matches among the rules queried on the whole document, changed since the last
     * resolution in the same scope, by index; null to match the whole document.
     *
     * @param list<\Dom\Element>             $originals
     * @param \WeakMap<\Dom\Element, string> $keys
     * @param \WeakMap<\Dom\Element, string> $signatures
     *
     * @return array<int, \Dom\Element>|null
     */
    private function changedElements(array $scope, array $originals, \WeakMap $keys, \WeakMap $signatures): ?array
    {
        if (null === $this->previous || $scope !== $this->previous['scope']) {
            return null;
        }
        $changed = [];
        foreach ($originals as $index => $element) {
            if (($this->previous['keys'][$element] ?? null) !== $keys[$element] || ($this->previous['signatures'][$element] ?? '') !== ($signatures[$element] ?? '')) {
                $changed[$index] = $element;
            }
        }

        // Each changed element is matched against every rule: past a few, matching the document at once is cheaper
        return \count($changed) > max(16, \count($originals) >> 4) ? null : $changed;
    }

    /**
     * Inline style declarations come last, in the normal style and in the starting style of the elements that have one.
     *
     * @param list<\Dom\Element> $styleElements
     */
    private function applyInlineStyles(array $styleElements, \WeakMap $elementStates, \WeakMap $normalWinners, ?\WeakMap $startingWinners, \WeakMap $startingElements): void
    {
        foreach ($styleElements as $element) {
            foreach (($elementStates[$element]['inline-declarations'] ?? DeclarationParser::parse($element->getAttribute('style') ?? '')) as $declarationIndex => $declaration) {
                $this->apply($normalWinners, $element, $declaration, \PHP_INT_MAX, \PHP_INT_MAX, CssRule::UNLAYERED, null, false, $declarationIndex);
                if (isset($startingElements[$element])) {
                    $this->apply($startingWinners, $element, $declaration, \PHP_INT_MAX, \PHP_INT_MAX, CssRule::UNLAYERED, null, false, $declarationIndex);
                }
            }
        }
    }

    /** The color-scheme of a <meta>, then the presentational hints of SVG attributes and HTML attributes, for the given elements. */
    private function applyDocumentHints(\Dom\Document $document, array $originals, \WeakMap $elementStates, \WeakMap $winners): void
    {
        if (null !== ($colorScheme = self::metaColorScheme($document)) && \in_array($document->documentElement, $originals, true)) {
            $this->apply($winners, $document->documentElement, new Declaration('color-scheme', $colorScheme), 0, -2);
        }
        foreach ($originals as $element) {
            $attributes = [];
            foreach ($element->attributes as $attribute) {
                $attributes[$attribute->name] = $attribute->value;
            }
            // Only SVG elements have presentation attributes: the others do not load SvgStyle
            if ('http://www.w3.org/2000/svg' === $element->namespaceURI) {
                foreach (SvgStyle::presentation($element) as $index => $declaration) {
                    $this->apply($winners, $element, $declaration, 0, -1, CssRule::UNLAYERED, null, false, $index);
                }
            }
            $tableAttributes = [];
            if (\in_array($element->localName, ['td', 'th'], true) && Namespaces::HTML === $element->namespaceURI && null !== $table = $element->parentElement?->closest('table')) {
                foreach ($table->attributes as $attribute) {
                    $tableAttributes[$attribute->name] = $attribute->value;
                }
            }
            $hints = PresentationalHints::declarations($element->localName, $attributes, $tableAttributes).';'.(($elementStates[$element] ?? [])['presentation-style'] ?? '');
            foreach (DeclarationParser::parse($hints) as $index => $declaration) {
                $this->apply($winners, $element, $declaration, 0, -1, CssRule::UNLAYERED, null, false, $index);
            }
        }
    }

    private static function metaColorScheme(\Dom\Document $document): ?string
    {
        foreach ($document->querySelectorAll('meta[name]') as $meta) {
            if ('color-scheme' === strtolower($meta->getAttribute('name')) && ColorScheme::valid($content = $meta->getAttribute('content') ?? '')) {
                return trim($content);
            }
        }

        return null;
    }

    /**
     * What the results of the last resolution were computed for, when they can be kept for the elements that did not
     * change.
     *
     * @param \WeakMap<CssRule, bool>|null                         $htmlNamespaceRules
     * @param list<array{int, CssRule, Selector, ?string, string}> $matching
     * @param list<int>                                            $active
     */
    private function incrementalScope(\Dom\Document $document, float $width, float $height, array $rules, ?\WeakMap $htmlNamespaceRules, array $matching, array $active, bool $mixedNamespaces, ?\SplObjectStorage $identities, ?\SplObjectStorage $styleParents): ?array
    {
        if (!$document instanceof \Dom\HTMLDocument || $mixedNamespaces || null !== $identities || null !== $styleParents || $this->variableColors) {
            return null;
        }
        foreach ($matching as [, $rule, , , $nativeSelector]) {
            if ($rule->starting) {
                return null;
            }
        }

        return [\WeakReference::create($document), $width, $height, $rules, $htmlNamespaceRules, $active, self::metaColorScheme($document)];
    }

    /**
     * Whether a native selector matches an element from the attributes of the element and of its ancestors alone: projected
     * states are attributes, but combinators toward siblings, :has() and positions among siblings read other elements.
     */
    private static function readsAncestorsOnly(string $nativeSelector): bool
    {
        $selector = preg_replace(['/"(?:[^"\\\\]|\\\\.)*+"|\'(?:[^\'\\\\]|\\\\.)*+\'/s', '/\[[^\]]*+\]/'], '', $nativeSelector);

        return null !== $selector && !preg_match('/[+~\\\\]|:(?:has|nth-|first-child|last-child|only-child|first-of-type|last-of-type|only-of-type|empty|scope)/i', $selector);
    }

    /**
     * The inputs of matching and of presentational hints of each element, with those of its ancestors.
     *
     * @param list<\Dom\Element> $originals
     * @param list<\Dom\Element> $mirrors
     *
     * @return \WeakMap<\Dom\Element, string>
     */
    private static function elementKeys(array $originals, array $mirrors, \WeakMap $elementStates): \WeakMap
    {
        /** @var \WeakMap<\Dom\Element, string> $keys */
        $keys = new \WeakMap();
        foreach ($mirrors as $index => $mirror) {
            $original = $originals[$index];
            $key = ($mirror->namespaceURI ?? '')."\0".$mirror->localName;
            foreach ([$mirror, $original] as $element) {
                $key .= "\1";
                foreach ($element->attributes as $attribute) {
                    $key .= \strlen($attribute->name).':'.$attribute->name.\strlen($attribute->value).':'.$attribute->value;
                }
            }
            $key .= "\1".($elementStates[$original]['presentation-style'] ?? '');
            $parent = $original->parentElement;
            $keys[$original] = hash('xxh128', (null === $parent ? '' : $keys[$parent] ?? '').$key);
        }

        return $keys;
    }

    /**
     * Gives the elements that did not change what they had from the last resolution, and keeps what the others have
     * for the next one.
     *
     * @param list<\Dom\Element>             $originals
     * @param \WeakMap<\Dom\Element, string> $keys
     * @param \WeakMap<\Dom\Element, string> $signatures
     * @param array<int, \Dom\Element>|null  $changed
     * @param array<string, \WeakMap>        $pseudoWinners
     */
    private function keepResults(array $scope, array $originals, \WeakMap $keys, \WeakMap $signatures, ?array $changed, \WeakMap $winners, array &$pseudoWinners, \WeakMap $matchedRules): void
    {
        if (null === $changed || null === $this->previous) {
            $results = new \WeakMap();
        } else {
            $results = $this->previous['results'];
            $this->resourceBases = $this->resourceBases || $this->previous['resourceBases'];
            foreach ($originals as $index => $element) {
                if (isset($changed[$index])) {
                    continue;
                }
                [$roles, $matched] = $results[$element];
                $this->restore($element, $roles, $winners, $pseudoWinners);
                if (null !== $matched) {
                    $matchedRules[$element] = $matched;
                }
            }
            $pseudoWinners = array_filter($pseudoWinners, static fn (\WeakMap $map): bool => 0 < \count($map));
        }
        foreach ($changed ?? $originals as $element) {
            $results[$element] = [$this->results($element, $winners, $pseudoWinners), $matchedRules[$element] ?? null];
        }
        $this->previous = ['scope' => $scope, 'keys' => $keys, 'signatures' => $signatures, 'results' => $results, 'roles' => array_keys($pseudoWinners), 'resourceBases' => $this->resourceBases];
    }

    /**
     * The winning declarations of an element and of its pseudo-elements, with their metadata.
     *
     * @param array<string, \WeakMap> $pseudoWinners
     *
     * @return array<string, array{array, ?array, ?array}>
     */
    private function results(\Dom\Element $element, \WeakMap $winners, array $pseudoWinners): array
    {
        $results = [];
        foreach (['' => $winners, ...$pseudoWinners] as $role => $target) {
            if (isset($target[$element])) {
                $results[$role] = [$target[$element], $this->explicitWinners[$target][$element] ?? null, $this->userAgentWinners[$target][$element] ?? null];
            }
        }

        return $results;
    }

    /**
     * Gives an element results from results() of an element with the same declarations.
     *
     * @param array<string, array{array, ?array, ?array}> $results
     * @param array<string, \WeakMap>                     $pseudoWinners
     */
    private function restore(\Dom\Element $element, array $results, \WeakMap $winners, array &$pseudoWinners): void
    {
        foreach ($results as $role => [$values, $explicit, $defaults]) {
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

    /**
     * The elements of the mirror that a native selector matches, or null when the engine rejects it.
     *
     * @param list<\Dom\Element> $mirrors
     *
     * @return list<\Dom\Element>|null
     */
    private static function query(\Dom\Document $mirror, array $mirrors, string $nativeSelector, bool &$emptyTextNormalized): ?array
    {
        // Native matching counts zero-length text children as content for :empty.
        if (!$emptyTextNormalized && false !== stripos($nativeSelector, ':empty') && null !== ValueTokenizer::findOutsideStrings($nativeSelector, '/:empty(?![\\w-])/i')) {
            self::removeEmptyTexts($mirrors);
            $emptyTextNormalized = true;
        }
        try {
            return iterator_to_array(Selector::queryAll($mirror, $nativeSelector), false);
        } catch (\DOMException) {
            return null;
        }
    }

    /** Native matching counts zero-length text children as content for :empty. */
    private static function removeEmptyTexts(array $mirrors): void
    {
        foreach ($mirrors as $candidate) {
            for ($child = $candidate->firstChild; null !== $child; $child = $next) {
                $next = $child->nextSibling;
                if ($child instanceof \Dom\Text && '' === $child->data) {
                    $candidate->removeChild($child);
                }
            }
        }
    }

    /**
     * The declarations of a rule are prepared once, so the next resolution shares them and what they give.
     */
    private function preparedDeclarations(CssRule $rule, Selector $selector, ?string $role): array
    {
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
            $this->resourceBases = true;
        }

        return $prepared;
    }

    /** Declarations that sessions apply as user-agent styles, after the rules of their origin. */
    private function applyUserAgentStyles(array $states, \WeakMap $winners, array &$pseudoWinners): void
    {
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
    }

    /** The winners before @starting-style rules applied, for the first style of the elements they match. */
    private function startingWinners(\WeakMap $winners, array $startingRules, \WeakMap $owners): \WeakMap
    {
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

        return $startingWinners;
    }

    private static function withDetachedTargets(array $originals, \SplObjectStorage $styleParents, \Dom\Document $document): array
    {
        $styleElements = $originals;
        foreach ($styleParents as $element) {
            $parent = $styleParents[$element];
            if ($element->ownerDocument !== $document || $element->isConnected || !$parent instanceof \Dom\Element || $parent->ownerDocument !== $document) {
                throw new InvalidArgumentException('Detached style targets and their parents must belong to the rendered document.');
            }
            $styleElements[] = $element;
        }

        return $styleElements;
    }

    public function hasResourceBases(): bool
    {
        return $this->resourceBases;
    }

    public function release(): void
    {
        $this->previous = null;
        $this->userAgentWinners = new \SplObjectStorage();
        $this->explicitWinners = new \SplObjectStorage();
        $this->expansionDefaults = [];
        $this->expansions = [];
        $this->expansionProperties = [];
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
            $this->expansions[$key] = DeclarationExpander::expand($declaration, $this->isColor, $this->allowUnitlessLengths, $allowUnitlessNumbers);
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

    private function declarationWinner(Declaration $declaration, int $specificity, int $order, string $layer, string $source, bool $userAgent, int $declarationIndex, bool $scoped, int $context, ?string $sourceValue, ?string $baseUrl): array
    {
        $rank = CascadePriority::of($declaration, $specificity, $order, $layer, $userAgent, $declarationIndex, $scoped, $context);
        $sourceValue ??= $declaration->value;
        $defaultsKey = $source.'\0'.$sourceValue;
        $implicit = isset(($this->expansionDefaults[$defaultsKey] ??= DeclarationExpander::implicitDefaults($source, $sourceValue, $this->isColor))[$declaration->property]);
        $winner = [$declaration->value, $rank, $source, $sourceValue, $implicit, $this->expansionProperties[$defaultsKey] ?? [$source]];
        if (null !== $baseUrl) {
            $winner[] = $baseUrl;
            $this->resourceBases = true;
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
    private function applyMatchedRules(\WeakMap $applied, array $applications, \WeakMap $winners, array &$pseudoWinners, bool $partial): void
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
                $shared = $this->results($element, $winners, $pseudoWinners);
            } else {
                $this->restore($element, $shared, $winners, $pseudoWinners);
            }
            // Elements with their own hints rarely share them, so few of them are kept to compare with, and always those without
            if (!$grouped && (\count($groups[$key] ?? []) < 8 || [null, null, null] === $own)) {
                $groups[$key][] = [$own, $shared, $declarations];
            }
        }
        // A resolution of a few elements keeps the groups of the others for the next one
        $this->sharedGroups = $partial ? $groups + $this->sharedGroups : $groups;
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
}
