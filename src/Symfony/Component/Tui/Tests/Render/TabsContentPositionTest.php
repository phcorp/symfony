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
use Symfony\Component\Tui\Style\Padding;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\ContainerWidget;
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
            $rows = array_map(static fn (array $row): string => rtrim(implode('', array_column($row, 'char'))), $cells);
            self::assertContains('Custom', $rows, implode("\n", $rows));
            $rect = $tui->getWidgetRect($marker);
            self::assertNotNull($rect);
            self::assertSame('Z', $cells[$rect->row][$rect->col]['char']);
        } finally {
            $tui->stop();
        }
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
