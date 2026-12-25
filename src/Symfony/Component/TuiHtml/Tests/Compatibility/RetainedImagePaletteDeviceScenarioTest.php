<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Compatibility;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Resource\FilesystemResourceLoader;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\TuiHtml\Style\Density;

final class RetainedImagePaletteDeviceScenarioTest extends TestCase
{
    private string|false $noColor;

    protected function setUp(): void
    {
        $this->noColor = getenv('NO_COLOR');
        putenv('NO_COLOR');
    }

    protected function tearDown(): void
    {
        putenv(false === $this->noColor ? 'NO_COLOR' : 'NO_COLOR='.$this->noColor);
    }

    #[DataProvider('provideOriginalPaletteVariants')]
    public function testOriginalPaletteVariantKeepsItsSourceAndRasterCapability(string $fixture, string $variant, int $colors, Density $density)
    {
        if (!class_exists(\GdImage::class)) {
            $this->markTestSkipped('GD is required by the original raster image fixture.');
        }
        $directory = __DIR__.'/../Fixtures/Compat';
        $html = file_get_contents($directory.'/'.$fixture.'.html');
        $options = null;
        foreach (FixtureVariants::fromHtml($html) as [$name,$actual]) {
            if ($variant === $name) {
                $options = $actual;
            }
        }$this->assertSame(['colors' => (string) $colors], $options);
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0;padding:0;font-size:16px;line-height:normal;color:default;background-color:transparent}</style>'.$html, \LIBXML_NOERROR);
        $source = $document->saveHtml();
        $nodes = iterator_to_array($document->querySelectorAll('p,div,img'));
        [$session,$lines,$unsupported] = DocumentScenario::render($document, new ResourceLoader(new FilesystemResourceLoader([$directory])->load(...)), 60, 80, $options + ['density' => $density->value], '#e5e5e5');
        $this->assertSame([], $unsupported);
        $this->assertSame($document, $session->getDocument());
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($nodes, iterator_to_array($document->querySelectorAll('p,div,img')));
        $this->assertSame($colors, $session->getContext()->mediaFeatures['color-index']);
        $this->assertSame('none', $session->getContext()->mediaFeatures['forced-colors']);
        $this->assertSame(['value' => $density->value], $session->getContext()->mediaFeatures['tui-density']);
        $physical = implode("\n", $lines);
        $this->assertStringNotContainsString('38;2;', $physical);
        $this->assertStringNotContainsString('48;2;', $physical);
        if (256 === $colors) {
            $this->assertMatchesRegularExpression('/\x1b\[[0-9;]*(?:38|48);5;[0-9]+[0-9;]*m/', $physical);
        } else {
            $this->assertStringNotContainsString('38;5;', $physical);
            $this->assertStringNotContainsString('48;5;', $physical);
            $this->assertMatchesRegularExpression('/\x1b\[[0-9;]*(?:3[0-7]|4[0-7]|9[0-7]|10[0-7])m/', $physical);
        }
        $result = $session->render();
        $operations = $result->getDisplayList()->getOperations();
        $paint = AnsiUtils::stripAnsiCodes($physical);
        $this->assertStringContainsString('An 8×8 PNG, 64px wide:', $paint);
        $this->assertStringContainsString('Ada Lovelace', $paint);
        $image = $document->querySelector('img');
        $images = array_values(array_filter($operations, static fn ($op) => 'image' === $op['type']));
        $this->assertNotEmpty($images);
        $sourceBytes = base64_decode(substr($image->getAttribute('src'), \strlen('data:image/png;base64,')), true);
        $this->assertSame(hash('sha256', $sourceBytes), hash('sha256', $images[0]['data']));
        $bounds = $result->getBounds($image)[0];
        $this->assertSame(64., $bounds->width);
        $this->assertSame(64., $bounds->height);
        $this->assertStringContainsString('▀', $paint);
        if (256 === $colors) {
            $this->assertStringContainsString('38;5;196', $physical);
            $this->assertStringContainsString('48;5;21', $physical);
        } else {
            $this->assertStringContainsString(';91', $physical);
            $this->assertStringContainsString(';44', $physical);
        }
    }

    public static function provideOriginalPaletteVariants(): iterable
    {
        foreach (Density::cases() as $density) {
            foreach (['html-img'] as $fixture) {
                foreach (['palette' => 256, 'basic' => 16] as $variant => $colors) {
                    yield $fixture.'/'.$variant.'/'.$density->value => [$fixture, $variant, $colors, $density];
                }
            }
        }
    }
}
