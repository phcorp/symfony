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
        $widget = $view->getRoot()->setMediaContext(new MediaContext(ColorScheme::Dark, $density, false, false, false, new CellSize(8, 16)));
        $select = $view->querySelector('select');
        if (!$listbox) {
            $view->getSession()->showPicker($select);
        }
        $source = $view->getDocument()->saveHtml();
        $rows = \array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), $widget->render(new RenderContext(30, 10)));
        $optionRows = $listbox ? $rows : \array_map(static fn (string $line): string => rtrim(substr($line, \strlen('│')), ' │'), array_values(array_filter($rows, static fn (string $row): bool => 1 === preg_match('/[abc] +│$/u', $row))));
        $this->assertSame(['  a', '* b', '  c'], $optionRows);
        $this->assertSame($source, $view->getDocument()->saveHtml());
        $this->assertSame('b', $view->getSession()->getValue($select));
    }

    #[DataProvider('provideModes')]
    public function testRichNativeOptionBodiesReachActualTerminalCells(Density $density, bool $listbox)
    {
        $view = new HtmlBuilder()->build('<style>option .ko{color:red}</style><select'.($listbox ? ' size="2"' : '').'><option>Paris up</option><option selected>Boston </option></select>');
        $widget = $view->getRoot()->setMediaContext(new MediaContext(ColorScheme::Dark, $density, false, false, false, new CellSize(8, 16)));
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
                        $this->assertMatchesRegularExpression('/\\x1b\\[[0-9;]*7(?:;[0-9;]*)?m/', $rawCells[$y][$x]['style']);
                    }
                }
            }
        }
        $this->assertSame('down', $red);
        $result = $view->getSession()->render();
        $this->assertSame('red', $result->getComputedStyle($span)['color']);
        $painted = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'] && 'down' === ($operation['text'] ?? null)));
        $this->assertCount(1, $painted);
        $this->assertSame('#ff0000', $painted[0]['color']);
        if (!$listbox) {
            $this->assertSame('invert(1)', $result->getComputedStyle($option)['filter']);
        }
        $this->assertSame('Boston down', $view->getSession()->getValue($select));
        $this->assertSame($source, $view->getDocument()->saveHtml());
        $this->assertSame($span, $option->querySelector('span'));
    }

    #[DataProvider('provideModes')]
    public function testAuthoredSelectionFilterOverridePreservesTheRichTextForeground(Density $density, bool $listbox)
    {
        $view = new HtmlBuilder()->build('<style>option .ko{color:red}select:focus option:checked{filter:none}</style><select'.($listbox ? ' size="2"' : '').'><option>Paris up</option><option selected>Boston </option></select>');
        $widget = $view->getRoot()->setMediaContext(new MediaContext(ColorScheme::Dark, $density, false, false, false, new CellSize(8, 16)));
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
        $this->assertSame('down', $red);
        $this->assertSame($source, $view->getDocument()->saveHtml());
        $this->assertSame($span, $option->querySelector('span'));
        $this->assertSame('Boston down', $view->getSession()->getValue($select));
    }

    public function testAuthoredOptionContentCannotExecuteTerminalControlBytes()
    {
        $view = new HtmlBuilder()->build('<style>option::checkmark{content:"\1b[2J*";margin-right:1ch}</style><select><option>a</option><option selected>b</option><option>c</option></select>');
        $widget = $view->getRoot()->setMediaContext(new MediaContext());
        $select = $view->querySelector('select');
        $view->getSession()->showPicker($select);
        $raw = implode("\n", $widget->render(new RenderContext(30, 10)));
        $this->assertStringNotContainsString("\x1b[2J", $raw);
        $this->assertStringContainsString('[2J* b', AnsiUtils::stripAnsiCodes($raw));
        $this->assertSame('b', $view->getSession()->getValue($select));
    }

    public static function provideModes(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            yield $density->value.' popup' => [$density, false];
            yield $density->value.' listbox' => [$density, true];
        }
    }
}
