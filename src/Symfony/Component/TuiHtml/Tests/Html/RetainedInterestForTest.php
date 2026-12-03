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
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class RetainedInterestForTest extends TestCase
{
    private const HTML = '<style>#tip { position-area: bottom span-right; margin: 0 }</style><p><button id="save" interestfor="tip">Save</button></p>
        <p>Some text</p><input id="field" aria-label="Field">
        <div id="tip" popover="hint">Saves the file</div>
        <div id="menu" popover>A menu</div>';

    private array $mounted = [];

    protected function tearDown(): void
    {
        foreach ($this->mounted as [$tui, $view]) {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('profiles')]
    public function testPointingAtItShowsTheHint(Density $density, int $scale)
    {
        [$tui, $view] = $this->mount($density, $scale);
        $session = $view->getSession();
        $save = $view->getById('save');
        $tip = $view->getById('tip');
        $source = $view->getDocument()->saveHtml();
        $button = $session->render()->getBounds($save)[0];
        $row = (int) floor($button->y / (16 * $scale));
        $column = (int) floor($button->x / (8 * $scale)) + 1;
        $view->getRoot()->handlePointer($row, $column);
        $tui->processRender();
        $result = $session->render();
        self::assertNotSame('none', $result->getComputedStyle($tip)['display']);
        $bounds = $result->getBounds($tip);
        self::assertCount(1, $bounds);
        self::assertSame($button->y / (16 * $scale) + 1, $bounds[0]->y / (16 * $scale));
        self::assertSame($button->x, $bounds[0]->x);
        $view->getRoot()->handlePointer(1, 30);
        $tui->processRender();
        self::assertSame([], $session->render()->getBounds($tip));
        self::assertSame($source, $view->getDocument()->saveHtml());
        self::assertSame($save, $view->getById('save'));
    }

    #[DataProvider('profiles')]
    public function testFocusingItShowsTheHint(Density $density, int $scale)
    {
        [$tui, $view] = $this->mount($density, $scale);
        $session = $view->getSession();
        $save = $view->getById('save');
        $field = $view->getById('field');
        $tip = $view->getById('tip');
        $session->focus($save);
        $tui->processRender();
        self::assertSame($save, $session->getFocusedElement());
        self::assertSame($view->getRoot(), $tui->getFocus());
        self::assertNotEmpty($session->render()->getBounds($tip));
        $tui->handleInput("\t");
        $tui->processRender();
        self::assertSame($field, $session->getFocusedElement());
        self::assertSame([], $session->render()->getBounds($tip));
    }

    #[DataProvider('profiles')]
    public function testAHintLeavesAutoPopoversOpen(Density $density, int $scale)
    {
        [$tui, $view] = $this->mount($density, $scale);
        $session = $view->getSession();
        $tip = $view->getById('tip');
        $menu = $view->getById('menu');
        $session->showPopover($menu);
        $session->focus($view->getById('save'));
        $tui->processRender();
        self::assertNotEmpty($session->render()->getBounds($menu));
        self::assertNotEmpty($session->render()->getBounds($tip));
        $tui->handleInput("\x1b");
        $tui->processRender();
        self::assertSame([], $session->render()->getBounds($tip));
        self::assertNotEmpty($session->render()->getBounds($menu));
        $tui->processRender();
        self::assertSame([], $session->render()->getBounds($tip));
    }

    public static function profiles(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([1, 2] as $scale) {
                yield $density->value.' '.$scale => [$density, $scale];
            }
        }
    }

    private function mount(Density $density, int $scale): array
    {
        $tui = new Tui(null, new VirtualTerminal(40, 12));
        $view = new HtmlBuilder()->build(self::HTML);
        $view->getRoot()->setMediaContext(new MediaContext(40, 12)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
        $view->mount($tui);
        $this->mounted[] = [$tui, $view];
        $tui->start();
        $tui->setFocus(null);
        $view->getSession()->focus(null);
        $tui->processRender();

        return [$tui, $view];
    }
}
