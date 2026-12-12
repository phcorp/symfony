<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Html\Element;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class NativePasswordElementTest extends TestCase
{
    #[DataProvider('provideDensities')]
    public function testOriginalPasswordDoesNotReachTerminalOutputThroughGeneratedContent(Density $density)
    {
        $view = new HtmlBuilder()->build('<style>input::before { content: attr(value) }</style><input type="password" id="p" aria-label="Password" value="s3cr3t">');
        $view->getRoot()->setMediaContext((new MediaContext(20, 4))->withDensity($density))->setDensity($density);
        $document = $view->getDocument();
        $source = $document->saveHtml();
        $terminal = new VirtualTerminal(20, 4);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $screen = new ScreenBuffer(20, 4);
            $screen->write($terminal->getOutput());
            self::assertStringContainsString('••••••', $screen->getScreen());
            self::assertStringNotContainsString('s3cr3t', $screen->getScreen());
            self::assertStringNotContainsString('s3cr3t', $terminal->getOutput());
            self::assertSame('s3cr3t', $view->getSession()->getValue($view->getById('p')));
            self::assertSame($source, $document->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function provideDensities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }
}
