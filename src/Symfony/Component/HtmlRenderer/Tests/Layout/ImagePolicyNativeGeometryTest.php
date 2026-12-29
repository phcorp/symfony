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

final class ImagePolicyNativeGeometryTest extends TestCase
{
    #[DataProvider('cases')]
    public function testImagePolicyUsesNativeIntrinsicGeometry(string $html, array $viewport, array $expected)
    {
        [$width, $height, $dpr] = $viewport;
        $session = new HtmlRenderer()->createSession($html, new RenderingContext($width, $height, null, null, null, null, ['resolution' => $dpr]));
        $document = $session->getDocument();
        $element = $document->getElementById('host');
        $source = $document->saveHtml();
        $result = $session->render();
        $bounds = $result->getBounds($element);
        $this->assertNotEmpty($bounds);
        $this->assertSame(\array_map(\floatval(...), $expected), [$bounds[0]->x, $bounds[0]->y, $bounds[0]->width, $bounds[0]->height]);
        $this->assertSame($element, $result->getDocument()->getElementById('host'));
        $this->assertSame($source, $document->saveHtml());
    }

    public static function cases(): iterable
    {
        $reference = json_decode(file_get_contents(__DIR__.'/../Fixtures/ImagePolicyNativeCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        $html = array_column($reference['scenes'], 'html', 'name');
        foreach ($reference['records'] as $record) {
            yield $record['name'].' '.implode('x', $record['viewport']) => [$html[$record['name']], $record['viewport'], $record['bounds']];
        }
    }
}
