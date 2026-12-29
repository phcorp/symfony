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

final class RetainedInertNavigationTest extends TestCase
{
    #[DataProvider('cases')]
    public function testInertSubtreesAreExcludedFromNativePointerAndDocumentNavigation(Density $density, string $html, array $expected)
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $view->getRoot()->setMediaContext(new MediaContext()->withDensity($density));
        $tui = new Tui(null, new VirtualTerminal(40, 8));
        $events = new \ArrayObject();
        $session = $view->getSession();
        $session->on('click', static function (DocumentEvent $event) use ($events): void {
            $events->append($event->target);
        }, $view->getById('off'));
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $this->assertSame([$view->getRoot()], $tui->getFocusManager()->getCycle());
            $off = $view->getById('off');
            $bounds = $session->render()->getViewportBounds($off);
            $this->assertNotNull($bounds);
            $row = (int) floor($bounds->y / 16);
            $column = (int) floor($bounds->x / 8);
            $this->assertSame($view->getById('main'), $view->getElementAt($row, $column));
            $view->getRoot()->handlePointerAt($row, $column, true);
            $this->assertSame([], $events->getArrayCopy());
            $this->assertNotSame($off, $session->getFocusedElement());
            if (null !== $back = $view->querySelector('#back')) {
                $this->assertSame('auto', $session->render()->getComputedStyle($back)['interactivity']);
                $backBounds = $session->render()->getViewportBounds($back);
                $this->assertNotNull($backBounds);
                $backRow = (int) floor($backBounds->y / 16);
                $backColumn = (int) floor($backBounds->x / 8);
                $tui->processRender();
                $this->assertSame($view->getById('main'), $view->getElementAt($backRow, $backColumn));
                $view->getRoot()->handlePointerAt($backRow, $backColumn, true);
                $this->assertNotSame($back, $session->getFocusedElement());
            }
            $tui->setFocus($view->getRoot());
            $focused = [];
            foreach ($expected as $id) {
                $tui->handleInput("\t");
                $focused[] = $session->getFocusedElement()?->id;
                $this->assertSame($view->getRoot(), $tui->getFocus());
            }
            $this->assertSame($expected, $focused);
            $tui->handleInput("\t");
            $this->assertSame($expected[0], $session->getFocusedElement()?->id);
            $this->assertSame($off, $view->getById('off'));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function cases(): iterable
    {
        foreach (Density::cases() as $density) {
            yield $density->value.' attribute' => [$density, '<main id="main"><div inert id="inert"><button id="off">Off</button></div><button id="on">On</button></main>', ['on']];
            yield $density->value.' CSS ancestor remains inert' => [$density, '<style>.busy { interactivity: inert } .back { interactivity: auto }</style><main id="main"><div class="busy"><button id="off">Off</button><button id="back" class="back">Back</button></div><button id="on">On</button></main>', ['on']];
        }
    }
}
