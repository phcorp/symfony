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
use Symfony\Component\HtmlRenderer\Layout\GridGeometry;

/**
 * Evaluates @supports conditions, apart from the parser: loaded for the first style sheet that has one.
 *
 * @internal
 */
final class SupportsCondition
{
    public function __construct(private readonly bool $allowUnitlessLengths)
    {
    }

    public function matches(string $condition): bool
    {
        $condition = trim($condition, " \t\n\r\f");
        if (preg_match('/^not\s+(.+)$/is', $condition, $m)) {
            return !$this->matches($m[1]);
        }
        foreach (['and', 'or'] as $operator) {
            $operands = CssParser::splitOperator($condition, $operator);
            if (\count($operands) > 1) {
                if (array_any($operands, static fn (string $operand): bool => false === ($open = strpos($operand, '(')) || !self::enclosed($operand, $open))) {
                    return false;
                }
                $results = \array_map($this->matches(...), $operands);

                return 'and' === $operator ? !\in_array(false, $results, true) : \in_array(true, $results, true);
            }
        }
        if (preg_match('/^selector\((.+)\)$/is', $condition, $m)) {
            try {
                Selector::parseList($m[1]);

                return true;
            } catch (InvalidArgumentException) {
                return false;
            }
        }
        if (str_starts_with($condition, '(') && self::enclosed($condition, 0)) {
            $inner = trim(substr($condition, 1, -1), " \t\n\r\f");
            if (preg_match('/^(--[\w-]+|[a-z-]+)\s*:\s*(.+)$/is', $inner, $m) && !preg_match('/^(not|selector)\b/i', $inner)) {
                return $this->declaration($m[1], preg_replace('/\s*!\s*important$/i', '', $m[2]));
            }

            return $this->matches($inner);
        }

        // Unknown functions, like font-tech(), are false
        return false;
    }

    private function declaration(string $property, string $value): bool
    {
        $property = strtolower($property);
        if (\in_array($property, ['grid-template-columns', 'grid-template-rows'], true)) {
            return $this->gridTracks(trim($value, " \t\n\r\f"));
        }
        $sourceValue = trim($value);
        $value = strtolower($sourceValue);
        if (str_starts_with($property, '--')) {
            return true;
        }
        if (\in_array($property, ['overflow-inline', 'overflow-block'], true)) {
            return [] !== DeclarationExpander::expand(new Declaration($property, $sourceValue), null, $this->allowUnitlessLengths);
        }
        if ('shape-outside' === $property) {
            return null === GradientParser::parse($sourceValue, static fn (string $value, bool $vertical): float => 0.0) && [] !== DeclarationExpander::expand(new Declaration($property, $sourceValue), null, $this->allowUnitlessLengths);
        }
        if ('display' === $property) {
            return \in_array(CssParser::display($value), ['none', 'contents', 'block', 'inline', 'inline-block', 'flex', 'inline-flex', 'grid', 'inline-grid', 'table', 'inline-table', 'table-row', 'table-cell', 'table-row-group', 'table-header-group', 'table-footer-group', 'flow-root'], true);
        }
        $keywords = match ($property) {
            'position' => ['static', 'relative', 'absolute', 'fixed'],
            'overflow' => ['visible', 'hidden', 'clip', 'scroll', 'auto'],
            'text-align' => ['left', 'right', 'center', 'start', 'end'],
            'white-space' => ['normal', 'pre', 'pre-wrap', 'pre-line', 'break-spaces', 'nowrap'],
            'flex-direction' => ['row', 'column', 'row-reverse', 'column-reverse'],
            'align-items' => ['normal', 'stretch', 'start', 'end', 'flex-start', 'flex-end', 'center', 'baseline', 'first baseline'],
            'justify-content' => ['normal', 'start', 'end', 'flex-start', 'flex-end', 'center', 'space-between', 'space-around', 'space-evenly'],
            default => [],
        };
        if ([] !== $keywords) {
            return \in_array($value, $keywords, true);
        }
        if ('grid-template' === $property && false !== strpbrk($sourceValue, "\"'")) {
            return [] !== DeclarationExpander::expand(new Declaration($property, $sourceValue), null, $this->allowUnitlessLengths);
        }
        if ('font-size' === $property && \in_array($value, ['xx-small', 'x-small', 'small', 'medium', 'large', 'x-large', 'xx-large', 'xxx-large', 'smaller', 'larger'], true)) {
            return [] !== DeclarationExpander::expand(new Declaration($property, $value), null, $this->allowUnitlessLengths);
        }
        if (\in_array(
            $property,
            [
                'writing-mode',
                'box-decoration-break',
                '-webkit-box-decoration-break',
                'text-indent',
                'gap',
                'row-gap',
                'column-gap',
                'font-weight',
                'font-style',
                'opacity',
                'shape-image-threshold',
                'caret',
                'caret-color',
                'caret-animation',
                'caret-shape',
                'border',
                'border-inline',
                'border-block',
                'border-inline-start',
                'border-inline-end',
                'border-block-start',
                'border-block-end',
                'place-items',
                'place-self',
                'background-position',
                'transform',
                'flex-grow',
                'flex-shrink',
                'border-color',
                'quotes',
                'order',
                'field-sizing',
                'reading-flow',
                'reading-order',
                'tab-size',
                'color',
                'background-color',
                'clip',
            ],
            true,
        )) {
            return [] !== DeclarationExpander::expand(new Declaration($property, $value), null, $this->allowUnitlessLengths);
        }
        if ('background' === $property) {
            return 'currentcolor' === $value || \is_array(ColorValue::parse($value));
        }

        if (!\in_array($property, ['width', 'height', 'min-width', 'max-width', 'min-height', 'max-height', 'margin', 'padding', 'font-size', 'line-height', 'top', 'right', 'bottom', 'left', 'gap', 'flex-basis'], true)) {
            return false;
        }
        if (\in_array($value, ['auto', 'min-content', 'max-content'], true)) {
            return \in_array($property, ['width', 'height', 'min-width', 'max-width', 'min-height', 'max-height', 'flex-basis', 'margin', 'top', 'right', 'bottom', 'left'], true);
        }
        if (!\in_array($property, ['line-height'], true) && [] === DeclarationExpander::expand(new Declaration($property, $value), null, $this->allowUnitlessLengths)) {
            return false;
        }
        $parts = ValueTokenizer::split($value);
        if ([] === $parts || \count($parts) > (\in_array($property, ['margin', 'padding'], true) ? 4 : ('gap' === $property ? 2 : 1))) {
            return false;
        }
        foreach ($parts as $part) {
            if (null === Length::evaluate($part, static fn (string $token): ?float => preg_match('/^[+-]?(?:\d+\.?\d*|\.\d+)(px|%|em|rem|r?ch|r?ex|r?cap|r?ic|r?lh|[sld]?v(?:w|h|min|max))?$/', $token) ? (float) $token : null)) {
                return false;
            }
        }

        return true;
    }

