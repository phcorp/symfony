<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Html;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

#[RequiresPhpExtension('gd')]
final class ResponsiveImageTest extends TestCase
{
    private const PICTURE = '<picture>
        <source media="(prefers-color-scheme: dark)" srcset="dark.png 1x, dark@2x.png 2x">
        <source media="(max-width: 240px)" srcset="narrow.png">
        <source media="screen { } p" srcset="braces.png">
        <source srcset="missing.png" type="image/avif">
        <source srcset="tiff.png" type="image/tiff">
        <img id="image" src="light.png" alt="Logo">
    </picture>';

    public function testAPictureShowsItsFirstSourceOfMatchingMediaAndSupportedType()
    {
        // Chrome 2026-11: dark.png in a dark scheme, missing.png (a broken image) in a light one: an invalid media matches nothing
        foreach ([[['prefers-color-scheme' => 'dark'], 640, ['dark.png']], [['prefers-color-scheme' => 'light'], 200, ['narrow.png']], [['prefers-color-scheme' => 'light'], 640, ['missing.png']]] as [$features, $width, $expected]) {
            [$session, $reads] = self::session(self::PICTURE, $width, $features);
            $image = $session->getDocument()->getElementById('image');
            $session->render();
            $this->assertSame($expected, $reads->getArrayCopy(), json_encode($features).' '.$width);
            $this->assertNull($image->getAttribute('class'));
            $this->assertSame('light.png', $image->getAttribute('src'));
        }
    }

    public function testASrcsetCandidateFollowsTheDensityAndIsDrawnAtItsDensity()
    {
        $html = '<img id="image" src="one.png" srcset="three.png 3x, two.png 2x, one.png 1x" alt="X">';
        foreach ([[1, 'one.png', 24.0], [2, 'two.png', 24.0], [2.5, 'three.png', 24.0], [4, 'three.png', 24.0]] as [$dppx, $expected, $width]) {
            [$session, $reads] = self::session($html, 640, ['resolution' => $dppx]);
            $bounds = $session->render()->getBounds($session->getDocument()->getElementById('image'))[0];
            $this->assertSame([$expected], $reads->getArrayCopy(), $dppx.'dppx: the least dense candidate at least as dense, else the densest.');
            $this->assertSame($width, $bounds->width, 'Its pixels divided by its density.');
        }
    }

    public function testWidthDescriptorsUseTheSizesAndUrlsMayHoldCommas()
    {
        $html = '<img id="image" src="fallback.png" srcset="s.png 400w, l.png 800w" sizes="(max-width: 200px) 100px, 400px">';
        foreach ([[1, 640, 's.png', 400.0], [2, 640, 'l.png', 400.0], [1, 200, 's.png', 100.0], [8, 200, 'l.png', 100.0]] as [$dppx, $width, $expected, $used]) {
            [$session, $reads] = self::session($html, $width, ['resolution' => $dppx]);
            $this->assertSame($used, $session->render()->getBounds($session->getDocument()->getElementById('image'))[0]->width);
            $this->assertSame([$expected], $reads->getArrayCopy());
        }
        [$session, $reads] = self::session('<img src="s.png" srcset="s.png 400w, l.png 800w">', 640, []);
        $session->render();
        $this->assertSame(['l.png'], $reads->getArrayCopy(), 'Without sizes, the width of the viewport: 640px wants the 800w candidate.');
        [$session, $reads] = self::session('<img srcset="data:image/png;base64,'.base64_encode(self::png(48)).' 2x, x.png">', 640, ['resolution' => 2]);
        $this->assertSame(24.0, $session->render()->getBounds($session->getDocument()->querySelector('img'))[0]->width, 'The data: URL holds a comma.');
        $this->assertSame([], $reads->getArrayCopy());
    }

    private static function session(string $body, int $width, array $features): array
    {
        $reads = new \ArrayObject();
        $loader = new ResourceLoader(static function (string $url) use ($reads): string {
            $reads[] = $url;
            if (!preg_match('/^(?:dark|narrow|light|braces|one|two|three|s|l)(?:@2x)?\.png$/', $url)) {
                throw new \RuntimeException('Not found.');
            }

            return self::png(['one.png' => 24, 'two.png' => 48, 'three.png' => 72, 's.png' => 400, 'l.png' => 800][$url] ?? 8);
        });
        $session = new HtmlRenderer()->createSession('<!doctype html><style>body{margin:0}</style>'.$body, new RenderingContext($width, 300, null, $loader, null, null, $features));

        return [$session, $reads];
    }

    private static function png(int $width): string
    {
        $image = imagecreatetruecolor($width, 2);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
