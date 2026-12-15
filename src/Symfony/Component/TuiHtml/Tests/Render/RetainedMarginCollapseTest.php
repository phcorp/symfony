<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Render;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedMarginCollapseTest extends TestCase
{
    #[DataProvider('scenes')]
    public function testCollapsedMarginsKeepTheirTextRowsAndBorderBoxes(string $html, array $positions, array $texts, array $legacyRows, array $nativeRects, Density $density, int $scale)
    {
        $terminal = new VirtualTerminal(20, 12);
        $tui = new Tui(null, $terminal);
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build('<style>html,body,div{margin:0;padding:0;font:16px/16px monospace}</style>'.$html);
        $view->getRoot()->setMediaContext(new MediaContext()->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
        $source = $view->getDocument()->saveHtml();
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $screen = new ScreenBuffer(20, 12);
            $screen->write($terminal->consumeOutput());
            $lines = explode("\n", $screen->getScreen());
            foreach ($texts as $row => $text) {
                $this->assertStringContainsString($text, $lines[$row]);
            }
            $result = $view->getSession()->render();
            $index = 0;
            foreach ($positions as $id => $row) {
                $element = $view->getById($id);
                $bounds = $result->getBounds($element);
                $this->assertCount(1, $bounds);
                $this->assertSame((float) ($row * 16 * $scale), $bounds[0]->y);
                $this->assertSame((float) ($nativeRects[$index++][1] * $scale), $bounds[0]->y);
                if (isset($legacyRows[$id])) {
                    [$marginBoxRow, $topMargin] = $legacyRows[$id];
                    $this->assertSame((float) $marginBoxRow, $bounds[0]->y / (16 * $scale) - $topMargin);
                }
                $this->assertSame($element, $view->getById($id));
            }
            $this->assertSame($source, $view->getDocument()->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function scenes(): iterable
    {
        $cases = [
            'siblings' => ['<div><div id="a" style="margin-bottom:1em">x0</div><div id="b" style="margin-top:3em">x1</div></div>', ['a' => 0, 'b' => 4], [0 => 'x0', 4 => 'x1'], ['a' => [0, 0], 'b' => [1, 3]]],
            'flex-column' => ['<div style="display:flex;flex-direction:column"><div id="a" style="margin-bottom:1em">x0</div><div id="b" style="margin-top:3em">x1</div></div>', ['a' => 0, 'b' => 5], [0 => 'x0', 5 => 'x1'], ['b' => [2, 3]]],
            'parent-child' => ['<div id="parent" style="margin-top:2em"><div id="child" style="margin-top:1em">x</div></div>', ['parent' => 2, 'child' => 2], [2 => 'x'], ['child' => [1, 1]]],
            'border-barrier' => ['<div id="parent" style="margin-top:2em;border:1px solid"><div id="child" style="margin-top:1em">x</div></div>', ['parent' => 2, 'child' => 4], [4 => 'x'], ['child' => [3, 1]]],
        ];
        $reference = json_decode(file_get_contents(__DIR__.'/../Fixtures/MarginCollapseNativeCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        $native = array_column($reference['cases'], 'rects', 'name');
        foreach ($cases as $name => $scene) {
            foreach ([Density::Regular, Density::Condensed] as $density) {
                foreach ([1, 2] as $scale) {
                    yield $name.' '.$density->value.' '.$scale => [...$scene, $native[$name], $density, $scale];
                }
            }
        }
    }
}
