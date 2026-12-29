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
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\Density;

final class RetainedDeviceScenarioTest extends TestCase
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

    #[DataProvider('provideOriginalDeviceVariants')]
    public function testOriginalDeviceVariantKeepsItsSourceAndPositiveEffect(string $fixture, string $variant, array $expectedOptions, Density $density)
    {
        if ('css-image-set' === $fixture && !class_exists(\GdImage::class)) {
            $this->markTestSkipped('GD is required by the original image fixture.');
        }
        $directory = __DIR__.'/../Fixtures/Compat';
        $html = file_get_contents($directory.'/'.$fixture.'.html');
        $options = null;
        foreach (FixtureVariants::fromHtml($html) as [$name, $actual]) {
            if ($name === $variant) {
                $options = $actual;
            }
        }
        $this->assertSame($expectedOptions, $options);
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0;padding:0;font-size:16px;line-height:normal;color:default;background-color:transparent}</style>'.$html, \LIBXML_NOERROR);
        $source = $document->saveHtml();
        $nodes = iterator_to_array($document->querySelectorAll('p,div,h1'));
        $columns = (int) ($options['columns'] ?? 60);
        $rows = (int) ($options['rows'] ?? 80);
        $dppx = (int) ($options['dppx'] ?? 1);
        [$session, $lines, $unsupported] = DocumentScenario::render($document, new ResourceLoader(new FilesystemResourceLoader([$directory])->load(...)), $columns, $rows, $options + ['density' => $density->value], '#e5e5e5');
        $this->assertSame([], $unsupported);
        $this->assertSame($document, $session->getDocument());
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($nodes, iterator_to_array($document->querySelectorAll('p,div,h1')));
        $context = $session->getContext();
        $this->assertSame((float) ($columns * 8 * $dppx), $context->width);
        $this->assertSame((float) ($rows * 16 * $dppx), $context->height);
        $this->assertInstanceOf(TerminalTextMeasurer::class, $context->textMeasurer);
        $this->assertSame(8. * $dppx, $context->textMeasurer->cellWidth);
        $this->assertSame(16. * $dppx, $context->textMeasurer->cellHeight);
        $this->assertSame((float) $dppx, $context->mediaFeatures['resolution']);
        $this->assertSame(['value' => $density->value], $context->mediaFeatures['tui-density']);
        $result = $session->render();
        $operations = $result->getDisplayList()->getOperations();
        $paint = AnsiUtils::stripAnsiCodes(implode("\n", $lines));
        if ('media' === $fixture) {
            $visible = match ($variant) {
                'narrow-light' => ['narrow', 'landscape-ratio', 'grid', 'color', 'nohover', 'light', 'notprint', 'custom'], 'accessible' => ['wide', 'tall', 'range', 'portrait', 'grid', 'mono', 'nohover', 'dark', 'contrast', 'motion', 'forced', 'notprint'], 'hidpi' => ['wide', 'tall', 'range', 'portrait', 'grid', 'color', 'hidpi', 'nohover', 'dark', 'notprint'],
            };
            if (Density::Condensed === $density) {
                $visible[] = 'condensed';
                $visible[] = 'custom';
            }
            foreach ($document->querySelectorAll('p') as $element) {
                $shown = \in_array($element->getAttribute('class'), $visible, true);
                $this->assertSame($shown ? 'block' : 'none', $result->getComputedStyle($element)['display']);
                $this->assertSame($shown, [] !== $result->getBounds($element));
            }
            foreach (match ($variant) {
                'narrow-light' => ['width below 50', 'light scheme'], 'accessible' => ['more contrast', 'reduced motion', 'forced colors'], 'hidpi' => ['2dppx'],
            } as $text) {
                $this->assertStringContainsString($text, $paint);
            }
            if ('accessible' === $variant) {
                $this->assertSame('active', $context->mediaFeatures['forced-colors']);
                $this->assertStringNotContainsString("\x1b[38;", implode('', $lines));
            }
        } elseif ('css-media-environment' === $fixture) {
            $this->assertSame('fine', $context->mediaFeatures['pointer']);
            $this->assertSame(256, $context->mediaFeatures['color-index']);
            foreach (['mouse', 'palette', 'sdr', 'defaults', 'fast', 'no-scripts', 'scrolls', 'device', 'one-screen'] as $class) {
                $this->assertSame('block', $result->getComputedStyle($document->querySelector('.'.$class))['display']);
            }
            foreach (['no-hover', 'no-pointer', 'true-colors'] as $class) {
                $this->assertSame([], $result->getBounds($document->querySelector('.'.$class)));
            }
            $this->assertStringContainsString('a mouse: hover and a fine pointer', $paint);
            $this->assertStringContainsString('a 256-color palette', $paint);
            $this->assertStringNotContainsString('no pointer', $paint);
        } elseif ('css-image-set' === $fixture) {
            $magenta = hash_file('sha256', $directory.'/magenta.png');
            foreach (['set', 'webkit', 'gradient'] as $class) {
                $element = $document->querySelector('.'.$class);
                $bounds = $result->getBounds($element)[0];
                $images = array_values(array_filter($operations, static fn (array $op): bool => 'background-image' === $op['type'] && $op['y'] === $bounds->y));
                $this->assertCount(1, $images, $class);
                $this->assertSame($magenta, hash('sha256', $images[0]['data']), $class);
            }
            $this->assertMatchesRegularExpression('/\x1b\[(?:[0-9]+;)*48;2;255;0;255(?:;[0-9]+)*m/', implode('', $lines));
            $this->assertStringContainsString('The', $paint);
            $this->assertStringContainsString('same, prefixed', $paint);
        } else {
            $this->assertTrue($context->textMeasurer->textSizing);
            $this->assertSame('32px', $result->getComputedStyle($document->querySelector('h1'))['font-size']);
            $this->assertSame(32., $result->getBounds($document->querySelector('h1'))[0]->height);
            $this->assertSame(48., $result->getBounds($document->querySelector('.three'))[0]->height);
            $this->assertSame(64., $result->getBounds($document->querySelector('.huge'))[0]->height);
            preg_match_all('/\x1b_pi:s;([^\x07]*)\x07/', implode('', $lines), $matches);
            $payload = implode('', \array_map(base64_decode(...), $matches[1]));
            foreach ([2, 3, 4] as $scale) {
                $this->assertStringContainsString("\x1b]66;s=".$scale.';', $payload);
            }
            $this->assertStringContainsString('Small is the size of the text', $paint);
        }
    }

    public function testSelectedBorderSourceTintsTheActualTerminalBorder()
    {
        if (!class_exists(\GdImage::class)) {
            $this->markTestSkipped('GD is required by the original image resources.');
        }
        $directory = __DIR__.'/../Fixtures/Compat';
        foreach ([Density::Regular, Density::Condensed] as $density) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0;padding:0;font-size:16px;line-height:normal;color:default;background-color:transparent}#box{width:12ch;height:3;border:1px solid black;border-image-source:image-set(url(quadrants.png) 1x,url(magenta.png) 2x);border-image-slice:1;border-image-width:1}</style><div id="box"></div>');
            $source = $document->saveHtml();
            [$session, $lines, $unsupported] = DocumentScenario::render($document, new ResourceLoader(new FilesystemResourceLoader([$directory])->load(...)), 40, 10, ['dppx' => '2', 'density' => $density->value], '#e5e5e5');
            $this->assertSame([], $unsupported);
            $this->assertSame($source, $document->saveHtml());
            $result = $session->render();
            $bounds = $result->getBounds($document->querySelector('#box'))[0];
            $this->assertSame([192., 96.], [$bounds->width, $bounds->height]);
            $borders = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'border' === $op['type']));
            $this->assertCount(1, $borders);
            $this->assertArrayHasKey('source', $borders[0]);
            $this->assertSame(hash_file('sha256', $directory.'/magenta.png'), hash('sha256', $borders[0]['source']['data']));
            $paint = AnsiUtils::stripAnsiCodes(implode("\n", $lines));
            $this->assertStringContainsString('┌──────────┐', $paint);
            $this->assertStringContainsString('└──────────┘', $paint);
            $this->assertMatchesRegularExpression('/\x1b\[(?:[0-9]+;)*38;2;255;0;255(?:;[0-9]+)*m/', implode('', $lines));
        }
    }

    public static function provideOriginalDeviceVariants(): iterable
    {
        foreach ([
            ['media', 'narrow-light', ['columns' => '40', 'rows' => '12', 'scheme' => 'light']],
            ['media', 'accessible', ['contrast' => '1', 'forced-colors' => '1', 'reduced-motion' => '1']],
            ['media', 'hidpi', ['dppx' => '2']],
            ['css-media-environment', 'mouse-256', ['pointer' => '1', 'colors' => '256']],
            ['css-image-set', 'hidpi', ['dppx' => '2']],
            ['css-font-size', 'sized', ['text-sizing' => '1']],
        ] as [$fixture, $variant, $options]) {
            foreach ([Density::Regular, Density::Condensed] as $density) {
                yield $fixture.' '.$variant.' '.$density->value => [$fixture, $variant, $options, $density];
            }
        }
    }
}
