<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Widget;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\ColorValue;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;
use Symfony\Component\TuiHtml\Widget\DocumentWidget;

final class DocumentColorPolicyTest extends TestCase
{
    #[DataProvider('provideColorExpressions')]
    public function testColorFunctionsKeepCssNamesWhenPaletteAliasesAreEnabled(string $value, ColorScheme $scheme, array $expected)
    {
        $media = new MediaContext($scheme);
        $session = (new HtmlRenderer())->createSession('<p style="margin:0;line-height:16px;color:'.htmlspecialchars($value).'">X</p>', $this->paletteContext());
        $widget = (new DocumentWidget($session))->setMediaContext($media);
        $lines = $widget->render(new RenderContext(20, 4));
        $cells = TerminalCellSnapshot::normalize(implode("\r\n", $lines), 20, 4);
        $this->assertSame('X', $cells[0][0][0]);
        $this->assertSame($expected, $cells[0][0][1]);
        $result = $session->render();
        $widget->render(new RenderContext(20, 4));
        $this->assertSame($result, $session->render());
    }

    public static function provideColorExpressions(): iterable
    {
        foreach ([ColorScheme::Light, ColorScheme::Dark] as $scheme) {
            foreach (['light-dark(blue,yellow)', 'color-mix(in srgb, blue, white)', 'rgb(from blue r g b)'] as $value) {
                yield $scheme->value.' '.$value => [$value, $scheme, match ($value) {
                    'light-dark(blue,yellow)' => ColorScheme::Dark === $scheme ? [255, 255, 0] : [0, 0, 255],
                    'color-mix(in srgb, blue, white)' => [128, 128, 255],
                    'rgb(from blue r g b)' => [0, 0, 255],
                }];
            }
        }
    }

    public function testChangingTheSchemeRefreshesLookupWithoutReplacingItsStableIdentity()
    {
        $session = (new HtmlRenderer())->createSession('<p style="color:light-dark(blue,yellow)">X</p>', $this->paletteContext());
        $widget = (new DocumentWidget($session))->setMediaContext(new MediaContext(ColorScheme::Dark));
        $context = new RenderContext(20, 4);
        $widget->render($context);
        $paragraph = $session->getDocument()->querySelector('p');
        $this->assertSame('#ffff00', $session->render()->getComputedStyle($paragraph)['color']);
        $lookup = $session->getContext()->colorLookup;
        $widget->setMediaContext(new MediaContext(ColorScheme::Light));
        $widget->render($context);
        $this->assertSame('#0000ff', $session->render()->getComputedStyle($paragraph)['color']);
        $this->assertSame($lookup, $session->getContext()->colorLookup);
    }

    public function testCallerAliasesAndExplicitLookupRetainPriority()
    {
        $context = new RenderingContext(160, 64, null, null, null, null, [], '', ['default' => '#123456', 'blue-500' => '#654321']);
        $session = (new HtmlRenderer())->createSession('<p style="color:default">X</p><p style="color:blue-500">Y</p>', $context);
        (new DocumentWidget($session))->render(new RenderContext(20, 4));
        $paragraphs = $session->getDocument()->querySelectorAll('p');
        $this->assertSame('#123456', $session->render()->getComputedStyle($paragraphs[0])['color']);
        $this->assertSame('#654321', $session->render()->getComputedStyle($paragraphs[1])['color']);
        $lookup = static fn (string $name, string $scheme): ?array => 'blue' === $name ? [[0.25, 0.5, 0.75], 1.0] : null;
        $context = new RenderingContext(160, 64, null, null, null, null, [], '', [], null, null, $lookup);
        $session = (new HtmlRenderer())->createSession('<p style="color:light-dark(blue,yellow)">X</p>', $context);
        $widget = (new DocumentWidget($session))->setMediaContext(new MediaContext(ColorScheme::Light));
        $widget->render(new RenderContext(20, 4));
        $this->assertSame($lookup, $session->getContext()->colorLookup);
        $this->assertSame('#4080bf', $session->render()->getComputedStyle($session->getDocument()->querySelector('p'))['color']);
    }

    private function paletteContext(): RenderingContext
    {
        return new RenderingContext(160, 64, null, null, null, null, [], '', [], null, null, static fn (string $value, string $scheme): ?array => \is_array($color = ColorValue::parse($value, $scheme)) ? $color : null);
    }
}
