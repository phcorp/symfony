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

final class RetainedTableElementTest extends TestCase
{
    #[DataProvider('provideDensities')]
    public function testOriginalTableKeepsCaptionColumnsAndSpanningCell(Density $density)
    {
        $html = <<<'HTML'
            <table>
              <caption>Scores</caption>
              <thead><tr><th>Name</th><th>Score</th></tr></thead>
              <tbody><tr><td>Ada</td><td>10</td></tr><tr><td colspan="2" id="wide">wide</td><td>x</td></tr></tbody>
            </table>
            HTML;
        $view = new HtmlBuilder()->build($html);
        $view->getRoot()->setMediaContext((new MediaContext(40, 20))->withDensity($density))->setDensity($density);
        $document = $view->getDocument();
        $source = $document->saveHtml();
        $terminal = new VirtualTerminal(40, 20);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $wide = $view->getById('wide');
            self::assertSame('2', $wide->getAttribute('colspan'));
            $screen = new ScreenBuffer(40, 20);
            $screen->write($terminal->getOutput());
            $text = $screen->getScreen();
            self::assertStringContainsString('Scores', $text);
            self::assertMatchesRegularExpression('/^Name Score$/m', $text);
            self::assertMatchesRegularExpression('/^Ada  10$/m', $text);
            self::assertMatchesRegularExpression('/^wide       x$/m', $text);
            self::assertSame($wide, $document->getElementById('wide'));
            self::assertNotEmpty($view->getSession()->render()->getBounds($wide));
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
