<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Tests\Render;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Exception\LogicException;
use Symfony\Component\Tui\Focus\FocusPolicyInterface;
use Symfony\Component\Tui\Render\ArrayLineBuffer;
use Symfony\Component\Tui\Render\ChromeApplier;
use Symfony\Component\Tui\Render\FrameWriterInterface;
use Symfony\Component\Tui\Render\LineBufferInterface;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Render\RendererInterface;
use Symfony\Component\Tui\Render\ScreenWriter;
use Symfony\Component\Tui\Render\WidgetRect;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Style\StyleSheet;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\TerminalInterface;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\InputWidget;
use Symfony\Component\Tui\Widget\TextWidget;

/**
 * A rendering backend written against the public API only, like one shipped in another package.
 */
final class ThirdPartyRendererTest extends TestCase
{
    public function testTheContractsUseNoInternalType()
    {
        $internal = [];
        foreach ([RendererInterface::class, FrameWriterInterface::class, FocusPolicyInterface::class, LineBufferInterface::class, ArrayLineBuffer::class, ChromeApplier::class, ScreenWriter::class] as $interface) {
            foreach ((new \ReflectionClass($interface))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                $types = [$method->getReturnType(), ...array_map(static fn (\ReflectionParameter $p) => $p->getType(), $method->getParameters())];
                foreach ($types as $type) {
                    foreach ($type instanceof \ReflectionUnionType || $type instanceof \ReflectionIntersectionType ? $type->getTypes() : [$type] as $named) {
                        if ($named instanceof \ReflectionNamedType && !$named->isBuiltin() && str_contains((string) (new \ReflectionClass($named->getName()))->getDocComment(), '@internal')) {
                            $internal[] = $interface.'::'.$method->getName().'(): '.$named->getName();
                        }
                    }
                }
            }
        }
        $this->assertSame([], $internal);
    }

    public function testAnotherRendererDrawsTheWidgetTree()
    {
        $terminal = new VirtualTerminal(20, 4);
        $renderer = new PlainRenderer();
        $tui = new Tui(null, $terminal, null, null, $renderer);
        $tui->setFrameWriter($writer = new PlainFrameWriter($terminal));
        $tui->add(new TextWidget('Hello'));
        $hidden = new InputWidget();
        $shown = new InputWidget();
        $renderer->refused = $hidden;
        $tui->add($hidden)->add($shown);
        $tui->start();
        $tui->processRender();

        $this->assertStringContainsString('[Hello]', $terminal->getOutput());
        $this->assertSame($shown, $tui->getFocusManager()->getFocus(), 'The focus policy of the renderer is asked.');
        $this->assertEquals(new WidgetRect(0, 0, 20, 1), $tui->getWidgetRect($renderer->drawn[0]));
        $tui->stop();
        $this->assertTrue($writer->closed);
    }

    public function testARendererThatFailsToTakeTheStyleSheetsLeavesThePreviousOneInPlace()
    {
        $tui = new Tui(new StyleSheet(), new VirtualTerminal(20, 4), null, null, $previous = new PlainRenderer());
        $tui->add($text = new TextWidget('Hello'));
        $failing = new PlainRenderer();
        $failing->failsToStyle = true;

        try {
            $tui->setRenderer($failing);
            $this->fail('The renderer fails.');
        } catch (\RuntimeException) {
        }

        $this->assertSame($previous, $tui->getRenderer());
        $tui->start();
        $tui->processRender();
        $this->assertSame([$text], $previous->drawn);
        $tui->stop();
    }

    public function testSelectingTheSelectedRendererAgainDoesNothing()
    {
        $tui = new Tui(new StyleSheet(), new VirtualTerminal(20, 4), null, null, $renderer = new PlainRenderer());
        $tui->addStyleSheet(new StyleSheet());

        $tui->setRenderer($renderer);

        $this->assertSame(2, $renderer->styleSheets, 'Its style sheets are not added again.');
    }

    public function testSelectingARendererKeepsTheFrameWriter()
    {
        $terminal = new VirtualTerminal(20, 4);
        $tui = new Tui(null, $terminal);
        $tui->setFrameWriter($writer = new PlainFrameWriter($terminal));
        $tui->setRenderer(new PlainRenderer());

        $this->assertSame($writer, $tui->getFrameWriter());
        $this->assertFalse($writer->closed);
    }

    public function testSelectingAFrameWriterClosesThePreviousOneOnce()
    {
        $terminal = new VirtualTerminal(20, 4);
        $tui = new Tui(null, $terminal);
        $this->assertInstanceOf(ScreenWriter::class, $tui->getFrameWriter(), 'The native writer by default.');
        $tui->setScrollOffset(2);
        $tui->setFrameWriter($previous = new PlainFrameWriter($terminal));
        $tui->setFrameWriter($previous);
        $this->assertFalse($previous->closed, 'Selected again, it is kept.');
        $tui->setFrameWriter($writer = new PlainFrameWriter($terminal));

        $this->assertTrue($previous->closed);
        $this->assertFalse($writer->closed);
        $this->assertSame(2, $writer->scrollOffset, 'It gets the scroll offset set before.');
        $this->assertSame($writer, $tui->getFrameWriter());
        $tui->start();
        $tui->stop();
        $this->assertTrue($writer->closed);
    }

