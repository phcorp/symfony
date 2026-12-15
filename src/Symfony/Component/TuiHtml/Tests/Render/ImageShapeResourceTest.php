<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Render;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderSession;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;

final class ImageShapeResourceTest extends TestCase
{
    public function testForcedFallbackDoesNotLoadAndNormalShapesShareEncodedResources()
    {
        foreach ([true, false, ['value' => 'active']] as $forced) {
            $reads = [];
            $data = file_get_contents(__DIR__.'/../Fixtures/shape-triangle.png');
            $loader = new ResourceLoader(static function (string $url) use (&$reads, $data): string {
                $reads[] = $url;

                return $data;
            });
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>body{margin:0;font:16px/16px monospace}p{margin:0}</style><div id="one" style="float:left;width:64px;height:64px;shape-outside:url(memory:triangle)"></div><p>'.str_repeat('ab cd ef gh ij ', 8).'</p><div style="clear:both;float:left;width:64px;height:64px;shape-outside:url(memory:triangle)"></div><p>after</p>');
            $source = $document->saveHtml();
            $owner = $document->getElementById('one');
            $result = (new HtmlRenderer())->render($document, new RenderingContext(240, 300, new TerminalTextMeasurer(), $loader, new TerminalLayoutMetrics(), null, ['forced-colors' => \is_array($forced) ? $forced : ($forced ? 'active' : 'none')]));
            $this->assertSame($forced ? [] : ['memory:triangle'], $reads);
            $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
            $this->assertSame(!$forced && \function_exists('imagecreatefromstring') ? 24.0 : 72.0, $text[0]['x']);
            $this->assertSame($source, $document->saveHtml());
            $this->assertSame($owner, $document->getElementById('one'));
        }
    }

    public function testSourceAndThresholdMutationsInvalidateTheShapeWithoutReplacingOwners()
    {
        $url = 'data:image/png;base64,'.base64_encode(file_get_contents(__DIR__.'/../Fixtures/shape-quarters.png'));
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>body{margin:0;font:16px/16px monospace}p{margin:0}</style><div id="float" style="float:left;width:32px;height:32px;shape-outside:url('.$url.')"></div><p>'.str_repeat('ab cd ef gh ij ', 8).'</p>');
        $owner = $document->getElementById('float');
        $source = $document->saveHtml();
        $session = new RenderSession($document, new RenderingContext(240, 300));
        $first = $session->render();
        $owner->setAttribute('style', $owner->getAttribute('style').';shape-image-threshold:.6');
        $second = $session->render();
        $positions = static fn ($result): array => array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']), 'x');
        $this->assertSame(32.0, $positions($first)[0]);
        $this->assertSame(\function_exists('imagecreatefromstring') ? 16.0 : 32.0, $positions($second)[0]);
        $owner->setAttribute('style', 'float:left;width:32px;height:32px;shape-outside:url(data:image/png;base64,broken)');
        $this->assertSame(32.0, $positions($session->render())[0]);
        $this->assertSame(32.0, $positions($first)[0]);
        $this->assertSame($owner, $document->getElementById('float'));
        $this->assertNotSame($source, $document->saveHtml());
    }
}
