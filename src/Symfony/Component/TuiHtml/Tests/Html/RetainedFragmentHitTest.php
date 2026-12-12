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
use Symfony\Component\TuiHtml\Render\TerminalRenderer;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedFragmentHitTest extends TestCase
{
    #[DataProvider('scenes')]
    public function testFragmentLinksAreActivatedWhereTheirTextIsDrawn(Density $density, string $html, int $columns, bool $textSizing, array $inside, array $outside, array $click)
    {
        $terminal = new VirtualTerminal($columns, 8);
        $tui = new Tui(null, $terminal);
        $tui->setRenderer(new TerminalRenderer($tui->getRenderer()));
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $view->getRoot()->setMediaContext(new MediaContext($columns, 8, ColorScheme::Dark, $density, false, false, false, null, false, 16777216, $textSizing));
        $document = $view->getDocument();
        $before = $document->saveHtml();
        $link = $document->querySelector('a');
        $target = $view->getById('t');
        $view->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            self::assertSame($link, $view->elementAt(...$inside));
            self::assertNotSame($link, $view->elementAt(...$outside));
            self::assertNull($view->getSession()->getTarget());
            self::assertSame($link, $view->getRoot()->handlePointer($click[0], $click[1], true));
            self::assertSame($target, $view->getSession()->getTarget());
            $tui->processRender();
            self::assertStringNotContainsString('tui-fragment', $terminal->consumeOutput());
            self::assertSame($link, $document->querySelector('a'));
            self::assertSame($target, $view->getById('t'));
            self::assertSame($before, $document->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function scenes(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            yield $density->value.' larger' => [$density, '<h1 style="font-size: 2em; margin: 0">Go <a href="#t">there</a></h1><p id="t">target</p>', 30, true, [1, 15], [0, 5], [0, 8]];
        }
    }
}
