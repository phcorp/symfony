<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Render;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Html\EmbeddedDocuments;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;

final class ClipEdgesRenderingTest extends TestCase
{
    public function testOpenEdgesOverrideAxisWithoutEscapingParentClip()
    {
        $text = ['type' => 'text', 'x' => 0.0, 'y' => 0.0, 'width' => 24.0, 'height' => 16.0, 'text' => 'ABC', 'color' => '#ffffff'];
        $edge = ['type' => 'push-clip', 'x' => 8.0, 'y' => 0.0, 'width' => 8.0, 'height' => 16.0, 'clip-x' => false, 'clip-left' => false, 'clip-right' => true, 'clip-y' => false];
        $ops = [$edge, $text, ['type' => 'pop-clip']];
        $line = new DisplayListRenderer()->render(new DisplayList($ops), 3, 1)[0];
        $this->assertSame('AB ', AnsiUtils::stripAnsiCodes($line));
        $outer = ['type' => 'push-clip', 'x' => 8.0, 'y' => 0.0, 'width' => 8.0, 'height' => 16.0];
        $line = new DisplayListRenderer()->render(new DisplayList([$outer, ...$ops, ['type' => 'pop-clip']]), 3, 1)[0];
        $this->assertSame(' B ', AnsiUtils::stripAnsiCodes($line));
        $line = new DisplayListRenderer()->render(new DisplayList(EmbeddedDocuments::place(new DisplayList($ops), new Rect(8, 0, 24, 16))), 5, 1)[0];
        $this->assertSame(' AB  ', AnsiUtils::stripAnsiCodes($line));
    }
}
