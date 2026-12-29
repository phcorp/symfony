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

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;

final class GridAutoFlowTest extends TestCase
{
    private const ITEMS = '<p>1</p><p>2</p><p>3</p><p>4</p><p>5</p>';

    public function testItemsFillTheRowsColumnAfterColumn()
    {
        // Like Chrome, the auto columns stretch to the room of the grid: 12.67 columns each
        $this->assertSame(
            [
                '┌───────────┐ ┌───────────┐ ┌──────────┐',
                '│1          │ │3          │ │5         │',
                '└───────────┘ └───────────┘ └──────────┘',
                '┌───────────┐ ┌───────────┐',
                '│2          │ │4          │',
                '└───────────┘ └───────────┘',
            ],
            $this->render('.g { grid-template-rows: auto auto; grid-auto-flow: column }'),
        );
    }

    public function testWithoutRowsEachItemHasItsColumn()
    {
        // Chrome: 12.67 columns each, stretched
        $this->assertSame(['┌───────────┐ ┌───────────┐ ┌──────────┐', '│1          │ │2          │ │3         │', '└───────────┘ └───────────┘ └──────────┘'], $this->render('.g { grid-auto-flow: column }', '<p>1</p><p>2</p><p>3</p>'));
    }

    public function testDenseFillsTheCellsLeftBefore()
    {
        // Chrome: 10.99, 16.01 and 11 columns, stretched by their content
        $this->assertSame(
            [
                '┌─────────┐ ┌──────────────┐ ┌─────────┐',
                '│1        │ │2 tall        │ │4        │',
                '└─────────┘ │              │ └─────────┘',
                '┌─────────┐ │              │',
                '│3        │ │              │',
                '└─────────┘ └──────────────┘',
            ],
            $this->render(
                '.g { grid-template-rows: auto auto; grid-auto-flow: column dense } .w { grid-row: span 2 }',
                '<p>1</p><p class="w">2 tall</p><p>3</p><p>4</p>',
            ),
        );
    }

    public function testTheItemsOfARowGoPastThoseBeforeThemAndPastTheExplicitColumns()
    {
        // Chrome: its implicit auto column stretched to the 28 columns left, past the 5 and 5 set
        $this->assertSame(
            [
                '┌───┐ ┌───┐ ┌──────────────────────────┐',
                '│1  │ │2  │ │3                         │',
                '└───┘ └───┘ └──────────────────────────┘',
            ],
            $this->render('.g { grid-template-columns: 5ch 5ch } .g p { grid-row: 1 }', '<p>1</p><p>2</p><p>3</p>'),
        );
        // Chrome: B at 24 in its implicit column, 16 wide
        $this->assertSame(
            [
                '      ┌───┐ ┌─────────┐ ┌──────────────┐',
                '      │D  │ │A        │ │B             │',
                '      └───┘ └─────────┘ └──────────────┘',
            ],
            $this->render(
                '.g { grid-template-columns: repeat(4, 5ch) } .g p { grid-row: 1 } .d { grid-column: 2 } .s { grid-column: span 2 }',
                '<p class="d">D</p><p class="s">A</p><p>B</p>',
            ),
        );
        $this->assertSame(
            ['┌───┐ ┌───┐ ┌─────────┐', '│B  │ │D  │ │A        │', '└───┘ └───┘ └─────────┘'],
            $this->render(
                '.g { grid-template-columns: repeat(4, 5ch); grid-auto-flow: dense } .g p { grid-row: 1 } .d { grid-column: 2 } .s { grid-column: span 2 }',
                '<p class="d">D</p><p class="s">A</p><p>B</p>',
            ),
            'Dense: in the first cells free.',
        );
    }

    public function testAFractionIsNoNarrowerThanTheLongestWordOfItsItems()
    {
        $this->assertSame(
            [
                '┌────────────────────┐ ┌───────────────┐',
                '│Supercalifragilistic│ │b              │',
                '└────────────────────┘ └───────────────┘',
            ],
            $this->render('.g { grid-template-columns: 1fr 3fr }', '<p>Supercalifragilistic</p><p>b</p>'),
        );
        // Chrome: 9.75 columns, the word not broken but past it, under the next item, which is painted over it
        $this->assertSame(
            [
                '┌────────┐ ┌───────────────────────────┐',
                '│Supercalif│bgilistic                  │',
                '└────────┘ └───────────────────────────┘',
            ],
            \array_slice(
                $this->render(
                    '.g { grid-template-columns: minmax(0, 1fr) 3fr }',
                    '<p>Supercalifragilistic</p><p>b</p>',
                ),
                0,
                4,
            ),
            'Unless its minimum says otherwise.',
        );
    }

    public function testJustifyContentPlacesTheColumnsOfTheGrid()
    {
        $items = '<p>a<br>b</p><p>x</p>';
        $this->assertSame(['              ┌───┐ ┌───┐', '              │a  │ │x  │', '              │b  │ │   │', '              └───┘ └───┘'], $this->render('.g { grid-template-columns: 5ch 5ch; justify-content: center }', $items), 'Its items stretched in their rows, not centered.');
        $this->assertSame(['                             ┌───┐ ┌───┐', '                             │a  │ │x  │', '                             │b  │ │   │', '                             └───┘ └───┘'], $this->render('.g { grid-template-columns: 5ch 5ch; justify-content: end }', $items));
        $this->assertSame(['┌───┐                              ┌───┐', '│a  │                              │x  │', '│b  │                              │   │', '└───┘                              └───┘'], $this->render('.g { grid-template-columns: 5ch 5ch; justify-content: space-between }', $items));
        $this->assertSame(['       ┌───┐       ┌───┐', '       │a  │       │x  │'], \array_slice($this->render('.g { grid-template-columns: 5ch 5ch; justify-content: space-evenly; column-gap: 0; width: 30 }', $items), 0, 2));
    }

    public static function provideItemAlignments(): iterable
    {
        yield 'stretched' => ['', 0, 3];
        yield 'start' => ['.g { align-items: start }', 0, 1];
        yield 'centered' => ['.g { align-items: center }', 1, 1];
        yield 'at the end' => ['#x { align-self: end }', 2, 1];
    }

    private function render(string $css, string $items = self::ITEMS): array
    {
        $terminal = new VirtualTerminal(40, 12);
        $tui = new Tui(null, $terminal);
        \Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory::withoutDocumentSpacing()->build('<style>.g { display: grid; column-gap: 1ch } .g p { border: 1px solid } '.$css.'</style><div class="g">'.$items.'</div>')->mount($tui);
        $tui->start();
        $tui->processRender();
        $buffer = new ScreenBuffer(40, 12);
        $buffer->write($terminal->getOutput());
        $tui->stop();

        return array_values(array_filter(\array_map(rtrim(...), explode("\n", $buffer->getScreen())), static fn (string $line) => '' !== $line));
    }
}
