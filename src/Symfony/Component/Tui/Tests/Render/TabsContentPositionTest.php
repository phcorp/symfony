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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Style\Border;
use Symfony\Component\Tui\Style\Direction;
use Symfony\Component\Tui\Style\Padding;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\CollapsibleWidget;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\ParentInterface;
use Symfony\Component\Tui\Widget\TabItem;
use Symfony\Component\Tui\Widget\TabPosition;
use Symfony\Component\Tui\Widget\TabsWidget;
use Symfony\Component\Tui\Widget\TextWidget;

final class TabsContentPositionTest extends TestCase
{
    #[DataProvider('positions')]
    public function testTrackedContentAndDescendantsMatchPaintAcrossCachedMovesResizeAndTabSwitches(TabPosition $position, bool $chrome)
    {
        $terminal = new VirtualTerminal(40, 25);
        $tui = new Tui(null, $terminal);
        $prefix = new TextWidget('Before');
        $tui->add($prefix);
        $tabs = new TabsWidget([], $position);
        if ($chrome) {
            $tabs->setStyle((new Style())->withPadding(Padding::all(1))->withBorder(Border::all(1, 'none')));
        }
        $content = (new ContainerWidget())->setLabel('First')->setStyle((new Style())->withPadding(Padding::all(1)));
        $content->add($marker = new class('Z') extends TextWidget {
            public int $renders = 0;

            public function render(RenderContext $context): array
            {
                ++$this->renders;

                return parent::render($context);
            }
        });
        $second = (new ContainerWidget())->setLabel('Second');
        $second->add($other = new TextWidget('Y'));
        $tabs->add($content)->add($second);
        $tui->add($tabs);
        $screen = new ScreenBuffer(40, 25);
        $tui->start();
        try {
            $check = static function (ContainerWidget $parent, TextWidget $child, string $character) use ($tui, $terminal, &$screen): void {
                $tui->processRender();
                $screen->write($terminal->consumeOutput());
                $outer = $tui->getWidgetRect($parent);
                $inner = $tui->getWidgetRect($child);
                self::assertNotNull($outer);
                self::assertNotNull($inner);
                self::assertTrue($outer->contains($inner->row, $inner->col));
                self::assertSame(1, $inner->rows);
                self::assertSame($character, $screen->getCells()[$inner->row][$inner->col]['char']);
            };
            $check($content, $marker, 'Z');
            $firstRow = $tui->getWidgetRect($marker)->row;
            $renders = $marker->renders;
            $tui->requestRender();
            $check($content, $marker, 'Z');
            self::assertSame($firstRow, $tui->getWidgetRect($marker)->row);
            self::assertSame($renders, $marker->renders);
            $tabs->setPosition(match ($position) {
                TabPosition::Top => TabPosition::Bottom,
                TabPosition::Bottom => TabPosition::Top,
                TabPosition::Left => TabPosition::Right,
                TabPosition::Right => TabPosition::Left,
            });
            $tui->requestRender();
            $check($content, $marker, 'Z');
            self::assertSame($renders, $marker->renders);
            $firstRow = $tui->getWidgetRect($marker)->row;
            $prefix->setText("Before\nAgain");
            $tui->requestRender();
            $check($content, $marker, 'Z');
            self::assertSame($firstRow + 1, $tui->getWidgetRect($marker)->row);
            self::assertSame($renders, $marker->renders);
            $terminal->simulateResize(50, 28);
            $screen = new ScreenBuffer(50, 28);
            $check($content, $marker, 'Z');
            self::assertGreaterThan($renders, $marker->renders);
            $tabs->setActiveTab(1);
            $tui->requestRender();
            $check($second, $other, 'Y');
            $tabs->setActiveTab(0);
            $tui->requestRender();
            $check($content, $marker, 'Z');
        } finally {
            $tui->stop();
        }
    }

