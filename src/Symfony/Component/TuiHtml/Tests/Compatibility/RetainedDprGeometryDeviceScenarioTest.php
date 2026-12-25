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
        $this->assertSame(['dppx' => '2'], $options);
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0;padding:0;font-size:16px;line-height:normal;color:default;background-color:transparent}</style>'.$html, \LIBXML_NOERROR);
        $source = $document->saveHtml();
        $nodes = iterator_to_array($document->querySelectorAll('p,div,input'));
        [$session,$lines,$unsupported] = DocumentScenario::render($document, new ResourceLoader(new FilesystemResourceLoader([$directory])->load(...)), 60, 80, $options + ['density' => $density->value], '#e5e5e5');
        $this->assertSame([], $unsupported);
        $this->assertSame($document, $session->getDocument());
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($nodes, iterator_to_array($document->querySelectorAll('p,div,input')));
        $context = $session->getContext();
        $this->assertSame(2., $context->mediaFeatures['resolution']);
        $this->assertSame(960., $context->width);
        $this->assertSame(2560., $context->height);
        $this->assertSame(16., $context->textMeasurer->cellWidth);
        $this->assertSame(32., $context->textMeasurer->cellHeight);
        $this->assertSame(['value' => $density->value], $context->mediaFeatures['tui-density']);
        $result = $session->render();
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn ($op) => 'text' === $op['type']));
        $paint = AnsiUtils::stripAnsiCodes(implode("\n", $lines));
        if ('box' === $fixture) {
            $matches = array_values(array_filter($text, static fn ($op) => 'px padding' === $op['text']));
            $this->assertCount(1, $matches);
            $this->assertSame(48., $matches[0]['x']);
            $this->assertStringContainsString('px padding', $paint);
            $this->assertSame(960., $result->getBounds($document->querySelector('.px'))[0]->width);
            $this->assertSame([], $result->getBounds($document->querySelector('.gone')));
        } else {
            foreach (['padding-left calc(' => 64., 'padding-left max(' => 48., 'padding-left clamp(' => 64.] as $prefix => $x) {
                $matches = array_values(array_filter($text, static fn ($op) => str_starts_with($op['text'], $prefix)));
                $this->assertCount(1, $matches);
                $this->assertSame($x, $matches[0]['x']);
            }
            $this->assertSame(320., $result->getBounds($document->querySelector('.min'))[0]->width);
            $this->assertStringContainsString('4 columns', $paint);
            $this->assertStringContainsString('3 columns', $paint);
            $this->assertSame('block', $result->getComputedStyle($document->querySelector('.wide'))['display']);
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
