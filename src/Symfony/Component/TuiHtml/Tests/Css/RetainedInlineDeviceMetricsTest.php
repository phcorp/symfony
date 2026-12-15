<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Css;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedInlineDeviceMetricsTest extends TestCase
{
    #[DataProvider('provideDensities')]
    public function testLiveDeviceMetricsResolveTheSameCssSpacingForEachFrame(Density $density)
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build('<p id="p"><span style="text-transform:uppercase">ABC</span></p>');
        $root = $view->getRoot();
        $root->setDensity($density)->setMediaContext((new MediaContext(40, 6))->withDensity($density));
        $document = $view->getDocument();
        $span = $document->querySelector('span');
        $terminal = new VirtualTerminal(40, 6);
        $buffer = new ScreenBuffer(40, 6);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $buffer->write($terminal->consumeOutput());
            self::assertSame('ABC', rtrim(explode("\n", $buffer->getScreen())[0]));
            $span->setAttribute('style', 'text-transform:lowercase;letter-spacing:8px;hyphens:auto');
            $source = $document->saveHtml();
            foreach ([[16, 'a b c', 8.0], [32, 'a  b  c', 16.0], [16, 'a b c', 8.0]] as [$height, $expected, $spacing]) {
                $root->setMediaContext((new MediaContext(40, 6))->withDensity($density)->withCellSize(new CellSize(8, $height)));
                $tui->processRender();
                $buffer->write($terminal->consumeOutput());
                self::assertSame($expected, rtrim(explode("\n", $buffer->getScreen())[0]));
                $result = $view->getSession()->render();
                $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op) => 'text' === $op['type']));
                self::assertSame($spacing, $text[0]['letter-spacing']);
                self::assertSame($source, $document->saveHtml());
                self::assertSame($span, $document->querySelector('span'));
            }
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
