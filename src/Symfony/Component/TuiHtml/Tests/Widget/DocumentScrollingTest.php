<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Widget;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Event\InputEvent;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Widget\DocumentWidget;

final class DocumentScrollingTest extends TestCase
{
    public function testNativePagingAndManualWheelUseDeviceCellsWithoutStealingFocus()
    {
        [$session, $widget, $tui] = $this->application();
        try {
            $box = $session->getDocument()->getElementById('box');
            $focused = $session->getFocusedElement();
            $tui->handleInput("\x1b[6~");
            $this->assertSame([0.0, 32.0], $session->getScroll($box));
            $tui->handleInput("\x1b[5~");
            $this->assertSame([0.0, 0.0], $session->getScroll($box));
            $tui->handleInput("\x1b[C");
            $this->assertSame([16.0, 0.0], $session->getScroll($box));
            $tui->handleInput("\x1b[D");
            $this->assertSame([0.0, 0.0], $session->getScroll($box));
            $this->assertTrue($widget->handleWheelAt(0, 1, 1, 2));
            $this->assertSame([16.0, 16.0], $session->getScroll($box));
            $this->assertSame($focused, $session->getFocusedElement());
            $this->assertFalse($widget->handleWheelAt(100, 1, 1));
            $before = $session->render();
            $this->assertFalse($widget->handleWheelAt(0, 1, 0));
            $this->assertSame($before, $session->render());
        } finally {
            $tui->stop();
        }
    }

    public function testApplicationMouseCaptureCanForwardNativeInputIntoTheSameWheelPath()
    {
        [$session, $widget, $tui] = $this->application();
        $capture = static function (InputEvent $event) use ($widget): void {
            if ("\x1b[<65;2;1M" === $event->getData()) {
                $widget->handleWheelAt(0, 1, 1);
                $event->stopPropagation();
            }
        };
        try {
            $box = $session->getDocument()->getElementById('box');
            $tui->handleInput("\x1b[<65;2;1M");
            $this->assertSame([0.0, 0.0], $session->getScroll($box), 'The application owns physical mouse capture.');
            $tui->addListener($capture, 10);
            $tui->handleInput("\x1b[<65;2;1M");
            $this->assertSame([0.0, 16.0], $session->getScroll($box));
            $session->on('wheel', static fn ($event) => $event->preventDefault());
            $tui->handleInput("\x1b[<65;2;1M");
            $this->assertSame([0.0, 16.0], $session->getScroll($box));
        } finally {
            $tui->getEventDispatcher()->removeListener(InputEvent::class, $capture);
            $tui->stop();
        }
    }

    public function testAFullScreenPageScrollsItsViewportAndPaintsAOneColumnBar()
    {
        $paragraphs = '';
        for ($line = 1; $line <= 40; ++$line) {
            $paragraphs .= '<p>Line '.$line.'</p>';
        }
        $session = new HtmlRenderer()->createSession('<!DOCTYPE html><style>p{margin:0}</style>'.$paragraphs, new RenderingContext(400, 200));
        $widget = new DocumentWidget($session);
        $tui = new Tui(null, new VirtualTerminal(30, 8));
        $tui->add($widget);
        $tui->start();
        $tui->setFocus($widget);
        $tui->processRender();
        $root = $session->getDocument()->documentElement;
        $screen = static fn (): array => \array_map(AnsiUtils::stripAnsiCodes(...), $widget->render(new RenderContext(30, 8, null, null, true)));
        try {
            $lines = $screen();
            $this->assertCount(8, $lines);
            $this->assertSame('Line 1', rtrim(mb_substr($lines[0], 0, 29)));
            // The last column holds the bar of the viewport, beside the content
            $this->assertSame(['┃', '┃', '│', '│', '│', '│', '│', '│'], \array_map(static fn (string $line): string => mb_substr($line, 29), $lines));
            $this->assertTrue($widget->handleWheelAt(1, 1, 2));
            $this->assertSame([0.0, 32.0], $session->getScroll($root));
            $this->assertSame('Line 3', rtrim(mb_substr($screen()[0], 0, 29)));
            $tui->handleInput("\x1b[6~");
            $this->assertSame([0.0, 144.0], $session->getScroll($root));
            $this->assertSame('Line 10', rtrim(mb_substr($screen()[0], 0, 29)));
            $tui->handleInput("\x1b[5~");
            $this->assertSame([0.0, 32.0], $session->getScroll($root));
        } finally {
            $tui->stop();
        }
    }

    #[DataProvider('caretProfiles')]
    public function testTheTerminalEndCaretReservesAWholeCellInsideItsInput(Density $density, string $style, string $color)
    {
        $session = new HtmlRenderer()->createSession('<input style="width:4ch;border:0;padding:0;'.$style.'">', new RenderingContext(320, 128));
        $widget = new DocumentWidget($session);
        $widget->setMediaContext((new MediaContext())->withDensity($density));
        $context = new RenderContext(40, 8);
        $widget->render($context);
        $widget->setFocused(true);
        $widget->handleInput('ABCDE');
        $lines = $widget->render($context);
        $input = $session->getDocument()->querySelector('input');
        $geometry = $session->render()->getScrollGeometry($input);
        $carets = array_values(array_filter($session->render()->getDisplayList()->getOperations(), static fn ($operation) => 'caret' === $operation['type']));
        $caret = $carets[array_key_last($carets)];
        $this->assertSame(8.0, $caret['width']);
        $this->assertGreaterThanOrEqual($geometry->port->x, $caret['x']);
        $this->assertLessThanOrEqual($geometry->port->x + $geometry->port->width, $caret['x'] + $caret['width']);
        $this->assertSame($color, $caret['color']);
        $this->assertStringContainsString(AnsiUtils::CURSOR_MARKER_PREFIX.'1;'.$color."\x07", implode('', $lines));
    }

    public static function caretProfiles(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            yield $density->value.' default' => [$density, '', '#e5e5e5'];
            yield $density->value.' authored white' => [$density, 'color:#fff', '#ffffff'];
            yield $density->value.' overridden caret' => [$density, 'color:red;caret-color:blue', '#0000ff'];
        }
    }

    private function application(): array
    {
        $session = new HtmlRenderer()->createSession('<div id="box" style="width:10;height:4;overflow:auto"><button>Go</button><div style="width:30;height:12">Tail</div></div>', new RenderingContext(400, 200));
        $widget = new DocumentWidget($session);
        $tui = new Tui(null, new VirtualTerminal(50, 16));
        $tui->add($widget);
        $tui->start();
        $tui->setFocus($widget);
        $tui->processRender();

        return [$session, $widget, $tui];
    }
}
