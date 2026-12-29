<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Render;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Html\HtmlView;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\DataProvider\DensityCasesTrait;

final class RetainedStaleGeometryTest extends TestCase
{
    use DensityCasesTrait;

    private array $mounted = [];

    #[DataProvider('scenes')]
    public function testResizeHistoryKeepsEveryFragmentAndPaintedRowAtItsFreshPosition(Density $density, string $scene, string $html)
    {
        [$view, $tui, $terminal] = $this->mount($html, $density);
        $nodes = iterator_to_array($view->getDocument()->querySelectorAll('*'));
        $source = $view->getDocument()->saveHtml();
        $wide = $this->snapshot($view);
        $this->assertNotEmpty($wide['fragments']);
        $terminal->simulateResize(40, 40);
        $tui->requestRender();
        $tui->processRender();
        $pending = new \ReflectionProperty(Tui::class, 'renderRequested');
        $this->assertTrue($pending->getValue($tui));
        $tui->processRender();
        $this->assertFalse($pending->getValue($tui));
        $this->assertSame(40, $tui->getWidgetRect($view->getRoot())->columns);
        $this->assertSame(320.0, $view->getSession()->getContext()->width);
        $this->assertNotSame($wide, $this->snapshot($view));
        $terminal->simulateResize(100, 40);
        $tui->requestRender();
        $tui->processRender();
        $pending = new \ReflectionProperty(Tui::class, 'renderRequested');
        $this->assertTrue($pending->getValue($tui));
        $tui->processRender();
        $this->assertFalse($pending->getValue($tui));
        $this->assertSame(100, $tui->getWidgetRect($view->getRoot())->columns);
        $this->assertSame(800.0, $view->getSession()->getContext()->width);
        [$fresh] = $this->mount($html, $density);
        $rebuilt = $this->snapshot($fresh);
        $this->assertSame($rebuilt, $this->snapshot($view));
        $this->assertSame($nodes, iterator_to_array($view->getDocument()->querySelectorAll('*')));
        $this->assertSame($source, $view->getDocument()->saveHtml());
        if ('testAnAnchorAfterAResizeAndBack' === $scene) {
            $this->assertSame(440.0, $view->getSession()->render()->getBounds($view->getById('side'))[0]->x);
        }
        if ('testAMultiColumnBoxAfterAResizeAndBack' === $scene) {
            $view->getSession()->invalidate();
            $view->getRoot()->invalidate();
            $tui->requestRender();
            $tui->processRender();
            $this->assertSame($rebuilt, $this->snapshot($view));
        }
    }

    #[DataProvider('densities')]
    public function testGrowingTextMovesACachedFlexSubtreeAfterReturningToTheOriginalViewport(Density $density)
    {
        $html = '<p id="top">top</p><div style="display: flex"><div>side</div><div style="flex: 1"><section><p>A paragraph with enough words to wrap differently at forty columns than at a hundred.</p></section></div></div>';
        [$view, $tui, $terminal] = $this->mount($html, $density);
        $top = $view->getById('top');
        foreach ([40, 100] as $columns) {
            $terminal->simulateResize($columns, 40);
            $tui->requestRender();
            $tui->processRender();
            $pending = new \ReflectionProperty(Tui::class, 'renderRequested');
            $this->assertTrue($pending->getValue($tui));
            $tui->processRender();
            $this->assertFalse($pending->getValue($tui));
            $this->assertSame($columns, $tui->getWidgetRect($view->getRoot())->columns);
        }
        $flex = $view->querySelector('div[style]');
        $before = $view->getSession()->render()->getBounds($flex)[0];
        $top->textContent = str_repeat('The text above grows and moves what follows. ', 6);
        $this->redraw($view, $tui);
        $this->assertGreaterThan($before->y, $view->getSession()->render()->getBounds($flex)[0]->y);
        [$fresh, $freshTui] = $this->mount($html, $density);
        $fresh->getById('top')->textContent = str_repeat('The text above grows and moves what follows. ', 6);
        $this->redraw($fresh, $freshTui);
        $this->assertSame($this->snapshot($fresh), $this->snapshot($view));
        $this->assertSame($top, $view->getById('top'));
        $this->assertSame($flex, $view->querySelector('div[style]'));
    }

