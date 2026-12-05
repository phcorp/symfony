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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class FlexAutoAlignmentTest extends TestCase
{
    #[DataProvider('provideAlignment')]
    public function testAutoUsesParentAlignmentWithoutChangingComputedValue(string $html, array $expected, bool $authoredAuto)
    {
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(200, 100, null, null, null, null, [], ''));
        $element = $session->getDocument()->querySelector('#p');
        $result = $session->render();
        $bounds = $result->getBounds($element)[0];
        $this->assertSame($expected, [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        if ($authoredAuto) {
            $this->assertSame('auto', $result->getComputedStyle($element)['align-self']);
        }
    }

    public function testStretchUsesParentWidthBeforeLayingOutPercentageDescendants()
    {
        $session = (new HtmlRenderer())->createSession('<div style="display:flex;flex-direction:column;width:100px;height:80px;align-items:stretch"><div id="p" style="height:10px;align-self:auto"><div id="nested" style="width:100%;height:5px"></div></div></div>', new RenderingContext(200, 100, null, null, null, null, [], ''));
        $result = $session->render();
        $this->assertSame(100.0, $result->getBounds($session->getDocument()->querySelector('#p'))[0]->width);
        $this->assertSame(100.0, $result->getBounds($session->getDocument()->querySelector('#nested'))[0]->width);
    }

    public static function provideAlignment(): iterable
    {
        yield 'row-absent' => ['<!doctype html><div style="display:flex;width:100px;height:80px;align-items:flex-end"><div id="p" style="width:20px;height:10px;"></div></div>', [0.0, 70.0, 20.0, 10.0], false];
        yield 'row-auto' => ['<!doctype html><div style="display:flex;width:100px;height:80px;align-items:flex-end"><div id="p" style="width:20px;height:10px;align-self:auto"></div></div>', [0.0, 70.0, 20.0, 10.0], true];
        yield 'row-explicit-start' => ['<div style="display:flex;width:100px;height:80px;flex-direction:row;align-items:flex-end"><div id="p" style="height:10px;width:20px;align-self:flex-start"></div></div>', [0.0, 0.0, 20.0, 10.0], false];
        yield 'column-auto' => ['<div style="display:flex;width:100px;height:80px;flex-direction:column;align-items:flex-end"><div id="p" style="height:10px;width:20px;align-self:auto"></div></div>', [80.0, 0.0, 20.0, 10.0], true];
        yield 'column-stretch-auto' => ['<div style="display:flex;width:100px;height:80px;flex-direction:column;align-items:stretch"><div id="p" style="height:10px;align-self:auto"></div></div>', [0.0, 0.0, 100.0, 10.0], true];
    }
}
