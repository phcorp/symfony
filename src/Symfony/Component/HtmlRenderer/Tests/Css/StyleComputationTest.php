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
use Symfony\Component\HtmlRenderer\Css\ParsedStylesheet;
use Symfony\Component\HtmlRenderer\Css\PreparedCascade;
use Symfony\Component\HtmlRenderer\Css\StyleComputation;

final class StyleComputationTest extends TestCase
{
    public function testEachComputationStartsWithoutState()
    {
        $stage = new PreparedCascade(\Dom\HTMLDocument::createEmpty(), 80, 24, new ParsedStylesheet([], [], [], [], [], []), [], new \WeakMap(), new \WeakMap(), null, new \WeakMap(), new \WeakMap(), [], new \SplObjectStorage(), new \SplObjectStorage(), null, null);
        $first = new StyleComputation($stage, null, 0, null, false);
        $second = new StyleComputation($stage, null, 0, null, false);

        $this->assertSame($stage, $first->stage);
        $this->assertCount(0, $first->result);
        $this->assertNotSame($first->result, $second->result);
        $this->assertNotSame($first->lineHeightMultipliers, $first->renderedElements);
        $this->assertNotSame($first->renderedElements, $first->siblingPositions);
        $this->assertNull($first->inheritedLengths);
        $this->assertNull($first->lastNormalQuery);
        $this->assertNull($first->lastPrincipalNormalization);
        $this->assertNull($first->lastInactiveTarget);
    }
}