    public function testOverriddenRenderIsHonoredAndParentRenderKeepsContentTracked()
    {
        $terminal = new VirtualTerminal(30, 8);
        $tui = new Tui(null, $terminal);
        $tabs = new class([], TabPosition::Top) extends TabsWidget {
            public function render(RenderContext $context): array
            {
                $lines = parent::render($context);
                $lines[0] = 'Custom';

                return $lines;
            }
        };
        $content = (new ContainerWidget())->setLabel('First');
        $content->add($marker = new TextWidget('Z'));
        $tabs->add($content);
        $tui->add($tabs);
        $screen = new ScreenBuffer(30, 8);
        $tui->start();
        try {
            $tui->processRender();
            $screen->write($terminal->consumeOutput());
            $cells = $screen->getCells();
            $rows = \array_map(static fn (array $row): string => rtrim(implode('', array_column($row, 'char'))), $cells);
            self::assertContains('Custom', $rows, implode("\n", $rows));
            $rect = $tui->getWidgetRect($marker);
            self::assertNotNull($rect);
            self::assertSame('Z', $cells[$rect->row][$rect->col]['char']);
        } finally {
            $tui->stop();
        }
    }

    #[DataProvider('chromes')]
    public function testCollapsibleContentIsTrackedWhereItIsDrawn(bool $chrome)
    {
        $terminal = new VirtualTerminal(30, 12);
        $tui = new Tui(null, $terminal);
        $tui->add($prefix = new TextWidget('Before'));
        $content = (new ContainerWidget())->setStyle((new Style())->withPadding(Padding::all(1)));
        $content->add($marker = new TextWidget('Z'));
        $collapsible = new CollapsibleWidget('Title', $content, true);
        if ($chrome) {
            $collapsible->setStyle((new Style())->withPadding(Padding::all(1))->withBorder(Border::all(1, 'none')));
        }
        $tui->add($collapsible);
        $screen = new ScreenBuffer(30, 12);
        $tui->start();
        try {
            $check = static function () use ($tui, $terminal, $screen, $content, $marker): void {
                $tui->processRender();
                $screen->write($terminal->consumeOutput());
                $outer = $tui->getWidgetRect($content);
                $inner = $tui->getWidgetRect($marker);
                self::assertNotNull($outer);
                self::assertNotNull($inner);
                self::assertTrue($outer->contains($inner->row, $inner->col));
                self::assertSame('Z', $screen->getCells()[$inner->row][$inner->col]['char']);
            };
            $check();
            $row = $tui->getWidgetRect($marker)->row;
            $prefix->setText("Before\nAgain");
            $tui->requestRender();
            $check();
            self::assertSame($row + 1, $tui->getWidgetRect($marker)->row);
            $collapsible->collapse();
            $tui->requestRender();
            $tui->processRender();
            self::assertNull($tui->getWidgetRect($marker));
            $collapsible->expand();
            $tui->requestRender();
            $check();
        } finally {
            $tui->stop();
        }
    }

    public function testContentOfAWidgetWhoseChromeIsClampedIsTrackedWhereItIsDrawn()
    {
        $terminal = new VirtualTerminal(9, 12);
        $tui = new Tui(null, $terminal);
        $row = (new ContainerWidget())->setStyle((new Style())->withDirection(Direction::Horizontal));
        $markers = [];
        foreach (['A', 'B', 'C'] as $text) {
            // 3 columns for 2 of border and 2 of padding: the padding is left out to keep a column for the content
            $tabs = new TabsWidget([new TabItem('t', 'T', (new ContainerWidget())->add($markers[] = new TextWidget($text)))]);
            $tabs->setStyle((new Style())->withPadding(new Padding(0, 1, 0, 1))->withBorder(Border::all(1, 'none')));
            $row->add($tabs);
        }
        $tui->add($row);
        $screen = new ScreenBuffer(9, 12);
        $tui->start();
        try {
            $tui->processRender();
            $screen->write($terminal->consumeOutput());
            foreach ($markers as $marker) {
                $rect = $tui->getWidgetRect($marker);
                self::assertNotNull($rect);
                self::assertSame($marker->getText(), $screen->getCells()[$rect->row][$rect->col]['char']);
            }
        } finally {
            $tui->stop();
        }
    }

