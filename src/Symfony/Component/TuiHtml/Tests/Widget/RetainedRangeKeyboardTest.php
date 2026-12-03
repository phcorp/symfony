<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Widget;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Event\DocumentEvent;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class RetainedRangeKeyboardTest extends TestCase
{
    #[DataProvider('provideDensities')]
    public function testOriginalKeysRespectBoundsAndEmitOnlyValueChanges(Density $density)
    {
        $view = new HtmlBuilder()->build('<input type="range" id="r" min="0" max="10" step="2" value="4">');
        $view->getRoot()->setMediaContext((new MediaContext(40, 4))->withDensity($density))->setDensity($density);
        $document = $view->getDocument();
        $source = $document->saveHtml();
        $session = $view->getSession();
        $range = $view->getById('r');
        $changes = [];
        $session->on('change', static function (DocumentEvent $event) use (&$changes, $session, $range): void {
            self::assertSame($range, $event->target);
            $changes[] = $session->getValue($event->target);
        }, $range);
        $tui = new Tui(null, new VirtualTerminal(40, 4));
        $view->mount($tui);
        try {
            $tui->start();
            $session->focus($range);
            foreach ([["\x1b[C", '6'], ["\x1b[F", '10'], ["\x1b[C", '10'], ["\x1b[H", '0']] as [$key, $expected]) {
                $tui->handleInput($key);
                self::assertSame($expected, $session->getValue($range));
                self::assertSame($range, $session->getFocusedElement());
                self::assertSame($view->getRoot(), $tui->getFocus());
            }
            self::assertSame(['6', '10', '0'], $changes);
            self::assertSame($source, $document->saveHtml());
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
