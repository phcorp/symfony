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

/**
 * @internal
 */
final class ElementValueResolver
{
    private array $functions = [];
    private int $siblingReads = 0;
    private int $attributeReads = 0;

    public function __construct(
        private readonly QueryEvaluator $queries,
        private readonly array $mediaFeatures,
        private readonly \Closure $isColor,
        private readonly bool $allowUnitlessLengths,
        private readonly ?\Closure $valueResolver,
    ) {
    }

    public function setFunctions(array $functions): void
    {
        $this->functions = $functions;
    }

    public function getSiblingReads(): int
    {
        return $this->siblingReads;
    }

    public function getAttributeReads(): int
    {
        return $this->attributeReads;
    }

    public function resolveRegisteredValues(array $values, array $registered, array $inherited): array
    {
        $resolvedValues = CustomProperties::resolve($values);
        $invalidRegistered = [];
        foreach ($registered as $property => [$inherits, $initial, $syntax]) {
            if (isset($values[$property]) && !PropertySyntax::matches($syntax, $resolvedValues[$property] ?? '', $this->isColor)) {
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

    public function resolveElementValues(array $scope, float $width, float $height, \Dom\Element $element, ?\Dom\Element $parent, array $attributes, \SplObjectStorage $siblingPositions): array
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

    public function resolveElementValue(string $resolved, array $scope, float $width, float $height, \Dom\Element $element, ?\Dom\Element $parent, array $attributes, \SplObjectStorage $siblingPositions): string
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

    public function resolveValue(string $value, array $scope, float $width, float $height): string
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
                        'media' => $this->queries->matchesMedia([MediaQuery::parse(str_starts_with($argument, '(') ? $argument : '('.$argument.')')], $width, $height),
                        'supports' => new CssParser(null, null, false, $this->allowUnitlessLengths)->supports(preg_match('/^(?:--[\\w-]+|[a-z-]+)\\s*:/i', $argument) ? '('.$argument.')' : $argument),
                        'style' => ContainerQuery::parse('style('.$argument.')')->matchesStyle($scope),
                        default => false,
                    };
                } catch (InvalidArgumentException) {
                    return false;
                }
            };
        };
        $evaluator = new FunctionEvaluator($this->functions, $substitute, fn (string $type, string $value): bool => PropertySyntax::matches($type, $value, $this->isColor), $conditions);

        return Conditional::resolve($evaluator->resolve($substitute($value, $scope), $scope), $conditions($scope));
    }
}
