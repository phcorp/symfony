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

final class RetainedForcedColorDeviceScenarioTest extends TestCase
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

    #[DataProvider('provideOriginalVariants')]
    public function testOriginalForcedVariantKeepsItsSourceAndCapabilityEffect(string $fixture, string $label, string $operation, Density $density)
    {
        if (\in_array($fixture, ['css-border-image', 'css-list-style-image'], true) && !class_exists(\GdImage::class)) {
            self::markTestSkipped('GD is required by the original fixture.');
        }
        $directory = __DIR__.'/../Fixtures/Compat';
        $html = file_get_contents($directory.'/'.$fixture.'.html');
        $options = null;
        foreach (FixtureVariants::fromHtml($html) as [$name,$actual]) {
            if ('forced' === $name) {
                $options = $actual;
            }
        }
        self::assertSame(['forced-colors' => '1'], $options);
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0;padding:0;font-size:16px;line-height:normal;color:default;background-color:transparent}</style>'.$html, \LIBXML_NOERROR);
        $source = $document->saveHtml();
        $nodes = iterator_to_array($document->querySelectorAll('p,div,li'));
        [$session,$lines,$unsupported] = DocumentScenario::render($document, new ResourceLoader(new FilesystemResourceLoader([$directory])->load(...)), 60, 80, $options + ['density' => $density->value], '#e5e5e5');
        self::assertSame([], $unsupported);
        self::assertSame($document, $session->getDocument());
        self::assertSame($source, $document->saveHtml());
        self::assertSame($nodes, iterator_to_array($document->querySelectorAll('p,div,li')));
        self::assertSame('active', $session->getContext()->mediaFeatures['forced-colors']);
        self::assertSame(['value' => $density->value], $session->getContext()->mediaFeatures['tui-density']);
        $result = $session->render();
        $operations = $result->getDisplayList()->getOperations();
        self::assertContains($operation, array_column($operations, 'type'));
        $physical = implode("\n", $lines);
        self::assertStringContainsString($label, AnsiUtils::stripAnsiCodes($physical));
        foreach ($nodes as $node) {
            self::assertNotEmpty($result->getBounds($node));
        }
        if ('css-forced-color-adjust' === $fixture) {
            $swatch = $document->querySelector('.swatch');
            self::assertSame('none', $result->getComputedStyle($swatch)['forced-color-adjust']);
            self::assertSame('yellow', $result->getComputedStyle($swatch)['color']);
            self::assertSame('lime', $result->getComputedStyle($swatch->querySelector('span'))['color']);
            self::assertMatchesRegularExpression('/\x1b\[[0-9;]*(?:33|38;2;255;255;0)[0-9;]*m/', $physical, 'The original opt-out retains yellow foreground paint.');
            self::assertMatchesRegularExpression('/\x1b\[[0-9;]*(?:44|48;2;0;0;255)[0-9;]*m/', $physical, 'The original opt-out retains blue background paint.');
            self::assertStringContainsString('38;2;0;255;0', $physical, 'The original inherited opt-out retains lime child ink.');
        } else {
            self::assertDoesNotMatchRegularExpression('/\x1b\[[0-9;]*(?:3[0-7]|4[0-7]|38;|48;)[0-9;]*m/', $physical);
        }
    }

    public static function provideOriginalVariants(): iterable
    {
        foreach (Density::cases() as $density) {
            foreach ([
                ['colors', 'ansi name', 'text'], ['css-border-image', 'Around the box', 'border'], ['css-borders', 'dashed', 'border'], ['css-colors', 'rebeccapurple (true color)', 'text'], ['css-forced-color-adjust', 'A swatch keeps its colors', 'rectangle'], ['css-gradient', 'A banner: three colors from left to right', 'gradient'], ['css-list-style-image', 'From the shorthand', 'image'],
            ] as $row) {
                yield $row[0].'/'.$density->value => [...$row, $density];
            }
        }
    }
}
