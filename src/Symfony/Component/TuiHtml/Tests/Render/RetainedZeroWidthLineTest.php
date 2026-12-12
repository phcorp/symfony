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
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\CpuTime;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedZeroWidthLineTest extends TestCase
{
    use CpuTime;

    #[DataProvider('densities')]
    public function testTextWithNoRoomPastItsPaddingStillAdvancesWithoutEmptyRetryRows(Density $density)
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build('<p style="margin:0;width:1ch;padding-left:2ch;overflow-wrap:anywhere">hello world</p>');
        $view->getRoot()->setMediaContext(new MediaContext(3, 10)->withDensity($density));
        $source = $view->getDocument()->saveHtml();
        // A viewport as wide as the padded paragraph and as tall as its ten rows, so that no letter is outside it
        $tui = new Tui(null, new VirtualTerminal(3, 10));
        $view->mount($tui);
        $tui->start();
        try {
            $start = self::cpuNow();
            $tui->processRender();
            self::assertLessThan(1, self::cpuNow() - $start);
            $result = $view->getSession()->render();
            $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
            self::assertCount(10, $text);
            self::assertSame(str_split('helloworld'), array_column($text, 'text'));
            self::assertSame(array_map(static fn (int $row): float => $row * 16.0, range(0, 9)), array_column($text, 'y'));
            self::assertSame(array_fill(0, 10, 16.0), array_column($text, 'x'));
            self::assertSame(array_fill(0, 10, 8.0), array_column($text, 'width'));
            self::assertSame($source, $view->getDocument()->saveHtml());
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
