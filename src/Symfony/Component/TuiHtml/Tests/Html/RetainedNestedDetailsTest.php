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

final class RetainedNestedDetailsTest extends TestCase
{
    #[DataProvider('densities')]
    public function testNestedControlsRetainTheirDrawnRowsAndOnlyTheSelectedSummaryToggles(Density $density)
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build('<p>top</p><details id="outer" open style="border: 1px solid; padding: 0 2ch"><summary>Sum</summary><p id="p">line <a href="#end">jump</a></p><details id="inner" open><summary>In</summary><button id="b">Press</button></details><input id="i"></details><p id="end">end</p>');
        $view->getRoot()->setMediaContext(new MediaContext(40, 12)->withDensity($density));
        $tui = new Tui(null, new VirtualTerminal(40, 12));
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $session = $view->getSession();
            $outer = $view->getById('outer');
            $inner = $view->getById('inner');
            $button = $view->getById('b');
            $input = $view->getById('i');
            foreach (['p' => [3.0, 3.0, 34.0, 1.0], 'inner' => [4.0, 3.0, 34.0, 2.0], 'b' => [5.0, 3.0, 9.0, 1.0], 'i' => [6.0, 3.0, 20.0, 1.0]] as $id => $expected) {
                $bounds = $session->render()->getViewportBounds($view->getById($id));
                self::assertNotNull($bounds);
                self::assertSame($expected, [$bounds->y / 16, $bounds->x / 8, $bounds->width / 8, $bounds->height / 16]);
            }
            self::assertSame($button, $view->elementAt(5, 4));
            self::assertSame($input, $view->elementAt(6, 4));
            self::assertSame($inner->querySelector('summary'), $view->elementAt(4, 4));
            self::assertSame($outer->querySelector('summary'), $view->elementAt(2, 4));
            $pressed = new \ArrayObject();
            $session->on('click', static function (DocumentEvent $event) use ($pressed): void {
                $pressed->append($event->target);
            }, $button);
            $view->getRoot()->handlePointer(5, 4, true);
            self::assertSame([$button], $pressed->getArrayCopy());
            self::assertTrue($outer->hasAttribute('open'));
            self::assertTrue($inner->hasAttribute('open'));
            $tui->processRender();
            $view->getRoot()->handlePointer(6, 4, true);
            self::assertSame($input, $session->getFocusedElement());
            self::assertSame($view->getRoot(), $tui->getFocus());
            self::assertTrue($outer->hasAttribute('open'));
            $tui->processRender();
            $view->getRoot()->handlePointer(3, 8, true);
            self::assertSame($view->getById('end'), $session->getTarget());
            self::assertTrue($outer->hasAttribute('open'));
            $tui->processRender();
            $view->getRoot()->handlePointer(4, 4, true);
            self::assertFalse($inner->hasAttribute('open'));
            self::assertTrue($outer->hasAttribute('open'));
            $tui->processRender();
            $bounds = $session->render()->getViewportBounds($input);
            self::assertNotNull($bounds);
            self::assertSame([5.0, 3.0, 20.0, 1.0], [$bounds->y / 16, $bounds->x / 8, $bounds->width / 8, $bounds->height / 16]);
            self::assertSame($input, $view->elementAt(5, 4));
            self::assertSame([], $session->render()->getBounds($button));
            self::assertSame($button, $view->getById('b'));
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
