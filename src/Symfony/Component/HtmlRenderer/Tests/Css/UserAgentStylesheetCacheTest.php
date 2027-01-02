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
use Symfony\Component\HtmlRenderer\Css\CssRule;
use Symfony\Component\HtmlRenderer\Css\Selector;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

final class UserAgentStylesheetCacheTest extends TestCase
{
    public function testDocumentsShareTheRulesOfAUserAgentStylesheet()
    {
        [$first, $second] = self::selectors('p.cache-shared { color: red }', 'p.cache-shared');

        $this->assertSame($first, $second);
    }

    public function testAUserAgentStylesheetWithImportsIsParsedForEachDocument()
    {
        [$first, $second] = self::selectors('@import "missing.css"; p.cache-imported { color: red }', 'p.cache-imported');

        $this->assertNotSame($first, $second);
        $this->assertSame($first->source, $second->source);
    }

    public function testAStyleSheetInUseStaysWhileOthersComeAndGo()
    {
        $first = self::selector('p.cache-recent { color: red }', 'p.cache-recent');
        for ($other = 0; $other < 8; ++$other) {
            self::selector('p.cache-other-'.$other.' { color: red }', 'p.cache-other-'.$other);
            self::selector('p.cache-recent { color: red }', 'p.cache-recent');
        }

        $this->assertSame($first, self::selector('p.cache-recent { color: red }', 'p.cache-recent'));
    }

    /** @return list<Selector> */
    private static function selectors(string $stylesheet, string $source): array
    {
        return [self::selector($stylesheet, $source), self::selector($stylesheet, $source)];
    }

    private static function selector(string $stylesheet, string $source): Selector
    {
        $resolver = new StyleResolver(new ResourceLoader(), new FontStyle(), new MonospaceTextMeasurer(), [], $stylesheet);
        $resolver->resolve(\Dom\HTMLDocument::createFromString('<!doctype html><p>x</p>'), 400, 200);
        $rules = array_filter((new \ReflectionProperty(StyleResolver::class, 'sourceStylesheet'))->getValue($resolver)->rules, static fn (CssRule $rule): bool => $source === $rule->selector->source);
        self::assertCount(1, $rules);

        return array_values($rules)[0]->selector;
    }
}
