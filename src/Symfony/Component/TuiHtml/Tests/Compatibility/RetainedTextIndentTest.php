<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Compatibility;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class RetainedTextIndentTest extends TestCase
{
    #[DataProvider('provideOriginalRows')]
    public function testOriginalInputKeepsItsTerminalRows(string $css, string $text, array $expected, Density $density)
    {
        $source = '<style>p { '.$css.' }</style><p>'.$text.'</p>';
        $metrics = new TerminalTextMeasurer(8, 16);
        $result = new HtmlRenderer()->render($source, new RenderingContext(80, 128, $metrics, null, new TerminalLayoutMetrics($metrics), new FontStyle('monospace', 16, 16), [], 'html,body,p{margin:0;padding:0;box-sizing:border-box}'));
        $lines = new DisplayListRenderer($metrics, new MediaContext(10, 8)->withDensity($density)->withForcedColors(false))->render($result->getDisplayList(), 10, 8);
        $screen = new ScreenBuffer(10, 8);
        $screen->write(implode("\r\n", $lines));
        $rows = array_map(rtrim(...), explode("\n", $screen->getScreen()));
        while ($rows && '' === end($rows)) {
            array_pop($rows);
        }
        self::assertSame($expected, $rows);
        self::assertSame($text, $result->getDocument()->querySelector('p')->innerHTML);
    }

    public static function provideOriginalRows(): iterable
    {
        $text = 'one two three four five six';
        $cases = [
            ['text-indent: 4ch', $text, ['    one', 'two three', 'four five', 'six']],
            ['padding-left: 2ch; text-indent: -2ch', $text, ['one two', '  three', '  four', '  five six']],
            ['text-indent: -3ch', $text, ['one two', '   three', '   four', '   five', '   six']],
            ['text-indent: 2ch hanging', $text, ['one two', '  three', '  four', '  five six']],
            ['text-indent: 2ch hanging', 'one two three four', ['one two', '  three', '  four']],
            ['text-indent: 2ch hanging', 'abc de fgh ij kl', ['abc de fgh', '  ij kl']],
            ['padding-left: 2ch; text-indent: -2ch', 'abc de fgh ij kl', ['abc de fgh', '  ij kl']],
            ['text-indent: 2ch hanging; text-align: justify', 'abc de fg hi jk', ['abc  de fg', '  hi jk']],
            ['text-indent: 40%', $text, ['    one', 'two three', 'four five', 'six']],
            ['text-indent: 2ch each-line', 'one two<br>three', ['  one two', '  three']],
            ['text-indent: 2ch', 'one two<br>three', ['  one two', 'three']],
            ['text-indent: 2ch 3ch', $text, ['one two', 'three four', 'five six']],
            ['text-indent: hanging', $text, ['one two', 'three four', 'five six']],
        ];
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ($cases as $index => $case) {
                yield $density->value.' '.$index => [...$case, $density];
            }
        }
    }
}
