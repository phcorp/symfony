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
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class NativeInlineOverflowAlignmentTest extends TestCase
{
    #[DataProvider('profiles')]
    public function testUnbreakableOverflowIsClippedAtItsDirectionalStart(string $alignment, string $direction, Density $density, int $scale)
    {
        $html = '<!doctype html><style>html,body{margin:0;padding:0}p{margin:0;width:5ch;white-space:nowrap;text-align:'.$alignment.';direction:'.$direction.'}</style><p><span id="span">abcdefghij</span></p>';
        $terminal = new VirtualTerminal(5, 3);
        $tui = new Tui(null, $terminal);
        $view = new HtmlBuilder()->build($html);
        $view->getRoot()->setMediaContext(new MediaContext()->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
        $document = $view->getSession()->getDocument();
        $source = $document->saveHtml();
        $span = $view->getById('span');
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $screen = new ScreenBuffer(5, 3);
            $screen->write($terminal->consumeOutput());
            $this->assertSame('rtl' === $direction ? 'fghij' : 'abcde', explode("\n", $screen->getScreen())[0]);
            $bounds = $view->getSession()->render()->getBounds($span)[0];
            $this->assertSame('rtl' === $direction ? -40.0 * $scale : 0.0, $bounds->x);
            $this->assertSame(80.0 * $scale, $bounds->width);
            $this->assertSame($span, $view->getById('span'));
            $this->assertSame($source, $document->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function profiles(): iterable
    {
        foreach (['start', 'end', 'left', 'right', 'center', 'justify'] as $alignment) {
            foreach (['ltr', 'rtl'] as $direction) {
                foreach ([Density::Regular, Density::Condensed] as $density) {
                    foreach ([1, 2] as $scale) {
                        yield $alignment.' '.$direction.' '.$density->value.' '.$scale => [$alignment, $direction, $density, $scale];
                    }
                }
            }
        }
    }
}
