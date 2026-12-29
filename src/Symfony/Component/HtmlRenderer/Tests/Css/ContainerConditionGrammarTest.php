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
use Symfony\Component\HtmlRenderer\Css\MediaQuery;
use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;

final class ContainerConditionGrammarTest extends TestCase
{
    public function testSizeConditionsRetainTheirSourceAndResolveAgainstExplicitMetrics()
    {
        $source = 'card ((width >= 4) and (height < 3)) or (width > 20)';
        $query = ContainerQuery::parse($source);
        $this->assertSame('card', $query->name);
        $this->assertSame('((width >= 4) and (height < 3)) or (width > 20)', $query->condition->source);
        $this->assertTrue($query->condition->evaluate(static fn (string $name, string $operator, ?string $value): bool => MediaQuery::compare('width' === $name ? 5 : 2, $operator, (float) $value)));
        $this->assertFalse($query->condition->evaluate(static fn (string $name, string $operator, ?string $value): bool => MediaQuery::compare(4, $operator, (float) $value)));
        $this->assertInstanceOf(MediaQuery::class, MediaQuery::parse('(width > 2)'));
    }

    public function testParse()
    {
        $this->assertNull(ContainerQuery::parse('(min-width: 30ch)')->name);
        $this->assertSame('card', ContainerQuery::parse('card (width > 30)')->name);
        $this->assertNull(ContainerQuery::parse('not (width > 30)')->name);
    }

    public function testAConditionIsRequired()
    {
        $this->expectException(InvalidArgumentException::class);
        ContainerQuery::parse('card');
    }

    public function testScrollStateQueries()
    {
        $query = ContainerQuery::parse('header scroll-state(stuck: top)');
        $this->assertSame('header', $query->name);
        $this->assertTrue($query->matchesScrollState(['stuck' => ['top']]));
        $this->assertFalse($query->matchesScrollState(['stuck' => ['bottom']]));
        $this->assertFalse($query->matchesScrollState([]));
        $this->assertTrue(ContainerQuery::parse('scroll-state(stuck: none)')->matchesScrollState([]));
        $this->assertTrue(ContainerQuery::parse('scroll-state(scrollable: y)')->matchesScrollState(['scrollable' => ['bottom']]), 'y is top or bottom.');
        $this->assertTrue(ContainerQuery::parse('scroll-state((snapped: block))')->matchesScrollState(['snapped' => ['y']]));
        $this->assertFalse(ContainerQuery::parse('scroll-state(snapped: both)')->matchesScrollState(['snapped' => ['y']]));
        $this->assertTrue(ContainerQuery::parse('not scroll-state(scrolled: block-end)')->matchesScrollState(['scrolled' => ['top']]));
        $this->assertTrue(ContainerQuery::parse('scroll-state(stuck: top) or scroll-state(scrollable: top)')->matchesScrollState(['scrollable' => ['top']]));
        $this->assertFalse(ContainerQuery::parse('scroll-state(stuck: top) and scroll-state(scrollable: top)')->matchesScrollState(['scrollable' => ['top']]));
    }

    public function testInvalidScrollStateQuery()
    {
        $this->expectException(InvalidArgumentException::class);
        ContainerQuery::parse('scroll-state(stuck: sideways)');
    }
}
