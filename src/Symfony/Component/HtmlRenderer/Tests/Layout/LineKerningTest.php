<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Layout;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LineKerning;

final class LineKerningTest extends TestCase
{
    /**
     * The line breaker asks for the change of each level of nested inline boxes, and of the parts it cuts from them: each
     * box is summed up once from the sums of the boxes it holds, rather than its texts listed again at each level.
     */
    public function testNestedInlineBoxesAreSummedUpOnce()
    {
        $items = [];
        foreach ([32, 64] as $depth) {
            $calls = 0;
            $kerning = self::kerning($calls);
            $boxes = [$box = new Box(null, 'inline', [], [new Box(null, 'inline', [], [], 'V A')])];
            for ($level = 1; $level < $depth; ++$level) {
                $boxes[] = $box = new Box(null, 'inline', [], [new Box(null, 'inline', [], [], 'V A'), $box, new Box(null, 'inline', [], [], 'V')]);
            }
            // The texts are "V A" once per level, the inner box after each but the innermost, then "V" once per level
            foreach ($boxes as $box) {
                $change = $kerning->inside($box, []);
            }
            $this->assertSame(-2.0 * \count($boxes), $change);
            $items[] = $calls;
        }

        $this->assertLessThan(2.5 * $items[0], $items[1]);
    }

    public function testEdgesAndWhatIsNotATextEndRuns()
    {
        $calls = 0;
        $kerning = self::kerning($calls);
        $text = static fn (string $text): Box => new Box(null, 'inline', [], [], $text);

        $this->assertSame(-2.0, $kerning->inside(new Box(null, 'inline', [], [$text('A'), $text('V')]), []));
        $this->assertSame(0.0, $kerning->inside(new Box(null, 'inline', [], [$text('A'), new Box(null, 'inline', ['padding-left' => '1px'], [$text('V')])]), []));
        $this->assertSame(0.0, $kerning->inside(new Box(null, 'inline', [], [new Box(null, 'inline', ['padding-right' => '1px'], [$text('A')]), $text('V')]), []));
        $this->assertSame(0.0, $kerning->inside(new Box(null, 'inline', [], [$text('A'), new Box(null, 'inline-block'), $text('V')]), []));
        // A box with nothing in it lets the run through
        $this->assertSame(-2.0, $kerning->inside(new Box(null, 'inline', [], [$text('A'), new Box(null, 'inline'), $text('V')]), []));
    }

    /**
     * Kerns "AV" by -2, half to each glyph, and counts the boxes it is asked about: a box holding inline boxes, a box
     * with padding when its style has one, a text, or what is not a text.
     */
    private static function kerning(int &$calls): LineKerning
    {
        $font = new FontStyle('monospace', 16, 16);

        return new LineKerning(
            static function (Box $box, FontStyle $font) use (&$calls): array {
                ++$calls;
                if ('inline' !== $box->display) {
                    return ['text', null, null];
                }
                if (null !== $box->text) {
                    return ['text', [$box->text, $font, 'font', [], 0, null, true, true, true, null], null];
                }

                return ['box', [$box, isset($box->style['padding-left']), isset($box->style['padding-right'])], \array_map(static fn (Box $child): array => [$child, $font], $box->children)];
            },
            static fn (Box $box, array $inherited): FontStyle => $font,
            static fn (string $previous, string $text, string $next): float => (str_ends_with($previous, 'A') && str_starts_with($text, 'V') ? -1.0 : 0.0) + (str_ends_with($text, 'A') && str_starts_with($next, 'V') ? -1.0 : 0.0),
            true,
        );
    }
}
