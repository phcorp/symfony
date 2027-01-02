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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class GeneratedMarkerImageTest extends TestCase
{
    public function testGeneratedImageAndTextArePartsOfOneOutsideMarker()
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"><rect width="16" height="16" fill="red"/></svg>';
        foreach (['list-item', 'inline list-item'] as $display) {
            foreach (['ltr', 'rtl'] as $direction) {
                $html = '<style>body{margin:0}#list{padding-inline-start:40px}#item{display:'.$display.';direction:'.$direction.';list-style-position:outside}#item::marker{content:url("data:image/svg+xml,'.rawurlencode($svg).'") " "}</style><div id="list" dir="'.$direction.'"><div id="item">item</div></div>';
                $session = (new HtmlRenderer())->createSession($html, new RenderingContext(320, 160, new MonospaceTextMeasurer(), null, null, new FontStyle('monospace', 16, 16)));
                $source = $session->getDocument()->saveHtml();
                $item = $session->getDocument()->querySelector('#item');
                $result = $session->render();
                $images = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'svg' === $op['type']));
                $this->assertCount(1, $images);
                $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type'] && 'item' === $op['text']));
                $this->assertCount(1, $text);
                $bounds = $result->getBounds($item)[0];
                if ('list-item' === $display && 'ltr' === $direction) {
                    $this->assertSame($bounds->x - 24, $images[0]['x']);
                } else {
                    $this->assertGreaterThanOrEqual(0.0, $images[0]['x']);
                }
                $this->assertSame(16.0, $images[0]['width']);
                $owners = [];
                $walk = static function ($fragment) use (&$walk, &$owners): void {
                    if (null !== $fragment->image) {
                        $owners[] = $fragment->node;
                    }
                    foreach ($fragment->children as $child) {
                        $walk($child);
                    }
                };
                $walk($result->getLayout());
                $this->assertSame([$item], $owners);
                $this->assertNotEmpty($result->getBounds($item, 'marker'));
                $this->assertSame($source, $session->getDocument()->saveHtml());
            }
        }
    }

    public function testNestedMarkersKeepTheirOwnersAndOneResourceRead()
    {
        $loads = [];
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"><rect width="16" height="16" fill="red"/></svg>';
        $loader = new \Symfony\Component\HtmlRenderer\Resource\ResourceLoader(static function (string $source) use (&$loads, $svg): string {
            $loads[] = $source;

            return $svg;
        });
        foreach (['outside', 'inside'] as $position) {
            $html = '<style>li{list-style-position:'.$position.'}li::marker{content:url(icon.svg) " "}</style><ul><li id="outer">outer<ul><li id="inner">inner</li></ul></li></ul>';
            $session = (new HtmlRenderer())->createSession($html, new RenderingContext(320, 160, null, $loader));
            $source = $session->getDocument()->saveHtml();
            $result = $session->render();
            $owners = [];
            $walk = static function ($fragment) use (&$walk, &$owners): void {
                if (null !== $fragment->image) {
                    $owners[] = $fragment->node;
                }
                foreach ($fragment->children as $child) {
                    $walk($child);
                }
            };
            $walk($result->getLayout());
            $this->assertSame([$session->getDocument()->querySelector('#outer'), $session->getDocument()->querySelector('#inner')], $owners);
            $this->assertCount(2, array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'svg' === $op['type']));
            $this->assertSame($source, $session->getDocument()->saveHtml());
        }
        $this->assertSame(['icon.svg', 'icon.svg'], $loads);
    }
}
