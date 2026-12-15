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
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class AnonymousCascadeTest extends TestCase
{
    #[DataProvider('provideDensities')]
    public function testAnonymousTextKeepsItsOwnersUsedStylesWithoutInheritingItsBackground(Density $density)
    {
        $view = new HtmlBuilder()->build('<!doctype html><style>@property --shade{syntax:"<color>";inherits:false;initial-value:blue}#owner{--shade:red;color:var(--shade);font-weight:700;font-style:italic;background:green}p{color:var(--shade)}</style><div id="owner">anonymous<p id="child">semantic child</p></div>');
        $view->getRoot()->setMediaContext(new MediaContext(80, 24, ColorScheme::Dark, $density, false, false));
        $owner = $view->getById('owner');
        $anonymous = $owner->firstChild;
        self::assertInstanceOf(\Dom\Text::class, $anonymous);
        $source = $view->getDocument()->saveHtml();
        $tui = new Tui(null, new VirtualTerminal(80, 24));
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $result = $view->getSession()->render();
            $runs = [];
            $visit = static function (Fragment $fragment) use (&$visit, &$runs): void {
                if (null !== $fragment->text) {
                    $runs[] = $fragment;
                }
                foreach ($fragment->children as $child) {
                    $visit($child);
                }
            };
            $visit($result->getLayout());
            self::assertCount(2, $runs);
            self::assertSame($anonymous, $runs[0]->node);
            self::assertSame('anonymous', $runs[0]->text);
            self::assertSame('red', $runs[0]->style['color']);
            self::assertSame('700', $runs[0]->style['font-weight']);
            self::assertSame('italic', $runs[0]->style['font-style']);
            self::assertArrayNotHasKey('background', $runs[0]->style);
            self::assertArrayNotHasKey('background-color', $runs[0]->style);
            self::assertSame('blue', $result->getComputedStyle($view->getById('child'))['color']);
            self::assertSame('blue', $runs[1]->style['color']);
            self::assertSame('green', $result->getComputedStyle($owner)['background-color']);
            $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
            self::assertSame(['anonymous', 'semantic child'], array_column($text, 'text'));
            self::assertSame(['red', 'blue'], array_column($text, 'color'));
            self::assertSame([700, 700], array_column($text, 'font-weight'));
            self::assertSame(['italic', 'italic'], array_column($text, 'font-style'));
            self::assertSame($source, $view->getDocument()->saveHtml());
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
