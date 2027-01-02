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
use Symfony\Component\HtmlRenderer\Css\ContainerQuery;
use Symfony\Component\HtmlRenderer\Css\CssParser;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\ContainerMap;
use Symfony\Component\HtmlRenderer\RenderingContext;

class ContainerQueryTest extends TestCase
{
    public function testQueryLengthsSeparateViewportContainerAndRootFontMetrics()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><style>@container(width > 10vw){p{color:red}}@container(width > 6em){p{padding:2px}}@container(width > 4rem){p{margin:3px}}@container(width > 11ch){p{top:1px}}@container(width > 20vw){p{left:1px}}</style><main><p>Text</p></main>');
        $map = new ContainerMap();
        $map[$document->documentElement] = ['style' => ['font-size' => '30px', 'line-height' => '36px'], 'width' => 800.0, 'height' => 600.0];
        $map[$document->querySelector('main')] = ['style' => ['container-type' => 'inline-size', 'font-size' => '20px', 'line-height' => '24px'], 'width' => 100.0, 'height' => 20.0];
        $resolver = new \Symfony\Component\HtmlRenderer\Css\StyleResolver(new \Symfony\Component\HtmlRenderer\Resource\ResourceLoader(), new \Symfony\Component\HtmlRenderer\Font\FontStyle(), new \Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer(), [], '');
        $values = $resolver->resolve($document, 800, 600, [], null, 0, $map)[$document->querySelector('p')];
        $this->assertSame('red', $values['color']);
        $this->assertArrayNotHasKey('padding-top', $values);
        $this->assertArrayNotHasKey('margin-left', $values);
        $this->assertArrayNotHasKey('top', $values);
        $this->assertArrayNotHasKey('left', $values);
    }

    public function testResolverUsesExplicitNearestEligibleContentMetrics()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><style>@container card (width > 300px){p{color:red}}@container (height > 100px){p{padding:2px}}@container style(--theme:dark){p{margin:3px}}</style><main><section><p>Text</p></section></main>');
        $outer = $document->querySelector('main');
        $inner = $document->querySelector('section');
        $paragraph = $document->querySelector('p');
        $map = new ContainerMap();
        $map[$outer] = ['style' => ['container-type' => 'size', 'container-name' => 'card'], 'width' => 500.0, 'height' => 200.0];
        $map[$inner] = ['style' => ['container-type' => 'inline-size', '--theme' => 'dark'], 'width' => 100.0, 'height' => 20.0];
        $resolver = new \Symfony\Component\HtmlRenderer\Css\StyleResolver();
        $this->assertSame('#000000', $resolver->resolve($document, 800, 600)[$paragraph]['color']);
        $this->assertTrue($resolver->hasContainerQueries());
        $values = $resolver->resolve($document, 800, 600, [], null, 0, $map)[$paragraph];
        $this->assertSame('red', $values['color']);
        $this->assertSame('2px', $values['padding-top']);
        $this->assertSame('3px', $values['margin-left']);
        $map[$outer] = ['style' => ['container-type' => 'size', 'container-name' => 'card'], 'width' => \INF, 'height' => 200.0];
        $this->assertSame('#000000', $resolver->resolve($document, 800, 600, [], null, 0, $map)[$paragraph]['color']);
    }

    public function testContainerUnitsInUrlsAndStringsStayAsWritten()
    {
        $html = '<!DOCTYPE html><style>main{container-type:inline-size;width:200px}</style><main><p id="a" style="width:10cqw;background-image:url(/i/10cqw.png), url(&quot;/i/2cqh.png&quot;), linear-gradient(red 10cqw, blue);cursor:url(\'/c/5cqi.cur\'), auto"></p></main>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(400, 300));
        $style = $session->render()->getComputedStyle($session->getDocument()->getElementById('a'));

        $this->assertSame('20px', $style['width']);
        $this->assertSame('url(/i/10cqw.png), url("/i/2cqh.png"), linear-gradient(red 20px, blue)', $style['background-image']);
        $this->assertSame("url('/c/5cqi.cur'), auto", $style['cursor']);
    }

    public function testContainerUnitsFollowAContainerResizedWithoutAStyleChangeOfTheirOwn()
    {
        $html = '<!DOCTYPE html><style>body{margin:0}main{container-type:inline-size;width:50%}p{margin:0;width:10cqw;height:1px}</style><div id="outer" style="width:400px"><main id="main"><p id="a"></p><p id="b"></p><p id="c"></p></main></div>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(400, 300));
        $widths = static function () use ($session): array {
            $result = $session->render();

            return \array_map(static fn (string $id): float => $result->getFirstBounds($session->getDocument()->getElementById($id))->width, ['a', 'b', 'c']);
        };
        $this->assertSame([20.0, 20.0, 20.0], $widths());
        // The container is resized, its style and theirs stay the same
        $session->getDocument()->getElementById('outer')->setAttribute('style', 'width:600px');
        $this->assertSame([30.0, 30.0, 30.0], $widths());
        $session->getDocument()->getElementById('main')->setAttribute('style', 'container-type:normal');
        // Without a container, the small viewport
        $this->assertSame([40.0, 40.0, 40.0], $widths());
    }

    public function testScrollQueryUsesNamedScrollContainerState()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><style>@container port scroll-state(scrollable:bottom){p{color:red}}</style><main><p>Text</p></main>');
        $map = new ContainerMap();
        $map[$document->querySelector('main')] = ['style' => ['container' => 'port / scroll-state'], 'width' => 100.0, 'height' => 20.0, 'scroll' => ['scrollable' => ['bottom']]];
        $values = new \Symfony\Component\HtmlRenderer\Css\StyleResolver()->resolve($document, 800, 600, [], null, 0, $map)[$document->querySelector('p')];
        $this->assertSame('red', $values['color']);
    }

    public function testSizeStyleAndScrollGrammarRemainIndependentOfDevices()
    {
        $query = ContainerQuery::parse('sidebar (width >= 300px) and style(--theme: dark)');
        $this->assertSame('sidebar', $query->name);
        $this->assertTrue($query->matchesStyle(['--theme' => 'dark']));
        $this->assertFalse($query->matchesStyle(['--theme' => 'light']));
        $this->assertTrue($query->condition->evaluate(static fn (string $feature, string $operator, ?string $value): bool => 'width' === $feature && '>=' === $operator && '300px' === $value));
        $scroll = ContainerQuery::parse('scroll-state(scrollable: bottom)');
        $this->assertTrue($scroll->matchesScrollState(['scrollable' => ['bottom']]));
        $this->assertFalse($scroll->matchesScrollState(['scrollable' => []]));
    }

    public function testParserRetainsQueriesWithoutApplyingUnknownMetrics()
    {
        $rules = new CssParser()->parse('@container (width > 300px){p{color:red}}');
        $this->assertCount(1, $rules);
        $this->assertInstanceOf(ContainerQuery::class, $rules[0]->containers[0]);
    }
}
