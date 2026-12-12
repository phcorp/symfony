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

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

#[RequiresPhpExtension('gd')]
final class HostSystemForegroundTest extends TestCase
{
    public function testExistingHostColorContractsReachSvgPixelsWithoutChangingTheSource()
    {
        foreach ([false, true] as $lookup) {
            foreach ([ColorScheme::Light, ColorScheme::Dark] as $scheme) {
                $color = ColorScheme::Light === $scheme ? '#123456' : '#abcdef';
                $rgb = ColorScheme::Light === $scheme ? '18;52;86' : '171;205;239';
                $resolve = static fn (string $name, string $localScheme): ?array => 'canvastext' === $name ? ['light' === $localScheme ? [18 / 255, 52 / 255, 86 / 255] : [171 / 255, 205 / 255, 239 / 255], 1.0] : null;
                $context = new RenderingContext(320, 160, null, null, null, null, [], null, $lookup ? [] : ['canvastext' => 'light-dark(#123456,#abcdef)'], null, null, $lookup ? $resolve : null);
                $view = (new HtmlBuilder($context))->build('<p style="color:CanvasText">Before <svg id="image" width="16" height="16" style="color:initial"><rect width="16" height="16" fill="currentColor"/></svg> After</p>');
                $owner = $view->querySelector('#image');
                $source = $view->getDocument()->saveHtml();
                $renderer = new Renderer();
                $tui = new Tui(null, new VirtualTerminal(40, 10), null, null, $renderer);
                $view->mount($tui);
                try {
                    $view->getRoot()->setMediaContext(new MediaContext(40, 10, $scheme, Density::Regular, false, false));
                    $lines = $renderer->renderWidgetLines($view->getRoot(), new RenderContext(40, 10))->toArray();
                    $result = $view->getSession()->render();
                    self::assertSame($color, $result->getComputedStyle($owner)['color']);
                    $images = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'svg' === $op['type']));
                    self::assertCount(1, $images);
                    self::assertSame($color, $images[0]['color']);
                    self::assertStringContainsString('38;2;'.$rgb, implode("\n", $lines));
                    self::assertSame($source, $view->getDocument()->saveHtml());
                    self::assertSame($owner, $view->querySelector('#image'));
                    self::assertSame($lines, $renderer->renderWidgetLines($view->getRoot(), new RenderContext(40, 10))->toArray());
                } finally {
                    $view->unmount();
                }
            }
        }
    }
}