    #[DataProvider('densities')]
    public function testTextMutationBesideFloatsKeepsTheColumnFragmentsOfTheDrawnLines(Density $density)
    {
        $text = str_repeat('Lorem ipsum dolor sit amet consectetur adipiscing elit sed do eiusmod tempor incididunt ut labore et dolore magna aliqua ut enim ad minim veniam. ', 3);
        $html = '<style>p { margin: 0 } .f { float: left; width: 5ch; height: 4em }</style><div style="display: flex"><div style="columns: 2; column-gap: 2ch"><div class="f">F</div><p>'.$text.'</p><p id="s">%s</p></div><p>side</p></div>';
        [$view, $tui] = $this->mount(\sprintf($html, 'one'), $density, 60);
        $source = $view->getById('s');
        $source->textContent = 'two';
        $this->redraw($view, $tui);
        [$fresh] = $this->mount(\sprintf($html, 'two'), $density, 60);
        $updated = $this->snapshot($view);
        $this->assertContains('two', array_column($updated['fragments'], 2));
        $this->assertNotContains('one', array_column($updated['fragments'], 2));
        $this->assertSame($this->snapshot($fresh), $updated);
        $this->assertSame($source, $view->getById('s'));
    }

    #[DataProvider('visibilityClasses')]
    public function testClassChangesForgetRemovedBoxesAndMatchAllFreshPhysicalTargets(Density $density, string $class)
    {
        $style = '<style>.flat, .flat select { display: contents } .gone { display: none }</style>';
        $page = static fn (string $class): string => $style.'<p>Top</p><div id="w" class="'.$class.'"><button id="b">Press</button><select id="s"><option>A</option><option>B</option></select></div><p>After</p>';
        [$view, $tui] = $this->mount($page(''), $density, 60);
        $session = $view->getSession();
        $select = $view->getById('s');
        $button = $view->getById('b');
        $wrapper = $view->getById('w');
        $this->assertNotEmpty($session->render()->getBounds($select));
        $bounds = $session->render()->getBounds($button)[0];
        $this->assertSame(0.0, fmod($bounds->y, 16.0));
        $row = (int) ($bounds->y / 16.0);
        $this->assertSame($button, $view->getElementAt($row, 0));
        $wrapper->classList->add($class);
        $this->redraw($view, $tui);
        [$fresh] = $this->mount($page($class), $density, 60);
        $this->assertSame($this->snapshot($fresh), $this->snapshot($view));
        $this->assertSame([], $session->render()->getBounds($wrapper));
        $this->assertSame([], $session->render()->getBounds($select));
        if ('gone' === $class) {
            $this->assertSame([], $session->render()->getBounds($button));
        } else {
            $this->assertNotEmpty($session->render()->getBounds($button));
            $this->assertSame($button, $view->getElementAt($row, 0));
        }
        for ($column = 0; $column < 20; ++$column) {
            $this->assertSame($fresh->getElementAt($row, $column)?->getNodePath(), $view->getElementAt($row, $column)?->getNodePath(), 'Physical column '.$column);
        }
        $this->assertSame($select, $view->getById('s'));
        $this->assertSame($button, $view->getById('b'));
        $this->assertSame($wrapper, $view->getById('w'));
    }

