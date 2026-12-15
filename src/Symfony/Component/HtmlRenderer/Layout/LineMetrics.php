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

use Symfony\Component\HtmlRenderer\Css\ComputedValues;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\Form\ControlState;
use Symfony\Component\HtmlRenderer\Html\Namespaces;

/**
 * @internal
 */
final class LineMetrics
{
    public function __construct(private readonly LayoutUnits $units, private readonly ?LayoutMetricsInterface $layoutMetrics)
    {
    }

    public static function textBaseline(FontStyle $font, TextMetrics $metrics): float
    {
        if (null !== $metrics->lineBaseline) {
            return $metrics->lineBaseline;
        }
        // Preserve the old subtraction order when the provider omits preferred normal metrics.
        $leading = null === $metrics->normalLineHeight ? $font->lineHeight - $metrics->ascent - $metrics->descent : $font->lineHeight - $metrics->normalLineHeight;

        return $leading / 2 + $metrics->ascent;
    }

    /**
     * @param array{float, float, float}                                            $state
     * @param array{float, float, float, string, float, float, float, float, float} $item
     *
     * @return array{float, float, float}
     */
    public static function extendLineMetrics(array $state, array $item): array
    {
        if (\in_array($item[3], ['top', 'bottom'], true)) {
            $state[2] = max($state[2], $item[4] + $item[7] + $item[8]);
        } else {
            $state[0] = max($state[0], $item[0] + $item[2] + $item[7]);
            $state[1] = max($state[1], $item[4] - $item[0] - $item[2] + $item[8]);
        }

        return $state;
    }

    public static function inlineBaselineOffset(Fragment $fragment): float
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
        // Like Chrome, a button or a single-line text field keeps the baseline of its text although it clips its overflow
        if (self::alignsByText($fragment) || \in_array(ComputedValues::overflowAxis($fragment->style, true), ['visible', 'clip'], true)) {
            for ($index = \count($fragment->children) - 1; $index >= 0; --$index) {
                $child = $fragment->children[$index];
                if (null === $child->topLayer && !Box::isAbsolutelyPositioned($child->style)) {
                    return ($child->bounds->y - $fragment->bounds->y) + self::inlineBaselineOffset($child) - (float) ($child->style['-renderer-relative-y'] ?? 0);
                }
            }
        }

        return $fragment->bounds->height;
    }

    private static function alignsByText(Fragment $fragment): bool
    {
        if (null !== $fragment->pseudoElement || !$fragment->node instanceof \Dom\Element || Namespaces::HTML !== $fragment->node->namespaceURI) {
            return false;
        }

        return ControlState::isButton($fragment->node) || 'input' === $fragment->node->localName && ControlState::isTextControl($fragment->node, strtolower($fragment->node->getAttribute('type') ?? 'text'));
    }

    /** @return array{float, float, TextMetrics} */
    public function lineStrut(FontStyle $font): array
    {
        $metrics = $this->units->measureText('', $font);
        $ascent = self::textBaseline($font, $metrics);

        return [$ascent, $font->lineHeight - $ascent, $metrics];
    }

    /**
     * @param array{float, float} $margins
     *
     * @return array{float, float, float, string, float, float, float, float, float}
     */
    public function inlineVerticalMetrics(Fragment $fragment, FontStyle $font, TextMetrics $metrics, array $style, array $margins = [0.0, 0.0], bool $emptyStrut = false): array
    {
        $align = $fragment->style['vertical-align'] ?? 'baseline';
        [$marginTop, $marginBottom] = $margins;
        $baseline = $marginTop + self::inlineBaselineOffset($fragment);
        $height = $marginTop + $fragment->bounds->height + $marginBottom;
        $childFont = $this->units->font($fragment->style, $style);
        if ($emptyStrut) {
            [$ascent, $descent, $childMetrics] = $this->lineStrut($childFont);
            $state = [$ascent, $descent, 0.0];
            foreach ($fragment->children as $child) {
                if (null === $child->topLayer && !Box::isAbsolutelyPositioned($child->style) && 'none' === ($child->style['float'] ?? 'none')) {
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
            default => $this->units->length($align, $childFont->lineHeight, $childFont, 'vertical-align', true, false) ?? 0.0,
        };
        $applied = $this->layoutMetrics?->constrainLength($shift, 'vertical-align-'.$align, true) ?? $shift;

        return [$baseline, $shift, $applied, $align, $height, $marginTop, $marginBottom, $emptyStrut ? 0.0 : -(float) ($fragment->style['-renderer-decoration-before'] ?? 0.0), $emptyStrut ? 0.0 : -(float) ($fragment->style['-renderer-decoration-after'] ?? 0.0)];
    }

    /** @param array{float, float, float} $state */
    public function lineBoxHeight(array $state): float
    {
        $required = max(0.0, $state[0] + $state[1], $state[2]);

        return $this->layoutMetrics?->constrainLength($required, 'line-box-height', true) ?? $required;
    }
}
