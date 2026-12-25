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
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\TabsWidget;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\DataProvider\DensitiesTrait;

final class NativeDocumentInteractionTest extends TestCase
{
    use DensitiesTrait;

    public function testSourceFocusEligibilityTracksCssAndInertMutations()
    {
        $view = new HtmlBuilder()->build('<style>.gone{display:none}.invisible{visibility:hidden}</style><div id="parent"><input id="field"></div>');
        $session = $view->getSession();
        $field = $view->getById('field');
        $parent = $view->getById('parent');
        $outer = new ContainerWidget();
        $outer->add($view->getRoot());
        $renderer = new Renderer();
        $refresh = static function () use ($view, $outer, $renderer): void {
            $view->getSession()->invalidate();
            $view->getRoot()->invalidate();
            $renderer->renderFrame($outer, 40, 10);
        };
        $eligible = static function (bool $expected) use ($session, $field): void {
            $session->focus(null);
            $session->focusNext();
            self::assertSame($expected ? $field : null, $session->getFocusedElement());
        };
        $eligible(true);
        $parent->setAttribute('class', 'gone');
        $refresh();
        $eligible(false);
        $parent->removeAttribute('class');
        $refresh();
        $eligible(true);
        $parent->setAttribute('class', 'invisible');
        $refresh();
        $eligible(false);
        $parent->removeAttribute('class');
        $refresh();
        $eligible(true);
        $parent->setAttribute('inert', '');
        $refresh();
        $eligible(false);
        $parent->removeAttribute('inert');
        $refresh();
        $eligible(true);
        $this->assertSame($field, $view->getById('field'));
        $this->assertNotNull($session->render());
    }

    public function testTabReachesLinksThatHoldOnlyBlocks()
    {
        $view = new HtmlBuilder()->build('<a id="first" href="#1">first</a><table><tr><td><a id="cell" href="#2"><div>Cell block link</div></a></td></tr></table><div><a id="flow" href="#3"><div>Flow block link</div></a></div><a id="last" href="#4">last</a>');
        $tui = new Tui(null, new VirtualTerminal(60, 12), null, null, new Renderer());
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $session = $view->getSession();
            $order = [];
            for ($i = 0; $i < 4; ++$i) {
                $session->focusNext();
                $order[] = $session->getFocusedElement()?->id;
            }
            $this->assertSame(['first', 'cell', 'flow', 'last'], $order);
        } finally {
            $tui->stop();
        }
    }

    #[DataProvider('densities')]
    public function testPhysicalSourceClicksNavigateFragmentsWithExplicitNativeTabs(Density $density)
    {
        foreach (['<p id="link" style="margin:0"><a href="#target">Jump</a></p><p id="target">Target</p>', '<tui-tabs><section title="First"><p id="link" style="margin:0"><a href="#target">Jump</a></p><p id="target">Target</p></section></tui-tabs>'] as $html) {
            $view = new HtmlBuilder()->build($html);
            $view->getRoot()->setMediaContext((new MediaContext())->withDensity($density));
            $source = $view->getDocument()->saveHtml();
            $renderer = new Renderer();
            $tui = new Tui(null, $terminal = new VirtualTerminal(40, 15), null, null, $renderer);
            if (str_starts_with($html, '<tui-tabs>')) {
                $tabs = new TabsWidget();
                $tui->add($tabs);
                $view->getRoot()->setLabel('First');
                $view->mount($tui, $tabs);
            } else {
                $view->mount($tui);
            }
            try {
                $tui->start();
                $tui->processRender();
                $session = $view->getSession();
                $link = $view->querySelector('a');
                $result = $session->render();
                $rect = $result->getBounds($view->getById('link'))[0];
                $operations = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'] && 'Jump' === $operation['text']));
                $this->assertCount(1, $operations);
                $this->assertSame('#target', $operations[0]['href']);
                $native = $tui->getWidgetRect($view->getRoot());
                $this->assertNotNull($native);
                $row = $native->row + (int) floor($rect->y / 16);
                $column = $native->col + (int) floor($rect->x / 8);
                $this->assertSame('#target', $view->getHrefAt($row, $column));
                $this->assertSame($link, $view->getElementAt($row, $column));
                $screen = new ScreenBuffer(40, 15);
                $screen->write($terminal->getOutput());
                $this->assertSame(['J', 'u', 'm', 'p'], array_column(\array_slice($screen->getCells()[$row], $column, 4), 'char'));
                $clicks = [];
                $session->on('click', static function ($event) use (&$clicks): void { $clicks[] = $event->target; });
                $this->assertNull($session->getTarget());
                $this->assertSame($link, $view->getRoot()->handlePointerAt((int) ($rect->y / 16), (int) ($rect->x / 8), true));
                $this->assertSame([$link], $clicks);
                $this->assertSame($view->getById('target'), $session->getTarget());
                $this->assertSame($view->getRoot(), $tui->getFocus());
                $tui->processRender();
                $this->assertSame($source, $view->getDocument()->saveHtml());
            } finally {
                $view->unmount();
                $tui->stop();
            }
        }
    }
}
