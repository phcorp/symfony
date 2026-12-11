<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Tests\Widget;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Ansi\Bidi;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Style\CursorShape;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\CollapsibleWidget;
use Symfony\Component\Tui\Widget\Editor\EditorRenderer;
use Symfony\Component\Tui\Widget\InputWidget;
use Symfony\Component\Tui\Widget\ParentInterface;
use Symfony\Component\Tui\Widget\TabItem;
use Symfony\Component\Tui\Widget\TabsWidget;
use Symfony\Component\Tui\Widget\TextWidget;

final class BidiConsumersTest extends TestCase
{
    protected function setUp(): void
    {
        // Whatever terminal runs the tests
        Bidi::setEnabled(true);
    }

    protected function tearDown(): void
    {
        Bidi::setEnabled(null);
    }

    #[RequiresPhpExtension('intl')]
    public function testWrappedChunksKeepTheFullLogicalParagraphLevel()
    {
        $source = 'אבג 12 a';
        $lines = self::editor($source, 4);
        self::assertSame([' גבא', 'a 12'], \array_slice($lines, 1, 2));
        foreach ($lines as $line) {
            self::assertSame(4, AnsiUtils::visibleWidth($line));
        }
    }

    #[RequiresPhpExtension('intl')]
    public function testInputMirrorsPunctuationWithoutChangingItsLogicalValue()
    {
        $input = new InputWidget();
        $input->setValue('שלום (עולם) 12');
        self::assertSame('>  12 (םלוע) םולש', rtrim(AnsiUtils::stripAnsiCodes($input->render(new RenderContext(40, 1))[0])));
        self::assertSame('שלום (עולם) 12', $input->getValue());
    }

    #[RequiresPhpExtension('intl')]
    public function testLinesRenderedOutsideOfAFrameFollowTheCurrentSetting()
    {
        $renderer = new Renderer();
        $widget = new TextWidget('> שלום abc');
        $line = static fn (): string => rtrim(AnsiUtils::stripAnsiCodes($renderer->renderWidgetLines($widget, new RenderContext(20, 1))->toArray()[0]));
        try {
            Bidi::setEnabled(false);
            self::assertSame('> שלום abc', $line());
            Bidi::setEnabled(true);
            $widget->invalidate();
            self::assertSame('> םולש abc', $line());
        } finally {
            Bidi::setEnabled(null);
        }
    }

    #[RequiresPhpExtension('intl')]
    public function testALineThatIsNotUtf8LeavesTheOthersOfItsWidgetReordered()
    {
        Bidi::setEnabled(true);
        try {
            $lines = self::frame(new TextWidget("> שלום abc\nab\xFFcd"));
            self::assertSame('> םולש abc', $lines[0]);
            self::assertStringStartsWith('ab', $lines[1]);
        } finally {
            Bidi::setEnabled(null);
        }
    }

    #[RequiresPhpExtension('intl')]
    public function testOtherWidgetsAreDrawnInVisualOrderAsLeftToRightParagraphs()
    {
        Bidi::setEnabled(true);
        try {
            $input = new InputWidget();
            $input->setValue('שלום world');
            self::assertSame(['> םולש abc', '>  world םולש'], self::frame(new TextWidget('> שלום abc'), $input));
            // Composed of the lines of their content, already in visual order, with their own text reordered
            $field = new InputWidget();
            $field->setValue('שלום world');
            self::assertSame(['▼ םולש', '> םולש abc'], self::frame(new CollapsibleWidget('שלום', new TextWidget('> שלום abc'), true)));
            self::assertSame(['▼ x', '>  world םולש'], self::frame(new CollapsibleWidget('x', $field, true)));
            $tabs = self::frame(new TabsWidget([new TabItem('a', 'שלום', new TextWidget('> שלום abc'))]));
            self::assertStringContainsString(' םולש ', $tabs[1]);
            self::assertContains('> םולש abc', $tabs);
        } finally {
            Bidi::setEnabled(null);
        }
        Bidi::setEnabled(false);
        try {
            self::assertSame(['> שלום abc'], self::frame(new TextWidget('> שלום abc')));
        } finally {
            Bidi::setEnabled(null);
        }
    }