    public function testNestedContentIsTrackedWithoutBeingRenderedTwice()
    {
        $terminal = new VirtualTerminal(40, 20);
        $tui = new Tui(null, $terminal);
        $tui->add(new TextWidget('Before'));
        $marker = new TextWidget('Z');
        $tabs = new class([new TabItem('a', 'A', (new ContainerWidget())->add($marker))]) extends TabsWidget {
            public int $renders = 0;

            public function render(RenderContext $context): array
            {
                ++$this->renders;

                return parent::render($context);
            }
        };
        $tabs->setStyle((new Style())->withPadding(Padding::all(1)));
        $collapsible = new CollapsibleWidget('Title', new CollapsibleWidget('Inner', $tabs, true), true);
        $collapsible->setStyle((new Style())->withBorder(Border::all(1, 'none')));
        $tui->add($collapsible);
        $screen = new ScreenBuffer(40, 20);
        $tui->start();
        try {
            foreach (['Z', 'Y', 'X'] as $character) {
                $marker->setText($character);
                $renders = $tabs->renders;
                $tui->requestRender();
                $tui->processRender();
                $screen->write($terminal->consumeOutput());
                self::assertSame($renders + 1, $tabs->renders);
                $rect = $tui->getWidgetRect($marker);
                self::assertNotNull($rect);
                self::assertSame($character, $screen->getCells()[$rect->row][$rect->col]['char']);
                self::assertTrue($tui->getWidgetRect($tabs)->contains($rect->row, $rect->col));
            }
        } finally {
            $tui->stop();
        }
    }

    #[DataProvider('measured')]
    public function testContentOfAWidgetRenderedWithoutAPositionIsNotTracked(bool $measured)
    {
        $terminal = new VirtualTerminal(30, 12);
        $tui = new Tui(null, $terminal);
        $root = new ContainerWidget();
        $root->add(new TextWidget('Before'));
        $content = (new ContainerWidget())->add($marker = new TextWidget('Z'));
        // Its lines drawn under some of its own: where the widget it rendered is drawn is not known
        $root->add(new class(new CollapsibleWidget('Title', $content, true)) extends AbstractWidget implements ParentInterface {
            public function __construct(private readonly AbstractWidget $child)
            {
            }

            public function all(): array
            {
                return [$this->child];
            }

            public function render(RenderContext $context): array
            {
                return ['header', 'header', ...$this->getContext()->renderWidget($this->child, $context)];
            }
        });
        if ($measured) {
            // A sibling filling the rows: the others are measured first, without their positions
            $root->add((new ContainerWidget())->expandVertically(true)->add(new TextWidget('fill')));
        }
        $tui->add($root);
        $tui->start();
        try {
            $tui->processRender();
            self::assertNull($tui->getWidgetRect($content));
            self::assertNull($tui->getWidgetRect($marker));
        } finally {
            $tui->stop();
        }
    }

    #[DataProvider('nestedUnderUnknownPosition')]
    public function testWidgetsUnderAContainerDrawnWhereItsPositionIsNotKnownAreNotTracked(string $nested, bool $measured)
    {
        $terminal = new VirtualTerminal(30, 20);
        $tui = new Tui(null, $terminal);
        $root = new ContainerWidget();
        $root->add(new TextWidget('Before'));
        $marker = new TextWidget('Z');
        $inner = match ($nested) {
            'tabs' => new TabsWidget([new TabItem('i', 'I', (new ContainerWidget())->add($marker))]),
            'collapsible' => new CollapsibleWidget('In', (new ContainerWidget())->add($marker), true),
            'text' => $marker,
        };
        // A container drawn under a line of the widget rendering it, itself drawn where it is known or not
        $root->add(self::underHeader((new ContainerWidget())->add($inner)));
        $root->add(self::underHeader(new TabsWidget([new TabItem('o', 'O', (new ContainerWidget())->add($other = new TextWidget('Y')))])));
        if ($measured) {
            $root->add((new ContainerWidget())->expandVertically(true)->add(new TextWidget('fill')));
        }
        $tui->add($root);
        $tui->start();
        try {
            for ($frame = 0; $frame < 2; ++$frame) {
                $tui->requestRender();
                $tui->processRender();
                self::assertNull($tui->getWidgetRect($inner));
                self::assertNull($tui->getWidgetRect($marker));
                self::assertNull($tui->getWidgetRect($other));
            }
        } finally {
            $tui->stop();
        }
    }

