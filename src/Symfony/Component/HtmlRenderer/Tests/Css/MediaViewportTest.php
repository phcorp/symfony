<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Css;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\CssRule;
use Symfony\Component\HtmlRenderer\Css\Declaration;
use Symfony\Component\HtmlRenderer\Css\MediaQuery;
use Symfony\Component\HtmlRenderer\Css\ParsedStylesheet;
use Symfony\Component\HtmlRenderer\Css\Selector;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

final class MediaViewportTest extends TestCase
{
    #[DataProvider('nativeScenes')]
    public function testViewportAndMediaTypeMatchChrome(array $scene, array $font)
    {
        [$width, $height, $dpr] = $scene['viewport'];
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>#probe{--viewport-hit:no}@media '.$scene['query'].'{#probe{--viewport-hit:yes}}</style><p id="probe">X</p>');
        $element = $document->getElementById('probe');
        $source = $document->saveHtml();
        $resolver = new StyleResolver(new ResourceLoader(), new FontStyle($font['family'], $font['size']), new MonospaceTextMeasurer($font['zeroWidth'] / $font['size']), ['type' => $scene['type'], 'resolution' => $dpr]);
        $styles = $resolver->resolve($document, $width, $height);
        $this->assertSame($scene['matches'] ? 'yes' : 'no', $styles[$element]['--viewport-hit']);
        $this->assertSame($element, $document->getElementById('probe'));
        $this->assertSame($source, $document->saveHtml());
    }

    #[DataProvider('elementCounts')]
    public function testEachMediaConditionIsEvaluatedOncePerStylesheetPass(int $count)
    {
        $reference = json_decode(file_get_contents(__DIR__.'/MediaViewportNativeCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        $document = \Dom\HTMLDocument::createFromString('<!doctype html>'.str_repeat('<p>X</p>', $count));
        $rules = $queries = [];
        foreach ($reference['queries'] as $index => $source) {
            $queries[] = $query = CountedViewportMediaQuery::parse($source);
            $rules[] = new CssRule(Selector::parse('p'), [new Declaration('--query-'.$index, 'yes')], [$query]);
        }
        $sheet = new ParsedStylesheet($rules);
        $resolver = new StyleResolver();
        foreach ([640, 648, 728] as $pass => $width) {
            $styles = $resolver->resolve($document, $width, 900, [], null, 0, null, $sheet);
            foreach ($queries as $index => $query) {
                $this->assertSame($pass + 1, $query->evaluations);
                $scene = array_values(array_filter($reference['cases'], static fn (array $scene): bool => $scene['query'] === $query->source && [$width, 900, 1] === $scene['viewport'] && 'screen' === $scene['type']))[0];
                foreach ($document->querySelectorAll('p') as $element) {
                    $this->assertSame($scene['matches'] ? 'yes' : null, $styles[$element]['--query-'.$index] ?? null);
                }
            }
        }
    }

    public static function nativeScenes(): iterable
    {
        $reference = json_decode(file_get_contents(__DIR__.'/MediaViewportNativeCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($reference['cases'] as $scene) {
            yield $scene['query'].' '.$scene['type'].' '.implode('x', $scene['viewport']) => [$scene, $reference['initialFont']];
        }
    }

    public static function elementCounts(): iterable
    {
        yield 'one element' => [1];
        yield 'one thousand elements' => [1000];
    }

    #[DataProvider('unknownConditions')]
    public function testUnknownConditionsMatchLikeBrowsersAndKeepTheStylesheet(string $query, bool $matches)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>#probe{--hit:no}@media '.$query.'{#probe{--hit:yes}}#probe{--after:yes}</style><p id="probe">X</p>');
        $resolver = new StyleResolver(new ResourceLoader(), new FontStyle('monospace', 16), new MonospaceTextMeasurer(0.5));
        $styles = $resolver->resolve($document, 800, 600);
        $element = $document->getElementById('probe');
        $this->assertSame($matches ? 'yes' : 'no', $styles[$element]['--hit']);
        $this->assertSame('yes', $styles[$element]['--after']);
    }

    /**
     * Checked with matchMedia() in Chrome 159.
     */
    public static function unknownConditions(): iterable
    {
        yield 'range prefix without a value' => ['(min-width)', false];
        yield 'negated range prefix without a value' => ['not (min-width)', false];
        yield 'unknown feature' => ['(foo)', false];
        yield 'negated unknown feature' => ['not (foo)', false];
        yield 'negated garbage' => ['not foo bar', false];
        yield 'unknown or true' => ['(foo) or (width > 0)', true];
        yield 'unknown and true' => ['(foo) and (width > 0)', false];
        yield 'negated unknown and false' => ['not ((foo) and (width < 0))', true];
        yield 'unknown in a list' => ['(min-width), screen', true];
        yield 'known feature' => ['(min-width: 100px)', true];
        yield 'negated known feature' => ['not (min-width: 100px)', false];
    }
}

final class CountedViewportMediaQuery extends MediaQuery
{
    public int $evaluations = 0;

    public function evaluate(\Closure $feature): bool
    {
        ++$this->evaluations;

        return parent::evaluate($feature);
    }
}
