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

final class InlineOverflowAlignmentNativeTest extends TestCase
{
    #[DataProvider('nativeScenes')]
    public function testOverflowKeepsChromeTextAlignment(array $scene, int $width, int $height, int $dpr)
    {
        $reference = $scene['rects'];
        $session = new HtmlRenderer()->createSession($scene['html'], new RenderingContext($width, $height, new MonospaceTextMeasurer($reference['advance'] / 16), null, null, null, ['resolution' => $dpr]));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $span = $document->getElementById('span');
        $result = $session->render();
        $fragments = $result->getBounds($span);
        $this->assertCount(1, $fragments);
        $this->assertEqualsWithDelta($reference['fragments'][0][0], $fragments[0]->x, 0.02);
        $this->assertEqualsWithDelta($reference['fragments'][0][2], $fragments[0]->width, 0.02);
        $paragraph = $result->getBounds($document->getElementById('p'))[0];
        $this->assertEqualsWithDelta($reference['paragraph'][2], $paragraph->width, 0.02);
        $this->assertEqualsWithDelta($reference['paragraph'][3], $paragraph->height, 0.02);
        $this->assertSame($span, $document->getElementById('span'));
        $this->assertSame($source, $document->saveHtml());
    }

    public static function nativeScenes(): iterable
    {
        $data = json_decode(file_get_contents(__DIR__.'/../Fixtures/InlineOverflowAlignmentNativeCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($data['cases'] as $scene) {
            foreach ($data['viewports'] as [$width, $height]) {
                foreach ($data['devicePixelRatios'] as $dpr) {
                    yield $scene['name'].' '.$width.' '.$dpr => [$scene, $width, $height, $dpr];
                }
            }
        }
    }
}
