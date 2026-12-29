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
use Symfony\Component\TuiHtml\Style\MediaContext;

/**
 * The parts a decorated inline box is cut into share the row of the text of their line, in lines taller than a row too, with
 * an empty box in them, which sits at the top of its row.
 */
final class DecoratedInlinePartRowTest extends TestCase
{
    #[DataProvider('provideRows')]
    public function testPartsShareTheRowOfTheirLine(string $css, string $html, array $expected)
    {
        $metrics = new TerminalTextMeasurer(8, 16);
        $result = new HtmlRenderer()->render('<style>'.$css.'</style>'.$html, new RenderingContext(80, 128, $metrics, null, new TerminalLayoutMetrics($metrics), new FontStyle('monospace', 16, 16), [], 'html,body,p{margin:0;padding:0}'));
        $lines = new DisplayListRenderer($metrics, new MediaContext()->withForcedColors(false))->render($result->getDisplayList(), 10, 8);
        $screen = new ScreenBuffer(10, 8);
        $screen->write(implode("\r\n", $lines));
        $rows = \array_map(rtrim(...), explode("\n", $screen->getScreen()));
        while ($rows && '' === end($rows)) {
            array_pop($rows);
        }

        $this->assertSame($expected, $rows);
    }

    public static function provideRows(): iterable
    {
        yield 'margin, one part' => ['p { line-height: 1.5 } b { margin-left: 1ch }', '<p>aa <b>bb</b> cc</p>', ['aa  bb cc']];
        yield 'margin, two parts' => ['p { line-height: 1.5 } b { margin-left: 1ch }', '<p>aa <b>bb cc dd</b> ee</p>', ['aa  bb cc', '', 'dd ee']];
        yield 'padding, two parts' => ['p { line-height: 1.5 } b { padding-left: 1ch }', '<p>aa <b>bb cc dd</b> ee</p>', ['aa  bb cc', '', 'dd ee']];
        yield 'undecorated' => ['p { line-height: 1.5 }', '<p>aa <b>bb cc dd</b> ee</p>', ['aa bb cc', '', 'dd ee']];
        yield 'line of a row' => ['b { margin-left: 1ch }', '<p>aa <b>bb cc dd</b> ee</p>', ['aa  bb cc', 'dd ee']];
        yield 'empty box first, one part' => ['p { line-height: 1.5 } b { padding-left: 1ch }', '<p>aa <b><i id="x"></i>bb</b> cc</p>', ['aa  bb cc']];
        yield 'empty box first, two parts' => ['p { line-height: 1.5 } b { padding-left: 1ch }', '<p>aa <b><i id="x"></i>bb cc dd</b> ee</p>', ['aa  bb cc', '', 'dd ee']];
    }
}
