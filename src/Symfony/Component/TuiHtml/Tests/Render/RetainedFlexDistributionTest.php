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
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedFlexDistributionTest extends TestCase
{
    #[DataProvider('provideLayouts')]
    public function testFlexDistributionKeepsPhysicalRowsAndElementPositions(string $html, int $columns, string $expected, array $positions, Density $density)
    {
        $terminal = new VirtualTerminal($columns, 5);
        $tui = new Tui(null, $terminal);
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
        $document = $view->getDocument();
        $source = $document->saveHtml();
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $buffer = new ScreenBuffer($columns, 5);
            $buffer->write($terminal->consumeOutput());
            $this->assertSame($expected, rtrim(explode("\n", $buffer->getScreen())[0]));
            $result = $view->getSession()->render();
            $actual = [];
            foreach ($positions as $i => $position) {
                $actual[] = $result->getBounds($view->getById('c'.$i))[0]->x;
            }
            $this->assertSame($positions, $actual);
            $this->assertSame($document, $view->getDocument());
            $this->assertSame($source, $document->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function provideLayouts(): iterable
    {
        foreach (Density::cases() as $density) {
            yield 'between15:'.$density->value => ['<div style="display:flex;justify-content:space-between;gap:0ch"><span id="c0" style="flex-grow:0;">a</span><span id="c1" style="flex-grow:0;">b</span><span id="c2" style="flex-grow:0;">c</span></div>', 15, 'a      b      c', [0.0, 56.0, 112.0], $density];
            yield 'around15:'.$density->value => ['<div style="display:flex;justify-content:space-around;gap:0ch"><span id="c0" style="flex-grow:0;">a</span><span id="c1" style="flex-grow:0;">b</span><span id="c2" style="flex-grow:0;">c</span></div>', 15, '  a    b    c', [16.0, 56.0, 96.0], $density];
            yield 'evenly15:'.$density->value => ['<div style="display:flex;justify-content:space-evenly;gap:0ch"><span id="c0" style="flex-grow:0;">a</span><span id="c1" style="flex-grow:0;">b</span><span id="c2" style="flex-grow:0;">c</span></div>', 15, '   a   b   c', [24.0, 56.0, 88.0], $density];
            yield 'gap2:'.$density->value => ['<div style="display:flex;justify-content:space-between;gap:2ch"><span id="c0" style="flex-grow:0;">aaaa</span><span id="c1" style="flex-grow:0;">bbbb</span></div>', 10, 'aaaa  bbbb', [0.0, 48.0], $density];
            yield 'gap1:'.$density->value => ['<div style="display:flex;justify-content:space-evenly;gap:1ch"><span id="c0" style="flex-grow:0;">aaaa</span><span id="c1" style="flex-grow:0;">bbbb</span></div>', 9, 'aaaa bbbb', [0.0, 40.0], $density];
            yield 'betweenone:'.$density->value => ['<div style="display:flex;justify-content:space-between;gap:0ch"><span id="c0" style="flex-grow:0;">a</span></div>', 9, 'a', [0.0], $density];
            yield 'evenlyone:'.$density->value => ['<div style="display:flex;justify-content:space-evenly;gap:0ch"><span id="c0" style="flex-grow:0;">a</span></div>', 9, '    a', [32.0], $density];
            yield 'flex:'.$density->value => ['<div style="display:flex;justify-content:space-between;gap:0ch"><span id="c0" style="flex-grow:1;">a</span><span id="c1" style="flex-grow:1;">b</span></div>', 10, 'a    b', [0.0, 40.0], $density];
            yield 'auto-last:'.$density->value => ['<div style="display:flex;justify-content:space-evenly;gap:1ch"><span id="c0" style="flex-grow:0;">a</span><span id="c1" style="flex-grow:0;">b</span><span id="c2" style="flex-grow:0;margin-left:auto">c</span></div>', 10, 'a b      c', [0.0, 16.0, 72.0], $density];
            yield 'auto-both:'.$density->value => ['<div style="display:flex;justify-content:normal;gap:0ch"><span id="c0" style="flex-grow:0;margin-left:auto;margin-right:auto">a</span></div>', 7, '   a', [24.0], $density];
            yield 'auto-pair:'.$density->value => ['<div style="display:flex;justify-content:normal;gap:0ch"><span id="c0" style="flex-grow:0;margin-right:auto">a</span><span id="c1" style="flex-grow:0;margin-left:auto">b</span></div>', 7, 'a     b', [0.0, 48.0], $density];
            yield 'empty:'.$density->value => ['<div style="display:flex;justify-content:space-around;gap:0ch"></div>', 9, '', [], $density];
            yield 'aroundone:'.$density->value => ['<div style="display:flex;justify-content:space-around;gap:0ch"><span id="c0" style="flex-grow:0;">a</span></div>', 9, '    a', [32.0], $density];
        }
    }
}
