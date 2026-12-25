<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Paint;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class NativePositionedOrderTest extends TestCase
{
    #[DataProvider('provideOrders')]
    public function testAutoPositionedSiblingsPaintInSourceOrder(bool $underFirst, string $outerStyle = 'position:relative')
    {
        $under = '<div id="under" style="position:absolute;inset:0"><div id="line" style="border-top:1px solid"></div></div>';
        $over = '<div style="position:relative;display:flex;justify-content:center"><span id="word" style="background:black;padding:0 8px">or</span></div>';
        $result = new HtmlRenderer()->render('<!doctype html><style>html,body{margin:0}#outer{'.$outerStyle.';width:160px;height:16px}</style><div id="outer">'.($underFirst ? $under.$over : $over.$under).'</div>', new RenderingContext(160, 160));
        $operations = array_values(array_filter(array_column($result->getDisplayList()->getOperations(), 'type'), static fn (string $type): bool => \in_array($type, ['border', 'text'], true)));
        $this->assertSame($underFirst ? ['border', 'text'] : ['text', 'border'], $operations);
        $this->assertSame($underFirst ? 'word' : 'line', $result->getElementAt(80, .5)?->id);
    }

    public function testFlexOrderStillControlsOverlappingPositionedItems()
    {
        $result = new HtmlRenderer()->render('<!doctype html><style>html,body{margin:0}main{display:flex;width:100px}section{position:relative;width:100px;flex-shrink:0}#first{order:2}#second{order:1;left:100px}</style><main><section id="first">First</section><section id="second">Second</section></main>', new RenderingContext(300, 100));
        $this->assertSame(['Second', 'First'], array_column($result->getDisplayList()->getOperations(), 'text'));
    }

    public function testPositionedPaintFollowsSlotOrderInsteadOfLightDomOrder()
    {
        $result = new HtmlRenderer()->render(
            '<!doctype html><style>html,body{margin:0}</style>'
            .'<x-host style="display:block;position:relative;width:160px;height:16px">'
            .'<template shadowrootmode="open"><slot name="under"></slot><slot name="over"></slot></template>'
            .'<div slot="over" style="position:relative;display:flex;justify-content:center">'
            .'<span style="background:black;padding:0 8px">or</span></div>'
            .'<div slot="under" style="position:absolute;inset:0"><div style="border-top:1px solid"></div></div>'
            .'</x-host>',
            new RenderingContext(160, 160),
        );
        $operations = array_values(array_filter(array_column($result->getDisplayList()->getOperations(), 'type'), static fn (string $type): bool => \in_array($type, ['border', 'text'], true)));
        $this->assertSame(['border', 'text'], $operations);
    }

    #[DataProvider('provideColumnSpans')]
    public function testPositionedContentAroundAColumnSpannerPaintsInSourceOrder(string $spanner)
    {
        $result = new HtmlRenderer()->render('<!doctype html><style>html,body{margin:0}main{columns:2;width:200px}div,h2{position:relative;margin:0}</style><main><div>Before</div>'.$spanner.'<div>After</div></main>', new RenderingContext(300, 100));
        $this->assertSame(['Before', 'Span', 'After'], array_column($result->getDisplayList()->getOperations(), 'text'));
    }

    public static function provideColumnSpans(): iterable
    {
        yield 'spanner' => ['<h2 style="column-span:all">Span</h2>'];
        yield 'nested spanner' => ['<section><h2 style="column-span:all">Span</h2></section>'];
    }

    #[DataProvider('provideOrderedContainers')]
    public function testAbsoluteItemsUseZeroForOrderModifiedPainting(string $display, int $relativeOrder, array $expected)
    {
        $result = new HtmlRenderer()->render('<!doctype html><style>html,body{margin:0}main{display:'.$display.';position:relative}#absolute{position:absolute;order:'.($relativeOrder > 0 ? 9 : -9).'}#relative{position:relative;order:'.$relativeOrder.'}</style><main><div id="absolute">Absolute</div><div id="relative">Relative</div></main>', new RenderingContext(300, 100));
        $this->assertSame($expected, array_column($result->getDisplayList()->getOperations(), 'text'));
    }

    public static function provideOrderedContainers(): iterable
    {
        foreach (['flex', 'grid'] as $display) {
            yield $display.' positive' => [$display, 1, ['Absolute', 'Relative']];
            yield $display.' negative' => [$display, -1, ['Relative', 'Absolute']];
        }
    }

    public static function provideOrders(): iterable
    {
        yield 'absolute before relative' => [true];
        yield 'absolute after relative' => [false];
        yield 'isolated parent' => [true, 'isolation:isolate'];
        yield 'static parent' => [true, 'position:static'];
    }
}
