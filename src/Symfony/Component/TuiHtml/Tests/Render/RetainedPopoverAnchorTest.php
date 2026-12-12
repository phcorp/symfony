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

final class RetainedPopoverAnchorTest extends TestCase
{
    #[DataProvider('densities')]
    public function testNativePopoverInputKeepsItsInvokerAsDocumentAnchor(Density $density)
    {
        $view = new HtmlBuilder()->build('<style>*{margin:0}button{margin-left:3ch;margin-top:2lh}#popup{inset:auto;margin:0;width:6ch;height:1lh;position-area:bottom span-right}</style><button id="show" popovertarget="popup">Show</button><div id="popup" popover>Menu</div>');
        $view->getRoot()->setMediaContext((new MediaContext(30, 12))->withDensity($density));
        $source = $view->getDocument()->saveHtml();
        $tui = new Tui(null, $terminal = new VirtualTerminal(30, 12));
        $view->mount($tui);
        $session = $view->getSession();
        $button = $view->getById('show');
        $popup = $view->getById('popup');
        $toggles = [];
        $session->on('toggle', static function ($event) use (&$toggles): void { $toggles[] = [$event->target, $event->data]; });
        try {
            $tui->start();
            $tui->processRender();
            self::assertSame([], $session->render()->getBounds($popup));
            $session->focus($button, true);
            self::assertSame($button, $session->getFocusedElement());
            self::assertSame($view->getRoot(), $tui->getFocus());
            $tui->handleInput("\r");
            $tui->processRender();
            $result = $session->render();
            $anchor = $result->getBounds($button)[0];
            $bounds = $result->getBounds($popup)[0];
            self::assertSame($anchor->x, $bounds->x);
            self::assertSame($anchor->y + $anchor->height, $bounds->y);
            self::assertSame([[$popup, ['oldState' => 'closed', 'newState' => 'open']]], $toggles);
            $native = $tui->getWidgetRect($view->getRoot());
            self::assertNotNull($native);
            $sourceBounds = array_map(static fn ($rect): array => [$rect->x, $rect->y, $rect->width, $rect->height], $result->getBounds($popup->firstChild));
            $texts = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'] && \in_array([$operation['x'], $operation['y'], $operation['width'], $operation['height']], $sourceBounds, true)));
            self::assertSame('Menu', implode('', array_column($texts, 'text')));
            $screen = new ScreenBuffer(30, 12);
            $screen->write($terminal->getOutput());
            foreach ($texts as $text) {
                $row = $native->row + (int) floor($text['y'] / 16);
                $column = $native->col + (int) floor($text['x'] / 8);
                self::assertSame(str_split($text['text']), array_column(\array_slice($screen->getCells()[$row], $column, \strlen($text['text'])), 'char'));
                self::assertSame($popup, $view->elementAt($row, $column));
            }
            self::assertSame($source, $view->getDocument()->saveHtml());
        } finally {
            $tui->stop();
            $view->unmount();
        }
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }
}