    #[DataProvider('densities')]
    public function testRowSpanningCellTextIsTrackedAtItsActualPaintedTerminalCells(Density $density)
    {
        // At the top of their cells, as the middle of a cell can fall between two terminal rows
        $html = '<table><tr><td id="span" rowspan="3" style="border: 1px solid; vertical-align: top">Drawn across three rows</td><td style="border: 1px solid">one</td></tr><tr><td style="border: 1px solid">two</td></tr><tr><td style="border: 1px solid">three</td><td rowspan="2" style="border: 1px solid; vertical-align: top">across two rows,<br>the last one<br>taller</td></tr><tr><td>four</td><td>five</td></tr></table>';
        [$view] = $this->mount($html, $density);
        $result = $view->getSession()->render();
        $cache = $view->getRoot()->getDrawnLines();
        $this->assertNotNull($cache);
        $lines = \array_map(AnsiUtils::stripAnsiCodes(...), $cache);
        foreach (['span' => 'Drawn across three rows', 'span2' => 'across two rows,'] as $id => $text) {
            $cell = 'span' === $id ? $view->getById('span') : $view->querySelectorAll('td')[4];
            $textNode = $cell->firstChild;
            $this->assertInstanceOf(\Dom\Text::class, $textNode);
            $bounds = $result->getBounds($textNode);
            $this->assertNotEmpty($bounds);
            $rect = $bounds[0];
            $this->assertSame(0.0, fmod($rect->x, 8.0));
            $this->assertSame(0.0, fmod($rect->y, 16.0));
            $row = (int) ($rect->y / 16.0);
            $column = (int) ($rect->x / 8.0);
            $this->assertSame($text, rtrim(mb_substr($lines[$row], $column, mb_strlen($text))));
            $this->assertSame($cell, $view->getElementAt($row, $column));
        }
    }

    #[DataProvider('disclosureWhitespace')]
    public function testDisclosureBodyGeometryTracksSourceTextAndSummaryMutations(Density $density, bool $preserveLineBreak)
    {
        $html = '<p id="top">top</p><details open id="d"><summary>A summary</summary><p>The content of an open disclosure.</p><button>Press</button></details><p>After it.</p>';
        if ($preserveLineBreak) {
            $html .= '<style>#top{white-space:pre-line}</style>';
        }
        [$view, $tui] = $this->mount($html, $density, 60);
        $elements = iterator_to_array($view->getDocument()->querySelectorAll('*'));
        $top = $view->getById('top');
        $details = $view->getById('d');
        $summary = $details->querySelector('summary');
        $button = $view->querySelector('button');
        $before = $view->getSession()->render()->getBounds($details)[0]->y;
        $top->textContent = "top\nnow two rows";
        $this->redraw($view, $tui);
        $grown = $view->getSession()->render()->getBounds($details)[0]->y;
        $this->assertSame($before + ($preserveLineBreak ? 16.0 : 0.0), $grown);
        [$fresh, $freshTui] = $this->mount($html, $density, 60);
        $fresh->getById('top')->textContent = "top\nnow two rows";
        $this->redraw($fresh, $freshTui);
        $this->assertSame($this->snapshot($fresh), $this->snapshot($view));
        $summary->textContent = 'Another summary';
        $this->redraw($view, $tui);
        [$redrawn, $redrawnTui] = $this->mount($html, $density, 60);
        $redrawn->getById('top')->textContent = "top\nnow two rows";
        $redrawn->getById('d')->querySelector('summary')->textContent = 'Another summary';
        $this->redraw($redrawn, $redrawnTui);
        $this->assertSame($this->snapshot($redrawn), $this->snapshot($view));
        $this->assertNotEmpty($view->getSession()->render()->getBounds($button));
        $this->assertSame('Another summary', $summary->textContent);
        $this->assertSame($elements, iterator_to_array($view->getDocument()->querySelectorAll('*')));
        $this->assertSame($button, $view->querySelector('button'));
        $this->assertSame($summary, $details->querySelector('summary'));
    }

    public static function disclosureWhitespace(): iterable
    {
        foreach (Density::cases() as $density) {
            yield $density->value.' normal' => [$density, false];
            yield $density->value.' pre-line' => [$density, true];
        }
    }