    #[RequiresPhpExtension('intl')]
    public function testLinesOfWidgetsRenderedByAnotherWidgetAreNotReorderedAgain()
    {
        Bidi::setEnabled(true);
        try {
            $parent = new class(new TextWidget('> שלום abc')) extends AbstractWidget implements ParentInterface {
                public function __construct(private readonly AbstractWidget $child)
                {
                }

                public function all(): array
                {
                    return [$this->child];
                }

                public function render(RenderContext $context): array
                {
                    return ['header', ...$this->getContext()->renderWidget($this->child, $context)];
                }
            };
            self::assertSame(['header', '> םולש abc'], self::frame($parent));

            // Its own lines are reordered when the widgets it rendered gave nothing to reorder
            $parent = new class(new TextWidget('plain'), new TextWidget('> שלום abc')) extends AbstractWidget implements ParentInterface {
                public function __construct(private readonly AbstractWidget $child, private readonly AbstractWidget $measured)
                {
                }

                public function all(): array
                {
                    return [$this->child];
                }

                public function render(RenderContext $context): array
                {
                    $this->getContext()->renderWidget($this->measured->setStyle(new Style(hidden: true)), $context);

                    return ['> שלום', ...$this->getContext()->renderWidget($this->child, $context)];
                }
            };
            self::assertSame(['> םולש', 'plain'], self::frame($parent));

            // Whatever the lines of the widgets it rendered hold
            $parent = new class(new TextWidget('> שלום abc')) extends AbstractWidget implements ParentInterface {
                public function __construct(private readonly AbstractWidget $child)
                {
                }

                public function all(): array
                {
                    return [$this->child];
                }

                public function render(RenderContext $context): array
                {
                    return ['> שלום', ...$this->getContext()->renderWidget($this->child, $context)];
                }
            };
            self::assertSame(['> םולש', '> םולש abc'], self::frame($parent));
        } finally {
            Bidi::setEnabled(null);
        }
    }

    #[RequiresPhpExtension('intl')]
    public function testLinesOfWidgetsRenderedByAnotherWidgetAreNotReorderedAgainInsideItsLines()
    {
        // Indented, the lines of the widget rendered are not reordered again, its own are
        $parent = new class(new TextWidget('> שלום abc')) extends AbstractWidget implements ParentInterface {
            public function __construct(private readonly AbstractWidget $child)
            {
            }

            public function all(): array
            {
                return [$this->child];
            }

            public function render(RenderContext $context): array
            {
                $lines = $this->getContext()->renderWidget($this->child, $context->withColumns($context->getColumns() - 2));

                return ['> עולם', ...\array_map(static fn (string $line): string => '  '.$line, $lines)];
            }
        };
        self::assertSame(['> םלוע', '  > םולש abc'], self::frame($parent));

        // A line of its own like one of the widget it rendered, in visual order, is reordered
        $parent = new class(new TextWidget('> שלום')) extends AbstractWidget implements ParentInterface {
            public function __construct(private readonly AbstractWidget $child)
            {
            }

            public function all(): array
            {
                return [$this->child];
            }

            public function render(RenderContext $context): array
            {
                $lines = $this->getContext()->renderWidget($this->child, $context);

                return [...$lines, '> םולש'.substr($lines[0], \strlen('> םולש'))];
            }
        };
        self::assertSame(['> םולש', '> שלום'], self::frame($parent));
    }

