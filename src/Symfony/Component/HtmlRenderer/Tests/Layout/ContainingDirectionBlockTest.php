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

final class ContainingDirectionBlockTest extends TestCase
{
    #[DataProvider('provideChromeCases')]
    public function testNormalBlockUsesItsContainingDirection(string $direction, string $tag, string $css, string $hostCss, float $x, float $width)
    {
        $result = new HtmlRenderer()->render('<!doctype html><style>html,body{margin:0;font:16px/16px sans-serif}</style><main style="width:100px;direction:'.$direction.';'.$hostCss.'"><'.$tag.' id="subject" style="'.$css.'">X</'.$tag.'></main>', new RenderingContext(200, 100, null, null, null, null, [], ''));
        $element = $result->getDocument()->getElementById('subject');
        $bounds = $result->getBounds($element)[0];
        $this->assertSame($x, $bounds->x);
        $this->assertSame($width, $bounds->width);
    }

    public static function provideChromeCases(): iterable
    {
        yield 'ltr-child-rtl' => ['ltr', 'div', 'direction:rtl;max-width:10px', '', 0.0, 10.0];
        yield 'rtl-child-ltr' => ['rtl', 'div', 'direction:ltr;max-width:10px', '', 90.0, 10.0];
        yield 'rtl-explicit' => ['rtl', 'div', 'width:10px', '', 90.0, 10.0];
        yield 'rtl-auto' => ['rtl', 'div', 'width:auto', '', 0.0, 100.0];
        yield 'rtl-min-overflow' => ['rtl', 'div', 'min-width:150px', '', -50.0, 150.0];
        yield 'rtl-explicit-overflow' => ['rtl', 'div', 'width:150px', '', -50.0, 150.0];
        yield 'rtl-fixed-margins' => ['rtl', 'div', 'direction:ltr;width:10px;margin-left:20px;margin-right:30px', '', 60.0, 10.0];
        yield 'rtl-overflow-fixed-margins' => ['rtl', 'div', 'direction:ltr;width:150px;margin-left:20px;margin-right:30px', '', -80.0, 150.0];
        yield 'rtl-margins' => ['rtl', 'div', 'width:10px;margin-left:5px;margin-right:7px', '', 83.0, 10.0];
        yield 'rtl-left-auto' => ['rtl', 'div', 'width:10px;margin-left:auto', '', 90.0, 10.0];
        yield 'rtl-right-auto' => ['rtl', 'div', 'width:10px;margin-right:auto', '', 0.0, 10.0];
        yield 'rtl-both-auto' => ['rtl', 'div', 'width:10px;margin:auto', '', 45.0, 10.0];
        yield 'rtl-fractional' => ['rtl', 'div', 'max-width:10.25px', '', 89.75, 10.25];
        yield 'rtl-flow-root' => ['rtl', 'div', 'display:flow-root;width:10px', '', 90.0, 10.0];
        yield 'rtl-flex-owner' => ['rtl', 'div', 'display:flex;width:10px', '', 90.0, 10.0];
        yield 'rtl-grid-owner' => ['rtl', 'div', 'display:grid;width:10px', '', 90.0, 10.0];
        yield 'flex-excluded' => ['ltr', 'div', 'direction:rtl;width:10px;flex:none', 'display:flex;', 0.0, 10.0];
        yield 'grid-excluded' => ['ltr', 'div', 'direction:rtl;width:10px', 'display:grid;', 0.0, 10.0];
        yield 'rtl-flex-item-excluded' => ['rtl', 'div', 'direction:ltr;width:10px;flex:none', 'display:flex;', 90.0, 10.0];
        yield 'rtl-grid-item-excluded' => ['rtl', 'div', 'direction:ltr;width:10px', 'display:grid;justify-items:center;', 45.0, 10.0];
        yield 'rtl-right-float-excluded' => ['rtl', 'div', 'float:right;width:10px', '', 90.0, 10.0];
        yield 'float-excluded' => ['rtl', 'div', 'float:left;width:10px', '', 0.0, 10.0];
        yield 'absolute-excluded' => ['rtl', 'div', 'position:absolute;left:0;width:10px', 'position:relative;', 0.0, 10.0];
        yield 'fieldset' => ['rtl', 'fieldset', 'width:10px;min-width:0;margin:0;padding:0;border:0', '', 90.0, 10.0];
        yield 'overflow-hidden' => ['rtl', 'div', 'max-width:10px;overflow:hidden', '', 90.0, 10.0];
    }
}
