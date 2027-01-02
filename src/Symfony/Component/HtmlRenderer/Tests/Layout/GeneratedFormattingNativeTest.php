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

final class GeneratedFormattingNativeTest extends TestCase
{
    #[DataProvider('nativeScenes')]
    public function testGeneratedFormattingContextsKeepTheirTextAndGeometry(array $scene, int $width, int $height, int $dpr)
    {
        $session = new HtmlRenderer()->createSession($scene['html'], new RenderingContext($width, $height, null, null, null, null, ['resolution' => $dpr]));
        $source = $session->getDocument()->saveHtml();
        $result = $session->render();
        $owner = $result->getBounds($session->getDocument()->getElementById('ref'))[0];
        $item = $result->getBounds($session->getDocument()->getElementById('item'))[0];
        $advance = $owner->width / 20;
        $nativeAdvance = $scene['rects'][0][2] / 20;
        $this->assertEqualsWithDelta($scene['rects'][0][3], $owner->height, 1e-12);
        $this->assertEqualsWithDelta($scene['rects'][1][0] / $nativeAdvance, $item->x / $advance, 0.002);
        $text = array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']), 'text');
        $this->assertContains('-', $text);
        $this->assertContains('tabled', $text);
        $this->assertSame($source, $session->getDocument()->saveHtml());
    }

    public static function nativeScenes(): iterable
    {
        $data = json_decode(file_get_contents(__DIR__.'/../Fixtures/GeneratedFormattingNativeCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($data['cases'] as $scene) {
            foreach ($data['viewports'] as [$width, $height]) {
                foreach ($data['devicePixelRatios'] as $dpr) {
                    yield $scene['name'].' '.$width.' '.$dpr => [$scene, $width, $height, $dpr];
                }
            }
        }
    }
}
