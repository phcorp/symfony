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
    public function collect(\Dom\Document $document, float $width, float $height, ParsedStylesheet $parsedStylesheet, array $rules, ?\WeakMap $htmlNamespaceRules, array $states, bool $hasScrollControls, ?\SplObjectStorage $containerMap = null, ?\SplObjectStorage $identities = null, ?\SplObjectStorage $styleParents = null): PreparedCascade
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
        $this->applyDocumentHints($document, $originals, $elementStates, $winners);
        $requirements = $this->requirements;
        $documentNames = SelectorRequirements::names($mirror);
        // Each element gets the declarations of its rules in rule order, after its presentational hints
        /** @var \WeakMap<\Dom\Element, list<int>> $applied */
        $applied = new \WeakMap();
        $applications = [];
        $emptyTextNormalized = false;
        foreach ($rules as $order => $rule) {
            if (!$this->queries->matchesMedia($rule->media, $width, $height)) {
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
                    self::removeEmptyTexts($mirrors);
                    $emptyTextNormalized = true;
                }
                try {
                    $elements = iterator_to_array(Selector::queryAll($mirror, $nativeSelector), false);
                } catch (\DOMException) {
                    continue;
                }
                if (isset($htmlNamespaceRules[$rule])) {
                    $elements = array_filter($elements, static fn (\Dom\Element $element): bool => Namespaces::HTML === $element->namespaceURI);
                }
                if ($rule->containers) {
                    $elements = array_filter($elements, fn (\Dom\Element $element): bool => $this->queries->matchesContainers($owners[$element], $rule->containers, $containerMap, $width, $height));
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
        }
        $this->applyMatchedRules($applied, $applications, $winners, $pseudoWinners);
        $this->applyUserAgentStyles($states, $winners, $pseudoWinners);
        $startingWinners = $startingRules ? $this->startingWinners($winners, $startingRules, $owners) : null;
        $normalWinners = $winners;
        $styleElements = null === $styleParents ? $originals : self::withDetachedTargets($originals, $styleParents, $document);
        foreach ($styleElements as $element) {
            foreach (($elementStates[$element]['inline-declarations'] ?? DeclarationParser::parse($element->getAttribute('style') ?? '')) as $declarationIndex => $declaration) {
                $this->apply($normalWinners, $element, $declaration, \PHP_INT_MAX, \PHP_INT_MAX, CssRule::UNLAYERED, null, false, $declarationIndex);
                if (isset($startingElements[$element])) {
                    $this->apply($startingWinners, $element, $declaration, \PHP_INT_MAX, \PHP_INT_MAX, CssRule::UNLAYERED, null, false, $declarationIndex);
                }
            }
        }

        return new PreparedCascade($document, $width, $height, $parsedStylesheet, $styleElements, $elementStates, $normalWinners, $startingWinners, $startingElements, $matchedRules, $pseudoWinners, $this->userAgentWinners, $this->explicitWinners, $identities, $styleParents);
    }

    /** The color-scheme of a <meta>, then the presentational hints of SVG attributes and HTML attributes. */
    private function applyDocumentHints(\Dom\Document $document, array $originals, \WeakMap $elementStates, \WeakMap $winners): void
    {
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
            $hints = PresentationalHints::declarations($element->localName, $attributes).';'.(($elementStates[$element] ?? [])['presentation-style'] ?? '');
            foreach (DeclarationParser::parse($hints) as $index => $declaration) {
                $this->apply($winners, $element, $declaration, 0, -1, CssRule::UNLAYERED, null, false, $index);
            }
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
}
