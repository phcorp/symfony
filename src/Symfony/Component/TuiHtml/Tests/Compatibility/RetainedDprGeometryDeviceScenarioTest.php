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

final class RetainedDprGeometryDeviceScenarioTest extends TestCase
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

    #[DataProvider('provideOriginalDprVariants')]
    public function testOriginalDprVariantKeepsItsSourceAndDeviceGeometry(string $fixture, Density $density)
    {
        $directory = __DIR__.'/../Fixtures/Compat';
        $html = file_get_contents($directory.'/'.$fixture.'.html');
        $options = null;
        foreach (FixtureVariants::fromHtml($html) as [$name,$actual]) {
            if ('hidpi' === $name) {
                $options = $actual;
            }
        }
        self::assertSame(['dppx' => '2'], $options);
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0;padding:0;font-size:16px;line-height:normal;color:default;background-color:transparent}</style>'.$html, \LIBXML_NOERROR);
        $source = $document->saveHtml();
        $nodes = iterator_to_array($document->querySelectorAll('p,div,input'));
        [$session,$lines,$unsupported] = DocumentScenario::render($document, new ResourceLoader(new FilesystemResourceLoader([$directory])->load(...)), 60, 80, $options + ['density' => $density->value], '#e5e5e5');
        self::assertSame([], $unsupported);
        self::assertSame($document, $session->getDocument());
        self::assertSame($source, $document->saveHtml());
        self::assertSame($nodes, iterator_to_array($document->querySelectorAll('p,div,input')));
        $context = $session->getContext();
        self::assertSame(2., $context->mediaFeatures['resolution']);
        self::assertSame(960., $context->width);
        self::assertSame(2560., $context->height);
        self::assertSame(16., $context->textMeasurer->cellWidth);
        self::assertSame(32., $context->textMeasurer->cellHeight);
        self::assertSame(['value' => $density->value], $context->mediaFeatures['tui-density']);
        $result = $session->render();
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn ($op) => 'text' === $op['type']));
        $paint = AnsiUtils::stripAnsiCodes(implode("\n", $lines));
        if ('box' === $fixture) {
            $matches = array_values(array_filter($text, static fn ($op) => 'px padding' === $op['text']));
            self::assertCount(1, $matches);
            self::assertSame(48., $matches[0]['x']);
            self::assertStringContainsString('px padding', $paint);
            self::assertSame(960., $result->getBounds($document->querySelector('.px'))[0]->width);
            self::assertSame([], $result->getBounds($document->querySelector('.gone')));
        } else {
            foreach (['padding-left calc(' => 64., 'padding-left max(' => 48., 'padding-left clamp(' => 64.] as $prefix => $x) {
                $matches = array_values(array_filter($text, static fn ($op) => str_starts_with($op['text'], $prefix)));
                self::assertCount(1, $matches);
                self::assertSame($x, $matches[0]['x']);
            }
            self::assertSame(320., $result->getBounds($document->querySelector('.min'))[0]->width);
            self::assertStringContainsString('4 columns', $paint);
            self::assertStringContainsString('3 columns', $paint);
            self::assertSame('block', $result->getComputedStyle($document->querySelector('.wide'))['display']);
        }
    }

    public static function provideOriginalDprVariants(): iterable
    {
        foreach (Density::cases() as $density) {
            foreach (['box', 'css-math'] as $fixture) {
                yield $fixture.'/hidpi/'.$density->value => [$fixture, $density];
            }
        }
    }
}
