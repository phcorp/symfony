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
use Symfony\Component\Tui\Style\Color;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class DocumentCascadeBoundaryTest extends TestCase
{
    #[DataProvider('profiles')]
    public function testAFramesInheritedStylesDoNotBecomeDeclarationsOfTheNestedDocument(Density $density, int $scale, ?string $nativeForeground)
    {
        $view = new HtmlBuilder()->build('<!doctype html><style>iframe{color:red;font-weight:700;font-style:italic}</style><iframe srcdoc="<p id=inner>nested text</p>"></iframe>');
        $view->getRoot()->setMediaContext(new MediaContext(40, 10)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
        $source = $view->getDocument()->saveHtml();
        $frame = $view->getDocument()->querySelector('iframe');
        $tui = new Tui(null, new VirtualTerminal(40, 10));
        $outer = new ContainerWidget();
        if (null !== $nativeForeground) {
            $outer->setStyle(new Style()->withColor($nativeForeground));
        }
        $expectedColor = null === $nativeForeground ? Color::named('default')->toHex() : Color::hex($nativeForeground)->toHex();
        $tui->add($outer);
        $view->mount($tui, $outer);
        $tui->start();
        try {
            $tui->processRender();
            $nested = $view->getSession()->getEmbeddedSession($frame);
            self::assertNotNull($nested);
            $parent = $view->getSession()->render()->getComputedStyle($frame);
            $element = $nested->getDocument()->getElementById('inner');
            $child = $nested->render()->getComputedStyle($element);
            self::assertSame('red', $parent['color']);
            self::assertSame('700', $parent['font-weight']);
            self::assertSame('italic', $parent['font-style']);
            self::assertSame($expectedColor, $child['color']);
            self::assertSame('400', $child['font-weight']);
            self::assertSame('normal', $child['font-style']);
            self::assertFalse($element->hasAttribute('style'));
            self::assertSame($source, $view->getDocument()->saveHtml());
            self::assertSame($nested, $view->getSession()->getEmbeddedSession($frame));
            self::assertSame($element, $nested->getDocument()->getElementById('inner'));
            $outer->setStyle(new Style()->withColor('#345678'));
            $tui->processRender();
            self::assertSame($nested, $view->getSession()->getEmbeddedSession($frame));
            self::assertSame($element, $nested->getDocument()->getElementById('inner'));
            $updated = $nested->render()->getComputedStyle($element);
            self::assertSame('#345678', $updated['color']);
            self::assertSame('400', $updated['font-weight']);
            self::assertSame('normal', $updated['font-style']);
            self::assertSame($source, $view->getDocument()->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function profiles(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([1, 2] as $scale) {
                foreach ([null, '#123456'] as $foreground) {
                    yield $density->value.' '.$scale.' '.($foreground ?? 'default') => [$density, $scale, $foreground];
                }
            }
        }
    }
}
