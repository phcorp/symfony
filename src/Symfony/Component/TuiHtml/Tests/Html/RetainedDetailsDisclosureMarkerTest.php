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
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedDetailsDisclosureMarkerTest extends TestCase
{
    #[DataProvider('defaultCases')]
    public function testInsideDisclosureMarkerAndPointerOwner(Density $density, bool $open, bool $explicit)
    {
        $html = '<details id="d"'.($open ? ' open' : '').'>'.($explicit ? '<summary>Summary</summary>' : '').'<p>Body</p></details>';
        $terminal = new VirtualTerminal(20, 6);
        $tui = new Tui(null, $terminal);
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $view->getRoot()->setDensity($density)->setMediaContext(new MediaContext(20, 6, ColorScheme::Dark, $density, false, false, false, new CellSize(8, 16)));
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $screen = new ScreenBuffer(20, 6);
            $screen->write($terminal->consumeOutput());
            self::assertSame(($open ? '▾ ' : '▸ ').($explicit ? 'Summary' : 'Details'), rtrim(explode("\n", $screen->getScreen())[0]));
            $session = $view->getSession();
            $details = $view->getById('d');
            $owner = $explicit ? $details->querySelector('summary') : $details;
            $children = iterator_to_array($details->childNodes);
            self::assertSame($owner, $session->render()->hitTest(4, 8));
            $view->getRoot()->handlePointer(0, 0, true);
            $tui->processRender();
            $screen->write($terminal->consumeOutput());
            self::assertSame(!$open, $details->hasAttribute('open'));
            self::assertSame($owner, $session->getFocusedElement());
            self::assertSame($view->getRoot(), $tui->getFocus());
            self::assertSame(($open ? '▸ ' : '▾ ').($explicit ? 'Summary' : 'Details'), rtrim(explode("\n", $screen->getScreen())[0]));
            self::assertSame($children, iterator_to_array($details->childNodes));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('authorCases')]
    public function testAuthoredMarkerPolicyAndClipping(Density $density, bool $explicit, string $rule, string $expected)
    {
        $html = '<style>'.$rule.'</style><details id="d" open>'.($explicit ? '<summary>Summary</summary>' : '').'<p>Body</p></details>';
        $terminal = new VirtualTerminal(20, 6);
        $tui = new Tui(null, $terminal);
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $view->getRoot()->setDensity($density)->setMediaContext(new MediaContext(20, 6, ColorScheme::Dark, $density, false, false, false, new CellSize(8, 16)));
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $screen = new ScreenBuffer(20, 6);
            $screen->write($terminal->consumeOutput());
            self::assertSame($expected, rtrim(explode("\n", $screen->getScreen())[0]));
            self::assertSame('Body', rtrim(explode("\n", $screen->getScreen())[1]));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function defaultCases(): iterable
    {
        foreach (Density::cases() as $density) {
            foreach ([false, true] as $open) {
                foreach ([false, true] as $explicit) {
                    yield $density->name.' '.($open ? 'open' : 'closed').' '.($explicit ? 'explicit' : 'fallback') => [$density, $open, $explicit];
                }
            }
        }
    }

    public static function authorCases(): iterable
    {
        foreach (Density::cases() as $density) {
            yield $density->name.' outside explicit' => [$density, true, 'summary{list-style-position:outside}', 'Summary'];
            yield $density->name.' none explicit' => [$density, true, 'summary{list-style:none}', 'Summary'];
            yield $density->name.' shadow fallback' => [$density, false, 'summary{list-style:none}', '▾ Details'];
            yield $density->name.' clipped explicit' => [$density, true, 'details{width:8ch;overflow:hidden}summary{white-space:nowrap}', '▾ Summar'];
            yield $density->name.' clipped fallback' => [$density, false, 'details{width:8ch;overflow:hidden;white-space:nowrap}', '▾ Detail'];
        }
    }
}
