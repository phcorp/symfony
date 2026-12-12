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
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class FacadeFocusEligibilityTest extends TestCase
{
    #[DataProvider('provideDensities')]
    public function testEligibilityTracksCssNativeAndInertMutationsAfterRendering(Density $density)
    {
        $view = new HtmlBuilder()->build('<style>.gone{display:none}.invisible{visibility:hidden}</style><div id="parent"><input id="field"></div>');
        $view->getRoot()->setMediaContext(new MediaContext(40, 10, ColorScheme::Dark, $density, false, false));
        $field = $view->getById('field');
        $parent = $view->getById('parent');
        $outer = new ContainerWidget();
        $tui = new Tui(null, new VirtualTerminal(40, 10));
        $tui->add($outer);
        $view->mount($tui, $outer);
        try {
            $tui->start();
            $eligible = static function (bool $expected) use ($tui, $view, $field): void {
                $view->getSession()->invalidate();
                $view->getRoot()->invalidate();
                $tui->requestRender();
                $tui->processRender();
                $tui->setFocus(null);
                $tui->handleInput("\x1b[17~");
                $tui->processRender();
                self::assertSame($expected ? $field : null, $view->getSession()->getFocusedElement());
            };
            $eligible(true);
            $parent->setAttribute('class', 'gone');
            $eligible(false);
            $parent->removeAttribute('class');
            $eligible(true);
            $parent->setAttribute('class', 'invisible');
            $eligible(false);
            $parent->removeAttribute('class');
            $eligible(true);
            $parent->setAttribute('inert', '');
            $eligible(false);
            $parent->removeAttribute('inert');
            $eligible(true);
            $outer->setStyle(new Style()->withHidden(true));
            $eligible(false);
            self::assertNull($tui->getFocus());
            $outer->setStyle(new Style()->withHidden(false));
            $eligible(true);
            self::assertSame($view->getRoot(), $tui->getFocus());
            self::assertSame($field, $view->getById('field'));
            self::assertSame($parent, $field->parentElement);
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('provideDensities')]
    public function testEmbeddedRememberedFocusSkipsAFieldHiddenSinceLeavingTheDocument(Density $density)
    {
        $view = new HtmlBuilder()->build('<iframe id="frame" style="width:30ch;height:6lh" srcdoc="&lt;input id=first&gt;&lt;div id=parent&gt;&lt;input id=remembered&gt;&lt;/div&gt;"></iframe>');
        $view->getRoot()->setMediaContext(new MediaContext(40, 10, ColorScheme::Dark, $density, false, false));
        $tui = new Tui(null, new VirtualTerminal(40, 10));
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $session = $view->getSession();
            $frame = $view->getById('frame');
            $child = $session->getEmbeddedSession($frame);
            self::assertNotNull($child);
            $remembered = $child->getDocument()->querySelector('#remembered');
            $first = $child->getDocument()->querySelector('#first');
            $session->focus($frame);
            $child->focus($remembered);
            $tui->setFocus($view->getRoot());
            self::assertSame($remembered, $child->getFocusedElement());
            $tui->setFocus(null);
            $tui->setFocus($view->getRoot());
            self::assertSame($remembered, $child->getFocusedElement());
            $tui->setFocus(null);
            $child->getDocument()->querySelector('#parent')->setAttribute('style', 'display:none');
            $child->invalidate();
            $view->getRoot()->invalidate();
            $tui->requestRender();
            $tui->processRender();
            $tui->setFocus($view->getRoot());
            $tui->processRender();
            self::assertSame($frame, $session->getFocusedElement());
            self::assertSame($first, $child->getFocusedElement());
            self::assertSame($child, $session->getFocusedSession());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function provideDensities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }
}
