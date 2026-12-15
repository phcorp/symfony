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

final class FlexShrinkMinimumNativeTest extends TestCase
{
    #[DataProvider('profiles')]
    public function testAutomaticAndExplicitMinimumsMatchNativeFlexShrink(array $scene, int $width, int $height, int $dpr)
    {
        $advance = $scene['rects'][0][2] / $scene['columns'];
        $session = new HtmlRenderer()->createSession($scene['html'], new RenderingContext($width, $height, new MonospaceTextMeasurer($advance / 16), null, null, null, ['resolution' => $dpr]));
        $source = $session->getDocument()->saveHtml();
        $result = $session->render();
        $row = $result->getBounds($result->getDocument()->getElementById('ref'))[0];
        $item = $result->getBounds($result->getDocument()->getElementById('item'))[0];
        $this->assertEqualsWithDelta($scene['rects'][1][2], $item->width, 0.02);
        $this->assertEqualsWithDelta($scene['rects'][1][0] - $scene['rects'][0][0], $item->x - $row->x, 0.02);
        $this->assertEqualsWithDelta($scene['rects'][1][3], $item->height, 0.02);
        $this->assertSame($source, $session->getDocument()->saveHtml());
    }

    public static function profiles(): iterable
    {
        $data = json_decode(file_get_contents(__DIR__.'/../Fixtures/FlexShrinkMinimumNativeCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($data['cases'] as $scene) {
            foreach ($data['viewports'] as [$width, $height]) {
                foreach ($data['devicePixelRatios'] as $dpr) {
                    yield $scene['name'].' '.$width.' '.$dpr => [$scene, $width, $height, $dpr];
                }
            }
        }
    }
}
