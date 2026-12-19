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
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class ReadingFlowDocumentTest extends TestCase
{
    #[DataProvider('provideDensity')]
    public function testRetainedFixtureUsesCoreReadingOrderThroughRealF6(Density $density)
    {
        $fixture = file_get_contents(__DIR__.'/../Fixtures/Compat/css-reading-flow.html');
        $view = (new HtmlBuilder())->build('<!doctype html><html><body>'.$fixture.'</body></html>');
        $view->getRoot()->setMediaContext(new MediaContext(60, 80, ColorScheme::Dark, $density))->setDensity($density);
        $tui = new Tui(null, new VirtualTerminal(60, 80));
        try {
            $view->mount($tui);
            $tui->start();
            $tui->processRender();
            $tui->setFocus(null);
            $expected = ['g2', 'g1', 'g3', 'r3', 'r2', 'r1', 'f2', 'f3', 'f1', 'o3', 'o1', 'o2', 'g2'];
            foreach ($expected as $id) {
                $tui->handleInput("\x1b[17~");
                $tui->processRender();
                $this->assertSame($view->getById($id), $view->getSession()->getFocusedElement());
            }
            $this->assertSame($fixture, file_get_contents(__DIR__.'/../Fixtures/Compat/css-reading-flow.html'));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function provideDensity(): iterable
    {
        yield 'regular' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }
}
