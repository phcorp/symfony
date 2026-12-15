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
use Symfony\Component\HtmlRenderer\Event\DocumentEvent;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\DataProvider\DensitiesTrait;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedLinkActivationTest extends TestCase
{
    use DensitiesTrait;

    #[DataProvider('densities')]
    public function testActivationUsesTheSourceLinkAfterItsPaintedCellChanges(Density $density)
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build('<div id="top"></div><p id="text">Read <a href="https://example.com/docs">the docs</a> or <a href="#end">the end</a></p><p id="end">End</p>');
        $view->getRoot()->setMediaContext(new MediaContext()->withDensity($density));
        $tui = new Tui(null, new VirtualTerminal(50, 10));
        $followed = new \ArrayObject();
        $view->getSession()->on('link', static function (DocumentEvent $event) use ($followed): void {
            $followed->append($event->data['href']);
        });
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $session = $view->getSession();
            $links = $view->querySelectorAll('a');
            $this->assertSame($links[0], $view->getElementAt(0, 6));
            $this->assertSame('https://example.com/docs', $view->getHrefAt(0, 6));
            $view->getById('top')->innerHTML = '<button>Over</button>';
            $session->invalidate();
            $tui->processRender();
            $this->assertNotSame($links[0], $view->getElementAt(0, 6));
            $session->activate($links[0]);
            $this->assertSame(['https://example.com/docs'], $followed->getArrayCopy());
            $this->assertSame($links[0], $session->getFocusedElement());
            $this->assertSame($view->getRoot(), $tui->getFocus());
            $session->activate($links[1]);
            $this->assertSame($view->getById('end'), $session->getTarget());
            $this->assertSame(['https://example.com/docs'], $followed->getArrayCopy());
            $view->getById('text')->setAttribute('inert', '');
            $session->invalidate();
            $session->activate($links[0]);
            $this->assertSame(['https://example.com/docs'], $followed->getArrayCopy());
            $this->assertSame($links[0], $view->querySelector('a'));
            $tui->processRender();
            $bounds = $session->render()->getViewportBounds($links[0]);
            $this->assertNotNull($bounds);
            $rect = $tui->getRenderer()->getWidgetRect($view->getRoot());
            $this->assertNotNull($rect);
            $row = $rect->row + (int) floor($bounds->y / 16);
            $column = $rect->col + (int) floor($bounds->x / 8) + 1;
            $this->assertSame('https://example.com/docs', $view->getHrefAt($row, $column));
            $this->assertSame('pointer', $view->getCursorAt($row, $column));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('densities')]
    public function testPointerActivationDismissesThePopoverAndRemovedLinksCannotActivate(Density $density)
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build('<p id="text">Read <a href="https://example.com/docs">the docs</a></p><div id="pop" popover>Menu</div>');
        $view->getRoot()->setMediaContext(new MediaContext()->withDensity($density));
        $tui = new Tui(null, new VirtualTerminal(50, 10));
        $followed = new \ArrayObject();
        $view->getSession()->on('link', static function (DocumentEvent $event) use ($followed): void {
            $followed->append($event->data['href']);
        });
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $session = $view->getSession();
            $link = $view->querySelector('a');
            $this->assertInstanceOf(\Dom\Element::class, $link);
            $popover = $view->getById('pop');
            $session->showPopover($popover);
            $tui->processRender();
            $this->assertSame('block', $session->render()->getComputedStyle($popover)['display']);
            $view->getRoot()->handlePointerAt(0, 6, true);
            $this->assertSame(['https://example.com/docs'], $followed->getArrayCopy());
            $this->assertSame('none', $session->render()->getComputedStyle($popover)['display']);
            $view->getById('text')->remove();
            $session->invalidate();
            $tui->processRender();
            $before = $session->getFocusedElement();
            $nativeFocus = $tui->getFocus();
            $session->activate($link);
            $this->assertSame(['https://example.com/docs'], $followed->getArrayCopy());
            $this->assertSame($before, $session->getFocusedElement());
            $this->assertSame($nativeFocus, $tui->getFocus());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }
}
