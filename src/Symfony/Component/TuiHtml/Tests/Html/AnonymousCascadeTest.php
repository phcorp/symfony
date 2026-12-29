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
        $view->getRoot()->setMediaContext(new MediaContext(ColorScheme::Dark, $density, false, false));
        $owner = $view->getById('owner');
        $anonymous = $owner->firstChild;
        $this->assertInstanceOf(\Dom\Text::class, $anonymous);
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
            $this->assertCount(2, $runs);
            $this->assertSame($anonymous, $runs[0]->node);
            $this->assertSame('anonymous', $runs[0]->text);
            $this->assertSame('red', $runs[0]->style['color']);
            $this->assertSame('700', $runs[0]->style['font-weight']);
            $this->assertSame('italic', $runs[0]->style['font-style']);
            $this->assertArrayNotHasKey('background', $runs[0]->style);
            $this->assertArrayNotHasKey('background-color', $runs[0]->style);
            $this->assertSame('blue', $result->getComputedStyle($view->getById('child'))['color']);
            $this->assertSame('blue', $runs[1]->style['color']);
            $this->assertSame('green', $result->getComputedStyle($owner)['background-color']);
            $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
            $this->assertSame(['anonymous', 'semantic child'], array_column($text, 'text'));
            $this->assertSame(['#ff0000', '#0000ff'], array_column($text, 'color'));
            $this->assertSame([700, 700], array_column($text, 'font-weight'));
            $this->assertSame(['italic', 'italic'], array_column($text, 'font-style'));
            $this->assertSame($source, $view->getDocument()->saveHtml());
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
