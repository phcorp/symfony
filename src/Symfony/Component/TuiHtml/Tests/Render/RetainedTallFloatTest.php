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
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\CpuTime;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedTallFloatTest extends TestCase
{
    use CpuTime;

    #[DataProvider('densities')]
    public function testTextWaitsBelowAllSixHundredFloatRows(Density $density)
    {
        $html = '<div style="float: left; width: 20ch; height: 600">x</div><p>after the float</p>';
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $view->getRoot()->setMediaContext(new MediaContext(20, 601)->withDensity($density));
        $paragraph = $view->querySelector('p');
        self::assertNotNull($paragraph);
        $source = $view->getDocument()->saveHtml();
        // A viewport that holds the whole page, so that nothing is outside it
        $terminal = new VirtualTerminal(20, 601);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        $tui->start();
        try {
            $start = self::cpuNow();
            $tui->processRender();
            self::assertLessThan(1, self::cpuNow() - $start);
            $result = $view->getSession()->render();
            $bounds = $result->getBounds($paragraph);
            self::assertCount(1, $bounds);
            self::assertSame([0, 601], [(int) ($bounds[0]->y / 16), (int) ($bounds[0]->height / 16)]);
            $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
            self::assertSame(['x', 'after the float'], array_column($text, 'text'));
            self::assertSame([0.0, 9600.0], array_column($text, 'y'));
            self::assertSame([8.0, 120.0], array_column($text, 'width'));
            self::assertSame([16.0, 16.0], array_column($text, 'height'));
            $screen = new ScreenBuffer(20, 601);
            $screen->write($terminal->consumeOutput());
            self::assertSame('x'.str_repeat(' ', 19), implode('', array_column($screen->getCells()[0], 'char')));
            foreach (\array_slice($screen->getCells(), 1, 599) as $row) {
                self::assertSame(str_repeat(' ', 20), implode('', array_column($row, 'char')));
            }
            self::assertSame(str_pad('after the float', 20), implode('', array_column($screen->getCells()[600], 'char')));
            self::assertSame($paragraph, $view->querySelector('p'));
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
