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
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedMixedFloatIntrinsicWidthTest extends TestCase
{
    #[DataProvider('provideDensities')]
    public function testOriginalInlineFloatAndBlockCompanionKeepTheirEightRows(Density $density)
    {
        $html = '<div style="position: relative; height: 8"><div style="position: absolute; top: 0; left: 0; border: 1px solid"><span style="float: left">[i]</span>Some text</div><div style="position: absolute; top: 4; left: 0; border: 1px solid"><span style="float: left">[i]</span><p>Some text</p></div></div>';
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $document = $view->getDocument();
        $source = $document->saveHtml();
        $owners = $view->querySelectorAll('div');
        $view->getRoot()->setMediaContext(new MediaContext(20, 10, ColorScheme::Dark, $density));
        $terminal = new VirtualTerminal(20, 10);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $screen = new ScreenBuffer(20, 10);
            $screen->write($terminal->consumeOutput());
            self::assertSame(['┌─────────────┐', '│[i] Some text│', '└─────────────┘', '', '┌─────────┐', '│[i] Some │', '│text     │', '└─────────┘'], array_map(rtrim(...), \array_slice(explode("\n", $screen->getScreen()), 0, 8)));
            $result = $view->getSession()->render();
            self::assertSame(120.0, $result->getBounds($owners[1])[0]->width);
            self::assertSame(88.0, $result->getBounds($owners[2])[0]->width);
            self::assertSame($owners, $view->querySelectorAll('div'));
            self::assertSame($source, $document->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function provideDensities(): iterable
    {
        foreach (Density::cases() as $density) {
            yield $density->value => [$density];
        }
    }
}
