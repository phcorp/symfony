<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Animation;

use Symfony\Component\HtmlRenderer\Css\Selector;
use Symfony\Component\HtmlRenderer\Css\ValueTokenizer;

/**
 * The CSS transitions of an element: for each property, how long a change of its value takes.
 *
 * @internal
 */
final class Transition
{
    /**
     * @param array<string, string> $computed
     */
    public static function fromDeclarations(array $computed): ?self
    {
        $list = static fn (string $property): array => isset($computed[$property]) ? \array_map(static fn (string $v) => strtolower(trim($v)), Selector::splitTopLevel($computed[$property])) : [];
        // The shorthand, one transition per comma, then the longhands, repeated like CSS lists
        $transitions = [];
        foreach ($list('transition') as $layer) {
            $property = 'all';
            $times = [];
            $timing = ['ease', 0, 'end'];
            $discrete = false;
            foreach (ValueTokenizer::split($layer) as $part) {
                if (null !== $time = Animation::time($part)) {
                    $times[] = $time;
                } elseif (null !== $t = Animation::timing($part)) {
                    $timing = $t;
                } elseif ('allow-discrete' === $part) {
                    $discrete = true;
                } elseif ('normal' !== $part) {
                    $property = $part;
                }
            }
            $transitions[] = [$property, $times[0] ?? 0.0, $times[1] ?? 0.0, $timing, $discrete];
        }
        foreach (['transition-property' => 0, 'transition-duration' => 1, 'transition-delay' => 2, 'transition-timing-function' => 3, 'transition-behavior' => 4] as $longhand => $index) {
            $values = $list($longhand);
            if (!$values) {
                continue;
            }
            if (0 === $index) {
                $transitions = \array_map(static fn (string $property, int $i) => [$property, ...\array_slice($transitions[$i] ?? ['', 0.0, 0.0, ['ease', 0, 'end'], false], 1)], $values, array_keys($values));
                continue;
            }
            foreach ($transitions as $i => $transition) {
                $value = $values[$i % \count($values)];
                $transition[$index] = match ($index) {
                    3 => Animation::timing($value) ?? $transition[3],
                    4 => 'allow-discrete' === $value,
                    default => Animation::time($value) ?? $transition[$index],
                };
                $transitions[$i] = $transition;
            }
        }
        $properties = [];
        foreach (\array_slice($transitions, 0, 32) as [$property, $duration, $delay, $timing, $discrete]) {
            if ('none' === $property || '' === $property) {
                continue;
            }
            // A later item wins over an earlier one: all over every property, a shorthand over its longhands. A
            // property of no duration is not transitioned, though an earlier item names it.
            if ('all' === $property) {
                $properties = [];
            }
            foreach ([$property, ...self::longhands($property)] as $name) {
                unset($properties[$name]);
                $properties[$name] = $duration > 0 ? [min($duration, 3600.0), max(-3600.0, min(3600.0, $delay)), $timing, $discrete] : null;
            }
        }

        return array_filter($properties) ? new self($properties) : null;
    }

    /**
     * How a property is transitioned, null when it is not.
     *
     * @return array{float, float, array{0: string, 1: int, 2: 'start'|'end'|'none'|'both', 3?: list<float>, points?: list<array{float, float}>}, bool}|null
     */
    public function of(string $property): ?array
    {
        return \array_key_exists($property, $this->properties) ? $this->properties[$property] : $this->properties['all'] ?? null;
    }

    /**
     * @return list<string>
     */
    private static function longhands(string $shorthand): array
    {
        if (str_starts_with($shorthand, 'border-') && \in_array(substr($shorthand, 7), ['top', 'right', 'bottom', 'left'], true)) {
            return [$shorthand.'-width', $shorthand.'-style', $shorthand.'-color'];
        }

        return match ($shorthand) {
            'margin', 'padding' => [$shorthand.'-top', $shorthand.'-right', $shorthand.'-bottom', $shorthand.'-left'],
            'inset' => ['top', 'right', 'bottom', 'left'],
            'border-width', 'border-style', 'border-color' => \array_map(static fn (string $side): string => 'border-'.$side.substr($shorthand, 6), ['top', 'right', 'bottom', 'left']),
            'border' => array_merge(...\array_map(static fn (string $side): array => ['border-'.$side.'-width', 'border-'.$side.'-style', 'border-'.$side.'-color'], ['top', 'right', 'bottom', 'left'])),
            'border-radius' => ['border-top-left-radius', 'border-top-right-radius', 'border-bottom-right-radius', 'border-bottom-left-radius'],
            'outline' => ['outline-color', 'outline-style', 'outline-width'],
            'background' => ['background-color', 'background-image', 'background-position', 'background-position-x', 'background-position-y', 'background-size', 'background-repeat', 'background-origin', 'background-clip', 'background-attachment'],
            'background-position' => ['background-position-x', 'background-position-y'],
            'flex' => ['flex-grow', 'flex-shrink', 'flex-basis'],
            'gap' => ['row-gap', 'column-gap'],
            'font' => ['font-style', 'font-variant', 'font-weight', 'font-stretch', 'font-size', 'line-height', 'font-family'],
            'text-decoration' => ['text-decoration-line', 'text-decoration-style', 'text-decoration-color', 'text-decoration-thickness'],
            'column-rule' => ['column-rule-width', 'column-rule-style', 'column-rule-color'],
            'columns' => ['column-width', 'column-count'],
            default => [],
        };
    }

    private function __construct(public readonly array $properties)
    {
    }
}
