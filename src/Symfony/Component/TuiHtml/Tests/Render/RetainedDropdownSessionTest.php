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
use Symfony\Component\TuiHtml\Tests\DataProvider\DensitiesTrait;

final class RetainedDropdownSessionTest extends TestCase
{
    use DensitiesTrait;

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
        $this->assertSame($select, $session->getFocusedElement());
        $this->assertSame($view->getRoot(), $tui->getFocus());
        $tui->handleInput("\r");
        $this->assertNotEmpty($session->render()->getBounds($select, 'picker'));
        $this->assertSame('yes', $session->render()->getComputedStyle($select)['--open-state']);
        $tui->handleInput("\x1b[B");
        $tui->handleInput("\x1b");
        $result = $session->render();
        $this->assertSame([], $result->getBounds($select, 'picker'));
        $this->assertNull($result->getComputedStyle($select)['--open-state'] ?? null);
        $this->assertSame('b', $session->getValue($select));
        $this->assertSame($select, $session->getFocusedElement());
        $this->assertSame($view->getRoot(), $tui->getFocus());
        $this->assertSame($source, $view->getDocument()->saveHtml());
    }

    #[DataProvider('densities')]
    public function testDownOpensThePickerAndTheFieldKeepsItsChoiceUntilConfirmation(Density $density)
    {
        [$tui, $view, $select, $terminal] = $this->mount($density);
        $session = $view->getSession();
        $tui->handleInput("\x1b[B");
        $this->assertNotEmpty($session->render()->getBounds($select, 'picker'));
        $tui->handleInput("\x1b[B");
        $this->assertSame('b', $session->getValue($select));
        $this->assertStringContainsString('[ b ▾ ]', $this->firstRow($tui, $terminal));
        $tui->handleInput("\r");
        $this->assertSame('c', $session->getValue($select));
        $this->assertSame([], $session->render()->getBounds($select, 'picker'));
        $this->assertStringContainsString('[ c ▾ ]', $this->firstRow($tui, $terminal));
    }

    #[DataProvider('densities')]
    public function testDocumentFocusLeavingClosesItsPicker(Density $density)
    {
        [$tui, $view, $select] = $this->mount($density);
        $session = $view->getSession();
        $session->showPicker($select);
        $tui->processRender();
        $this->assertNotEmpty($session->render()->getBounds($select, 'picker'));
        $after = $view->getById('after');
        $session->focus($after);
        $tui->processRender();
        $this->assertSame($after, $session->getFocusedElement());
        $this->assertSame([], $session->render()->getBounds($select, 'picker'));
        $this->assertSame($view->getRoot(), $tui->getFocus());
    }

    #[DataProvider('densities')]
    public function testTheOriginalLabelClickFocusesItsAssociatedSourceControl(Density $density)
    {
        [$tui, $view, $select] = $this->mount($density);
        $session = $view->getSession();
        $session->focus($view->getById('after'));
        $tui->processRender();
        $label = $view->getDocument()->querySelector('label');
        $this->assertSame($label, $view->getElementAt(0, 1));
        $this->assertSame($label, $view->getRoot()->handlePointerAt(0, 1, true));
        $this->assertSame($select, $session->getFocusedElement());
        $this->assertSame($view->getRoot(), $tui->getFocus());
        $this->assertSame('Pick', $label->textContent);
        $this->assertSame($select->id, $label->getAttribute('for'));
    }

    private function mount(Density $density, string $css = '', string $class = ''): array
    {
        $terminal = new VirtualTerminal(30, 10);
        $tui = new Tui(null, $terminal);
        $view = new HtmlBuilder()->build('<style>'.$css.'</style><label for="s">Pick</label><select id="s" class="'.$class.'"><option>a</option><option selected>b</option><option>c</option></select><button id="after">After</button>');
        $view->getRoot()->setMediaContext(new MediaContext()->withDensity($density));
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
