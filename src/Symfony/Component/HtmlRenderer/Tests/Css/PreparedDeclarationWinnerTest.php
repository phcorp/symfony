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
use Symfony\Component\HtmlRenderer\Css\ParsedStylesheet;
use Symfony\Component\HtmlRenderer\Css\Selector;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

class PreparedDeclarationWinnerTest extends TestCase
{
    #[DataProvider('borderOrders')]
    public function testLosingExplicitBorderCandidatesAreRetainedForEveryOwner(string $rules)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>'.$rules.'</style><div class="outer"><p id="one" class="candidate">A</p><p id="two" class="candidate">B</p></div>');
        $resolver = new StyleResolver();
        $resolver->resolve($document, 320, 240);
        foreach (['one', 'two'] as $id) {
            $record = $resolver->getCascadeRecord($document->getElementById($id));
            $color = $record['declarations']['border-left-color'];
            $this->assertTrue($color['implicit']);
            $this->assertSame('red', $color['explicit-candidate'][0]);
            $this->assertSame('border', $color['source']);
            $this->assertSame('1px solid', $color['source-value']);
        }
    }

    public static function borderOrders(): iterable
    {
        yield 'explicit first' => ['.candidate{border-color:red}.outer .candidate{border:1px solid}'];
        yield 'explicit last' => ['.outer .candidate{border:1px solid}.candidate{border-color:red}'];
    }

    public function testAuthorRevertRetainsTheLosingUserAgentValueAndAuthorPseudoWins()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>p{color:revert;padding-left:revert}p::before{content:"author";color:red}</style><p id="one">A</p><p id="two">B</p>');
        $resolver = new StyleResolver(new ResourceLoader(), new FontStyle(), new MonospaceTextMeasurer(), [], 'p{color:blue;padding-left:3px}p::before{content:"UA";color:green}');
        $styles = $resolver->resolve($document, 320, 240);
        foreach (['one', 'two'] as $id) {
            $element = $document->getElementById($id);
            $this->assertSame('blue', $styles[$element]['color']);
            $this->assertSame('3px', $styles[$element]['padding-left']);
            $this->assertSame('"author"', $resolver->getPseudoStyle($element, 'before')['content']);
            $this->assertSame('red', $resolver->getPseudoStyle($element, 'before')['color']);
        }
    }

    public function testEachDeclarationKeepsItsStylesheetBaseForAllMatchedOwners()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p id="one" class="a">A</p><p id="two" class="a">B</p><p id="three" class="b">C</p>');
        $rules = [
            new CssRule(Selector::parse('.a'), [new Declaration('background-image', 'url(icon.svg)', false, 'https://a.example/one/style.css')]),
            new CssRule(Selector::parse('.b'), [new Declaration('background-image', 'url(icon.svg)', false, 'https://b.example/two/style.css')]),
        ];
        $resolver = new StyleResolver(new ResourceLoader(), new FontStyle(), new MonospaceTextMeasurer(), [], '');
        $styles = $resolver->resolve($document, 320, 240, [], null, 0, null, new ParsedStylesheet($rules));
        foreach (['one', 'two'] as $id) {
            $this->assertStringContainsString('https://a.example/one/icon.svg', $styles[$document->getElementById($id)]['background-image']);
        }
        $this->assertStringContainsString('https://b.example/two/icon.svg', $styles[$document->getElementById('three')]['background-image']);
    }

    #[DataProvider('reentrantResolvers')]
    public function testColorLookupCanReenterResolutionWithoutOverwritingThePreparedWinner(bool $same)
    {
        $resolver = null;
        $busy = false;
        $nestedCalls = 0;
        $nested = \Dom\HTMLDocument::createFromString('<!doctype html><style>em{color:blue;border:2px solid red}</style><em>Nested</em>');
        $lookup = static function (string $name, ?string $scheme) use (&$resolver, &$busy, &$nestedCalls, $nested, $same): ?array {
            if ('hosttone' !== $name) {
                return null;
            }
            if (!$busy && 0 === $nestedCalls) {
                $busy = true;
                ++$nestedCalls;
                $target = $same ? $resolver : new StyleResolver();
                $styles = $target->resolve($nested, 64, 64);
                self::assertSame('blue', $styles[$nested->querySelector('em')]['color']);
                $busy = false;
            }

            return [[17, 34, 51], 1.0];
        };
        $resolver = new StyleResolver(new ResourceLoader(), new FontStyle(), new MonospaceTextMeasurer(), [], '', [], $lookup);
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>.x{border:1px solid hosttone;color:hosttone}</style><p class="x">A</p><p class="x">B</p>');
        $styles = $resolver->resolve($document, 320, 240);
        foreach ($document->querySelectorAll('p') as $element) {
            $this->assertSame('hosttone', $styles[$element]['color']);
            $this->assertSame('hosttone', $resolver->getCascadeRecord($element)['declarations']['color']['value']);
        }
        $this->assertSame(1, $nestedCalls);
    }

    public static function reentrantResolvers(): iterable
    {
        yield 'independent resolver' => [false];
        yield 'same resolver' => [true];
    }
}
