<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Paint\Painter;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingResult;
use Symfony\Component\HtmlRenderer\Resource\ImageResource;

final class ImageMapObjectFitTest extends TestCase
{
    public function testMapCoordinatesFollowTheBorderBoxIndependentlyOfObjectFit()
    {
        foreach (['ImageMapObjectFit.json' => '', 'ImageMapPadding.json' => 'box-sizing:content-box;padding:8px;border:4px solid;'] as $fixture => $edges) {
            foreach (json_decode(file_get_contents(__DIR__.'/Fixtures/'.$fixture), true, 512, \JSON_THROW_ON_ERROR)['controls'] as $case) {
                $session = new HtmlRenderer()->createSession(file_get_contents(__DIR__.'/Fixtures/ImageMapObjectFit.html'), new RenderingContext(320, 160));
                $document = $session->getDocument();
                $image = $document->querySelector('img');
                $image->setAttribute('style', $edges.'width:128px;height:128px;object-fit:'.$case['fit']);
                $source = $document->saveHtml();
                $result = $session->render();
                foreach ($case['hits'] as [$x, $y, $expected]) {
                    $this->assertSame($document->getElementById($expected), $result->getElementAt($x, $y), $fixture.' '.$case['fit'].' '.$x.','.$y);
                }
                $this->assertSame($source, $document->saveHtml());
            }
        }
    }

    public function testRepeatedNativeImageOwnersKeepTheirOwnBorderBoxAndClipping()
    {
        $document = \Dom\HTMLDocument::createFromString(file_get_contents(__DIR__.'/Fixtures/ImageMapObjectFit.html'), \LIBXML_NOERROR);
        $image = $document->getElementById('image');
        $resource = ImageResource::fromString('<svg xmlns="http://www.w3.org/2000/svg" width="64" height="32"><rect width="64" height="32" fill="green"/></svg>');
        $first = new Fragment($image, new Rect(0, 0, 80, 48), [], null, [new Fragment($image, new Rect(16, 8, 64, 32), [], null, [], $resource, [1.0, 0.0, 0.0, 1.0, 8.0, 0.0])]);
        $second = new Fragment($image, new Rect(96, 0, 80, 48), [], null, [new Fragment($image, new Rect(112, 8, 64, 32), [], null, [], $resource, [1.0, 0.0, 0.0, 1.0, 8.0, 0.0])]);
        $root = new Fragment($image, new Rect(0, 0, 200, 80), [], null, [$first, $second]);
        $display = new Painter()->paint($root);
        $result = new RenderingResult($document, new \SplObjectStorage(), $root, $display);
        foreach ([8.0, 104.0] as $x) {
            $this->assertSame($document->getElementById('a'), $result->getElementAt($x, 8));
        }
        foreach ([36.0, 132.0] as $x) {
            $this->assertSame($document->getElementById('b'), $result->getElementAt($x, 16));
        }
        $annotations = array_values(array_filter($display->getOperations(), static fn (array $operation) => 'image-map' === $operation['type']));
        $this->assertSame([0.0, 96.0], array_column($annotations, 'x'));
        $this->assertSame([80.0, 80.0], array_column($annotations, 'width'));
    }
}
