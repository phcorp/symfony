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
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedPercentageTranslationTest extends TestCase
{
    #[DataProvider('densities')]
    public function testAnAbsoluteElementIsCenteredByItsOwnSize(Density $density)
    {
        $terminal = new VirtualTerminal(40, 12);
        $tui = new Tui(null, $terminal);
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build('<style>.box { position: relative; height: 10 } .center { position: absolute; left: 50%; top: 50%; transform: translate(-50%, -50%); width: 10ch; height: 2 } .nudged { position: relative; width: 20ch; transform: translateX(50%) }</style>
            <div class="box"><p class="center" id="center">centered</p></div><p class="nudged" id="nudged">moved by half its width</p>');
        $view->getRoot()->setMediaContext(new MediaContext(40, 12)->withDensity($density));
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $center = $view->getSession()->render()->getViewportBounds($view->getById('center'));
            self::assertNotNull($center);
            self::assertSame([4.0, 15.0, 10.0, 2.0], [$center->y / 16, $center->x / 8, $center->width / 8, $center->height / 16], 'Its middle at the middle of the box: 20 - 5, 5 - 1.');
            $buffer = new ScreenBuffer(40, 12);
            $buffer->write($terminal->consumeOutput());
            $line = array_values(array_filter(explode("\n", $buffer->getScreen()), static fn (string $line) => str_contains($line, 'moved')))[0] ?? '';
            self::assertSame(10, strspn($line, ' '), 'A relative one moves by half its own width, 20 columns.');
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('densities')]
    public function testAPercentageMixedWithALengthInCalc(Density $density)
    {
        $terminal = new VirtualTerminal(40, 4);
        $tui = new Tui(null, $terminal);
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build('<p style="position: relative; width: 10ch; transform: translateX(calc(1 * 100% + 2ch))">moved</p>');
        $view->getRoot()->setMediaContext(new MediaContext(40, 4)->withDensity($density));
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $buffer = new ScreenBuffer(40, 4);
            $buffer->write($terminal->consumeOutput());
            self::assertSame(12, strspn(explode("\n", $buffer->getScreen())[0], ' '), 'Its own width and 2 columns.');
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }
}
