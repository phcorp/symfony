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
use Symfony\Component\HtmlRenderer\Css\ColorValue;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class NativeMarkerColorTest extends TestCase
{
    #[DataProvider('profiles')]
    public function testGroupColorDoesNotOverrideTheDocumentMarkerCascade(Density $density, int $scale)
    {
        $native = json_decode(file_get_contents(__DIR__.'/../Fixtures/ScrollMarkerColorNativeCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        $view = new HtmlBuilder()->build($native['source']);
        $view->getRoot()->setMediaContext(new MediaContext(60, 20, ColorScheme::Light)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
        $source = $view->getDocument()->saveHtml();
        $paragraphs = $view->querySelectorAll('p');
        $renderer = new Renderer();
        $tui = new Tui(null, new VirtualTerminal(60, 20), null, null, $renderer);
        $outer = new ContainerWidget();
        $tui->add($outer);
        $view->mount($tui, $outer);
        try {
            foreach ([0, 500] as $time) {
                if ($time) {
                    $view->getSession()->advance($time / 1000);
                    $view->getRoot()->invalidate();
                }
                $renderer->renderFrame($outer, 60, 20);
                $colors = [];
                foreach ($view->getSession()->render()->getDisplayList()->getOperations() as $operation) {
                    if ('text' === $operation['type'] && \in_array($operation['text'], ['One', 'Two', 'Three', 'Four', 'Five'], true)) {
                        $colors[$operation['text']] = ColorValue::stringify(ColorValue::parse($operation['color']));
                    }
                }
                self::assertSame('#0000ee', $colors['One']);
                self::assertSame('#00ffff', $colors['Two']);
                self::assertSame('#ff0000', $colors['Three']);
                self::assertSame('#ff0000', $colors['Four']);
                self::assertNotSame($colors['One'], $colors['Five']);
                self::assertSame($time ? '#004080' : '#0000ff', $colors['Five']);
                foreach ($colors as $label => $color) {
                    $records = array_filter($native['records'], static fn (array $record): bool => $label.' '.$time === $record['name']);
                    self::assertCount(6, $records);
                    foreach ($records as $record) {
                        self::assertSame($record['styles']['color'], \sprintf('rgb(%d, %d, %d)', hexdec(substr($color, 1, 2)), hexdec(substr($color, 3, 2)), hexdec(substr($color, 5, 2))));
                        self::assertSame(1, $record['animationCount']);
                    }
                }
            }
            self::assertSame($source, $view->getDocument()->saveHtml());
            self::assertSame($paragraphs, $view->querySelectorAll('p'));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function profiles(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([1, 2] as $scale) {
                yield $density->value.' '.$scale => [$density, $scale];
            }
        }
    }
}
