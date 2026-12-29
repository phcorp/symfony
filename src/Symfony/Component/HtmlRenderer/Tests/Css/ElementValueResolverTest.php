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
use Symfony\Component\HtmlRenderer\Css\CssParser;
use Symfony\Component\HtmlRenderer\Css\ElementValueResolver;
use Symfony\Component\HtmlRenderer\Css\QueryEvaluator;
use Symfony\Component\HtmlRenderer\Css\TypographyResolver;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;

final class ElementValueResolverTest extends TestCase
{
    public function testCustomPropertiesAndEnvironmentValuesAreSubstituted()
    {
        $resolver = $this->resolver(['environment' => ['safe-area-inset-top' => '3px']]);

        $this->assertSame('3px', $resolver->resolveValue('env(safe-area-inset-top)', [], 800, 600));
        $this->assertSame('blue', $resolver->resolveValue('if(media(width >= 500px): blue; else: red)', [], 800, 600));
        $this->assertSame('red', $resolver->resolveValue('if(media(width >= 500px): blue; else: red)', [], 400, 600));
        $this->assertSame('1px', $resolver->resolveValue('1px', [], 800, 600));
    }

    public function testAValueResolverReplacesTheSubstitution()
    {
        $resolver = new ElementValueResolver($this->queries(), [], static fn (): bool => true, false, static fn (string $value, array $scope): string => 'resolved '.$value.' '.\count($scope));

        $this->assertSame('resolved env(a) 1', $resolver->resolveValue('env(a)', ['--a' => '1px'], 800, 600));
        $this->assertSame('var(--a)', $resolver->resolveValue('var(--a)', ['--a' => '1px'], 800, 600));
    }

    public function testCustomFunctionsComeFromTheActiveStylesheet()
    {
        $resolver = $this->resolver();
        $this->assertSame('--double(2px)', $resolver->resolveValue('--double(2px)', [], 800, 600));

        $parser = new CssParser();
        $parser->parse('@function --double(--value) { result: calc(var(--value) * 2) }');
        $resolver->setFunctions($parser->takeFunctions());
        $this->assertSame('calc(2px * 2)', $resolver->resolveValue('--double(2px)', [], 800, 600));
    }

    public function testSiblingAndAttributeReadsAreCounted()
    {
        $document = \Dom\HTMLDocument::createFromString('<ul><li>A</li><li id="b" data-gap="4px">B</li><li>C</li></ul>', \LIBXML_NOERROR);
        $element = $document->getElementById('b');
        $resolver = $this->resolver();
        $positions = new \SplObjectStorage();

        $values = $resolver->resolveElementValues(['order' => 'sibling-index()', 'width' => 'calc(sibling-count() * 1px)', 'gap' => 'attr(data-gap type(<length>))', 'content' => 'sibling-index()'], 800, 600, $element, $element->parentElement, ['data-gap' => '4px'], $positions);

        $this->assertSame(['order' => '2', 'width' => 'calc(3 * 1px)', 'gap' => '4px', 'content' => 'sibling-index()'], $values);
        $this->assertSame(2, $resolver->getSiblingReads());
        $this->assertSame(1, $resolver->getAttributeReads());
        $this->assertSame([1, 3], $positions[$element->parentElement->firstElementChild]);
    }

    public function testInvalidRegisteredValuesFallBack()
    {
        $resolver = $this->resolver();
        $registered = ['--size' => [true, '1px', '<length>'], '--local' => [false, null, '<length>']];

        [$values, $resolved, $invalid] = $resolver->resolveRegisteredValues(['--size' => 'red', '--local' => 'blue', 'width' => 'var(--size)'], $registered, ['--size' => '5px']);

        $this->assertSame(['--size' => '5px', 'width' => 'var(--size)'], $values);
        $this->assertSame('5px', $resolved['width']);
        $this->assertSame(['--size' => true, '--local' => true], $invalid);
    }

    private function resolver(array $mediaFeatures = []): ElementValueResolver
    {
        return new ElementValueResolver($this->queries($mediaFeatures), $mediaFeatures, static fn (string $value): bool => 'red' === $value || 'blue' === $value, false, null);
    }

    private function queries(array $mediaFeatures = []): QueryEvaluator
    {
        return new QueryEvaluator($mediaFeatures, new TypographyResolver(new FontStyle(), new MonospaceTextMeasurer(), null));
    }
}
