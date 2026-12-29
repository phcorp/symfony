<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Html;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class RetainedSelectMarkupTest extends TestCase
{
    #[DataProvider('scenes')]
    public function testNativeRichOptionsKeepTheirValuesAndPaintedStyles(string $html, array $expected, Density $density, int $scale)
    {
        $terminal = new VirtualTerminal(40, 12);
        $tui = new Tui(null, $terminal);
        $view = new HtmlBuilder()->build($html);
        $view->getRoot()->setMediaContext(new MediaContext()->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
        $source = $view->getDocument()->saveHtml();
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $screen = new ScreenBuffer(40, 12);
            $screen->write($terminal->consumeOutput());
            $session = $view->getSession();
            $selects = [];
            foreach ($session->getComposedElements() as [$element]) {
                if ('select' === $element->localName) {
                    $selects[] = $element;
                }
            }
            $this->assertCount(\count($expected), $selects);
            foreach ($expected as $index => [$label, $tag, $text, $code]) {
                $select = $selects[$index];
                $rich = $select->querySelector($tag);
                $this->assertNotNull($rich);
                $this->assertSame($text, $rich->textContent);
                $this->assertSame($label, $session->getValue($select));
                $session->focus($select);
                $session->showPicker($select);
                $tui->processRender();
                $screen->write($terminal->consumeOutput());
                $bounds = $session->render()->getBounds($rich);
                $this->assertNotEmpty($bounds);
                $row = (int) floor($bounds[0]->y / (16 * $scale));
                $column = (int) floor($bounds[0]->x / (8 * $scale));
                $cells = $screen->getCells()[$row];
                $this->assertSame($text, implode('', array_column(\array_slice($cells, $column, \strlen($text)), 'char')));
                $this->assertMatchesRegularExpression('/(?:\[|;)'.$code.'(?:;|m)/', $cells[$column]['style']);
                $this->assertSame($select, $session->getFocusedElement());
                $this->assertSame($view->getRoot(), $tui->getFocus());
                $session->hidePicker($select);
                $tui->processRender();
                $screen->write($terminal->consumeOutput());
            }
            $this->assertSame($source, $view->getDocument()->saveHtml());
            if (null !== $script = $view->getDocument()->querySelector('script')) {
                $this->assertSame('const html = "<select></select>";', $script->textContent);
                $this->assertSame('quoted > <select>', $view->getDocument()->querySelector('div')->getAttribute('title'));
            }
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function scenes(): iterable
    {
        $scenes = [
            'selects' => ['<!doctype html><select id="a"><option>A <b>one</b></option></select><select id="b"><option>B <i>two</i></select>', [['A one', 'b', 'one', 1], ['B two', 'i', 'two', 3]]],
            'raw' => ['<!doctype html><title>Literal &lt;select&gt;</title><style>p::before { content: "<select>" }</style><script>const html = "<select></select>";</script><!-- <select> --><div title="quoted > <select>">x</div><textarea>&lt;select&gt;</textarea><select><option><b>x</b></option></select>', [['x', 'b', 'x', 1]]],
            'shadow' => ['<x-host><template shadowrootmode="open"><select id="s"><option><b>x</b></option></select></template></x-host>', [['x', 'b', 'x', 1]]],
        ];
        foreach ($scenes as $name => $scene) {
            foreach ([Density::Regular, Density::Condensed] as $density) {
                foreach ([1, 2] as $scale) {
                    yield $name.' '.$density->value.' '.$scale => [...$scene, $density, $scale];
                }
            }
        }
    }
}
