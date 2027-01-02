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
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class BlockDistributionNativeTest extends TestCase
{
    #[DataProvider('nativeScenes')]
    public function testCenteredBoxesAndFlexDistributionMatchChrome(array $scene, int $width, int $height, int $dpr)
    {
        [$rectangle, $coordinate, $columns] = $scene['advanceFrom'];
        $advance = $scene['rects'][$rectangle][$coordinate] / $columns;
        $session = new HtmlRenderer()->createSession($scene['html'], new RenderingContext($width, $height, new MonospaceTextMeasurer($advance / 16), null, null, null, ['resolution' => $dpr]));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $result = $session->render();
        foreach ($scene['selectors'] as $index => $id) {
            $owner = $document->getElementById($id);
            $bounds = $result->getBounds($owner)[0];
            foreach ([$bounds->x, $bounds->y, $bounds->width, $bounds->height] as $axis => $value) {
                $this->assertEqualsWithDelta($scene['rects'][$index][$axis], $value, 0.02, $id.' coordinate '.$axis);
            }
        }
        $this->assertSame($source, $document->saveHtml());
    }

    public static function nativeScenes(): iterable
    {
        $data = json_decode(file_get_contents(__DIR__.'/../Fixtures/BlockDistributionNativeCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($data['cases'] as $scene) {
            foreach ($data['viewports'] as [$width, $height]) {
                foreach ($data['devicePixelRatios'] as $dpr) {
                    yield $scene['name'].' '.$width.' '.$dpr => [$scene, $width, $height, $dpr];
                }
            }
        }
    }
}
