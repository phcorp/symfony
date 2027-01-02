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
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Html\HtmlView;

final class ColumnsDocumentTest extends TestCase
{
    private array $mounted = [];

    protected function tearDown(): void
    {
        foreach ($this->mounted as [$tui, $view]) {
            $view->unmount();
            $tui->stop();
        }
    }

    public function testTheCountAndTheWidthShareTheRoom()
    {
        $this->assertSame([[0, 18], [20, 18], [40, 18]], $this->columns('columns: 3', 58, 3), 'The room shared, gaps of two.');
        $this->assertSame([[0, 13], [15, 13], [30, 13], [45, 13]], $this->columns('column-width: 12ch', 58, 4), 'As many as fit at the least width.');
        $this->assertSame([[0, 28], [30, 28]], $this->columns('columns: 2 12ch', 58, 2), 'At most the count.');
        $this->assertSame([[0, 10], [0, 10]], $this->columns('column-width: 20ch', 10, 2), 'At least one.');
    }

    public function testColumnsNarrowerThanACellLeaveTheirContentVisible()
    {
        // Like browsers: the columns have no width, and what they hold goes past them
        [, , $screen] = $this->mount('<style>p { margin: 0 }</style><div style="columns: 50; column-gap: 1"><p>a</p><p>b</p><p>c</p><p>d</p><p>e</p></div>', 9);
        $this->assertSame('abcde', rtrim($screen()[0]));
    }

    public function testOneColumnIsNoMultiColumnLayout()
    {
        $this->assertSame([[0, 20], [0, 20]], $this->columns('columns: 1', 20, 2));
    }

    public function testTheRuleTakesItsStyleWidthAndColorFromTheShorthandAndTheLonghands()
    {
        [, , $screen, $output] = $this->mount('<style>p { margin: 0 }</style><div style="columns: 12ch 3; column-gap: 1; column-rule: dotted red"><p>a</p><p>b</p><p>c</p></div>', 40);
        $this->assertSame('a           ┊b           ┊c', rtrim($screen()[0]));
        $this->assertStringContainsString("\e[0;38;2;255;0;0m┊", $output());

        [, , , $output] = $this->mount('<style>p { margin: 0 }</style><div style="column-count: 2; column-rule-style: solid; column-rule-color: #123456"><p>a</p><p>b</p></div>', 20);
        $this->assertStringContainsString("\e[0;38;2;18;52;86m│", $output());

        [, , $screen] = $this->mount('<style>p { margin: 0 }</style><div style="column-count: 2; column-rule: 0 solid"><p>a</p><p>b</p></div>', 20);
        $this->assertSame('a          b', rtrim($screen()[0]), 'A zero width rule is none.');
    }

    public function testTheGapIsOneEmByDefault()
    {
        $this->assertSame([[0, 9], [11, 9]], $this->columns('column-count: 2', 20, 2));
    }

    public function testABlockThatAvoidsBreaksIsNotSplit()
    {
        [, $view] = $this->mount('<style>p { margin: 0 }</style><div style="columns: 2"><p>a</p><p id="kept" style="break-inside: avoid">b<br>c<br>d</p></div>', 20);
        $this->assertCount(1, $view->getSession()->render()->getBounds($view->getById('kept')));
    }

    private function columns(string $css, int $width, int $count): array
    {
        [, $view] = $this->mount('<style>p { margin: 0 }</style><div style="'.$css.'">'.str_repeat('<p>x</p>', $count).'</div>', $width);

        return \array_map(static function (\Dom\Element $element) use ($view): array {
            $bounds = $view->getSession()->render()->getBounds($element)[0];

            return [(int) ($bounds->x / 8), (int) ($bounds->width / 8)];
        }, $view->querySelectorAll('p'));
    }

    /**
     * @return array{Tui, HtmlView, \Closure(): list<string>, \Closure(): string}
     */
    private function mount(string $html, int $columns): array
    {
        $terminal = new VirtualTerminal($columns, 6);
        $tui = new Tui(null, $terminal);
        $view = (new HtmlBuilder())->build($html)->mount($tui);
        $this->mounted[] = [$tui, $view];
        $tui->start();
        $tui->processRender();
        $output = $terminal->consumeOutput();
        $buffer = new ScreenBuffer($columns, 6);
        $buffer->write($output);

        return [$tui, $view, static fn (): array => explode("\n", $buffer->getScreen()), static fn (): string => $output];
    }
}
