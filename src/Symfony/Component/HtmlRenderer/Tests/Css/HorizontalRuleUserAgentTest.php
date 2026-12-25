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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class HorizontalRuleUserAgentTest extends TestCase
{
    public function testTheDefaultRuleMatchesChromeGeometry()
    {
        $result = (new HtmlRenderer())->render('<!doctype html><hr>', new RenderingContext(160, 160));
        $hr = $result->getDocument()->querySelector('hr');
        $style = $result->getComputedStyle($hr);
        $this->assertSame('block', $style['display']);
        $this->assertSame('inset', $style['border-top-style'] ?? null);
        $this->assertSame('1px', $style['border-top-width'] ?? null);
        $bounds = $result->getBounds($hr)[0];
        $this->assertEquals([8, 8, 144, 2], [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        $this->assertContains('border', array_column($result->getDisplayList()->getOperations(), 'type'));
    }

    public function testAuthorStylesOverrideTheUserAgentGeometry()
    {
        $result = (new HtmlRenderer())->render('<!doctype html><style>body{margin:0}hr{border:0;width:20px;height:5px;margin:0;background:blue}</style><hr>', new RenderingContext(160, 160));
        $hr = $result->getDocument()->querySelector('hr');
        $bounds = $result->getBounds($hr)[0];
        $this->assertEquals([0, 0, 20, 5], [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        $this->assertNotContains('border', array_column($result->getDisplayList()->getOperations(), 'type'));
        $this->assertSame('blue', $result->getComputedStyle($hr)['background-color']);
    }
}