    public function testWidgetsUnderAWidgetMeasuredForItsWidthAndDrawnWhereItsPositionIsNotKnownAreNotTracked()
    {
        $terminal = new VirtualTerminal(30, 12);
        $tui = new Tui(null, $terminal);
        $content = (new ContainerWidget())->add($marker = new TextWidget('Z'));
        // Measured for its width first, then drawn from the lines the measure left in the cache of the tabs
        $wrapper = self::underHeader(new TabsWidget([new TabItem('a', 'A', $content)]));
        $wrapper->setStyle((new Style())->withFlex(0));
        $row = (new ContainerWidget())->setStyle((new Style())->withDirection(Direction::Horizontal))->add($wrapper);
        $tui->add(new TextWidget('Before'));
        $tui->add($row);
        $tui->start();
        try {
            $tui->processRender();
            self::assertNull($tui->getWidgetRect($content));
            self::assertNull($tui->getWidgetRect($marker));
        } finally {
            $tui->stop();
        }
    }

    #[DataProvider('nestedUnderUnknownPosition')]
    public function testWidgetsDrawnWhereTheirPositionIsKnownThenWhereItIsNotAreForgotten(string $nested, bool $measured)
    {
        $terminal = new VirtualTerminal(30, 20);
        $tui = new Tui(null, $terminal);
        $root = new ContainerWidget();
        $root->add(new TextWidget('Before'));
        $marker = new TextWidget('Z');
        $inner = match ($nested) {
            'tabs' => new TabsWidget([new TabItem('i', 'I', (new ContainerWidget())->add($marker))]),
            'collapsible' => new CollapsibleWidget('In', (new ContainerWidget())->add($marker), true),
            'text' => $marker,
        };
        $child = (new ContainerWidget())->add($inner);
        // Draws its child at a position it tells, then in lines of its own
        $root->add($switching = new class($child) extends AbstractWidget implements ParentInterface {
            public bool $positioned = true;

            public function __construct(private readonly AbstractWidget $child)
            {
            }

            public function all(): array
            {
                return [$this->child];
            }

            public function render(RenderContext $context): array
            {
                if ($this->positioned) {
                    return ['header', ...$this->getContext()->renderWidgetAt($this->child, $context, 1, 0)];
                }

                return ['header', 'header', ...$this->getContext()->renderWidget($this->child, $context)];
            }
        });
        if ($measured) {
            $root->add((new ContainerWidget())->expandVertically(true)->add(new TextWidget('fill')));
        }
        $tui->add($root);
        $tui->start();
        try {
            $tui->processRender();
            self::assertNotNull($tui->getWidgetRect($child));
            self::assertNotNull($tui->getWidgetRect($marker));
            $switching->positioned = false;
            $switching->invalidate();
            for ($frame = 0; $frame < 2; ++$frame) {
                $tui->requestRender();
                $tui->processRender();
                self::assertNull($tui->getWidgetRect($child));
                self::assertNull($tui->getWidgetRect($inner));
                self::assertNull($tui->getWidgetRect($marker));
            }
        } finally {
            $tui->stop();
        }
    }

    public static function nestedUnderUnknownPosition(): iterable
    {
        foreach (['tabs', 'collapsible', 'text'] as $nested) {
            yield $nested => [$nested, false];
            yield $nested.' measured first' => [$nested, true];
        }
    }

    private static function underHeader(AbstractWidget $child): AbstractWidget
    {
        return new class($child) extends AbstractWidget implements ParentInterface {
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
    }

    public static function measured(): iterable
    {
        yield 'drawn' => [false];
        yield 'measured first' => [true];
    }

    public static function chromes(): iterable
    {
        yield 'plain' => [false];
        yield 'chrome' => [true];
    }

    public static function positions(): iterable
    {
        foreach (TabPosition::cases() as $position) {
            foreach ([false, true] as $chrome) {
                yield $position->value.' '.($chrome ? 'chrome' : 'plain') => [$position, $chrome];
            }
        }
    }
}