    public function testAPreviousWriterThatFailsToCloseLeavesTheNewOneInPlace()
    {
        $terminal = new VirtualTerminal(20, 4);
        $tui = new Tui(null, $terminal);
        $tui->setFrameWriter($previous = new PlainFrameWriter($terminal));
        $previous->failsToClose = true;

        try {
            $tui->setFrameWriter($writer = new PlainFrameWriter($terminal));
            $this->fail('The previous writer fails.');
        } catch (\RuntimeException) {
        }

        $this->assertSame($writer, $tui->getFrameWriter());
    }

    public function testTheFrameWriterIsSelectedBeforeTheFirstStart()
    {
        $terminal = new VirtualTerminal(20, 4);
        $tui = new Tui(null, $terminal);
        $tui->start();
        $tui->stop();

        $this->expectException(LogicException::class);
        $tui->setFrameWriter(new PlainFrameWriter($terminal));
    }

    public function testWidgetsSeeTheFrameWriterOfTheTui()
    {
        $terminal = new VirtualTerminal(20, 4);
        $tui = new Tui(null, $terminal);
        $tui->add($text = new TextWidget('Hello'));
        $tui->setFrameWriter($writer = new PlainFrameWriter($terminal));

        $this->assertSame($writer, $text->getContext()?->getFrameWriter());
    }

    public function testStoppingGivesTheTerminalBackWhenTheWriterFails()
    {
        $terminal = new VirtualTerminal(20, 4);
        $tui = new Tui(null, $terminal, null, null, new PlainRenderer());
        $tui->setFrameWriter($writer = new PlainFrameWriter($terminal));
        $tui->start();
        $writer->failsToClose = true;
        $terminal->clearOutput();

        try {
            $tui->stop();
            $this->fail('The writer fails.');
        } catch (\RuntimeException) {
        }

        $this->assertStringContainsString("\x1b[?25h", $terminal->getOutput(), 'The cursor is shown again.');
        $this->assertFalse($tui->isRunning());
    }

    public function testARendererThatRefusesTheFocusedWidgetTakesTheFocusAway()
    {
        $tui = new Tui(null, new VirtualTerminal(20, 4));
        $tui->add($a = new InputWidget())->add($b = new InputWidget());
        $tui->setFocus($a);
        $renderer = new PlainRenderer();
        $renderer->refused = $a;

        $tui->setRenderer($renderer);

        $this->assertNull($tui->getFocusManager()->getFocus());
        $this->assertFalse($a->isFocused());
        $tui->handleInput("\x1b[17~"); // F6
        $this->assertSame($b, $tui->getFocusManager()->getFocus());
    }

    public function testAFocusedWidgetTheRendererNoLongerAllowsGetsNoInput()
    {
        $tui = new Tui(null, new VirtualTerminal(20, 4), null, null, $renderer = new PlainRenderer());
        $tui->add($input = new InputWidget())->add(new InputWidget());
        $tui->setFocus($input);
        $tui->handleInput('a');
        $this->assertSame('a', $input->getValue());

        // Like a widget the renderer hides, which it knows once it draws a frame
        $renderer->refused = $input;
        $tui->requestRender();
        $tui->processRender();
        $tui->handleInput('b');

        $this->assertSame('a', $input->getValue());
        $this->assertNull($tui->getFocusManager()->getFocus());
    }

    public function testADisabledFocusedWidgetLosesTheFocus()
    {
        $tui = new Tui(null, new VirtualTerminal(20, 4));
        $tui->add($input = new InputWidget())->add($next = new InputWidget());
        $tui->setFocus($input);

        $input->setState(AbstractWidget::STATE_DISABLED);
        $tui->handleInput('x');

        $this->assertNull($tui->getFocusManager()->getFocus());
        $this->assertSame('', $input->getValue());
        $tui->handleInput("\x1b[17~"); // F6
        $this->assertSame($next, $tui->getFocusManager()->getFocus());
    }

    public function testTheNativeRendererSelectedAgainDrawsTheSameFrame()
    {
        $draw = static function (bool $switch): string {
            $terminal = new VirtualTerminal(30, 6);
            $tui = new Tui(new StyleSheet()->addRule('.title', new Style()->withColor('green')->withBold(true)), $terminal);
            $tui->add(new TextWidget('Name')->addStyleClass('title'));
            $tui->add($input = new InputWidget());
            $input->setValue('Ada');
            if ($switch) {
                $tui->setRenderer(new PlainRenderer());
                $tui->setRenderer(new Renderer());
            }
            $tui->getFocusManager()->setFocus($input);
            $tui->start();
            $tui->processRender();
            $tui->stop();

            return $terminal->getOutput();
        };

        $this->assertSame($draw(false), $draw(true));
    }

