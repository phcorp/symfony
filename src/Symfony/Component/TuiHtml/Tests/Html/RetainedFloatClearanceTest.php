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

final class RetainedFloatClearanceTest extends TestCase
{
    #[DataProvider('provideCases')]
    public function testClearedFlexRowsFollowCssMarginCollapse(string $html, array $expected, Density $density)
    {
        $terminal = new VirtualTerminal(20, 8);
        $tui = new Tui(null, $terminal);
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $document = $view->getDocument();
        $serialized = $document->saveHtml();
        $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $screen = new ScreenBuffer(20, 8);
            $screen->write($terminal->consumeOutput());
            $this->assertSame($expected, \array_map('rtrim', \array_slice(explode("\n", $screen->getScreen()), 0, \count($expected))));
            $this->assertSame($document, $view->getDocument());
            $this->assertSame($serialized, $document->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function provideCases(): iterable
    {
        $cases = [
            ['<div style="float: left; width: 5ch; height: 3">F</div><div style="clear: both; margin-top: 2; display: flex"><span>a</span><span>b</span></div>', ['F', '', '', 'ab']],
            ['<div style="float: right; width: 5ch; height: 3">R<br>R<br>R</div><div style="clear: both; margin-top: 2; display: flex"><span>a</span><span>b</span></div>', ['               R', '               R', '               R', 'ab']],
            ['<div style="float: right; width: 5ch; height: 3">R<br>R<br>R</div><div style="clear: left; margin-top: 2; display: flex"><span>a</span><span>b</span></div>', ['', '', 'ab             R', '               R', '               R']],
        ];
        foreach ($cases as $index => [$html, $expected]) {
            foreach (Density::cases() as $density) {
                yield $index.' '.$density->value => [$html, $expected, $density];
            }
        }
    }
}
