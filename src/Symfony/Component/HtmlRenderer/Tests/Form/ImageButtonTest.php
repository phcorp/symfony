<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Form;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Event\PointerEvent;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ImageButtonTest extends TestCase
{
    public function testImageInputsReuseTheImageResourceAndIntrinsicDimensions()
    {
        $url = 'data:image/svg+xml;base64,'.base64_encode('<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"><rect width="16" height="16" fill="red"/></svg>');
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><img id="image" src="'.$url.'"><input id="button" type="image" alt="Search" src="'.$url.'">');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(320, 200));
        foreach (['image', 'button'] as $id) {
            $bounds = $result->getBounds($document->getElementById($id))[0];
            $this->assertSame([16.0, 16.0], [$bounds->width, $bounds->height], $id);
        }
        $images = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'svg' === $operation['type']));
        $this->assertCount(2, $images);
        $this->assertSame($images[0]['data'], $images[1]['data']);
        $this->assertSame('Search', $document->getElementById('button')->getAttribute('alt'));
    }

    public function testAuthorAndPresentationalDimensionsRemainImageDimensions()
    {
        $url = 'data:image/svg+xml;base64,'.base64_encode('<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"/>');
        foreach (['width="24" height="12"' => [24.0, 12.0], 'width="24" height="12" style="width:32px;height:8px"' => [32.0, 8.0]] as $attributes => $expected) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><input type="image" '.$attributes.' src="'.$url.'">');
            $result = (new HtmlRenderer())->render($document, new RenderingContext(320, 200));
            $bounds = $result->getBounds($document->querySelector('input'))[0];
            $this->assertSame($expected, [$bounds->width, $bounds->height]);
            $this->assertCount(1, array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'svg' === $operation['type']));
        }
    }

    public function testImageSubmitButtonsSendThePointerPositionInTheirContentBox()
    {
        $url = 'data:image/svg+xml;base64,'.base64_encode('<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"/>');
        $html = '<!DOCTYPE html><body style="margin:0"><form><input type="image" name="map" src="'.$url.'" style="display:block;width:200px;height:100px;border:5px solid;padding:10px"></form>';
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(800, 600));
        $image = $session->getDocument()->querySelector('input');
        $this->assertSame(['map.x' => '150', 'map.y' => '60'], $session->activate($image, 165.0, 75.0)?->values);
        $session->handlePointer(new PointerEvent('down', 100, 40));
        $this->assertSame(['map.x' => '85', 'map.y' => '25'], $session->handlePointer(new PointerEvent('up', 100, 40))?->values);
        $this->assertSame(['map.x' => '0', 'map.y' => '0'], $session->activate($image)?->values);
    }
}
