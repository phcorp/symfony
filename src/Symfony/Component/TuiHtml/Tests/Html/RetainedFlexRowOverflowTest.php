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
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class RetainedFlexRowOverflowTest extends TestCase
{
    public function testCenteredOverflowIsPaintedAboveAndBelowTheRow()
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            $terminal = new VirtualTerminal(20, 10);
            $tui = new Tui(null, $terminal);
            $view = \Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory::withoutDocumentSpacing()->build('<div style="padding-top: 3"><div style="display: flex; align-items: center; height: 1"><div>a<br>b<br>c<br>d<br>e</div><div>X</div></div></div>');
            $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
            $view->mount($tui);
            try {
                $tui->start();
                $tui->processRender();
                $buffer = new ScreenBuffer(20, 10);
                $buffer->write($terminal->getOutput());
                $this->assertSame(['', 'a', 'b', 'cX', 'd', 'e'], explode("\n", $buffer->getScreen()));
            } finally {
                $tui->stop();
            }
        }
    }

    public function testWrappedTextOverflowsBothEdgesOfACenteredRow()
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            $terminal = new VirtualTerminal(20, 10);
            $tui = new Tui(null, $terminal);
            $view = \Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory::withoutDocumentSpacing()->build('<div style="padding-top: 3"><div style="display: flex; align-items: center; height: 1"><div style="width: 1ch">a b c d e</div><div>X</div></div></div>');
            $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
            $view->mount($tui);
            try {
                $tui->start();
                $tui->processRender();
                $buffer = new ScreenBuffer(20, 10);
                $buffer->write($terminal->getOutput());
                $this->assertSame(['', 'a', 'b', 'cX', 'd', 'e'], explode("\n", $buffer->getScreen()));
            } finally {
                $tui->stop();
            }
        }
    }

    public function testVisibleFlexOverflowKeepsTheFilterOfItsAncestor()
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            $terminal = new VirtualTerminal(20, 10);
            $tui = new Tui(null, $terminal);
            $view = \Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory::withoutDocumentSpacing()->build('<div style="padding-top: 3; filter: grayscale(1)"><div style="display: flex; align-items: center; height: 1"><div style="color: red">a<br>b<br>c<br>d<br>e</div><div>X</div></div></div>');
            $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
            $view->mount($tui);
            try {
                $tui->start();
                $tui->processRender();
                $buffer = new ScreenBuffer(20, 10);
                $buffer->write($terminal->getOutput());
                $this->assertStringContainsString('a', $buffer->getScreen());
                $this->assertStringNotContainsString("\x1b[31m", $buffer->getStyledScreen());
                $this->assertStringContainsString("\x1b[38;2;54;54;54ma", $buffer->getStyledScreen());
                $this->assertStringNotContainsString("\x1b[38;2;255;0;0m", $buffer->getStyledScreen());
            } finally {
                $tui->stop();
            }
        }
    }

    #[DataProvider('clippingBoxes')]
    public function testFlexOverflowStopsAtAClippingAncestor(string $outer, string $rowStyle, array $expected)
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            $terminal = new VirtualTerminal(20, 10);
            $tui = new Tui(null, $terminal);
            $view = \Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory::withoutDocumentSpacing()->build('<div style="'.$outer.'"><div style="padding-top: 3"><div style="display: flex; align-items: center; height: 1; '.$rowStyle.'"><div>a<br>b<br>c<br>d<br>e</div><div>X</div></div></div></div>');
            $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
            $view->mount($tui);
            try {
                $tui->start();
                $tui->processRender();
                $buffer = new ScreenBuffer(20, 10);
                $buffer->write($terminal->getOutput());
                $this->assertSame($expected, explode("\n", $buffer->getScreen()));
            } finally {
                $tui->stop();
            }
        }
    }

    public static function clippingBoxes(): iterable
    {
        yield ['overflow: hidden; height: 4', '', ['', 'a', 'b', 'cX']];
        yield ['', 'overflow: hidden', ['', '', '', 'cX']];
        yield ['overflow: auto; height: 4; scrollbar-width: none', '', ['', 'a', 'b', 'cX']];
    }

    #[DataProvider('provideAlignments')]
    public function testAnItemTallerThanARowOfASetHeightOverflowsItAsAligned(string $align, string $row)
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            $terminal = new VirtualTerminal(20, 6);
            $tui = new Tui(null, $terminal);
            $view = \Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory::withoutDocumentSpacing()->build('<div style="display: flex; align-items: '.$align.'; height: 3em; border: 1px solid"><div id="tall">a<br>b<br>c<br>d<br>e</div><div>x</div></div><p>after</p>');
            $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
            $view->mount($tui);
            try {
                $tui->start();
                $tui->processRender();
                $buffer = new ScreenBuffer(20, 6);
                $buffer->write($terminal->consumeOutput());
                $this->assertSame($row, rtrim(explode("\n", $buffer->getScreen())[1]));
            } finally {
                $tui->stop();
            }
        }
    }

    public static function provideAlignments(): iterable
    {
        yield 'centered, over both sides' => ['center', '│cx                │'];
        yield 'at the start' => ['flex-start', '│ax                │'];
        yield 'at the end, over the top' => ['flex-end', '│ex                │'];
    }

    public function testBorderedAutoStretchUsesTheRowsCrossSize()
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([['a', ['   ┌─┐X', 'x  └a┘']], ['a<br>b', ['   ┌─┐X', 'x  └a┘', '    b']]] as [$content, $expected]) {
                $view = \Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory::withoutDocumentSpacing()->build('<div style="display: flex; height: 1"><div style="border: 1px solid; margin-left: 3ch">'.$content.'</div><div>X</div></div><p>x</p>');
                $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
                $source = $view->getDocument()->saveHtml();
                $lines = $view->getRoot()->render(new \Symfony\Component\Tui\Render\RenderContext(20, 6));
                $this->assertSame($expected, \array_slice(\array_map(static fn (string $line): string => rtrim(\Symfony\Component\Tui\Ansi\AnsiUtils::stripAnsiCodes($line)), iterator_to_array($lines)), 0, \count($expected)));
                $bounds = $view->getSession()->render()->getBounds($view->querySelector('div > div'))[0];
                $this->assertSame(32.0, $bounds->height);
                $this->assertSame($source, $view->getDocument()->saveHtml());
            }
        }
    }

    public function testExplicitFlexStartKeepsTheFormerNaturalBorderedRows()
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([['a', ['   ┌─┐X', 'x  │a│', '   └─┘']], ['a<br>b', ['   ┌─┐X', 'x  │a│', '   │b│', '   └─┘']]] as [$content, $expected]) {
                $view = \Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory::withoutDocumentSpacing()->build('<div style="display: flex; height: 1"><div style="align-self: flex-start; border: 1px solid; margin-left: 3ch">'.$content.'</div><div>X</div></div><p>x</p>');
                $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
                $source = $view->getDocument()->saveHtml();
                $lines = $view->getRoot()->render(new \Symfony\Component\Tui\Render\RenderContext(20, 6));
                $this->assertSame($expected, \array_slice(\array_map(static fn (string $line): string => rtrim(\Symfony\Component\Tui\Ansi\AnsiUtils::stripAnsiCodes($line)), iterator_to_array($lines)), 0, \count($expected)));
                $this->assertSame($source, $view->getDocument()->saveHtml());
            }
        }
    }

    public function testOverflowMutationDropsStalePaintAndHitRegions()
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            $terminal = new VirtualTerminal(20, 10);
            $tui = new Tui(null, $terminal);
            $view = \Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory::withoutDocumentSpacing()->build('<style>p { margin: 0 }</style><p>previous<br>previous<br>previous</p><div style="display: flex; align-items: center; height: 1"><p id="tall">a<br>b<br>c<br>d<br>e</p><div>X</div></div><p>after</p>');
            $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
            $tall = $view->querySelector('#tall');
            $previous = $view->querySelector('p');
            $previousSource = $view->getDocument()->saveHtml($previous);
            $view->mount($tui);
            try {
                $tui->start();
                $tui->processRender();
                $buffer = new ScreenBuffer(20, 10);
                $buffer->write($terminal->consumeOutput());
                $this->assertSame(['previous', 'arevious', 'brevious', 'cX', 'after', 'e'], explode("\n", $buffer->getScreen()));
                $this->assertSame($tall, $view->getSession()->render()->getElementAt(4, 88));
                $tui->requestRender();
                $tui->processRender();
                $buffer->write($terminal->consumeOutput());
                $this->assertSame(['previous', 'arevious', 'brevious', 'cX', 'after', 'e'], explode("\n", $buffer->getScreen()));
                $tall->textContent = 'z';
                $view->getSession()->invalidate();
                $tui->requestRender();
                $tui->processRender();
                $buffer->write($terminal->consumeOutput());
                $this->assertSame(['previous', 'previous', 'previous', 'zX', 'after'], explode("\n", $buffer->getScreen()));
                $result = $view->getSession()->render();
                // Only the root element is left there, which any point of the viewport outside the other boxes hits, like Chrome
                $this->assertSame($result->getDocument()->documentElement, $result->getElementAt(4, 88));
                $this->assertSame(16., $result->getBounds($tall)[0]->height);
                $this->assertSame($tall, $view->querySelector('#tall'));
                $this->assertSame($previous, $view->querySelector('p'));
                $this->assertSame($previousSource, $view->getDocument()->saveHtml($previous));
            } finally {
                $view->unmount();
                $tui->stop();
            }
        }
    }
}
