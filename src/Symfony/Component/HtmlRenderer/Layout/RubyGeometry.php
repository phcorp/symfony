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

use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\Text\LineBreaks;

/** @internal */
final class RubyGeometry
{
    /**
     * Where the annotation of a ruby pair stands: like Chrome, its em box on that of the base, over or under it,
     * whatever their line heights, outside the pair, which is as tall as its base.
     *
     * @param array{float, float} $baseEm       The top and bottom of the em box of the base, in it
     * @param array{float, float} $annotationEm The top and bottom of the em box of the annotation, in it
     */
    public static function annotationOffset(array $baseEm, array $annotationEm, bool $under): float
    {
        return $under ? $baseEm[1] - $annotationEm[0] : $baseEm[0] - $annotationEm[1];
    }

    /**
     * The em box of a text as Chrome stacks ruby runs by it, its ascent and descent over and under its baseline: those
     * of its font, less the whole pixels by which they pass those of the em box of the fonts it is drawn with.
     *
     * @return array{float, float}
     */
    public static function emBox(TextMetrics $metrics, float $emAscent, float $emDescent): array
    {
        [$ascent, $descent] = [round($metrics->ascent), round($metrics->descent)];

        return [$ascent - floor(max(0.0, $ascent - $emAscent)), $descent - floor(max(0.0, $descent - $emDescent))];
    }

    /**
     * How Chrome spreads the narrower run of a ruby pair over the space the wider one leaves it: the space before it,
     * the space its justification opportunities share, and the space after it.
     *
     * With space-around, the edges take half the share of an opportunity each, or half the space without
     * opportunities; an annotation takes no more than its font size on each edge.
     *
     * @param float|null $annotationFontSize The font size of the run when it is the annotation
     *
     * @return array{float, float, float}
     */
    public static function spread(float $space, string $text, string $align, ?float $annotationFontSize = null): array
    {
        $count = self::opportunities($text);

        return match (true) {
            $space <= 0 => [0.0, 0.0, 0.0],
            'start' === $align => [0.0, 0.0, $space],
            'center' === $align || 0 === $count => [$space / 2, 0.0, $space / 2],
            'space-between' === $align => [0.0, $space, 0.0],
            default => self::around($space, $count, $annotationFontSize),
        };
    }

    /**
     * How far an annotation wider than its base may overhang the text beside its pair, before the text tells: like
     * Chrome, the space its base leaves at that edge, up to half the font size of the annotation.
     *
     * @return array{float, float}
     */
    public static function overhang(float $space, string $baseText, string $align, float $annotationFontSize): array
    {
        // Like Chrome, an empty base, which nothing justifies, keeps its annotation over it
        if ($space <= 0 || 'space-between' === $align || '' === $baseText) {
            return [0.0, 0.0];
        }
        if ('start' === $align) {
            return [0.0, min($space, $annotationFontSize / 2)];
        }
        $count = self::opportunities($baseText);
        $inset = min(0 === $count ? $space / 2 : self::around($space, $count)[0], $annotationFontSize / 2);

        return [$inset, $inset];
    }

    /**
     * The justification opportunities of a run, as justification counts them: between its graphemes in ideographic
     * text without spaces, at the spaces between its words otherwise.
     */
    private static function opportunities(string $text): int
    {
        $text = trim($text, ' ');
        if (!str_contains($text, ' ') && LineBreaks::isIdeographic($text)) {
            return max(0, (preg_match_all('/\X/u', $text) ?: 0) - 1);
        }

        return preg_match_all('/ +/', $text) ?: 0;
    }

    /** @return array{float, float, float} */
    private static function around(float $space, int $count, ?float $annotationFontSize = null): array
    {
        $inset = $space / ($count + 1);
        if (null !== $annotationFontSize) {
            $inset = min(2 * $annotationFontSize, $inset);
        }

        return [$inset / 2, $space - $inset, $inset / 2];
    }
}
