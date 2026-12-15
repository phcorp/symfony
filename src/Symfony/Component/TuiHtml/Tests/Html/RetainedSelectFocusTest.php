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
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class RetainedSelectFocusTest extends TestCase
{
    private array $mounted = [];

    #[DataProvider('densities')]
    public function testHiddenContentTakesNoFocus(Density $density)
    {
        [$tui, $view] = $this->mount(<<<'HTML'
            <style>.skipped { content-visibility: hidden; border: 1px solid }</style>
            <div class="skipped"><input id="a" aria-label="a"></div>
            <input id="b" aria-label="b">
            <input id="c" aria-label="c">
            HTML, $density);
        $source = $view->getDocument()->saveHtml();
        $this->assertNull($tui->getFocus(), 'Like browsers, nothing has the focus before the first Tab.');
        $order = [];
        for ($i = 0; $i < 3; ++$i) {
            $tui->handleInput("\x1b[17~");
            $order[] = $view->getSession()->getFocusedElement()?->id;
            self::assertSame($view->getRoot(), $tui->getFocus());
        }
        $this->assertSame(['b', 'c', 'b'], $order, 'The first control focused, and the cycle, skip what is inside an element whose content is hidden.');
        self::assertSame($source, $view->getDocument()->saveHtml());
    }

    #[DataProvider('densities')]
    public function testTheFirstFocusSkipsWhatCssHides(Density $density)
    {
        [$tui, $view] = $this->mount(<<<'HTML'
            <style>.gone { display: none } .invisible { visibility: hidden }</style>
            <input id="a" aria-label="a" class="gone">
            <div class="invisible"><input id="b" aria-label="b"></div>
            <input id="c" aria-label="c">
            HTML, $density);
        $source = $view->getDocument()->saveHtml();
        $tui->handleInput("\x1b[17~");
        $this->assertSame($view->getRoot(), $tui->getFocus());
        $this->assertSame('c', $view->getSession()->getFocusedElement()?->id, 'The first Tab skips what CSS hides.');
        self::assertSame($source, $view->getDocument()->saveHtml());
    }

    #[DataProvider('selectProfiles')]
    public function testTheFocusCycleGoesThroughSelects(Density $density, string $select, array $order)
    {
        [$tui, $view] = $this->mount('<form><input id="a" aria-label="a">'.$select.'<input id="c" aria-label="c"></form>', $density);
        $source = $view->getDocument()->saveHtml();
        foreach ($order as $id) {
            $tui->handleInput("\x1b[17~");
            $this->assertSame($view->getRoot(), $tui->getFocus());
            $this->assertSame($view->getById($id), $view->getSession()->getFocusedElement(), 'F6 goes to '.$id.'.');
        }
        foreach ([...\array_slice(array_reverse($order), 1), $order[\count($order) - 1]] as $id) {
            $tui->handleInput("\x1b[17;2~");
            $this->assertSame($view->getRoot(), $tui->getFocus());
            $this->assertSame($view->getById($id), $view->getSession()->getFocusedElement(), 'Shift+F6 goes back to '.$id.'.');
        }
        self::assertSame($source, $view->getDocument()->saveHtml());
    }

    public static function provideSelects(): iterable
    {
        $options = '<option>x</option><option>y</option>';

        yield 'dropdown' => ['<select id="b" name="b">'.$options.'</select>', ['a', 'b', 'c']];
        yield 'multiple' => ['<select id="b" name="b" multiple>'.$options.'</select>', ['a', 'b', 'c']];
        yield 'list box' => ['<select id="b" name="b" size="4">'.$options.'</select>', ['a', 'b', 'c']];
        yield 'disabled' => ['<select id="b" name="b" disabled>'.$options.'</select>', ['a', 'c']];
        yield 'in a disabled fieldset' => ['<fieldset disabled><select id="b" name="b">'.$options.'</select></fieldset>', ['a', 'c']];
    }

    public static function densities(): iterable
    {
        foreach (Density::cases() as $density) {
            yield $density->value => [$density];
        }
    }

    public static function selectProfiles(): iterable
    {
        foreach (self::densities() as [$density]) {
            foreach (self::provideSelects() as $name => [$html, $order]) {
                yield $density->value.' '.$name => [$density, $html, $order];
            }
        }
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->mounted) as [$tui, $view]) {
            $view->unmount();
            $tui->stop();
        }
        $this->mounted = [];
    }

    private function mount(string $html, Density $density): array
    {
        $tui = new Tui(null, new VirtualTerminal(40, 10));
        $view = new HtmlBuilder()->build($html);
        $view->getRoot()->setMediaContext(new MediaContext(40, 10)->withDensity($density));
        $view->mount($tui);
        $this->mounted[] = [$tui, $view];
        $tui->start();
        $tui->processRender();
        self::assertNull($view->getSession()->getFocusedElement());
        self::assertSame([$view->getRoot()], $tui->getFocusManager()->getCycle());

        return [$tui, $view];
    }
}
