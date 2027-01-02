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

final class FailedImageWhitespaceNativeTest extends TestCase
{
    #[DataProvider('profiles')]
    public function testFailedImagePreservesItsAllocationAndFollowingWhitespace(array $scene, int $width, int $height, int $dpr)
    {
        $advance = $scene['rects'][1][2] / 7;
        $session = new HtmlRenderer()->createSession($scene['html'], new RenderingContext($width, $height, new MonospaceTextMeasurer($advance / 16), null, null, null, ['resolution' => $dpr]));
        $source = $session->getDocument()->saveHtml();
        $result = $session->render();
        $image = $session->getDocument()->querySelector('img');
        $box = $result->getBounds($image)[0];
        $this->assertEqualsWithDelta($scene['rects'][0][2], $box->width, 0.02);
        $this->assertEqualsWithDelta($scene['rects'][0][3], $box->height, 0.02);
        $after = $result->getBounds($session->getDocument()->querySelector('p')->lastChild);
        $left = min(\array_map(static fn ($rect) => $rect->x, $after));
        $right = max(\array_map(static fn ($rect) => $rect->x + $rect->width, $after));
        $this->assertEqualsWithDelta($box->x + $box->width, $left, 0.02);
        $this->assertEqualsWithDelta($scene['rects'][1][2], $right - $left, 0.02);
        $this->assertSame($source, $session->getDocument()->saveHtml());
    }

    public static function profiles(): iterable
    {
        $data = json_decode(file_get_contents(__DIR__.'/../Fixtures/FailedImageWhitespaceNativeCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($data['cases'] as $scene) {
            foreach ($data['viewports'] as [$width, $height]) {
                foreach ($data['devicePixelRatios'] as $dpr) {
                    yield $scene['name'].' '.$width.' '.$dpr => [$scene, $width, $height, $dpr];
                }
            }
        }
    }
}
