<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Html\Element;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class RetainedNewElementFocusCycleTest extends TestCase
{
    #[DataProvider('provideDensities')]
    public function testOriginalControlsKeepTheirSemanticCycleInsideOneNativeWidget(Density $density)
    {
        $view = new HtmlBuilder()->build(<<<'HTML'
            <button id="b">Go</button>
            <input type="checkbox" id="c" aria-label="c">
            <input type="radio" id="r" aria-label="r">
            <button id="d" disabled>Off</button>
            HTML);
        $view->getRoot()->setMediaContext((new MediaContext(40, 10))->withDensity($density))->setDensity($density);
        $document = $view->getDocument();
        $source = $document->saveHtml();
        $session = $view->getSession();
        $tui = new Tui(null, new VirtualTerminal(40, 10));
        $view->mount($tui);
        try {
            $tui->start();
            $session->focus($view->getById('b'));
            self::assertSame([$view->getRoot()], $tui->getFocusManager()->getCycle());
            $observed = [$session->getFocusedElement()];
            foreach (['c', 'r'] as $id) {
                $tui->handleInput("\t");
                self::assertSame($view->getById($id), $session->getFocusedElement());
                self::assertSame($view->getRoot(), $tui->getFocus());
                $observed[] = $session->getFocusedElement();
            }
            self::assertSame([$view->getById('b'), $view->getById('c'), $view->getById('r')], $observed);
            self::assertFalse($session->focusNext(false, false));
            self::assertSame($view->getById('r'), $session->getFocusedElement());
            foreach (['c', 'b'] as $id) {
                $tui->handleInput("\x1b[Z");
                self::assertSame($view->getById($id), $session->getFocusedElement());
                self::assertSame($view->getRoot(), $tui->getFocus());
            }
            self::assertSame($source, $document->saveHtml());
            foreach (['b', 'c', 'r', 'd'] as $id) {
                self::assertSame($document->getElementById($id), $view->getById($id));
            }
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
