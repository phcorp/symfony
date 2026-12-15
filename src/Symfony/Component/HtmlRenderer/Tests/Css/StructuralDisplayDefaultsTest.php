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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class StructuralDisplayDefaultsTest extends TestCase
{
    #[DataProvider('provideElements')]
    public function testMeasuredDefaultsRespectTheElementNamespace(string $namespace, string $tag, string $expected, int $width, int $height, int $resolution)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><body></body>');
        if ('svg' === $namespace) {
            $root = $document->createElementNS('http://www.w3.org/2000/svg', 'svg');
            $document->body->append($root);
            $element = $document->createElementNS('http://www.w3.org/2000/svg', $tag);
            $root->append($element);
        } else {
            $element = $document->createElement($tag);
            $document->body->append($element);
        }
        $element->textContent = 'Text';
        $source = $document->saveHtml();
        $session = new HtmlRenderer()->createSession($document, new RenderingContext($width, $height, null, null, null, null, ['resolution' => $resolution]));
        $this->assertSame($expected, $session->render()->getComputedStyle($element)['display']);
        $this->assertSame('svg' === $namespace ? 'http://www.w3.org/2000/svg' : 'http://www.w3.org/1999/xhtml', $element->namespaceURI);
        $this->assertSame($document, $session->getDocument());
        $this->assertSame($source, $document->saveHtml());
    }

    #[DataProvider('provideHtmlElements')]
    public function testAuthorDisplayAndResetsOverrideTheStructuralDefault(string $tag, int $width, int $height, int $resolution)
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><'.$tag.' id="probe">Text</'.$tag.'>', new RenderingContext($width, $height, null, null, null, null, ['resolution' => $resolution]));
        $document = $session->getDocument();
        $element = $document->getElementById('probe');
        $original = $document->saveHtml();
        foreach (['inline' => 'inline', 'none' => 'none', 'initial' => 'inline', 'revert' => 'block', 'revert-layer' => 'block', 'contents' => 'contents', 'unset' => 'inline'] as $value => $expected) {
            $element->setAttribute('style', 'display:'.$value);
            $source = $document->saveHtml();
            $result = $session->render();
            $this->assertSame($expected, $result->getComputedStyle($element)['display']);
            if (\in_array($value, ['none', 'contents'], true)) {
                $this->assertSame([], $result->getBounds($element));
            }
            $this->assertSame($element, $document->getElementById('probe'));
            $this->assertSame($source, $document->saveHtml());
        }
        foreach (['initial' => 'inline', 'unset' => 'inline', 'revert' => 'block', 'revert-layer' => 'block'] as $value => $expected) {
            $element->setAttribute('style', 'all:'.$value);
            $source = $document->saveHtml();
            $this->assertSame($expected, $session->render()->getComputedStyle($element)['display']);
            $this->assertSame($source, $document->saveHtml());
        }
        $element->removeAttribute('style');
        $this->assertSame('block', $session->render()->getComputedStyle($element)['display']);
        $this->assertSame($original, $document->saveHtml());
    }

    public static function provideElements(): iterable
    {
        foreach (['dl', 'dt', 'dd', 'menu', 'search', 'hgroup'] as $tag) {
            foreach (['html' => 'block', 'svg' => 'inline'] as $namespace => $expected) {
                foreach (self::provideViewports() as $viewport => [$width, $height, $resolution]) {
                    yield $namespace.' '.$tag.' '.$viewport => [$namespace, $tag, $expected, $width, $height, $resolution];
                }
            }
        }
        foreach (self::provideViewports() as $viewport => [$width, $height, $resolution]) {
            yield 'html custom '.$viewport => ['html', 'render-probe', 'inline', $width, $height, $resolution];
        }
    }

    public static function provideHtmlElements(): iterable
    {
        foreach (['dl', 'dt', 'dd', 'menu', 'search', 'hgroup'] as $tag) {
            foreach (self::provideViewports() as $viewport => [$width, $height, $resolution]) {
                yield $tag.' '.$viewport => [$tag, $width, $height, $resolution];
            }
        }
    }

    public static function provideViewports(): iterable
    {
        foreach (['mobile' => [390, 844], 'tablet' => [768, 1024], 'desktop' => [1440, 900]] as $viewport => [$width, $height]) {
            foreach ([1, 2] as $resolution) {
                yield $viewport.' @'.$resolution => [$width, $height, $resolution];
            }
        }
    }
}
