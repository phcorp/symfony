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
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class OutsideFloatMarkerTest extends TestCase
{
    #[DataProvider('cases')]
    public function testOutsideMarkersUseTheAvailableFloatBandIndependentlyOfTextAlignment(array $case)
    {
        [$width, $height, $resolution] = $case['viewport'];
        $metrics = new MonospaceTextMeasurer($case['advance'] / 16);
        $session = new HtmlRenderer()->createSession($case['html'], new RenderingContext($width, $height, $metrics, null, null, new FontStyle('monospace', 16, 16), ['resolution' => $resolution]));
        $document = $session->getDocument();
        $item = $document->getElementById('item');
        $source = $document->saveHtml();
        $result = $session->render();
        $itemBounds = $result->getBounds($item)[0];
        $markers = $result->getBounds($item, 'marker');
        $this->assertNotEmpty($markers);
        foreach ($markers as $marker) {
            $this->assertEqualsWithDelta($case['marker'][0] - $case['item'][0], $marker->x - $itemBounds->x, .02);
            $this->assertEqualsWithDelta($case['marker'][1] - $case['item'][1], $marker->y - $itemBounds->y, .02);
            $this->assertEqualsWithDelta($case['marker'][2], $marker->width, .02);
            $this->assertEqualsWithDelta($case['marker'][3], $marker->height, .02);
        }
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($item, $document->getElementById('item'));
    }

    public static function cases(): iterable
    {
        $reference = json_decode(file_get_contents(__DIR__.'/OutsideFloatMarkerCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($reference['cases'] as $case) {
            yield implode('x', $case['viewport']).' '.$case['direction'].' '.$case['side'].' '.$case['floatWidth'].' '.($case['leadingBreak'] ? 'break' : 'text').' '.$case['alignment'].(isset($case['start']) ? ' '.$case['start'] : '') => [$case];
        }
    }
}
