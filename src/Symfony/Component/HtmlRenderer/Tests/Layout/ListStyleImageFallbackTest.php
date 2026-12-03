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
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

final class ListStyleImageFallbackTest extends TestCase
{
    public function testAnUnavailableListImageUsesTheListStyleType()
    {
        $reads = [];
        $loader = new ResourceLoader(static function (string $url) use (&$reads): string {
            $reads[] = $url;

            return 'not an image';
        });
        $session = new HtmlRenderer()->createSession('<style>li{list-style:square url(missing.png)}</style><ul><li id="first">one</li><li>two</li></ul>', new RenderingContext(320, 160, null, $loader));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $first = $session->render();
        $text = array_column(array_filter($first->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']), 'text');
        self::assertCount(2, array_filter($text, static fn (string $text): bool => str_contains($text, '▪')));
        self::assertNotEmpty($first->getBounds($document->getElementById('first'), 'marker'));
        self::assertSame(['missing.png'], $reads);
        self::assertSame($first, $session->render());
        self::assertSame($source, $document->saveHtml());
    }

    public function testAnExplicitMarkerContentDoesNotAcquireATypeFallback()
    {
        $loader = new ResourceLoader(static fn (): string => 'not an image');
        $session = new HtmlRenderer()->createSession('<style>li{list-style:square}li::marker{content:url(missing.png)}</style><ul><li>one</li></ul>', new RenderingContext(320, 160, null, $loader));
        $text = array_column(array_filter($session->render()->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']), 'text');
        self::assertSame([], array_filter($text, static fn (string $text): bool => str_contains($text, '▪')));
    }

    #[RequiresPhpExtension('gd')]
    public function testAnImageMarkerStandsSevenPixelsFromItsText()
    {
        $image = imagecreatetruecolor(16, 16);
        ob_start();
        imagepng($image);
        $png = 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
        // Chrome 2026-11: the image at 137..153, the gradient a 6px square ending at 153, the text at 160, inside too
        $session = new HtmlRenderer()->createSession('<style>html,body{margin:0;font:16px/16px monospace}ul{margin:0;padding:0 0 0 160px}</style><ul style="list-style-image:url('.$png.')"><li id="image">one</li></ul><ul style="list-style-image:linear-gradient(red,blue)"><li id="gradient">two</li></ul><ul style="list-style:inside url('.$png.')"><li id="inside">three</li></ul>', new RenderingContext(400, 300));
        $document = $session->getDocument();
        $result = $session->render();
        $images = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'image' === $op['type']));
        self::assertSame([137.0, 16.0], [$images[0]['x'], $images[0]['width']]);
        self::assertSame(160.0, $result->getBounds($document->getElementById('image'))[0]->x);
        $gradient = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'gradient' === $op['type'] || 'background-image' === $op['type']));
        self::assertCount(1, $gradient);
        self::assertEqualsWithDelta(153.0 - 6.4, $gradient[0]['x'], 1e-9);
        self::assertEqualsWithDelta(6.4, $gradient[0]['width'], 1e-9);
        self::assertSame([160.0, 16.0], [$images[1]['x'], $images[1]['width']]);
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type'] && 'three' === $op['text']));
        self::assertSame(183.0, $text[0]['x'], 'The inside image, 7px, then its text.');
    }

    #[DataProvider('nativeProfiles')]
    public function testFailedImagesMatchTheNativeTypeFallback(array $failed, array $plain)
    {
        self::assertSame($plain['marker'], $failed['marker']);
        self::assertSame($plain['text'], $failed['text']);
        self::assertSame($plain['item'], $failed['item']);
        [$width, $height] = $failed['viewport'];
        $renderer = new HtmlRenderer();
        $context = new RenderingContext($width, $height);
        $failedResult = $renderer->render($failed['html'], $context);
        $plainResult = $renderer->render($plain['html'], $context);
        self::assertSame($plainResult->getDisplayList()->getOperations(), $failedResult->getDisplayList()->getOperations());
    }

    public static function nativeProfiles(): iterable
    {
        $reference = json_decode(file_get_contents(__DIR__.'/ListStyleImageFallbackCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach (array_chunk($reference['cases'], 2) as $index => [$failed, $plain]) {
            yield 'profile '.$index => [$failed, $plain];
        }
    }
}
