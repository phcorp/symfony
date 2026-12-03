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
            self::markTestSkipped('The GdImage class is needed.');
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
        self::assertSame([], $unsupported);
        self::assertSame($document, $session->getDocument());
        self::assertSame($source, $document->saveHtml());
        self::assertSame($nodes, iterator_to_array($document->querySelectorAll('p,div,img,a,iframe')));
        switch ($fixture) {
            case 'stylesheets':
                self::assertSame(['linked.css', 'linked-wide.css', 'imported.css'], array_column($reads, 0));
                foreach ($reads as [$url,$hash]) {
                    self::assertSame(hash_file('sha256', $directory.'/'.$url), $hash);
                }
                self::assertSame('green', $result->getComputedStyle($document->querySelector('.linked'))['color']);
                self::assertSame('italic', $result->getComputedStyle($document->querySelector('.imported'))['font-style']);
                self::assertSame('narrow' === $variant ? '400' : '700', $result->getComputedStyle($document->querySelector('.wide'))['font-weight']);
                self::assertSame('narrow' === $variant ? '#e5e5e5' : 'cyan', $result->getComputedStyle($document->querySelector('.wide'))['color']);
                self::assertStringContainsString('styled by a linked stylesheet', $paint);
                self::assertStringContainsString('38;2;0;128;0', $physical);
                break;
            case 'html-base':
                self::assertSame([], $reads);
                self::assertSame('https://symfony.com/doc/current/', $document->querySelector('base')->getAttribute('href'));
                self::assertContains('https://symfony.com/doc/current/components/tui.html', array_column($operations, 'href'));
                self::assertSame('components/tui.html', $document->querySelector('a')->getAttribute('href'));
                self::assertStringContainsString('Relative links go to the documentation', $paint);
                break;
            case 'css-background-image':
                self::assertSame([['quadrants.png', hash_file('sha256', $directory.'/quadrants.png')], ['nowhere.png', null]], $reads);
                $images = array_values(array_filter($operations, static fn ($op) => 'background-image' === $op['type']));
                self::assertCount(6, $images);
                foreach ($images as $image) {
                    self::assertSame('image/png', $image['mime-type']);
                    self::assertSame(hash_file('sha256', $directory.'/quadrants.png'), hash('sha256', $image['data']));
                }
                self::assertStringContainsString('A missing image: the color only', $paint);
                self::assertStringContainsString('▀', $paint);
                self::assertNotEmpty($result->getBounds($document->querySelector('.missing')));
                break;
            case 'css-background-svg':
                // Data URLs are decoded internally by ResourceLoader, never sent to the external callback.
                self::assertSame([], $reads);
                $images = array_values(array_filter($operations, static fn ($op) => 'background-image' === $op['type']));
                self::assertCount(2, $images);
                foreach ($images as $image) {
                    self::assertSame('image/svg+xml', $image['mime-type']);
                }
                self::assertStringContainsString('<path', $images[0]['data']);
                self::assertStringContainsString('<circle', $images[1]['data']);
                self::assertStringContainsString('A cross drawn from an SVG data URL', $paint);
                self::assertStringContainsString('▀', $paint);
                break;
            case 'html-iframe':
                self::assertSame([['https://example.com', null]], $reads);
                $frames = iterator_to_array($document->querySelectorAll('iframe'));
                self::assertCount(4, $frames);
                $first = $session->getEmbeddedSession($frames[0]);
                self::assertNotNull($first);
                self::assertNotSame($document, $first->getDocument());
                $childResult = $first->render();
                self::assertSame('#22c55e', $childResult->getComputedStyle($first->getDocument()->querySelector('p'))['color']);
                self::assertSame('400', $childResult->getComputedStyle($first->getDocument()->querySelector('.bold'))['font-weight']);
                self::assertNull($session->getEmbeddedSession($frames[3]));
                $nested = $session->getEmbeddedSession($frames[1]);
                self::assertNotNull($nested);
                self::assertNotNull($nested->getEmbeddedSession($nested->getDocument()->querySelector('iframe')));
                $narrow = $session->getEmbeddedSession($frames[2]);
                self::assertNotNull($narrow);
                self::assertSame('none', $narrow->render()->getComputedStyle($narrow->getDocument()->querySelector('.wide'))['display']);
                self::assertStringContainsString('Inside: green', $paint);
                self::assertStringContainsString('38;2;34;197;94', $physical);
                break;
            case 'html-img-unloaded':
                self::assertSame([['xterm.png', null], ['icon.png', null]], $reads);
                self::assertSame(['xterm.png', 'icon.png'], array_map(static fn ($e) => $e->getAttribute('src'), iterator_to_array($document->querySelectorAll('img'))));
                self::assertNotContains('image', array_column($operations, 'type'));
                self::assertStringContainsString('xterm, a terminal emulator', $paint);
                self::assertStringContainsString('like a thumbnail not loaded', $paint);
                foreach ($document->querySelectorAll('img') as $image) {
                    self::assertNotEmpty($result->getBounds($image));
                }
                break;
        }
        $before = $reads;
        self::assertSame($result, $session->render());
        self::assertSame($before, $reads);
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
