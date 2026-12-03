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
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedDetailsSummaryTest extends TestCase
{
    #[DataProvider('detailsCases')]
    public function testGeneratedSummaryKeepsItsPhysicalPointerRow(Density $density, bool $label)
    {
        $html = '<details id="d" open><p id="p">text</p></details>';
        $terminal = new VirtualTerminal(40, 8);
        $tui = new Tui(null, $terminal);
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build(($label ? '<label for="c">'.$html.'</label>' : $html).'<input type="checkbox" id="c">');
        $view->getRoot()->setDensity($density)->setMediaContext(new MediaContext(40, 8, ColorScheme::Dark, $density, false, false, false, new CellSize(8, 16)));
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $screen = new ScreenBuffer(40, 8);
            $screen->write($terminal->consumeOutput());
            $lines = explode("\n", $screen->getScreen());
            self::assertStringContainsString('Details', $lines[0]);
            self::assertStringContainsString('text', $lines[1]);
            $session = $view->getSession();
            $details = $view->getById('d');
            $paragraph = $view->getById('p');
            $children = iterator_to_array($details->childNodes);
            self::assertSame(16.0, $session->render()->getBounds($paragraph)[0]->y);
            $view->getRoot()->handlePointer(1, 0, true);
            self::assertTrue($details->hasAttribute('open'));
            self::assertFalse($session->isChecked($view->getById('c')));
            $view->getRoot()->handlePointer(0, 0, true);
            $tui->processRender();
            $screen->write($terminal->consumeOutput());
            self::assertFalse($details->hasAttribute('open'));
            self::assertFalse($session->isChecked($view->getById('c')));
            self::assertSame($details, $session->getFocusedElement());
            self::assertSame($view->getRoot(), $tui->getFocus());
            self::assertSame([], $session->render()->getBounds($paragraph));
            self::assertStringNotContainsString('text', $screen->getScreen());
            self::assertSame($children, iterator_to_array($details->childNodes));
            self::assertSame($paragraph, $view->getById('p'));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function detailsCases(): iterable
    {
        foreach (Density::cases() as $density) {
            yield $density->name.' standalone' => [$density, false];
            yield $density->name.' label' => [$density, true];
        }
    }
}
