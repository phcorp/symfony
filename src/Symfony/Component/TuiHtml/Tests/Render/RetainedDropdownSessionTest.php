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
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class RetainedDropdownSessionTest extends TestCase
{
    private array $mounted = [];

    protected function tearDown(): void
    {
        foreach ($this->mounted as [$tui, $view]) {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('densities')]
    public function testEscapeClosesThePickerWithoutCommittingItsActiveOption(Density $density)
    {
        [$tui, $view, $select] = $this->mount($density, 'select:open{--open-state:yes}');
        $session = $view->getSession();
        $source = $view->getDocument()->saveHtml();
        self::assertSame($select, $session->getFocusedElement());
        self::assertSame($view->getRoot(), $tui->getFocus());
        $tui->handleInput("\r");
        self::assertNotEmpty($session->render()->getBounds($select, 'picker'));
        self::assertSame('yes', $session->render()->getComputedStyle($select)['--open-state']);
        $tui->handleInput("\x1b[B");
        $tui->handleInput("\x1b");
        $result = $session->render();
        self::assertSame([], $result->getBounds($select, 'picker'));
        self::assertNull($result->getComputedStyle($select)['--open-state'] ?? null);
        self::assertSame('b', $session->getValue($select));
        self::assertSame($select, $session->getFocusedElement());
        self::assertSame($view->getRoot(), $tui->getFocus());
        self::assertSame($source, $view->getDocument()->saveHtml());
    }

    #[DataProvider('densities')]
    public function testDownOpensThePickerAndTheFieldKeepsItsChoiceUntilConfirmation(Density $density)
    {
        [$tui, $view, $select, $terminal] = $this->mount($density);
        $session = $view->getSession();
        $tui->handleInput("\x1b[B");
        self::assertNotEmpty($session->render()->getBounds($select, 'picker'));
        $tui->handleInput("\x1b[B");
        self::assertSame('b', $session->getValue($select));
        self::assertStringContainsString('[ b ▾ ]', $this->firstRow($tui, $terminal));
        $tui->handleInput("\r");
        self::assertSame('c', $session->getValue($select));
        self::assertSame([], $session->render()->getBounds($select, 'picker'));
        self::assertStringContainsString('[ c ▾ ]', $this->firstRow($tui, $terminal));
    }

    #[DataProvider('densities')]
    public function testDocumentFocusLeavingClosesItsPicker(Density $density)
    {
        [$tui, $view, $select] = $this->mount($density);
        $session = $view->getSession();
        $session->showPicker($select);
        $tui->processRender();
        self::assertNotEmpty($session->render()->getBounds($select, 'picker'));
        $after = $view->getById('after');
        $session->focus($after);
        $tui->processRender();
        self::assertSame($after, $session->getFocusedElement());
        self::assertSame([], $session->render()->getBounds($select, 'picker'));
        self::assertSame($view->getRoot(), $tui->getFocus());
    }

    #[DataProvider('densities')]
    public function testTheOriginalLabelClickFocusesItsAssociatedSourceControl(Density $density)
    {
        [$tui, $view, $select] = $this->mount($density);
        $session = $view->getSession();
        $session->focus($view->getById('after'));
        $tui->processRender();
        $label = $view->getDocument()->querySelector('label');
        self::assertSame($label, $view->elementAt(0, 1));
        self::assertSame($label, $view->getRoot()->handlePointer(0, 1, true));
        self::assertSame($select, $session->getFocusedElement());
        self::assertSame($view->getRoot(), $tui->getFocus());
        self::assertSame('Pick', $label->textContent);
        self::assertSame($select->id, $label->getAttribute('for'));
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }

    private function mount(Density $density, string $css = '', string $class = ''): array
    {
        $terminal = new VirtualTerminal(30, 10);
        $tui = new Tui(null, $terminal);
        $view = new HtmlBuilder()->build('<style>'.$css.'</style><label for="s">Pick</label><select id="s" class="'.$class.'"><option>a</option><option selected>b</option><option>c</option></select><button id="after">After</button>');
        $view->getRoot()->setMediaContext(new MediaContext(30, 10)->withDensity($density));
        $view->mount($tui);
        $this->mounted[] = [$tui, $view];
        $tui->start();
        $tui->handleInput("\x1b[17~");
        $tui->processRender();

        return [$tui, $view, $view->getById('s'), $terminal];
    }

    private function firstRow(Tui $tui, VirtualTerminal $terminal): string
    {
        $tui->requestRender();
        $tui->processRender();
        $screen = new ScreenBuffer(30, 10);
        $screen->write($terminal->getOutput());

        return implode('', array_column($screen->getCells()[0], 'char'));
    }
}
