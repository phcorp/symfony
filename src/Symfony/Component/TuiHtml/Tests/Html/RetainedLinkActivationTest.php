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
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedLinkActivationTest extends TestCase
{
    #[DataProvider('densities')]
    public function testActivationUsesTheSourceLinkAfterItsPaintedCellChanges(Density $density)
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build('<div id="top"></div><p id="text">Read <a href="https://example.com/docs">the docs</a> or <a href="#end">the end</a></p><p id="end">End</p>');
        $view->getRoot()->setMediaContext(new MediaContext(50, 10)->withDensity($density));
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
            self::assertSame($links[0], $view->elementAt(0, 6));
            self::assertSame('https://example.com/docs', $view->hrefAt(0, 6));
            $view->getById('top')->innerHTML = '<button>Over</button>';
            $session->invalidate();
            $tui->processRender();
            self::assertNotSame($links[0], $view->elementAt(0, 6));
            $session->activate($links[0]);
            self::assertSame(['https://example.com/docs'], $followed->getArrayCopy());
            self::assertSame($links[0], $session->getFocusedElement());
            self::assertSame($view->getRoot(), $tui->getFocus());
            $session->activate($links[1]);
            self::assertSame($view->getById('end'), $session->getTarget());
            self::assertSame(['https://example.com/docs'], $followed->getArrayCopy());
            $view->getById('text')->setAttribute('inert', '');
            $session->invalidate();
            $session->activate($links[0]);
            self::assertSame(['https://example.com/docs'], $followed->getArrayCopy());
            self::assertSame($links[0], $view->querySelector('a'));
            $tui->processRender();
            $bounds = $session->render()->getViewportBounds($links[0]);
            self::assertNotNull($bounds);
            $rect = $tui->getRenderer()->getWidgetRect($view->getRoot());
            self::assertNotNull($rect);
            $row = $rect->row + (int) floor($bounds->y / 16);
            $column = $rect->col + (int) floor($bounds->x / 8) + 1;
            self::assertSame('https://example.com/docs', $view->hrefAt($row, $column));
            self::assertSame('pointer', $view->cursorAt($row, $column));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('densities')]
    public function testPointerActivationDismissesThePopoverAndRemovedLinksCannotActivate(Density $density)
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build('<p id="text">Read <a href="https://example.com/docs">the docs</a></p><div id="pop" popover>Menu</div>');
        $view->getRoot()->setMediaContext(new MediaContext(50, 10)->withDensity($density));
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
            self::assertInstanceOf(\Dom\Element::class, $link);
            $popover = $view->getById('pop');
            $session->showPopover($popover);
            $tui->processRender();
            self::assertSame('block', $session->render()->getComputedStyle($popover)['display']);
            $view->getRoot()->handlePointer(0, 6, true);
            self::assertSame(['https://example.com/docs'], $followed->getArrayCopy());
            self::assertSame('none', $session->render()->getComputedStyle($popover)['display']);
            $view->getById('text')->remove();
            $session->invalidate();
            $tui->processRender();
            $before = $session->getFocusedElement();
            $nativeFocus = $tui->getFocus();
            $session->activate($link);
            self::assertSame(['https://example.com/docs'], $followed->getArrayCopy());
            self::assertSame($before, $session->getFocusedElement());
            self::assertSame($nativeFocus, $tui->getFocus());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }
}
