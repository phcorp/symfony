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
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class NativeApplicationStateTest extends TestCase
{
    #[DataProvider('profiles')]
    public function testMediaContextReachesTheDocumentWithTheApplicationViewport(Density $density, int $scale)
    {
        $terminal = new VirtualTerminal(50, 7);
        $renderer = new Renderer();
        $tui = new Tui(null, $terminal, null, null, $renderer);
        $outer = new ContainerWidget();
        $tui->add($outer);
        $view = new HtmlBuilder()->build('');
        $view->getRoot()->setMediaContext(new MediaContext(80, 24)->withDensity($density)->withReducedMotion(true)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
        $view->mount($tui, $outer);
        try {
            $renderer->renderFrame($outer, 50, 7);
            $context = $view->getSession()->getContext();
            self::assertSame('reduce', $context->mediaFeatures['prefers-reduced-motion']);
            self::assertSame(50.0, $context->width / (8 * $scale));
            self::assertSame(7.0, $context->height / (16 * $scale));
            self::assertSame($density->value, $context->mediaFeatures['tui-density']['value']);
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function profiles(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([1, 2] as $scale) {
                yield $density->value.' '.$scale => [$density, $scale];
            }
        }
    }
}
