<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Content;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Content\ContentLayout;
use Symfony\Component\HtmlRenderer\Event\KeyboardEvent;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\HtmlRenderer\Paint\Painter;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Style\Color;
use Symfony\Component\TuiHtml\Content\CellDisplayList;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;

class NativePopupSurfaceTest extends TestCase
{
    public function testOpaqueSurfaceClearsSpacesWithTheActualBackdrop()
    {
        foreach (['default', '#0000ee', '#124578'] as $background) {
            $native = new CellDisplayList()->convert([' X '], 3, 1, Color::hex('#eeeeee'), 'default' === $background ? Color::named('default') : Color::hex($background));
            $native = $this->surface($native, $background);
            new ContentLayout(16, $native);
            $this->assertSame($background, $native->getOperations()[0]['color']);
            $lines = new DisplayListRenderer()->render(new DisplayList([
                ['type' => 'text', 'x' => 0.0, 'y' => 0.0, 'width' => 24.0, 'height' => 16.0, 'text' => 'ABC', 'color' => '#eeeeee'],
                ...$native->getOperations(),
            ]), 3, 1);
            $cells = TerminalCellSnapshot::normalize(implode("\n", $lines), 3, 1);
            $this->assertSame('X', $cells[0][1][0]);
            $this->assertSame(' ', $cells[0][0][0] ?? ' ');
            $this->assertSame(' ', $cells[0][2][0] ?? ' ');
        }
    }

    public function testRealNativePopupClearsOnlyItsContentSurface()
    {
        foreach ([false, true] as $forcedColors) {
            foreach (['', 'body{background:blue}', 'body{background:blue}input[list]+select{background:#124578}', 'input[list]+select{padding-right:2ch}', 'input::picker{background:#124578;padding-right:2ch}'] as $css) {
                $html = '<style>'.$css.'</style><label for="city">City</label><input id="city" list="cities" style="border:1px solid;max-width:24ch"><datalist id="cities"><option>Paris</option><option>Lyon</option><option>Lille</option></datalist><p>ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz</p>';
                $view = new HtmlBuilder()->build($html);
                $document = $view->getDocument();
                $source = $document->saveHtml();
                $widget = $view->getRoot();
                $widget->setMediaContext(new MediaContext(ColorScheme::Dark)->withForcedColors($forcedColors));
                $context = new RenderContext(40, 15);
                $before = TerminalCellSnapshot::normalize(implode("\n", $widget->render($context)), 40, 15, [229, 229, 229]);
                $session = $view->getSession();
                $input = $view->getById('city');
                $session->focus($input);
                $session->handleKey(new KeyboardEvent('l', 'l'));
                $after = TerminalCellSnapshot::normalize(implode("\n", $widget->render($context)), 40, 15, [229, 229, 229]);
                $geometry = $session->render()->getScrollGeometry($input, 'picker');
                $this->assertNotNull($geometry);
                $port = $geometry->port;
                $left = (int) ($port->x / 8);
                $top = (int) ($port->y / 16);
                $width = (int) ($port->width / 8);
                foreach (['Lyon', 'Lille'] as $index => $choice) {
                    $row = '';
                    for ($column = $left; $column < $left + $width; ++$column) {
                        $row .= $after[$top + $index][$column][0] ?? ' ';
                    }
                    $this->assertSame(str_pad($choice, $width), $row, $css);
                }
                $picker = $session->render()->getBounds($input, 'picker')[0];
                $outside = 0;
                for ($column = 0; $column < 40; ++$column) {
                    if ($column * 8 < $picker->x || $column * 8 >= $picker->x + $picker->width) {
                        $this->assertSame($before[$top][$column] ?? null, $after[$top][$column] ?? null);
                        ++$outside;
                    }
                }
                $this->assertGreaterThan(0, $outside);
                $this->assertSame($source, $document->saveHtml());
            }
        }
    }

    public function testReverseRetainsBackdropAndSurfaceRespectsClipping()
    {
        $native = new CellDisplayList()->convert(["\x1b[7mX\x1b[0m  "], 3, 1, Color::hex('#eeeeee'), Color::hex('#0000ee'));
        $native = $this->surface($native, '#0000ee');
        $lines = new DisplayListRenderer()->render(new DisplayList([
            ['type' => 'text', 'x' => 0.0, 'y' => 0.0, 'width' => 24.0, 'height' => 16.0, 'text' => 'ABC', 'color' => '#eeeeee'],
            ['type' => 'push-clip', 'x' => 0.0, 'y' => 0.0, 'width' => 16.0, 'height' => 16.0],
            ...$native->getOperations(),
            ['type' => 'pop-clip'],
        ]), 3, 1);
        $cells = TerminalCellSnapshot::normalize(implode("\n", $lines), 3, 1);
        $this->assertSame(['X', [0, 0, 238], [238, 238, 238], ''], $cells[0][0]);
        $this->assertSame(' ', $cells[0][1][0]);
        $this->assertSame('C', $cells[0][2][0]);
    }

    public function testOrdinaryNativeContentStillPreservesUnpaintedCells()
    {
        $native = new CellDisplayList()->convert([' X '], 3, 1, Color::hex('#eeeeee'), Color::named('default'));
        $this->assertNotContains('rectangle', array_column($native->getOperations(), 'type'));
        $lines = new DisplayListRenderer()->render(new DisplayList([
            ['type' => 'text', 'x' => 0.0, 'y' => 0.0, 'width' => 24.0, 'height' => 16.0, 'text' => 'ABC', 'color' => '#eeeeee'],
            ...$native->getOperations(),
        ]), 3, 1);
        $this->assertSame('AXC', implode('', array_column(TerminalCellSnapshot::normalize(implode("\n", $lines), 3, 1)[0], 0)));
    }

    private function surface(DisplayList $native, string $background): DisplayList
    {
        return new Painter()->paint(new Fragment(null, new Rect(0, 0, 24, 16), [], null, [], null, null, [], null, null, null, null, null, null, new ContentLayout(16, $native, true, $background)));
    }
}
