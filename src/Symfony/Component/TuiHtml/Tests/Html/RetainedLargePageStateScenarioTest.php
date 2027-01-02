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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class RetainedLargePageStateScenarioTest extends TestCase
{
    private string|false $noColor;

    protected function setUp(): void
    {
        $this->noColor = getenv('NO_COLOR');
        putenv('NO_COLOR');
    }

    protected function tearDown(): void
    {
        false === $this->noColor ? putenv('NO_COLOR') : putenv('NO_COLOR='.$this->noColor);
    }

    #[DataProvider('provideCases')]
    public function testOriginalStateChangesKeepFreshPaintAndIndependentEffects(string $name, string $html, string $selector, int $columns, int $rows, Density $density)
    {
        [$tui, $terminal, $view, $screen, , $initialOutput] = $this->mount($html, $columns, $rows, $density);
        $fresh = null;
        $unsubscribe = null;
        try {
            $session = $view->getSession();
            $document = $view->getDocument();
            $source = $document->saveHtml();
            $target = $view->querySelector($selector);
            $before = $session->render();
            $beforeScreen = $screen->getStyledScreen();
            $beforeLines = $this->nonemptyLines($screen);
            $bounds = $before->getBounds($target)[0];
            $point = [$bounds->x + min(4.0, $bounds->width / 2), $bounds->y + min(8.0, $bounds->height / 2)];
            if ('ancestor-background' === $name) {
                $this->assertStringContainsString('48;2;255;0;0', $initialOutput);
            } elseif ('list-recount' === $name) {
                $this->assertSame([' 3. ', '10. ', ' 9. ', '5. ', '6. '], $this->listPrefixes($screen));
            }
            $changes = 0;
            $unsubscribe = $session->onInvalidation(static function () use (&$changes): void { ++$changes; });
            $hit = $session->handlePointerAt(...$point);
            $this->assertInstanceOf(\Dom\Element::class, $hit);
            $this->assertTrue($target === $hit || $target->contains($hit));
            $this->assertSame(1, $changes);
            $this->assertSame($hit, $session->handlePointerAt(...$point));
            $this->assertSame(1, $changes);
            $unsubscribe();
            $unsubscribe = null;
            $tui->requestRender();
            $tui->processRender();
            $updatedOutput = $terminal->consumeOutput();
            $screen->write($updatedOutput);
            $after = $session->render();
            $fresh = $this->mount($html, $columns, $rows, $density, $point);
            $freshTarget = $fresh[2]->querySelector($selector);
            $this->assertTrue($freshTarget === $fresh[4] || $freshTarget->contains($fresh[4]));
            $this->assertSame($fresh[3]->getStyledScreen(), $screen->getStyledScreen());
            $this->assertSame($source, $fresh[2]->getDocument()->saveHtml());
            $this->assertSame($target, $view->querySelector($selector));
            $this->assertSame($document, $view->getDocument());
            $this->assertSame($source, $document->saveHtml());

            if ('The children of the element inherit its new color' === $name) {
                $paragraphs = $view->querySelectorAll('p');
                foreach (\array_slice($paragraphs, 0, 2) as $paragraph) {
                    $this->assertSame('red', $after->getComputedStyle($paragraph)['color']);
                    $this->assertNotSame('red', $before->getComputedStyle($paragraph)['color']);
                }
                $this->assertNotSame('red', $after->getComputedStyle($paragraphs[2])['color']);
                $this->assertStringContainsString('38;2;255;0;0', $this->cell($screen, 'b')[2]);
                $this->assertStringNotContainsString('38;2;255;0;0', $this->cell($screen, 'c')[2]);
            } elseif ('A parent styled by :has()' === $name) {
                $parent = $target->parentElement;
                $this->assertSame('blue', $after->getComputedStyle($parent)['background-color']);
                $this->assertArrayNotHasKey('background-color', $before->getComputedStyle($parent));
                $this->assertStringContainsString('48;2;0;0;255', $this->cell($screen, 'b')[2]);
                $this->assertStringNotContainsString('48;2;0;0;255', $this->cell($screen, 'c')[2]);
            } elseif ('The following siblings of the element' === $name) {
                $paragraphs = $view->querySelectorAll('p');
                $this->assertSame('red', $after->getComputedStyle($paragraphs[1])['color']);
                $this->assertSame('700', $after->getComputedStyle($paragraphs[1])['font-weight']);
                $this->assertSame('red', $after->getComputedStyle($paragraphs[2])['color']);
                $this->assertSame('400', $after->getComputedStyle($paragraphs[2])['font-weight']);
                $this->assertStringContainsString("\x1b[1;", $this->cell($screen, 'b')[2]);
                $this->assertStringContainsString('38;2;255;0;0', $this->cell($screen, 'c')[2]);
            } elseif ('The counters of the elements after it' === $name) {
                $this->assertSame(['10. a', '11. b', '12. c'], $this->nonemptyLines($screen));
                $this->assertSame(['1. a', '2. b', '3. c'], $beforeLines);
            } elseif ('A cell of a table' === $name) {
                $this->assertSame('blue', $after->getComputedStyle($target)['background-color']);
                $this->assertSame('2ch', $after->getComputedStyle($target)['padding-left']);
                $this->assertGreaterThan($before->getBounds($target)[0]->width, $after->getBounds($target)[0]->width);
                $this->assertSame(2, $this->cell($screen, 'a')[0]);
                $this->assertSame($this->cell($screen, 'b')[0], $this->cell($screen, 'd')[0]);
                $this->assertStringContainsString('48;2;0;0;255', $this->cell($screen, 'a')[2]);
            } elseif ('Nothing styled by the state' === $name) {
                $this->assertSame($beforeScreen, $screen->getStyledScreen());
                $this->assertSame(['a', 'b'], $this->nonemptyLines($screen));
            } elseif ('ancestor-background' === $name) {
                $this->assertStringContainsString('48;2;0;0;255', $updatedOutput);
                $this->assertStringNotContainsString('48;2;255;0;0', $updatedOutput);
                $this->assertSame('#0000ff', $after->getComputedStyle($target)['background-color']);
                $this->assertSame(3, $this->cell($screen, 'x')[0]);
                $this->assertStringContainsString('48;2;0;0;255', $screen->getCells()[0][0]['style']);
            } elseif ('list-recount' === $name) {
                $this->assertSame([' 3. ', '10. ', ' 9. ', '5. ', '6. '], $this->listPrefixes($screen));
            }
        } finally {
            $unsubscribe?->__invoke();
            if (null !== $fresh) {
                $fresh[2]->unmount();
                $fresh[0]->stop();
            }
            $view->unmount();
            $tui->stop();
        }
    }

    public static function provideCases(): iterable
    {
        $cases = [
            'The children of the element inherit its new color' => ['<style>div:hover { color: red } p { margin: 0 }</style><div><p>a</p><section><p>b</p></section></div><p>c</p>', 'div', 40, 12],
            'A parent styled by :has()' => ['<style>div:has(p:hover) { background: blue } p { margin: 0 }</style><div><p>a</p><p>b</p></div><p>c</p>', 'p', 40, 12],
            'The following siblings of the element' => ['<style>.a:hover ~ p { color: red } .a:hover + p { font-weight: bold } p { margin: 0 }</style><p class="a">a</p><p>b</p><p>c</p>', '.a', 40, 12],
            'The counters of the elements after it' => ['<style>body { counter-reset: n } p { margin: 0; counter-increment: n } p:hover { counter-increment: n 10 } p::before { content: counter(n) ". " }</style><p>a</p><p>b</p><div><p>c</p></div>', 'p', 40, 12],
            'A cell of a table' => ['<style>td:hover { background: blue; padding: 0 2ch }</style><table><tr><td>a</td><td>b</td></tr><tr><td>c</td><td>d</td></tr></table>', 'td', 40, 12],
            'Nothing styled by the state' => ['<style>p { margin: 0 }</style><p>a</p><p>b</p>', 'p', 40, 12],
            'ancestor-background' => ['<style>.outer { background: #ff0000 } .outer:hover { background: #0000ff }</style><div class="outer"><div><div style="margin-left: 2ch; padding-left: 1ch">x</div></div></div>', '.outer', 20, 5],
            'list-recount' => ['<ol reversed><li>a</li><li value="10">b</li><li>c</li></ol><ol start="5"><li>d</li><li>e</li></ol>', 'li', 40, 12],
        ];
        foreach ($cases as $name => [$html, $selector, $columns, $rows]) {
            foreach (Density::cases() as $density) {
                yield $name.' '.$density->value => [$name, $html, $selector, $columns, $rows, $density];
            }
        }
    }

    private function mount(string $html, int $columns, int $rows, Density $density, ?array $point = null): array
    {
        $terminal = new VirtualTerminal($columns, $rows);
        $tui = new Tui(null, $terminal);
        $view = (new HtmlBuilder())->build($html);
        $view->getRoot()->setMediaContext(new MediaContext(ColorScheme::Dark, $density));
        $hit = null;
        if (null !== $point) {
            $view->getRoot()->render(new RenderContext($columns, $rows));
            $hit = $view->getSession()->handlePointerAt(...$point);
        }
        $view->mount($tui);
        $tui->start();
        $tui->processRender();
        $screen = new ScreenBuffer($columns, $rows);
        $initialOutput = $terminal->consumeOutput();
        $screen->write($initialOutput);

        return [$tui, $terminal, $view, $screen, $hit, $initialOutput];
    }

    private function nonemptyLines(ScreenBuffer $screen): array
    {
        return array_values(array_filter(\array_map('rtrim', explode("\n", $screen->getScreen())), static fn (string $line): bool => '' !== $line));
    }

    private function listPrefixes(ScreenBuffer $screen): array
    {
        return \array_map(static fn (string $line): string => substr($line, 0, -1), $this->nonemptyLines($screen));
    }

    private function cell(ScreenBuffer $screen, string $character): array
    {
        $cells = [];
        foreach ($screen->getCells() as $row => $line) {
            foreach ($line as $column => $cell) {
                if ($character === $cell['char']) {
                    $cells[] = [$column, $row, $cell['style']];
                }
            }
        }
        $this->assertCount(1, $cells);

        return $cells[0];
    }
}
