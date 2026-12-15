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
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;

final class NativeLiteralColorLookupTest extends TestCase
{
    #[DataProvider('provideCapabilities')]
    public function testResolvedLookupColorsReachTheNativeCapabilityAdapter(Density $density, int $colors, string $code)
    {
        $lookup = static fn (string $name, string $scheme): ?array => 'blue' === $name ? [[1.0, 0.0, 0.0], 1.0] : null;
        $context = new RenderingContext(160, 64, null, null, null, null, [], null, [], null, null, $lookup);
        $view = new HtmlBuilder($context)->build('<style>p{margin:0}</style><p id="literal" style="color:blue">Literal</p><p id="function" style="color:color-mix(in srgb,blue 100%,black 0%)">Function</p>');
        $view->getRoot()->setMediaContext((new MediaContext())->withDensity($density)->withColors($colors));
        $document = $view->getDocument();
        $source = $document->saveHtml();
        $terminal = new VirtualTerminal(20, 4);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $result = $view->getSession()->render();
            $this->assertSame('#ff0000', $result->getComputedStyle($document->getElementById('literal'))['color']);
            $this->assertSame('color(srgb 1 0 0)', $result->getComputedStyle($document->getElementById('function'))['color']);
            $output = $terminal->getOutput();
            $cells = TerminalCellSnapshot::normalize($output, 20, 4);
            $this->assertSame(['L', [255, 0, 0], [0, 0, 0], ''], $cells[0][0]);
            $this->assertSame(['F', [255, 0, 0], [0, 0, 0], ''], $cells[1][0]);
            $screen = new ScreenBuffer(20, 4);
            $screen->write($output);
            $this->assertSame($code, TerminalCellSnapshot::sgrState($screen->getCells()[0][0]['style'])['fg']);
            $this->assertSame($lookup, $view->getSession()->getContext()->colorLookup);
            $this->assertSame($source, $document->saveHtml());
            $this->assertSame($document->getElementById('literal'), $view->getById('literal'));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function provideCapabilities(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([16 => '91', 256 => '38;5;196', MediaContext::TRUE_COLORS => '38;2;255;0;0'] as $colors => $code) {
                yield $density->value.' '.$colors => [$density, $colors, $code];
            }
        }
    }
}
