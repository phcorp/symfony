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
use Symfony\Component\HtmlRenderer\RenderingResult;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\DataProvider\RegularCondensedDensitiesTrait;

final class RetainedFlexAllocationScenarioTest extends TestCase
{
    use RegularCondensedDensitiesTrait;

    private Density $density;

    #[DataProvider('densities')]
    public function testTheMarginsOfAnItemComeAroundItsWidth(Density $density)
    {
        $this->density = $density;
        foreach (['width: 6ch', 'flex: none; width: 6ch', 'flex: 0 0 6ch', 'flex-basis: 6ch'] as $css) {
            $this->assertSame([10, 1], $this->widths('#a { '.$css.'; margin: 0 2ch }'), $css);
        }
        $this->assertSame([14, 1], $this->widths('#a { width: 25%; margin: 0 2ch }'), 'A percentage.');
        $this->assertSame([10, 30], $this->widths('#a { flex: 1; max-width: 6ch; margin: 0 2ch } #b { flex: 1 }'), 'A max-width bounds the box.');
        $this->assertSame([22, 18], $this->widths('#a { flex: 1 1 6ch; margin: 0 2ch } #b { flex: 1 1 6ch }'), 'A growing item from its basis.');
    }

    #[DataProvider('densities')]
    public function testWrapReverseStartsItsLinesAtTheBottom(Density $density)
    {
        $this->density = $density;
        $this->assertSame([5, 5, 4], $this->rows('.row { flex-wrap: wrap-reverse; height: 6em; align-content: flex-start } .row > * { width: 8ch }'));
        $this->assertSame([1, 1, 0], $this->rows('.row { flex-wrap: wrap-reverse; height: 6em; align-content: start } .row > * { width: 8ch }'));
        $this->assertSame([1, 1, 0], $this->rows('.row { flex-wrap: wrap-reverse; height: 6em; align-content: flex-end } .row > * { width: 8ch }'));
        $this->assertSame([2, 2, 2], $this->rows('.row { flex-wrap: wrap-reverse; height: 3em; align-items: flex-start }'));
    }

    #[DataProvider('densities')]
    public function testAGrowingItemOfAColumnStaysWithinItsMaxHeight(Density $density)
    {
        $this->density = $density;
        $heights = function (string $css): array {
            $result = $this->render('<style>.column { display: flex; flex-direction: column; height: 8em } '.$css.'</style><div class="column"><div id="a">a</div><div id="b">b</div><div id="c">c</div></div>', 20, 10);

            return \array_map(fn (string $id): array => [$this->cell($result, $id, 'y'), $this->cell($result, $id, 'height')], ['a', 'b', 'c']);
        };
        $this->assertSame([[0, 1], [1, 3], [4, 1]], $heights('#b { flex: 1; max-height: 3em; border: 1px solid }'));
        $this->assertSame([[0, 2], [2, 5], [7, 1]], $heights('#a { flex: 1; max-height: 2em } #b { flex: 1 }'));
        $this->assertSame([[0, 1], [3, 3], [7, 1]], $heights('.column { justify-content: space-between } #b { flex: 1; max-height: 3em; border: 1px solid }'));
    }

    #[DataProvider('densities')]
    public function testAlignSelfOfFlexStartOrFlexEndSwapsInAWrapReverseRow(Density $density)
    {
        $this->density = $density;
        $this->assertSame([2, 0, 0], $this->rows('.row { flex-wrap: wrap-reverse; height: 3em } #a { align-self: flex-start } #b { height: 3em }'));
        $this->assertSame([0, 0, 0], $this->rows('.row { flex-wrap: wrap-reverse; height: 3em } #a { align-self: flex-end } #b { height: 3em }'));
        $this->assertSame([0, 0, 0], $this->rows('.row { flex-wrap: wrap-reverse; height: 3em } #a { align-self: start } #b { height: 3em }'));
        $this->assertSame([2, 0, 0], $this->rows('.row { flex-wrap: wrap; height: 3em } #a { align-self: flex-end } #b { height: 3em }'));
    }

    private function widths(string $css, string $a = 'a', string $b = 'b'): array
    {
        $result = $this->render('<style>.row { display: flex } '.$css.'</style><div class="row"><div id="a">'.$a.'</div><div id="b">'.$b.'</div></div>', 40, 5);

        return [$this->cell($result, 'b', 'x'), $this->cell($result, 'b', 'width')];
    }

    private function rows(string $css): array
    {
        $result = $this->render('<style>.row { display: flex; flex-wrap: wrap } '.$css.'</style><div class="row"><div id="a">aa</div><div id="b">bb</div><div id="c">cc</div></div>', 20, 5);

        return \array_map(fn (string $id): int => $this->cell($result, $id, 'y'), ['a', 'b', 'c']);
    }

    private function render(string $html, int $columns, int $rows): RenderingResult
    {
        $terminal = new VirtualTerminal($columns, $rows);
        $tui = new Tui(null, $terminal);
        $view = (new HtmlBuilder())->build($html);
        $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($this->density));
        $document = $view->getDocument();
        $source = $document->saveHtml();
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $buffer = new ScreenBuffer($columns, $rows);
            $buffer->write($terminal->consumeOutput());
            $this->assertMatchesRegularExpression('/[abc]/', $buffer->getScreen());
            $this->assertNotNull($tui->getWidgetRect($view->getRoot()));
            $result = $view->getSession()->render();
            $this->assertSame($document, $result->getDocument());
            $this->assertSame($source, $document->saveHtml());

            return $result;
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    private function cell(RenderingResult $result, string $id, string $property): int
    {
        $element = $result->getDocument()->getElementById($id);
        $this->assertNotNull($element);
        $bounds = $result->getBounds($element);
        $this->assertCount(1, $bounds);
        $value = $bounds[0]->$property / ('y' === $property || 'height' === $property ? 16 : 8);
        $this->assertSame(floor($value), $value);

        return (int) $value;
    }
}
