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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class StickyTableCellTest extends TestCase
{
    public function testStickyCellsAreLimitedByTheTableInsteadOfTheShortRow()
    {
        $html = '<!doctype html><style>html,body{margin:0}#port{height:64px;overflow:auto}table{border-spacing:0;width:100px}td,th{padding:0;height:16px;font:16px/16px monospace}th{position:sticky;top:0;background:blue}</style><div id="port"><table><thead><tr><th>Header</th></tr></thead><tbody>';
        foreach (range(1, 8) as $i) {
            $html .= '<tr><td>'.$i.'</td></tr>';
        }
        $html .= '</tbody></table></div>';
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(200, 200, null, null, null, new FontStyle('monospace', 16, 16), [], ''));
        $port = $session->getDocument()->querySelector('#port');
        $th = $session->getDocument()->querySelector('th');
        $session->render();
        $session->scroll($port, 0, 64);
        $result = $session->render();
        $this->assertSame(64., $result->getScrollGeometry($port)->offsetY);
        $this->assertSame(0., $result->getBounds($th)[0]->y);
        $this->assertLessThan(0., $result->getBounds($th->parentElement)[0]->y);
    }

    public function testInternalTableBoxesShareTheTableLimitWithoutChangingScrollExtent()
    {
        foreach (['th', 'thead', 'thead tr', 'tbody tr:first-child td'] as $target) {
            $html = '<!doctype html><style>html,body{margin:0}#port{height:64px;overflow:auto}table{border-spacing:0;width:100px}td,th{padding:0;height:16px;font:16px/16px monospace}'.$target.'{position:sticky;top:0}</style><div id="port"><table><thead><tr><th>Header</th></tr></thead><tbody>';
            foreach (range(1, 8) as $i) {
                $html .= '<tr><td>'.$i.'</td></tr>';
            }
            $html .= '</tbody></table><div style="height:128px"></div></div>';
            $context = new RenderingContext(200, 300, null, null, null, new FontStyle('monospace', 16, 16), [], '');
            $session = (new HtmlRenderer())->createSession($html, $context);
            $document = $session->getDocument();
            $source = $document->saveHtml();
            $port = $document->querySelector('#port');
            $sticky = $port->querySelector($target);
            $initial = $session->render()->getScrollGeometry($port);
            $this->assertSame(208., $initial->maxY);
            foreach ([[64., 0.], [144., -16.], [160., -32.]] as [$offset, $expected]) {
                $session->scroll($port, 0, $offset);
                $result = $session->render();
                $this->assertSame($expected, $result->getBounds($sticky)[0]->y, $target);
                $this->assertSame($initial->maxY, $result->getScrollGeometry($port)->maxY);
                $this->assertSame($source, $document->saveHtml());
                $this->assertSame($sticky, $port->querySelector($target));
                $fresh = (new HtmlRenderer())->createSession($html, $context);
                $freshPort = $fresh->getDocument()->querySelector('#port');
                $fresh->scroll($freshPort, 0, $offset);
                $this->assertSame($expected, $fresh->render()->getBounds($freshPort->querySelector($target))[0]->y, 'fresh '.$target);
            }
        }
    }

    public function testNormalCellDescendantsKeepTheirOwnContainingBlockAndNearestPort()
    {
        foreach ([['visible', 64, 80., -32.], ['hidden', 32, 64., -64.]] as [$overflow, $height, $offset, $expected]) {
            $css = 'html,body{margin:0}#port{height:64px;overflow:auto}table{border-spacing:0;width:100px}td{height:160px;padding:0;vertical-align:top}#bound{height:'.$height.'px;overflow:'.$overflow.'}#sticky{position:sticky;top:0;height:16px}';
            $session = (new HtmlRenderer())->createSession('<!doctype html><style>'.$css.'</style><div id="port"><table><tbody><tr><td><div id="bound"><div id="sticky">X</div></div></td></tr></tbody></table><div style="height:128px"></div></div>', new RenderingContext(200, 300, null, null, null, new FontStyle('monospace', 16, 16), [], ''));
            $port = $session->getDocument()->querySelector('#port');
            $session->scroll($port, 0, $offset);
            $result = $session->render();
            $this->assertSame($expected, $result->getBounds($session->getDocument()->querySelector('#sticky'))[0]->y);
            if ('hidden' === $overflow) {
                $this->assertSame(0., $result->getScrollGeometry($session->getDocument()->querySelector('#bound'))->maxY);
            }
        }
    }
}
