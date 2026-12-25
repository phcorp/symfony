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

final class OriginalCorpusSmokeTest extends TestCase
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

    #[DataProvider('provideOriginalInputs')]
    public function testOriginalInputRendersPortableRecordingWithoutAComparisonOracle(string $fixture, string $variant, array $options)
    {
        $directory = __DIR__.'/../Fixtures/Compat';
        $html = file_get_contents($directory.'/'.$fixture.'.html');
        preg_match_all('/<!--\s*requires:\s*(.*?)\s*-->/', $html, $requirements);
        foreach ($requirements[1] as $classes) {
            foreach (preg_split('/\s+/', trim($classes), -1, \PREG_SPLIT_NO_EMPTY) ?: [] as $class) {
                if (!class_exists($class)) {
                    $this->markTestSkipped(\sprintf('The %s class is needed.', $class));
                }
            }
        }
        $document = DocumentScenario::document($html);
        $root = $document->documentElement;
        $reads = [];
        $filesystem = new FilesystemResourceLoader([$directory]);
        $loader = new ResourceLoader(static function (string $url) use ($filesystem, &$reads): ?string {
            try {
                $bytes = $filesystem->load($url);
                $reads[] = ['source' => $url, 'sha256' => hash('sha256', $bytes)];

                return $bytes;
            } catch (\Throwable) {
                $reads[] = ['source' => $url, 'sha256' => null];

                return null;
            }
        });
        [$session,$lines,$unsupported] = DocumentScenario::render($document, $loader, (int) ($options['columns'] ?? 60), (int) ($options['rows'] ?? 80), $options, '#e5e5e5');
        $this->assertSame([], $unsupported);
        $this->assertSame($document, $session->getDocument());
        $this->assertSame($root, $session->getDocument()->documentElement);
        $operations = $session->render()->getDisplayList()->getOperations();
        self::assertPortable($operations);
        $bytes = serialize($operations);
        $this->assertSame($bytes, serialize(unserialize($bytes, ['allowed_classes' => false])));
        foreach ($lines as $line) {
            $this->assertIsString($line);
            $this->assertSame(1, preg_match('//u', $line));
        }
        foreach ($reads as $read) {
            $this->assertIsString($read['source']);
            if (null !== $read['sha256']) {
                $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $read['sha256']);
            }
        }
    }

    public function testProviderRetainsAllOriginalCases()
    {
        $this->assertCount(634, iterator_to_array(self::provideOriginalInputs()));
    }

    public static function provideOriginalInputs(): iterable
    {
        yield from ConformanceTest::provideFixtures();
    }

    private static function assertPortable(mixed $value): void
    {
        if (\is_array($value)) {
            foreach ($value as $child) {
                self::assertPortable($child);
            }

            return;
        }
        self::assertTrue(null === $value || \is_scalar($value), 'Recorded display-list values must be portable scalar or array data.');
    }
}
