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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Style\Direction;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\TextWidget;
use Symfony\Component\TuiHtml\Render\CellBuffer;
use Symfony\Component\TuiHtml\Widget\DocumentWidget;

class NativeRendererUniqueRegressionTest extends TestCase
{
    public function testSeeThroughBackgroundMatchesParametersWithoutChangingForegroundParameters()
    {
        $buffer = new CellBuffer(3, 1, false, true);
        $buffer->writeAnsiLines(["\x1b[48;2;0;0;255mA\x1b[48:2::0:0:255mB\x1b[1;48:2:0:0:255mC"], 0, 0, true, '48;2;0;0;255');
        $cells = iterator_to_array($buffer->getCoveredCells());
        self::assertSame(['A', 'B', 'C'], array_column($cells, 'text'));
        self::assertSame(['', '', ''], array_column($cells, 'background'));
        self::assertSame([0, 0, 1], array_column($cells, 'attributes'));

        $buffer = new CellBuffer(2, 1, false, true);
        $buffer->writeAnsiLines(["\x1b[38;2;41;0;0;41mD\x1b[38;5;41mE"], 0, 0, true, '41');
        $cells = iterator_to_array($buffer->getCoveredCells());
        self::assertSame(['D', 'E'], array_column($cells, 'text'));
        self::assertSame(['', ''], array_column($cells, 'background'));
        self::assertSame(['38;2;41;0;0', '38;5;41'], array_column($cells, 'foreground'), 'Not the parameters of a foreground.');
    }

    public function testEmptyNaturalInlineGridAndFlexContentHasTheBrowserZeroWidth()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0;font:16px/16px monospace}#grid{display:inline-grid;grid-template-columns:auto}#flex{display:inline-flex}</style><div id="grid"><span id="grid-empty"></span></div><div id="flex"><span id="flex-empty"></span></div>');
        $result = new HtmlRenderer()->render($document, new RenderingContext(320, 240));
        foreach (['grid', 'grid-empty', 'flex', 'flex-empty'] as $id) {
            self::assertSame(0.0, $result->getBounds($document->getElementById($id))[0]->width);
        }
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $root->setStyle(new Style()->withDirection(Direction::Horizontal));
        $root->add($empty = new TextWidget(''));
        $renderer->renderFrame($root, 20, 4);
        self::assertSame(1, $renderer->measureIntrinsicWidth($empty, 20, 4));
    }

    public function testPercentageWidthTracksItsActualContainingBlockAtTheSameViewport()
    {
        $session = new HtmlRenderer()->createSession('<div id="parent" style="width:20ch"><div id="child" style="box-sizing:border-box;width:50%;border:1px solid">a</div></div>', new RenderingContext(320, 80, null, null, null, null, [], ''));
        $widget = new DocumentWidget($session);
        $context = new RenderContext(40, 5);
        $narrow = $widget->render($context);
        $element = $session->getDocument()->getElementById('child');
        self::assertSame(10, AnsiUtils::visibleWidth(rtrim(AnsiUtils::stripAnsiCodes($narrow[0]))));
        self::assertSame(80.0, $session->render()->getBounds($element)[0]->width);
        $first = $session->render()->getDisplayList();
        self::assertSame($narrow, $widget->render($context));
        self::assertSame($first, $session->render()->getDisplayList());
        $session->getDocument()->getElementById('parent')->setAttribute('style', 'width:40ch');
        $wide = $widget->render($context);
        self::assertSame(20, AnsiUtils::visibleWidth(rtrim(AnsiUtils::stripAnsiCodes($wide[0]))));
        self::assertSame(160.0, $session->render()->getBounds($element)[0]->width);
        self::assertNotSame($first, $session->render()->getDisplayList());
        $session->getDocument()->getElementById('parent')->setAttribute('style', 'width:20ch');
        self::assertSame($narrow, $widget->render($context));
    }
}
