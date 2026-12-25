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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class NativeFrameFitPolicyTest extends TestCase
{
    #[DataProvider('provideConstraints')]
    public function testTerminalFrameFitRemainsBelowAuthoredWidthConstraints(string $declaration, int $expected, int $density, Density $terminalDensity)
    {
        $view = new HtmlBuilder(null, new HtmlRenderer(), new TerminalTextMeasurer(8 * $density, 16 * $density))->build('<iframe id="frame" style="width:38ch;'.$declaration.'" srcdoc="Child"></iframe>');
        $view->getRoot()->setMediaContext(new MediaContext()->withCellSize(new CellSize(8 * $density, 16 * $density))->withDensity($terminalDensity));
        $frame = $view->getById('frame');
        $source = $view->getDocument()->saveHtml();
        $outer = new ContainerWidget();
        $outer->add($view->getRoot());
        new Renderer()->renderFrame($outer, 35, 15);
        $this->assertSame((float) ($expected * 8 * $density), $view->getSession()->render()->getBounds($frame)[0]->width, $declaration);
        $this->assertSame($source, $view->getDocument()->saveHtml());
        $this->assertSame($frame, $view->getById('frame'));
    }

    public static function provideConstraints(): iterable
    {
        foreach ([1, 2] as $density) {
            foreach (['' => 35, 'max-width:none' => 38, 'min-width:40ch' => 40] as $declaration => $expected) {
                foreach ([Density::Regular, Density::Condensed] as $terminalDensity) {
                    yield $density.' '.$declaration.' '.$terminalDensity->value => [$declaration, $expected, $density, $terminalDensity];
                }
            }
        }
    }
}
