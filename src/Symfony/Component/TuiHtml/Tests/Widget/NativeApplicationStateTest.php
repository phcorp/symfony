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
use Symfony\Component\Tui\Widget\LoaderWidget;
use Symfony\Component\Tui\Widget\ProgressBarWidget;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class NativeApplicationStateTest extends TestCase
{
    #[DataProvider('profiles')]
    public function testTheReducedMotionOfTheApplicationIsKept(Density $density, int $scale)
    {
        $terminal = new VirtualTerminal(40, 5);
        $tui = new Tui(null, $terminal);
        $tui->setReducedMotion();
        $view = new HtmlBuilder()->build('<p>a</p>');
        $view->getRoot()->setDensity($density);
        $view->mount($tui);
        try {
            $view->mount($tui);
            self::assertTrue($tui->prefersReducedMotion());
            $view->getRoot()->setMediaContext(new MediaContext(60, 10)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
            self::assertTrue($tui->prefersReducedMotion(), 'A document profile does not change the application preference.');
            $terminal->simulateResize(60, 10);
            self::assertTrue($tui->prefersReducedMotion());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('profiles')]
    public function testReducedMotionFreezesAnimations(Density $density, int $scale)
    {
        $tui = new Tui(null, new VirtualTerminal(40, 5));
        $view = new HtmlBuilder()->build('');
        $view->getRoot()->setMediaContext(new MediaContext()->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
        $view->mount($tui);
        try {
            $tui->setReducedMotion();
            self::assertTrue($tui->prefersReducedMotion());
            $tui->add($loader = new LoaderWidget('x'));
            $tui->add($bar = new ProgressBarWidget());
            $loader->setSpinner('line');
            $loader->setIntervalMs(80);
            $loader->start();
            $bar->start();
            $frame = $loader->getSpinnerFrame();
            self::assertFalse($loader->tick(0.24));
            self::assertSame($frame, $loader->getSpinnerFrame());
            $offset = $bar->getBarOffset();
            $bar->tick();
            $bar->tick();
            self::assertSame($offset, $bar->getBarOffset());
            $tui->setReducedMotion(false);
            self::assertTrue($loader->tick(0.24));
            self::assertNotSame($frame, $loader->getSpinnerFrame());
            $bar->tick();
            self::assertNotSame($offset, $bar->getBarOffset());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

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
            self::assertFalse($tui->prefersReducedMotion(), 'Document preferences stay local to the document.');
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
