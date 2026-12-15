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
        $view->getRoot()->setMediaContext(new MediaContext(ColorScheme::Dark, $density, false, false, false, new CellSize(8, 16)));
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $screen = new ScreenBuffer(40, 8);
            $screen->write($terminal->consumeOutput());
            $lines = explode("\n", $screen->getScreen());
            $this->assertStringContainsString('Details', $lines[0]);
            $this->assertStringContainsString('text', $lines[1]);
            $session = $view->getSession();
            $details = $view->getById('d');
            $paragraph = $view->getById('p');
            $children = iterator_to_array($details->childNodes);
            $this->assertSame(16.0, $session->render()->getBounds($paragraph)[0]->y);
            $view->getRoot()->handlePointerAt(1, 0, true);
            $this->assertTrue($details->hasAttribute('open'));
            $this->assertFalse($session->isChecked($view->getById('c')));
            $view->getRoot()->handlePointerAt(0, 0, true);
            $tui->processRender();
            $screen->write($terminal->consumeOutput());
            $this->assertFalse($details->hasAttribute('open'));
            $this->assertFalse($session->isChecked($view->getById('c')));
            $this->assertSame($details, $session->getFocusedElement());
            $this->assertSame($view->getRoot(), $tui->getFocus());
            $this->assertSame([], $session->render()->getBounds($paragraph));
            $this->assertStringNotContainsString('text', $screen->getScreen());
            $this->assertSame($children, iterator_to_array($details->childNodes));
            $this->assertSame($paragraph, $view->getById('p'));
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
