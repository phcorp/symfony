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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class BlockGeometryRegressionTest extends TestCase
{
    #[DataProvider('provideBorders')]
    public function testVisibleBorderStyleUsesInitialMediumWithoutChangingAbsentOrZeroBorders(string $css, array $expected)
    {
        $session = (new HtmlRenderer())->createSession('<div id="owner" style="width:20px;'.$css.'"><div id="child" style="height:10px"></div></div>', new RenderingContext(200, 100, null, null, null, null, [], ''));
        $result = $session->render();
        $owner = $result->getBounds($session->getDocument()->querySelector('#owner'))[0];
        $child = $result->getBounds($session->getDocument()->querySelector('#child'))[0];
        $this->assertSame($expected, [$owner->width, $owner->height, $child->x, $child->y]);
    }

    public static function provideBorders(): iterable
    {
        yield 'solid style only' => ['border-style:solid', [26.0, 16.0, 3.0, 3.0]];
        yield 'double style only' => ['border-style:double', [26.0, 16.0, 3.0, 3.0]];
        yield 'one visible side' => ['border-left-style:solid', [23.0, 10.0, 3.0, 0.0]];
        yield 'no border declared' => ['', [20.0, 10.0, 0.0, 0.0]];
        yield 'none style' => ['border-style:none', [20.0, 10.0, 0.0, 0.0]];
        yield 'hidden style' => ['border-style:hidden', [20.0, 10.0, 0.0, 0.0]];
        yield 'explicit zero preserved' => ['border-width:0;border-style:solid', [20.0, 10.0, 0.0, 0.0]];
        yield 'explicit width preserved' => ['border:1px solid', [22.0, 12.0, 1.0, 1.0]];
    }

    public function testInternalWidthOnlyBoxKeepsItsExistingSolidBorderContract()
    {
        $layout = new LayoutEngine(new MonospaceTextMeasurer());
        $fragment = $layout->layout(new Box(null, 'block', ['width' => '20px', 'height' => '10px', 'border-width' => '1px']), 200, 100);
        $this->assertSame([22.0, 12.0], [$fragment->bounds->width, $fragment->bounds->height]);
    }

    #[DataProvider('provideAutoMargins')]
    public function testBlockAutoMarginsUseRemainingRoomAfterSizeConstraints(string $css, float $x, float $width, string $parentDirection = 'ltr')
    {
        $session = (new HtmlRenderer())->createSession('<div style="width:100px;direction:'.$parentDirection.'"><div id="child" style="width:20px;height:10px;'.$css.'"></div></div>', new RenderingContext(200, 100, null, null, null, null, [], ''));
        $bounds = $session->render()->getBounds($session->getDocument()->querySelector('#child'))[0];
        $this->assertSame([$x, 0.0, $width, 10.0], [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
    }

    public static function provideAutoMargins(): iterable
    {
        yield 'both auto' => ['margin:auto', 40.0, 20.0];
        yield 'left auto' => ['margin-left:auto', 80.0, 20.0];
        yield 'right auto' => ['margin-right:auto', 0.0, 20.0];
        yield 'explicit left with auto right' => ['margin-left:2px;margin-right:auto', 2.0, 20.0];
        yield 'width auto consumes room' => ['width:auto;margin-inline:auto', 0.0, 100.0];
        yield 'max width before distribution' => ['width:auto;max-width:20px;margin-inline:auto', 40.0, 20.0];
        yield 'minimum width overflows without negative centering' => ['min-width:120px;margin-inline:auto', 0.0, 120.0];
        yield 'overflow does not negatively center LTR' => ['width:120px;margin-inline:auto;direction:ltr', 0.0, 120.0];
        yield 'RTL overflow uses containing direction' => ['width:120px;margin-inline:auto', -20.0, 120.0, 'rtl'];
        yield 'opposite child direction keeps containing rule' => ['width:120px;margin-inline:auto;direction:ltr', -20.0, 120.0, 'rtl'];
        yield 'inline block stays inline' => ['display:inline-block;vertical-align:top;margin-inline:auto', 0.0, 20.0];
        yield 'float auto margins remain zero' => ['float:left;margin-inline:auto', 0.0, 20.0];
    }

    public function testFieldsetShellAndLegendMoveTogetherWithAutoMargins()
    {
        $session = (new HtmlRenderer())->createSession('<div style="width:100px"><fieldset id="owner" style="width:20px;padding:0;border:1px solid;margin:0 auto"><legend id="legend" style="width:10px;height:5px;padding:0"></legend><div id="child" style="height:10px"></div></fieldset></div>', new RenderingContext(200, 100, null, null, null, null, [], ''));
        $result = $session->render();
        foreach (['owner' => [39.0, 0.0, 22.0, 16.0], 'legend' => [40.0, 0.0, 10.0, 5.0], 'child' => [40.0, 5.0, 20.0, 10.0]] as $id => $expected) {
            $bounds = $result->getBounds($session->getDocument()->querySelector('#'.$id))[0];
            $this->assertSame($expected, [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        }
    }

    public function testPositionedAutoMarginsKeepTheirExistingEquation()
    {
        $session = (new HtmlRenderer())->createSession('<div style="position:relative;width:100px;height:30px"><div id="child" style="position:absolute;left:0;right:0;width:20px;height:10px;margin:0 auto"></div></div>', new RenderingContext(200, 100, null, null, null, null, [], ''));
        $bounds = $session->render()->getBounds($session->getDocument()->querySelector('#child'))[0];
        $this->assertSame([40.0, 20.0], [$bounds->x, $bounds->width]);
    }

    public function testFlexItemsKeepTheirOwnAutoMarginDistribution()
    {
        $session = (new HtmlRenderer())->createSession('<div style="display:flex;width:100px"><div id="a" style="width:20px;height:10px;margin-left:auto"></div><div id="b" style="width:10px;height:10px"></div></div>', new RenderingContext(200, 100, null, null, null, null, [], ''));
        $result = $session->render();
        $this->assertSame(70.0, $result->getBounds($session->getDocument()->querySelector('#a'))[0]->x);
        $this->assertSame(90.0, $result->getBounds($session->getDocument()->querySelector('#b'))[0]->x);
    }

    #[DataProvider('provideRowDirections')]
    public function testFlexPhysicalRowDirectionDoesNotChangeLogicalReadingOrder(string $direction, string $axis, array $expected)
    {
        $session = (new HtmlRenderer())->createSession('<div style="display:flex;direction:'.$direction.';flex-direction:'.$axis.';width:100px;reading-flow:flex-flow"><i id="a" tabindex="0" style="width:20px;height:10px"></i><i id="b" tabindex="0" style="width:10px;height:10px"></i></div>', new RenderingContext(200, 100, null, null, null, null, [], ''));
        $document = $session->getDocument();
        $result = $session->render();
        $this->assertSame($expected, [$result->getBounds($document->querySelector('#a'))[0]->x, $result->getBounds($document->querySelector('#b'))[0]->x]);
        $session->focusNext();
        $this->assertSame('a', $session->getFocusedElement()->id);
        $session->focusNext();
        $this->assertSame('b', $session->getFocusedElement()->id);
    }

    public static function provideRowDirections(): iterable
    {
        yield 'LTR row' => ['ltr', 'row', [0.0, 20.0]];
        yield 'LTR reversed row' => ['ltr', 'row-reverse', [80.0, 70.0]];
        yield 'RTL row' => ['rtl', 'row', [80.0, 70.0]];
        yield 'RTL reversed row' => ['rtl', 'row-reverse', [0.0, 20.0]];
    }
}
