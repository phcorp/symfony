<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\BrowserReference;

use Symfony\Component\HtmlRenderer\Font\EmBoxTextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\GlyphAdvanceTextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\RunContextTextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;

/**
 * Replays Chrome's recorded measurements: the width of each text, its font's ascent, descent, normal line height and
 * x-height, the em box of its fonts when recorded, and, when recorded, the advance of a text between two graphemes of one shaped run and the unshaped advances
 * of the glyphs of "x" and "0".
 */
final class RecordedTextMeasurer implements RunContextTextMeasurerInterface, GlyphAdvanceTextMeasurerInterface, EmBoxTextMeasurerInterface
{
    /**
     * @param array<string, array<string, list<float>>> $measurements The width, ascent and descent of each text, by font, then the em box of its fonts where recorded
     * @param array<string, array<string, float>>       $runs         The advances of texts between two graphemes, by font, see runs()
     * @param array<string, array<string, float>>       $advances     The unshaped advances of glyphs, by font and character
     * @param bool                                      $emBoxes      Whether the em boxes of the fonts are replayed
     */
    public function __construct(private readonly array $measurements, private readonly array $normalMetrics = [], private readonly array $runs = [], private readonly array $advances = [], private readonly bool $emBoxes = false)
    {
    }

    /**
     * Keys the recorded advances of texts between two graphemes for the constructor.
     *
     * @param array<string, list<array{string, string, string, float}>> $runs The advances by font: the grapheme before, the text, the grapheme after and the advance
     *
     * @return array<string, array<string, float>>
     */
    public static function runs(array $runs): array
    {
        $keyed = [];
        foreach ($runs as $key => $advances) {
            foreach ($advances as [$previous, $text, $next, $width]) {
                $keyed[$key][$previous."\0".$text."\0".$next] = $width;
            }
        }

        return $keyed;
    }

    public function measure(string $text, FontStyle $font): TextMetrics
    {
        $key = self::key($font);
        if (!isset($this->measurements[$key]) || !\array_key_exists($text, $this->measurements[$key])) {
            throw new \LogicException(\sprintf('Chrome did not record typography "%s" for text "%s".', $key, json_encode($text, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR)));
        }
        [$width, $ascent, $descent] = $this->measurements[$key][$text];

        if (!isset($this->normalMetrics[$key]['lineHeight'])) {
            throw new \LogicException(\sprintf('Chrome did not record a normal line height for typography "%s".', $key));
        }

        // Chrome floors the half-leading above the text to whole pixels
        $halfLeading = floor(($font->lineHeight - $ascent - $descent) / 2 * 64) / 64;

        return new TextMetrics($width, $ascent, $descent, null, null, $this->normalMetrics[$key]['lineHeight'], lineBaseline: $ascent + floor($halfLeading), capHeight: $this->normalMetrics[$key]['capHeight'] ?? null, xHeight: $this->normalMetrics[$key]['xHeight'] ?? null);
    }

    /**
     * A scene that asks for them records the em box of the fonts of each text too, after its width, ascent and descent.
     */
    public function measureEmBox(string $text, FontStyle $font): ?array
    {
        if (!$this->emBoxes) {
            return null;
        }
        $measurement = $this->measurements[self::key($font)][$text] ?? [];

        return isset($measurement[3], $measurement[4]) ? [(float) $measurement[3], (float) $measurement[4]] : null;
    }

    /**
     * References recorded without runs keep the measured width of each piece.
     */
    public function measureInRun(string $previous, string $text, string $next, FontStyle $font): float
    {
        if (!$this->runs) {
            return $this->measure($text, $font)->width;
        }
        $key = self::key($font);
        if (!isset($this->runs[$key][$previous."\0".$text."\0".$next])) {
            throw new \LogicException(\sprintf('Chrome did not record typography "%s" for text "%s" in a run.', $key, json_encode([$previous, $text, $next], \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR)));
        }

        return $this->runs[$key][$previous."\0".$text."\0".$next];
    }

    /**
     * Chrome's average character of a text field records the advance of "x", rounded up to a whole pixel from a half as
     * the field rounds it; references recorded without advances keep the measured width.
     */
    public function measureGlyphAdvance(string $character, FontStyle $font): float
    {
        if (!$this->advances) {
            return $this->measure($character, $font)->width;
        }
        $key = self::key($font);
        if (!isset($this->advances[$key][$character])) {
            throw new \LogicException(\sprintf('Chrome did not record typography "%s" for the glyph advance of "%s".', $key, $character));
        }

        return $this->advances[$key][$character];
    }

    private static function key(FontStyle $font): string
    {
        $family = strtolower(trim(preg_replace('/\s+/', ' ', preg_replace('/\s*,\s*/', ',', str_replace(['"', "'"], '', $font->family)))));

        // Chrome serializes a computed font size to six significant digits, like 13.3333px for smaller than 16px
        return json_encode([$family, round($font->size, 4), $font->weight, $font->direction, $font->style, $font->letterSpacing, $font->wordSpacing], \JSON_THROW_ON_ERROR);
    }
}
