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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\CascadeCollector;
use Symfony\Component\HtmlRenderer\Css\ColorResolver;
use Symfony\Component\HtmlRenderer\Css\CssParser;
use Symfony\Component\HtmlRenderer\Css\ElementStateProjector;
use Symfony\Component\HtmlRenderer\Css\ParsedStylesheet;
use Symfony\Component\HtmlRenderer\Css\PreparedCascade;
use Symfony\Component\HtmlRenderer\Css\QueryEvaluator;
use Symfony\Component\HtmlRenderer\Css\TypographyResolver;
use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;

final class CascadeCollectorTest extends TestCase
{
    public function testTheMostSpecificRuleWins()
    {
        [$stage, $document] = $this->collect('<p id="x" class="a">One</p>', '#x { color: blue } p { color: red } .a { color: green }');
        $element = $document->getElementById('x');

        $this->assertSame('blue', $stage->winners[$element]['color'][0]);
        $this->assertSame([0 => 0, 1 => 1, 2 => 2], $stage->matchedRules[$element]);
    }

    public function testImportantAndInlineDeclarationsWin()
    {
        [$stage, $document] = $this->collect('<p id="x" style="color: red; margin-top: 2px">One</p>', '#x { color: blue; margin-top: 1px !important }');
        $element = $document->getElementById('x');

        $this->assertSame('red', $stage->winners[$element]['color'][0]);
        $this->assertSame('1px', $stage->winners[$element]['margin-top'][0]);
    }

    public function testShorthandsAreExpanded()
    {
        [$stage, $document] = $this->collect('<p id="x">One</p>', 'p { margin: 1px 2px }');
        $winners = $stage->winners[$document->getElementById('x')];

        $this->assertSame('1px', $winners['margin-top'][0]);
        $this->assertSame('2px', $winners['margin-left'][0]);
        $this->assertSame('margin', $winners['margin-left'][2]);
    }

    public function testElementsMatchingTheSameRulesGetTheSameWinners()
    {
        [$stage, $document] = $this->collect('<p id="x">One</p><p id="y">Two</p>', 'p { color: blue } p::before { content: "a" }');

        $this->assertSame($stage->winners[$document->getElementById('x')], $stage->winners[$document->getElementById('y')]);
        $this->assertSame('"a"', $stage->pseudoWinners['before'][$document->getElementById('y')]['content'][0]);
    }

    public function testStartingStylesAreCollectedApart()
    {
        [$stage, $document] = $this->collect('<p id="x">One</p><p id="y" class="a">Two</p>', 'p { opacity: 1 } @starting-style { .a { opacity: 0 } }');
        $element = $document->getElementById('y');

        $this->assertSame('1', $stage->winners[$element]['opacity'][0]);
        $this->assertSame('0', $stage->startingWinners[$element]['opacity'][0]);
        $this->assertFalse(isset($stage->startingElements[$document->getElementById('x')]));
    }

    public function testDeclarationsWithBaseUrlsAreReported()
    {
        $collector = $this->collector();
        $this->collect('<p>One</p>', 'p { color: blue }', $collector);
        $this->assertFalse($collector->hasResourceBases());

        $this->collect('<p>One</p>', 'p { background-image: url(a.png) }', $collector, 'https://example.com/style.css');
        $this->assertTrue($collector->hasResourceBases());

        $collector->release();
        $this->collect('<p>One</p>', 'p { color: blue }', $collector);
        $this->assertFalse($collector->hasResourceBases());
    }

    public function testDetachedStyleTargetsMustBelongToTheDocument()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><p>One</p>', \LIBXML_NOERROR);
        $parents = new \SplObjectStorage();
        $parents[\Dom\HTMLDocument::createEmpty()->createElement('p')] = $document->body;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Detached style targets and their parents must belong to the rendered document.');
        $this->collector()->collect($document, 800, 600, new ParsedStylesheet(), [], null, [], false, null, null, $parents);
    }

    private function collector(): CascadeCollector
    {
        $colors = new ColorResolver([], null, 'light');

        return new CascadeCollector(new QueryEvaluator([], new TypographyResolver(new FontStyle(), new MonospaceTextMeasurer(), null)), new ElementStateProjector('ltr'), $colors->isColor(...));
    }

    /**
     * @return array{PreparedCascade, \Dom\HTMLDocument}
     */
    private function collect(string $html, string $css, ?CascadeCollector $collector = null, ?string $baseUrl = null): array
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html>'.$html, \LIBXML_NOERROR);
        $rules = (new CssParser())->parse($css, [], null, $baseUrl);

        return [($collector ?? $this->collector())->collect($document, 800, 600, new ParsedStylesheet($rules), $rules, null, [], false), $document];
    }
}