    public static function visibilityClasses(): iterable
    {
        foreach (Density::cases() as $density) {
            foreach (['flat', 'gone'] as $class) {
                yield $density->value.' '.$class => [$density, $class];
            }
        }
    }

    public static function scenes(): iterable
    {
        foreach (Density::cases() as $density) {
            yield $density->value.' testRectsAfterAResizeAndBack' => [$density, 'testRectsAfterAResizeAndBack', '<div>'.str_repeat('<p>A paragraph with enough words to wrap differently at forty columns than at a hundred.</p>', 6).'</div>'];
            yield $density->value.' testTheContentOfAnOpenDisclosureAfterAResizeAndBack' => [$density, 'testTheContentOfAnOpenDisclosureAfterAResizeAndBack', '<details open><summary>A summary</summary><p>The content of an open disclosure, which it draws itself under its summary.</p></details><p>After it.</p>'];
            yield $density->value.' testRectsOfFlexAndGridItemsAfterAResizeAndBack' => [
                $density,
                'testRectsOfFlexAndGridItemsAfterAResizeAndBack',
                '<div style="display: flex"><div>side</div><div style="flex: 1"><section>'
                    .'<p>A paragraph in a flex item that wraps at forty columns.</p><p>Another one, as long as it is.</p>'
                    .'</section></div></div><div style="display: grid; grid-template-columns: auto 1fr 2fr"><span>k</span>'
                    .'<div><b>v</b> a value that wraps at forty columns</div>'
                    .'<p>A note in the last column, that wraps too.</p></div>',
            ];
            yield $density->value.' testAnAnchorAfterAResizeAndBack' => [$density, 'testAnAnchorAfterAResizeAndBack', '<style>#a { anchor-name: --a; margin: 0 auto; width: 10ch } #side { position: fixed; position-anchor: --a; top: anchor(top); left: anchor(right) }</style><p>first</p><p id="a">anchor</p><p id="side">beside</p>'];
            yield $density->value.' testAMultiColumnBoxAfterAResizeAndBack' => [$density, 'testAMultiColumnBoxAfterAResizeAndBack', '<style>div { columns: 2; column-gap: 2ch } p { margin: 0 } section { border: 1px solid; padding: 0 1ch }</style><div id="box"><section><p>A box sliced across the columns has its top edge in the first piece only and its bottom edge in the last.</p></section></div>'];
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->mounted as [$view, $tui]) {
            $view->unmount();
            $tui->stop();
        }
    }

    private function snapshot(HtmlView $view): array
    {
        $fragments = [];
        $walk = static function (Fragment $fragment, string $path) use (&$walk, &$fragments): void {
            $rect = $fragment->bounds;
            $fragments[$path] = [$fragment->node?->getNodePath(), $fragment->pseudoElement, $fragment->text, $rect->x, $rect->y, $rect->width, $rect->height];
            foreach ($fragment->children as $index => $child) {
                $walk($child, $path.'/'.$index);
            }
        };
        $walk($view->getSession()->render()->getLayout(), 'root');
        $cache = $view->getRoot()->getDrawnLines();
        $this->assertNotNull($cache);

        return ['fragments' => $fragments, 'frame' => $cache];
    }

    private function redraw(HtmlView $view, Tui $tui): void
    {
        $view->getSession()->invalidate();
        $view->getRoot()->invalidate();
        $tui->requestRender();
        $tui->processRender();
    }

    private function mount(string $html, Density $density, int $columns = 100): array
    {
        $view = (new HtmlBuilder())->build($html);
        $view->getRoot()->setMediaContext(new MediaContext(ColorScheme::Dark, $density));
        $terminal = new VirtualTerminal($columns, 40);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        $this->mounted[] = [$view, $tui];
        $tui->start();
        $tui->processRender();

        return [$view, $tui, $terminal];
    }
}
