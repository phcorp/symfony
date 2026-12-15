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
use Symfony\Component\TuiHtml\Widget\DocumentWidget;

class NativeRendererUniqueRegressionTest extends TestCase
{
    public function testEmptyNaturalInlineGridAndFlexContentHasTheBrowserZeroWidth()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0;font:16px/16px monospace}#grid{display:inline-grid;grid-template-columns:auto}#flex{display:inline-flex}</style><div id="grid"><span id="grid-empty"></span></div><div id="flex"><span id="flex-empty"></span></div>');
        $result = new HtmlRenderer()->render($document, new RenderingContext(320, 240));
        foreach (['grid', 'grid-empty', 'flex', 'flex-empty'] as $id) {
            $this->assertSame(0.0, $result->getBounds($document->getElementById($id))[0]->width);
        }
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $root->setStyle(new Style()->withDirection(Direction::Horizontal));
        $root->add($empty = new TextWidget(''));
        $renderer->renderFrame($root, 20, 4);
        $this->assertSame(1, $renderer->measureIntrinsicWidth($empty, 20, 4));
    }

    public function testPercentageWidthTracksItsActualContainingBlockAtTheSameViewport()
    {
        $session = new HtmlRenderer()->createSession('<div id="parent" style="width:20ch"><div id="child" style="box-sizing:border-box;width:50%;border:1px solid">a</div></div>', new RenderingContext(320, 80, null, null, null, null, [], ''));
        $widget = new DocumentWidget($session);
        $context = new RenderContext(40, 5);
        $narrow = $widget->render($context);
        $element = $session->getDocument()->getElementById('child');
        $this->assertSame(10, AnsiUtils::visibleWidth(rtrim(AnsiUtils::stripAnsiCodes($narrow[0]))));
        $this->assertSame(80.0, $session->render()->getBounds($element)[0]->width);
        $first = $session->render()->getDisplayList();
        $this->assertSame($narrow, $widget->render($context));
        $this->assertSame($first, $session->render()->getDisplayList());
        $session->getDocument()->getElementById('parent')->setAttribute('style', 'width:40ch');
        $wide = $widget->render($context);
        $this->assertSame(20, AnsiUtils::visibleWidth(rtrim(AnsiUtils::stripAnsiCodes($wide[0]))));
        $this->assertSame(160.0, $session->render()->getBounds($element)[0]->width);
        $this->assertNotSame($first, $session->render()->getDisplayList());
        $session->getDocument()->getElementById('parent')->setAttribute('style', 'width:20ch');
        $this->assertSame($narrow, $widget->render($context));
    }
}