    private function gridTracks(string $value, bool $repeated = false, bool $fixedOnly = false): bool
    {
        if (\strlen($value) > 65536 || preg_match('/[\x00-\x08\x0b\x0e-\x1f\x7f]/', $value)) {
            return false;
        }
        if (!$repeated && \in_array(strtolower($value), ['none', 'subgrid'], true)) {
            return true;
        }
        $valid = true;
        $plain = preg_replace_callback('/\[([^\[\]]*)\]/', static function (array $match) use (&$valid): string {
            foreach (preg_split('/\s+/', trim($match[1]), -1, \PREG_SPLIT_NO_EMPTY) ?: [] as $name) {
                $valid = $valid && preg_match('/^-?[a-z_][\w-]*$/iD', $name) && !\in_array(strtolower($name), ['auto', 'span', 'inherit', 'initial', 'unset', 'revert', 'revert-layer'], true);
            }

            return ' ';
        }, $value);
        if (!$valid || false !== strpbrk($plain, '[]') || !$parts = ValueTokenizer::split($plain)) {
            return false;
        }
        $automatic = preg_match_all('/\brepeat\(\s*auto-(?:fill|fit)\s*,/i', $plain);
        if ($automatic > 1) {
            return false;
        }
        $fixedOnly = $fixedOnly || $automatic > 0;
        $length = fn (string $part): ?float => !\in_array(strtolower($part), ['auto', 'min-content', 'max-content', 'fit-content', 'stretch'], true) && $this->declaration('width', $part) ? 0.0 : null;
        $count = 0;
        foreach ($parts as $part) {
            if (false !== $open = strpos($part, '(')) {
                if (ValueTokenizer::closingParenthesis($part, $open) !== \strlen($part) - 1) {
                    return false;
                }
            }
            if (preg_match('/^repeat\((.*)\)$/isD', $part, $match)) {
                $args = Selector::splitTopLevel($match[1]);
                if ($repeated || 2 !== \count($args) || !preg_match('/^(?:[1-9]\d*|auto-fill|auto-fit)$/iD', $args[0]) || ctype_digit($args[0]) && (int) $args[0] > 1000 || !$this->gridTracks($args[1], true, $fixedOnly)) {
                    return false;
                }
                $count += (ctype_digit($args[0]) ? (int) $args[0] : 1) * \count(GridGeometry::tracks($args[1], 100, 0, $length));
            } else {
                $fixed = null !== $length($part);
                if (preg_match('/^minmax\((.*)\)$/isD', $part, $match)) {
                    $args = Selector::splitTopLevel($match[1]);
                    if (2 !== \count($args) || null === $length($args[0]) && !\in_array(strtolower($args[0]), ['auto', 'min-content', 'max-content'], true) || null === $length($args[1]) && !\in_array(strtolower($args[1]), ['auto', 'min-content', 'max-content'], true) && !preg_match('/^(?:\d*\.?\d+)fr$/iD', $args[1])) {
                        return false;
                    }
                    $fixed = null !== $length($args[0]) || null !== $length($args[1]);
                } elseif (preg_match('/^fit-content\((.*)\)$/isD', $part, $match)) {
                    if (null === $length($match[1])) {
                        return false;
                    }
                    $fixed = false;
                } elseif (!$fixed && !\in_array(strtolower($part), ['auto', 'min-content', 'max-content'], true) && !preg_match('/^(?:\d*\.?\d+)fr$/iD', $part)) {
                    return false;
                }
                if ($fixedOnly && !$fixed) {
                    return false;
                }
                ++$count;
            }
            if ($count > 1000) {
                return false;
            }
        }

        return [] !== GridGeometry::tracks($value, 100, 0, $length);
    }

    /**
     * Whether the parenthesis at $open closes at the end of $value.
     */
    private static function enclosed(string $value, int $open): bool
    {
        try {
            return ValueTokenizer::closingParenthesis($value, $open) === \strlen($value) - 1;
        } catch (InvalidArgumentException) {
            return false;
        }
    }
}
