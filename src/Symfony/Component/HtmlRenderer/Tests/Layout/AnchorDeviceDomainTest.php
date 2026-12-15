<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Layout;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class AnchorDeviceDomainTest extends TestCase
{
    #[DataProvider('devices')]
    public function testAnchorGeometryIsNotConvertedToDeviceUnitsTwice(float $horizontal, float $vertical, float $pixel, bool $allow)
    {
        $metrics = new class($horizontal, $vertical, $pixel) implements LayoutMetricsInterface {
            public function __construct(private float $horizontal, private float $vertical, private float $pixel)
            {
            }

            public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
            {
                return '' === $unit ? $number * ($vertical ? $this->vertical : $this->horizontal) : ('px' === $unit ? $resolved * $this->pixel : $resolved);
            }

            public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float
            {
                return $length;
            }

            public function outsideMarkerGutter(float $naturalGroupWidth): float
            {
                return 0.0;
            }

            public function scrollbarThickness(bool $vertical, bool $thin = false): float
            {
                return 0.0;
            }

            public function distribute(array $lengths, bool $vertical): array
            {
                return $lengths;
            }
        };
        $unit = $allow ? '' : 'px';
        $html =
            '<!doctype html><style>*{margin:0;padding:0;border:0}#a{anchor-name:--a;position:relative;left:3'
            .$unit
            .';top:2'
            .$unit
            .';width:5'
            .$unit
            .';height:4'
            .$unit
            .'}.tip{position:fixed;position-anchor:--a;left:anchor(right);top:anchor(bottom);'
            .'width:calc(anchor-size(width)*2 + 1px);height:anchor-size(height)}'
            .'.cross{position:fixed;position-anchor:--a;left:anchor(left);top:anchor(top);'
            .'width:anchor-size(height);height:anchor-size(width)}'
            .'.missing{position:fixed;position-anchor:--absent;width:anchor-size(width,3px);'
            .'height:anchor-size(height,2px)}</style><div id="a"></div><aside class="tip"></aside>'
            .'<aside class="cross"></aside><aside class="missing"></aside>';
        $document = \Dom\HTMLDocument::createFromString($html);
        $source = $document->saveHtml();
        $session = new HtmlRenderer()->createSession($document, new RenderingContext(4000, 4000, null, null, $metrics, null, [], '', [], null, null, null, $allow));
        $result = $session->render();
        $x = $allow ? $horizontal : $pixel;
        $y = $allow ? $vertical : $pixel;
        $anchor = $result->getBounds($document->querySelector('#a'))[0];
        $this->assertSame([3 * $x, 2 * $y, 5 * $x, 4 * $y], [$anchor->x, $anchor->y, $anchor->width, $anchor->height]);
        $tip = $result->getBounds($document->querySelector('.tip'))[0];
        $this->assertSame([8 * $x, 6 * $y, 10 * $x + $pixel, 4 * $y], [$tip->x, $tip->y, $tip->width, $tip->height]);
        $cross = $result->getBounds($document->querySelector('.cross'))[0];
        $this->assertSame([3 * $x, 2 * $y, 4 * $y, 5 * $x], [$cross->x, $cross->y, $cross->width, $cross->height]);
        $missing = $result->getBounds($document->querySelector('.missing'))[0];
        $this->assertSame([3 * $pixel, 2 * $pixel], [$missing->width, $missing->height]);
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($document, $result->getDocument());
    }

    public static function devices(): iterable
    {
        foreach ([[1., 1.], [8., 16.], [16., 32.], [2.5, 3.75]] as [$x,$y]) {
            foreach ([1., 2.] as $pixel) {
                foreach ([false, true] as $allow) {
                    yield "$x/$y/$pixel/".(int) $allow => [$x, $y, $pixel, $allow];
                }
            }
        }
    }
}
