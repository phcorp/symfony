<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Css;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class LogicalOverflowTest extends TestCase
{
    #[DataProvider('provideAxes')]
    public function testLogicalOverflowUsesTheWritingModeAxis(string $mode, string $logical, string $physical, string $dimension, string $direction)
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>html,body{margin:0}#port{width:100px;height:50px;writing-mode:'.$mode.';direction:'.$direction.';'.$logical.':scroll}#child{'.$dimension.':300px}</style><div id="port"><div id="child"></div></div>', new RenderingContext(500, 500, null, null, null, new FontStyle('monospace', 16, 16), [], ''));
        $port = $session->getDocument()->querySelector('#port');
        $result = $session->render();
        $this->assertSame('scroll', $result->getComputedStyle($port)[$physical] ?? null);
        $scroll = $result->getScrollGeometry($port);
        $this->assertNotNull($scroll);
        if ('rtl' === $direction && 'width' === $dimension) {
            $this->assertSame(-200., $result->getBounds($session->getDocument()->querySelector('#child'))[0]->x);
            $physicalSession = (new HtmlRenderer())->createSession(str_replace($logical.':scroll', $physical.':scroll', $session->getDocument()->saveHtml()), $session->getContext());
            $physicalScroll = $physicalSession->render()->getScrollGeometry($physicalSession->getDocument()->querySelector('#port'));
            $this->assertNotNull($physicalScroll);
            $this->assertSame([$physicalScroll->maxX, $physicalScroll->maxY], [$scroll->maxX, $scroll->maxY]);
        } else {
            $this->assertGreaterThan(0., 'width' === $dimension ? $scroll->maxX : $scroll->maxY);
        }
    }

    public static function provideAxes(): iterable
    {
        foreach (['ltr', 'rtl'] as $direction) {
            yield ['horizontal-tb', 'overflow-inline', 'overflow-x', 'width', $direction];
            yield ['horizontal-tb', 'overflow-block', 'overflow-y', 'height', $direction];
            yield ['vertical-rl', 'overflow-inline', 'overflow-y', 'height', $direction];
            yield ['vertical-rl', 'overflow-block', 'overflow-x', 'width', $direction];
        }
    }

    public function testSupportsUsesTheSameKnownLogicalGrammar()
    {
        $parser = new \Symfony\Component\HtmlRenderer\Css\CssParser();
        foreach (['overflow-inline', 'overflow-block'] as $property) {
            foreach (['visible', 'hidden', 'clip', 'scroll', 'AUTO', 'inherit', 'initial', 'unset', 'revert', 'revert-layer', 'var(--mode)'] as $value) {
                $this->assertTrue($parser->supports('('.$property.':'.$value.')'), $property.':'.$value);
            }
            foreach (['diagonal', 'scroll hidden', 'var('] as $value) {
                $this->assertFalse($parser->supports('('.$property.':'.$value.')'), $property.':'.$value);
            }
        }
    }

    public function testLogicalAndPhysicalDeclarationsKeepTheirCascadeOrderAndInvalidFallback()
    {
        foreach ([
            ['overflow-inline:hidden;overflow-x:scroll', 'scroll'],
            ['overflow-x:scroll;overflow-inline:hidden', 'hidden'],
            ['overflow-inline:scroll;overflow-inline:diagonal', 'scroll'],
            ['overflow-inline:scroll!important;overflow-x:hidden', 'scroll'],
            ['--mode:scroll;overflow-inline:var(--mode)', 'scroll'],
            ['overflow-inline:scroll;overflow-inline:initial', 'visible'],
            ['overflow-inline:scroll;overflow-inline:unset', 'visible'],
        ] as [$css, $expected]) {
            $session = (new HtmlRenderer())->createSession('<!doctype html><style>#p{'.$css.'}</style><div id="p">X</div>', new RenderingContext(100, 100));
            $this->assertSame($expected, $session->render()->getComputedStyle($session->getDocument()->querySelector('#p'))['overflow-x'] ?? 'visible', $css);
        }
    }

    public function testSupportsControlsActualPaintAndPhysicalOverflowStillWorks()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>#p{color:red}@supports (overflow-inline:scroll){#p{color:lime}}#port{overflow-x:scroll;width:40px}#child{width:100px;height:10px}</style><p id="p">X</p><div id="port"><div id="child"></div></div>', new RenderingContext(200, 200));
        $result = $session->render();
        $this->assertSame('lime', $result->getComputedStyle($session->getDocument()->querySelector('#p'))['color']);
        $this->assertContains('#00ff00', array_column($result->getDisplayList()->getOperations(), 'color'));
        $this->assertSame(60., $result->getScrollGeometry($session->getDocument()->querySelector('#port'))->maxX);
    }
}
