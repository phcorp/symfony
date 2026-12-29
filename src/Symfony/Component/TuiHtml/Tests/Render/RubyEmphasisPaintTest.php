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
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\DataProvider\DensitiesTrait;

final class RubyEmphasisPaintTest extends TestCase
{
    use DensitiesTrait;

    #[DataProvider('densities')]
    public function testTerminalRubyRetainsTheAnnotationAndItsOutsideEmphasis(Density $density)
    {
        $view = new HtmlBuilder()->build('<style>p{margin:0;text-emphasis:dot}</style><p><ruby>漢<rt id="rt">kan</rt></ruby>字</p>');
        $view->getRoot()->setMediaContext((new MediaContext())->withDensity($density));
        $tui = new Tui(null, $terminal = new VirtualTerminal(10, 6));
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $marks = array_values(array_filter($view->getSession()->render()->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'] && '•' === $operation['text']));
            $this->assertCount(2, $marks);
            $this->assertSame([0.0, 16.0], array_column($marks, 'y'));
            $this->assertSame('none', $view->getSession()->render()->getComputedStyle($view->getSession()->getDocument()->getElementById('rt'))['text-emphasis-style']);
            $screen = new ScreenBuffer(10, 6);
            $screen->write($terminal->getOutput());
            // Like Chrome, the annotation wider than its base overhangs the text after it
            $this->assertSame([' •', 'kan•', '漢字'], \array_slice(\array_map('rtrim', explode("\n", $screen->getScreen())), 0, 3));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }
}
