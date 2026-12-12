<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Compatibility;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedSmoothScrollLifecycleTest extends TestCase
{
    #[DataProvider('provideDensities')]
    public function testTheMountedDocumentUsesOnlyTheExistingNativeTick(Density $density)
    {
        $terminal = new VirtualTerminal(40, 10);
        $buffer = new ScreenBuffer(40, 10);
        $tui = new Tui(null, $terminal);
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build('<div id="box" style="overflow-x: auto; width: 10ch; scroll-behavior: smooth"><pre>'.implode('', range('a', 'z')).'abcd</pre></div>');
        $view->getRoot()->setMediaContext((new MediaContext(40, 10))->withDensity($density));
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $session = $view->getSession();
            $box = $view->getById('box');
            $session->scroll($box, 160, 0);
            $tui->requestRender();
            $tui->processRender();
            $buffer->write($terminal->consumeOutput());
            self::assertSame([0.0, 0.0], $session->getScroll($box));
            self::assertTrue($session->isAnimating());
            self::assertSame('a', explode("\n", $buffer->getScreen())[0][0]);
            usleep(200000);
            $tui->tick();
            $buffer->write($terminal->consumeOutput());
            self::assertSame([160.0, 0.0], $session->getScroll($box));
            self::assertFalse($session->isAnimating());
            self::assertSame('u', explode("\n", $buffer->getScreen())[0][0]);
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function provideDensities(): iterable
    {
        yield [Density::Regular];
        yield [Density::Condensed];
    }
}
