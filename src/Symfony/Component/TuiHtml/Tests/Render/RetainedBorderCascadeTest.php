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
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedBorderCascadeTest extends TestCase
{
    #[DataProvider('scenes')]
    public function testBorderPaintUsesTheComputedColor(string $css, string $color, string $sequence, Density $density, int $scale)
    {
        $terminal = new VirtualTerminal(20, 10);
        $tui = new Tui(null, $terminal);
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build('<style>p{margin:0;width:10ch;height:3lh;color:blue}'.$css.'</style><p id="p">text</p>');
        $view->getRoot()->setMediaContext(new MediaContext()->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
        $element = $view->getById('p');
        $source = $view->getDocument()->saveHtml();
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $screen = new ScreenBuffer(20, 10);
            $screen->write($terminal->consumeOutput());
            $first = $view->getSession()->render();
            foreach (['top', 'right', 'bottom', 'left'] as $edge) {
                $this->assertSame($color, $first->getComputedStyle($element)['border-'.$edge.'-color']);
            }
            $cell = $screen->getCells()[0][0];
            $this->assertNotSame(' ', $cell['char']);
            $this->assertStringContainsString($sequence, $cell['style']);
            $this->assertStringNotContainsString('38;2;255;0;0', $cell['style']);
            $this->assertSame($source, $view->getDocument()->saveHtml());
            $this->assertSame($element, $view->getById('p'));
            $element->setAttribute('style', 'color:lime');
            $view->getSession()->invalidate();
            $tui->processRender();
            $screen->write($terminal->consumeOutput());
            $this->assertSame('lime', $view->getSession()->render()->getComputedStyle($element)['border-top-color']);
            $this->assertStringContainsString('38;2;0;255;0', $screen->getCells()[0][0]['style']);
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function scenes(): iterable
    {
        $cases = [
            'source order' => 'p{border-color:red;border:1px solid;border:2px dashed}',
            'important' => 'p{border-color:red!important;border:1px solid!important;border:2px dashed!important}',
            'layers' => '@layer base{p{border-color:red}}p{border:1px solid;border:2px dashed}',
            'explicit currentColor' => 'p{border-color:red;border:1px solid currentColor}',
        ];
        foreach ($cases as $name => $css) {
            foreach ([Density::Regular, Density::Condensed] as $density) {
                foreach ([1, 2] as $scale) {
                    yield $name.' '.$density->value.' '.$scale => [$css, 'blue', '38;2;0;0;255', $density, $scale];
                }
            }
        }
    }
}
