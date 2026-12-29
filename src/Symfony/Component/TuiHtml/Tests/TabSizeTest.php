<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class TabSizeTest extends TestCase
{
    #[DataProvider('stops')]
    public function testTerminalStopsQuantizeOnlyThroughTheDevicePolicy(string $size, int $column)
    {
        foreach ([new \Symfony\Component\TuiHtml\Style\CellSize(8, 16), new \Symfony\Component\TuiHtml\Style\CellSize(16, 32)] as $cell) {
            $view = new HtmlBuilder(null, new \Symfony\Component\HtmlRenderer\HtmlRenderer(), new \Symfony\Component\TuiHtml\Render\TerminalTextMeasurer($cell->width, $cell->height))->build('<!doctype html><style>html,body,p{margin:0}p{font:16px/16px monospace;white-space:pre;tab-size:'.$size.'}</style><p>A&#9;<span id="b">B</span></p>');
            $view->getRoot()->setMediaContext(new MediaContext()->withCellSize($cell));
            $lines = $view->getRoot()->render(new RenderContext(100, 8));
            $bounds = $view->getSession()->render()->getBounds($view->getById('b'))[0];
            $this->assertSame($column * (float) $cell->width, $bounds->x);
            $this->assertStringContainsString('A'.str_repeat(' ', $column - 1).'B', \Symfony\Component\Tui\Ansi\AnsiUtils::stripAnsiCodes($lines[0]));
            $this->assertSame("A\tB", $view->getSession()->getDocument()->querySelector('p')->textContent);
        }
    }

    public static function stops(): iterable
    {
        yield 'default eight' => ['', 8];
        yield 'fractional rounds to cell' => ['2.5', 3];
        yield 'length ch' => ['6ch', 6];
        yield 'length px' => ['24px', 3];
        yield 'terminal authored cap' => ['1000', 64];
    }
}
