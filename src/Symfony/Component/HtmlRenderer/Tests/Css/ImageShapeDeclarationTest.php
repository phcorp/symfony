<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Css;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\CssParser;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ImageShapeDeclarationTest extends TestCase
{
    public function testCapabilitiesAdmitImageSourcesAndOnlyValidThresholds()
    {
        $parser = new CssParser();
        foreach (['url("shape.png")', 'image-set(url("shape.png") 1x,url("shape2.png") 2x)'] as $value) {
            $this->assertTrue($parser->supports('(shape-outside:'.$value.')'));
        }
        foreach (['.6', '60%', 'calc(.2 + .4)', 'var(--threshold)'] as $value) {
            $this->assertTrue($parser->supports('(shape-image-threshold:'.$value.')'));
        }
        foreach (['nope', '2px', 'calc(2px)'] as $value) {
            $this->assertFalse($parser->supports('(shape-image-threshold:'.$value.')'));
        }
        $this->assertFalse($parser->supports('(shape-outside:linear-gradient(red,blue))'));
    }

    public function testInvalidLaterThresholdDoesNotOverrideTheEarlierValidValue()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>#float{--threshold:.6;shape-image-threshold:var(--threshold);shape-image-threshold:invalid}</style><div id="float"></div>');
        $owner = $document->getElementById('float');
        $source = $document->saveHtml();
        $result = (new HtmlRenderer())->render($document, new RenderingContext(240, 300));
        $this->assertSame('.6', $result->getComputedStyle($owner)['shape-image-threshold']);
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($owner, $document->getElementById('float'));
    }
}
