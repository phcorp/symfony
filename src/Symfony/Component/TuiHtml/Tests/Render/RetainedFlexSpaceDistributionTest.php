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
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedFlexSpaceDistributionTest extends TestCase
{
    #[DataProvider('provideDensities')]
    public function testOriginalTenColumnSpaceBetweenKeepsItsFirstRemainder(Density $density)
    {
        $html = '<div style="display:flex;justify-content:space-between;gap:0ch"><span id="c0" style="flex-grow:0;">a</span><span id="c1" style="flex-grow:0;">b</span><span id="c2" style="flex-grow:0;">c</span></div>';
        $terminal = new VirtualTerminal(10, 5);
        $tui = new Tui(null, $terminal);
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
        $document = $view->getDocument();
        $source = $document->saveHtml();
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $screen = new ScreenBuffer(10, 5);
            $screen->write($terminal->consumeOutput());
            $this->assertSame('a    b   c', rtrim(explode("\n", $screen->getScreen())[0]));
            $result = $view->getSession()->render();
            foreach ([0.0, 40.0, 72.0] as $index => $x) {
                $this->assertSame($x, $result->getBounds($view->getById('c'.$index))[0]->x);
            }
            $this->assertSame($document, $view->getDocument());
            $this->assertSame($source, $document->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function provideDensities(): iterable
    {
        foreach (Density::cases() as $density) {
            yield $density->value => [$density];
        }
    }
}
