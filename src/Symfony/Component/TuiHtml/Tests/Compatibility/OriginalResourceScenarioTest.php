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

final class OriginalResourceScenarioTest extends TestCase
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

    #[DataProvider('provideOriginalResourceInputs')]
    public function testOriginalResourceSourceKeepsItsLoadingAndPaint(string $fixture, string $variant, array $options)
    {
        if (\in_array($fixture, ['css-background-image', 'css-background-svg'], true) && !class_exists(\GdImage::class)) {
            $this->markTestSkipped('The GdImage class is needed.');
        }
        $directory = __DIR__.'/../Fixtures/Compat';
        $html = file_get_contents($directory.'/'.$fixture.'.html');
        $document = DocumentScenario::document($html);
        $source = $document->saveHtml();
        $nodes = iterator_to_array($document->querySelectorAll('p,div,img,a,iframe'));
        $reads = [];
        $filesystem = new FilesystemResourceLoader([$directory]);
        $loader = new ResourceLoader(static function (string $url) use ($filesystem, &$reads): ?string {
            try {
                $bytes = $filesystem->load($url);
                $reads[] = [$url, hash('sha256', $bytes)];

                return $bytes;
            } catch (\Throwable) {
                $reads[] = [$url, null];

                return null;
            }
        });
        [$session,$lines,$unsupported] = DocumentScenario::render($document, $loader, (int) ($options['columns'] ?? 60), (int) ($options['rows'] ?? 80), $options, '#e5e5e5');
        $result = $session->render();
        $operations = $result->getDisplayList()->getOperations();
        $physical = implode("\n", $lines);
        $paint = AnsiUtils::stripAnsiCodes($physical);
        $this->assertSame([], $unsupported);
        $this->assertSame($document, $session->getDocument());
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($nodes, iterator_to_array($document->querySelectorAll('p,div,img,a,iframe')));
        switch ($fixture) {
            case 'stylesheets':
                $this->assertSame(['linked.css', 'linked-wide.css', 'imported.css'], array_column($reads, 0));
                foreach ($reads as [$url,$hash]) {
                    $this->assertSame(hash_file('sha256', $directory.'/'.$url), $hash);
                }
                $this->assertSame('green', $result->getComputedStyle($document->querySelector('.linked'))['color']);
                $this->assertSame('italic', $result->getComputedStyle($document->querySelector('.imported'))['font-style']);
                $this->assertSame('narrow' === $variant ? '400' : '700', $result->getComputedStyle($document->querySelector('.wide'))['font-weight']);
                $this->assertSame('narrow' === $variant ? '#e5e5e5' : 'cyan', $result->getComputedStyle($document->querySelector('.wide'))['color']);
                $this->assertStringContainsString('styled by a linked stylesheet', $paint);
                $this->assertStringContainsString('38;2;0;128;0', $physical);
                break;
            case 'html-base':
                $this->assertSame([], $reads);
                $this->assertSame('https://symfony.com/doc/current/', $document->querySelector('base')->getAttribute('href'));
                $this->assertContains('https://symfony.com/doc/current/components/tui.html', array_column($operations, 'href'));
                $this->assertSame('components/tui.html', $document->querySelector('a')->getAttribute('href'));
                $this->assertStringContainsString('Relative links go to the documentation', $paint);
                break;
            case 'css-background-image':
                $this->assertSame([['quadrants.png', hash_file('sha256', $directory.'/quadrants.png')], ['nowhere.png', null]], $reads);
                $images = array_values(array_filter($operations, static fn ($op) => 'background-image' === $op['type']));
                $this->assertCount(6, $images);
                foreach ($images as $image) {
                    $this->assertSame('image/png', $image['mime-type']);
                    $this->assertSame(hash_file('sha256', $directory.'/quadrants.png'), hash('sha256', $image['data']));
                }
                $this->assertStringContainsString('A missing image: the color only', $paint);
                $this->assertStringContainsString('▀', $paint);
                $this->assertNotEmpty($result->getBounds($document->querySelector('.missing')));
                break;
            case 'css-background-svg':
                // Data URLs are decoded internally by ResourceLoader, never sent to the external callback.
                $this->assertSame([], $reads);
                $images = array_values(array_filter($operations, static fn ($op) => 'background-image' === $op['type']));
                $this->assertCount(2, $images);
                foreach ($images as $image) {
                    $this->assertSame('image/svg+xml', $image['mime-type']);
                }
                $this->assertStringContainsString('<path', $images[0]['data']);
                $this->assertStringContainsString('<circle', $images[1]['data']);
                $this->assertStringContainsString('A cross drawn from an SVG data URL', $paint);
                $this->assertStringContainsString('▀', $paint);
                break;
            case 'html-iframe':
                $this->assertSame([['https://example.com', null]], $reads);
                $frames = iterator_to_array($document->querySelectorAll('iframe'));
                $this->assertCount(4, $frames);
                $first = $session->getEmbeddedSession($frames[0]);
                $this->assertNotNull($first);
                $this->assertNotSame($document, $first->getDocument());
                $childResult = $first->render();
                $this->assertSame('#22c55e', $childResult->getComputedStyle($first->getDocument()->querySelector('p'))['color']);
                $this->assertSame('400', $childResult->getComputedStyle($first->getDocument()->querySelector('.bold'))['font-weight']);
                $this->assertNull($session->getEmbeddedSession($frames[3]));
                $nested = $session->getEmbeddedSession($frames[1]);
                $this->assertNotNull($nested);
                $this->assertNotNull($nested->getEmbeddedSession($nested->getDocument()->querySelector('iframe')));
                $narrow = $session->getEmbeddedSession($frames[2]);
                $this->assertNotNull($narrow);
                $this->assertSame('none', $narrow->render()->getComputedStyle($narrow->getDocument()->querySelector('.wide'))['display']);
                $this->assertStringContainsString('Inside: green', $paint);
                $this->assertStringContainsString('38;2;34;197;94', $physical);
                break;
            case 'html-img-unloaded':
                $this->assertSame([['xterm.png', null], ['icon.png', null]], $reads);
                $this->assertSame(['xterm.png', 'icon.png'], \array_map(static fn ($e) => $e->getAttribute('src'), iterator_to_array($document->querySelectorAll('img'))));
                $this->assertNotContains('image', array_column($operations, 'type'));
                $this->assertStringContainsString('xterm, a terminal emulator', $paint);
                $this->assertStringContainsString('like a thumbnail', $paint);
                foreach ($document->querySelectorAll('img') as $image) {
                    $this->assertNotEmpty($result->getBounds($image));
                }
                // Like browsers, the floated table of the figure is as wide as its columns: those of the image, unloaded
                // but sized by its attributes, and the paragraph flows beside it
                $figure = $result->getBounds($document->querySelector('figure'))[0];
                $image = $result->getBounds($document->querySelector('figure img'))[0];
                $paragraph = $result->getBounds($document->querySelector('p'))[0];
                $this->assertEqualsWithDelta($image->width, $figure->width - 16, 8, 'The figure is the image and its borders');
                $this->assertLessThan($paragraph->width, $figure->width);
                break;
        }
        $before = $reads;
        $this->assertSame($result, $session->render());
        $this->assertSame($before, $reads);
    }

    public static function provideOriginalResourceInputs(): iterable
    {
        foreach (['stylesheets', 'html-base', 'css-background-image', 'css-background-svg', 'html-iframe', 'html-img-unloaded'] as $fixture) {
            $html = file_get_contents(__DIR__.'/../Fixtures/Compat/'.$fixture.'.html');
            foreach (FixtureVariants::fromHtml($html) as [$variant,$options]) {
                yield $fixture.' '.$variant => [$fixture, $variant, $options];
            }
        }
    }
}