    #[RequiresPhpExtension('intl')]
    public function testOwnLinesHoldingTheTextOfAWidgetRenderedBesideTheirOwnAreReordered()
    {
        $framed = static fn (string $title, AbstractWidget ...$children): AbstractWidget => new class($title, $children) extends AbstractWidget implements ParentInterface {
            /**
             * @param list<AbstractWidget> $children
             */
            public function __construct(private readonly string $title, private readonly array $children)
            {
            }

            public function all(): array
            {
                return $this->children;
            }

            public function render(RenderContext $context): array
            {
                $lines = [$this->title];
                $half = intdiv($context->getColumns() - 3, 2);
                $rendered = \array_map(fn (AbstractWidget $child): array => $this->getContext()->renderWidget($child, $context->withColumns($half)), $this->children);
                foreach ($rendered[0] as $i => $line) {
                    $lines[] = '│'.implode('│', \array_map(static fn (array $childLines): string => $childLines[$i] ?? '', $rendered)).'│';
                }

                return $lines;
            }
        };

        // A short line of the widget rendered, framed, found in the title: the title is still reordered
        self::assertSame(['▼ םלוע םולש', '│ש│'], self::frame($framed('▼ שלום עולם', new TextWidget('ש'))));
        self::assertSame(['▼ םלוע םולש', '│שלום│'], self::frame($framed('▼ שלום עולם', new TextWidget('םולש'))));
        // Lines holding those of several widgets rendered, and nothing else to reorder, are left as they are
        self::assertSame(['▼ םלוע', '│םולש│ש│'], self::frame($framed('▼ עולם', new TextWidget('שלום'), new TextWidget('ש'))));
    }

    public function testDisabledBidiLeavesBothConsumersInLogicalOrder()
    {
        Bidi::setEnabled(false);
        try {
            self::assertLogicalConsumers();
        } finally {
            Bidi::setEnabled(null);
        }
    }

    public function testAReorderingTerminalReceivesLogicalOrder()
    {
        $before = getenv('TERM_PROGRAM');
        putenv('TERM_PROGRAM=Apple_Terminal');
        Bidi::setEnabled(null);
        try {
            self::assertFalse(Bidi::isEnabled());
            self::assertLogicalConsumers();
        } finally {
            putenv(false === $before ? 'TERM_PROGRAM' : 'TERM_PROGRAM='.$before);
            Bidi::setEnabled(null);
        }
    }

    public function testUnavailableIntlKeepsTheExistingLogicalFallback()
    {
        if (class_exists(\IntlChar::class)) {
            self::markTestSkipped('This control runs on the actual no-Intl platform.');
        }
        Bidi::setEnabled(true);
        try {
            self::assertFalse(Bidi::isEnabled());
            self::assertLogicalConsumers();
        } finally {
            Bidi::setEnabled(null);
        }
    }

    private static function assertLogicalConsumers(): void
    {
        $input = new InputWidget();
        $input->setValue('שלום world');
        self::assertSame('> שלום world', rtrim(AnsiUtils::stripAnsiCodes($input->render(new RenderContext(20, 1))[0])));
        self::assertSame('שלום (עולם) 12', rtrim(self::editor('שלום (עולם) 12', 40)[1]));
        self::assertSame('שלום world', $input->getValue());
    }

    /**
     * @return list<string> The lines of the widgets drawn in a terminal, one under the other
     */
    private static function frame(AbstractWidget ...$widgets): array
    {
        $tui = new Tui(null, new VirtualTerminal(30, 12));
        foreach ($widgets as $widget) {
            $tui->add($widget);
        }
        $tui->start();
        try {
            $lines = [];
            foreach ($widgets as $widget) {
                array_push($lines, ...$widget->getContext()->renderWidget($widget, new RenderContext(30, 12)));
            }
        } finally {
            $tui->stop();
        }

        return array_values(array_filter(\array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), $lines), static fn (string $line): bool => '' !== $line));
    }

    private static function editor(string $source, int $columns): array
    {
        return \array_map(AnsiUtils::stripAnsiCodes(...), (new EditorRenderer())->render([$source], ['scroll_offset' => 0, 'scroll_row' => 0, 'visible_line_count' => 1, 'lines_above' => 0, 'lines_below' => 0], 0, 0, $columns, 10, false, false, CursorShape::Block, new Style()));
    }
}
