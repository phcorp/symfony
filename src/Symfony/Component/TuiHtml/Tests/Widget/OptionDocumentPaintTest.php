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
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;

class OptionDocumentPaintTest extends TestCase
{
    #[DataProvider('provideModes')]
    public function testAuthoredNativeOptionMarksPreserveHiddenAdvances(Density $density, bool $listbox)
    {
        $view = new HtmlBuilder()->build('<style>option::checkmark{content:"*";margin-right:1ch}</style><select'.($listbox ? ' size="3"' : '').'><option>a</option><option selected>b</option><option>c</option></select>');
        $widget = $view->getRoot()->setMediaContext(new MediaContext(30, 10, ColorScheme::Dark, $density, false, false, false, new CellSize(8, 16)))->setDensity($density);
        $select = $view->querySelector('select');
        if (!$listbox) {
            $view->getSession()->showPicker($select);
        }
        $source = $view->getDocument()->saveHtml();
        $rows = array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), $widget->render(new RenderContext(30, 10)));
        $optionRows = $listbox ? $rows : array_map(static fn (string $line): string => rtrim(substr($line, \strlen('│')), ' │'), array_values(array_filter($rows, static fn (string $row): bool => 1 === preg_match('/[abc] +│$/u', $row))));
        self::assertSame(['  a', '* b', '  c'], $optionRows);
        self::assertSame($source, $view->getDocument()->saveHtml());
        self::assertSame('b', $view->getSession()->getValue($select));
    }

    #[DataProvider('provideModes')]
    public function testRichNativeOptionBodiesReachActualTerminalCells(Density $density, bool $listbox)
    {
        $view = new HtmlBuilder()->build('<style>option .ko{color:red}</style><select'.($listbox ? ' size="2"' : '').'><option>Paris up</option><option selected>Boston </option></select>');
        $widget = $view->getRoot()->setMediaContext(new MediaContext(40, 10, ColorScheme::Dark, $density, false, false, false, new CellSize(8, 16)))->setDensity($density);
        $select = $view->querySelector('select');
        $option = $select->querySelector('[selected]');
        $span = $view->getDocument()->createElement('span');
        $span->className = 'ko';
        $span->textContent = 'down';
        $option->append($span);
        if (!$listbox) {
            $view->getSession()->showPicker($select);
        }
        $source = $view->getDocument()->saveHtml();
        $lines = $widget->render(new RenderContext(40, 10));
        $cells = TerminalCellSnapshot::normalize(implode("\n", $lines), 40, 10);
        $screen = new \Symfony\Component\Tui\Terminal\ScreenBuffer(40, 10);
        $screen->write(implode("\r\n", $lines));
        $rawCells = $screen->getCells();
        $red = '';
        foreach ($cells as $y => $row) {
            foreach ($row as $x => $cell) {
                if ([255, 0, 0] === $cell[$listbox ? 1 : 2]) {
                    $red .= $cell[0];
                    if (!$listbox) {
                        self::assertMatchesRegularExpression('/\\x1b\\[[0-9;]*7(?:;[0-9;]*)?m/', $rawCells[$y][$x]['style']);
                    }
                }
            }
        }
        self::assertSame('down', $red);
        $result = $view->getSession()->render();
        self::assertSame('red', $result->getComputedStyle($span)['color']);
        $painted = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'] && 'down' === ($operation['text'] ?? null)));
        self::assertCount(1, $painted);
        self::assertSame('red', $painted[0]['color']);
        if (!$listbox) {
            self::assertSame('invert(1)', $result->getComputedStyle($option)['filter']);
        }
        self::assertSame('Boston down', $view->getSession()->getValue($select));
        self::assertSame($source, $view->getDocument()->saveHtml());
        self::assertSame($span, $option->querySelector('span'));
    }

    #[DataProvider('provideModes')]
    public function testAuthoredSelectionFilterOverridePreservesTheRichTextForeground(Density $density, bool $listbox)
    {
        $view = new HtmlBuilder()->build('<style>option .ko{color:red}select:focus option:checked{filter:none}</style><select'.($listbox ? ' size="2"' : '').'><option>Paris up</option><option selected>Boston </option></select>');
        $widget = $view->getRoot()->setMediaContext(new MediaContext(40, 10, ColorScheme::Dark, $density, false, false, false, new CellSize(8, 16)))->setDensity($density);
        $select = $view->querySelector('select');
        $option = $select->querySelector('[selected]');
        $span = $view->getDocument()->createElement('span');
        $span->className = 'ko';
        $span->textContent = 'down';
        $option->append($span);
        if (!$listbox) {
            $view->getSession()->showPicker($select);
        }
        $source = $view->getDocument()->saveHtml();
        $cells = TerminalCellSnapshot::normalize(implode("\n", $widget->render(new RenderContext(40, 10))), 40, 10);
        $red = '';
        foreach ($cells as $row) {
            foreach ($row as $cell) {
                if ([255, 0, 0] === $cell[1]) {
                    $red .= $cell[0];
                }
            }
        }
        self::assertSame('down', $red);
        self::assertSame($source, $view->getDocument()->saveHtml());
        self::assertSame($span, $option->querySelector('span'));
        self::assertSame('Boston down', $view->getSession()->getValue($select));
    }

    public function testAuthoredOptionContentCannotExecuteTerminalControlBytes()
    {
        $view = new HtmlBuilder()->build('<style>option::checkmark{content:"\1b[2J*";margin-right:1ch}</style><select><option>a</option><option selected>b</option><option>c</option></select>');
        $widget = $view->getRoot()->setMediaContext(new MediaContext(30, 10));
        $select = $view->querySelector('select');
        $view->getSession()->showPicker($select);
        $raw = implode("\n", $widget->render(new RenderContext(30, 10)));
        self::assertStringNotContainsString("\x1b[2J", $raw);
        self::assertStringContainsString('[2J* b', AnsiUtils::stripAnsiCodes($raw));
        self::assertSame('b', $view->getSession()->getValue($select));
    }

    public static function provideModes(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            yield $density->value.' popup' => [$density, false];
            yield $density->value.' listbox' => [$density, true];
        }
    }
}