    public function testAWidgetAddedBackIsDrawnAfresh()
    {
        $terminal = new VirtualTerminal(20, 4);
        $screen = new ScreenBuffer(20, 4);
        $tui = new Tui(null, $terminal);
        $tui->add($text = new TextWidget('Hello'));
        $tui->start();
        $tui->processRender();
        $screen->write($terminal->consumeOutput());
        $this->assertStringContainsString('Hello', $screen->getScreen());

        // Outside a tick, a change asks for the frame itself
        $tui->remove($text);
        $tui->requestRender();
        $tui->processRender();
        $screen->write($terminal->consumeOutput());
        $this->assertStringNotContainsString('Hello', $screen->getScreen());

        $text->setText('Bye');
        $tui->add($text);
        $tui->requestRender();
        $tui->processRender();
        $screen->write($terminal->consumeOutput());
        $tui->stop();

        $this->assertStringContainsString('Bye', $screen->getScreen());
    }
}

final class PlainRenderer implements RendererInterface, FocusPolicyInterface
{
    public ?AbstractWidget $refused = null;
    /** @var list<AbstractWidget> */
    public array $drawn = [];
    public int $styleSheets = 0;
    public bool $failsToStyle = false;

    public function addStyleSheet(StyleSheet $styleSheet): void
    {
        if ($this->failsToStyle) {
            throw new \RuntimeException('Not a stylesheet for this renderer.');
        }
        ++$this->styleSheets;
    }

    public function resolveElement(AbstractWidget $widget, string $element): Style
    {
        return new Style();
    }

    public function getWidgetRect(AbstractWidget $widget): ?WidgetRect
    {
        $row = array_search($widget, $this->drawn, true);

        return false === $row ? null : new WidgetRect($row, 0, 20, 1);
    }

    public function removeWidgetRect(AbstractWidget $widget): void
    {
        $this->drawn = array_filter($this->drawn, static fn (AbstractWidget $drawn): bool => $drawn !== $widget);
    }

    public function renderFrame(ContainerWidget $root, int $columns, int $rows): LineBufferInterface
    {
        $this->drawn = [];
        $lines = [];
        foreach ($root->all() as $widget) {
            if ($widget instanceof TextWidget) {
                $this->drawn[] = $widget;
                $lines[] = '['.$widget->getText().']';
            }
        }

        return new PlainLines($lines);
    }

    public function renderWidgetLines(AbstractWidget $widget, RenderContext $context): LineBufferInterface
    {
        return new PlainLines($widget->render($context));
    }

    public function renderWidgetLinesAt(AbstractWidget $widget, RenderContext $context, int $row, int $column): LineBufferInterface
    {
        return $this->renderWidgetLines($widget, $context);
    }

    public function resolveStyle(AbstractWidget $widget): Style
    {
        return new Style();
    }

    public function allowsFocus(AbstractWidget $widget): bool
    {
        return $widget !== $this->refused;
    }

    public function orderFocusCycle(array $widgets): array
    {
        return $widgets;
    }
}

final class PlainFrameWriter implements FrameWriterInterface
{
    public bool $closed = false;
    public bool $failsToClose = false;
    public int $scrollOffset = 0;
    private int $lineCount = 0;

    public function __construct(private readonly TerminalInterface $terminal)
    {
    }

    public function writeFrame(LineBufferInterface $lines): void
    {
        $this->terminal->write(implode("\r\n", $lines->toArray()));
        $this->lineCount = \count($lines);
    }

    public function reset(): void
    {
    }

    public function restart(): void
    {
    }

    public function close(): void
    {
        if ($this->failsToClose) {
            throw new \RuntimeException('The terminal went away.');
        }
        $this->closed = true;
    }

    public function setScrollOffset(int $offset): void
    {
        $this->scrollOffset = $offset;
    }

    public function getState(): array
    {
        return ['cursor_row' => max(0, $this->lineCount - 1), 'line_count' => $this->lineCount];
    }

    public function onTerminalHeightChange(int $previousRows, int $rows): void
    {
        $this->reset();
    }
}

/**
 * @implements \IteratorAggregate<int, string>
 */
final class PlainLines implements LineBufferInterface, \IteratorAggregate
{
    /**
     * @param list<string> $lines
     */
    public function __construct(private readonly array $lines)
    {
    }

    public function getLine(int $index): string
    {
        return $this->lines[$index];
    }

    public function slice(int $offset, int $length): array
    {
        return \array_slice($this->lines, $offset, $length);
    }

    public function toArray(): array
    {
        return $this->lines;
    }

    public function getMaxVisibleWidth(): int
    {
        return max(0, ...array_map('strlen', $this->lines));
    }

    public function count(): int
    {
        return \count($this->lines);
    }

    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->lines);
    }
}
