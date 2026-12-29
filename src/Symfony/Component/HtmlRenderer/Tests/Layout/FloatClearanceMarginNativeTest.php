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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class FloatClearanceMarginNativeTest extends TestCase
{
    #[DataProvider('nativeScenes')]
    public function testClearanceAndParentMarginsMatchChrome(array $scene, int $width, int $height, int $dpr)
    {
        $session = new HtmlRenderer()->createSession($scene['html'], new RenderingContext($width, $height, null, null, null, null, ['resolution' => $dpr]));
        $source = $session->getDocument()->saveHtml();
        $result = $session->render();
        $float = $result->getBounds($session->getDocument()->getElementById('ref'))[0];
        $item = $result->getBounds($session->getDocument()->getElementById('item'))[0];
        $this->assertEqualsWithDelta($scene['rects'][0][1], $float->y, 1e-12);
        $this->assertEqualsWithDelta($scene['rects'][1][1], $item->y, 1e-12);
        $this->assertEqualsWithDelta($scene['rects'][0][3], $float->height, 1e-12);
        $this->assertEqualsWithDelta($scene['rects'][1][3], $item->height, 1e-12);
        $this->assertEqualsWithDelta($scene['rects'][1][2] / $scene['rects'][0][2], $item->width / $float->width, 0.001);
        $this->assertEqualsWithDelta($scene['rects'][0][0] / $scene['rects'][0][2], $float->x / $float->width, 0.001);
        $this->assertSame($source, $session->getDocument()->saveHtml());
    }

    public static function nativeScenes(): iterable
    {
        $data = json_decode(file_get_contents(__DIR__.'/../Fixtures/FloatClearanceMarginNativeCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($data['cases'] as $scene) {
            foreach ($data['viewports'] as [$width, $height]) {
                foreach ($data['devicePixelRatios'] as $dpr) {
                    yield $scene['name'].' '.$width.' '.$dpr => [$scene, $width, $height, $dpr];
                }
            }
        }
    }
}
