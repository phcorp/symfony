<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Html;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingResult;

final class RetainedTextDocumentTest extends TestCase
{
    public function testWhitespaceCollapses()
    {
        $this->assertSame('a b c', self::text(self::render("<p>\n  a   b\n\tc  </p>")));
    }

    public function testPreservesWhitespaceInPre()
    {
        $this->assertSame("  a\n    b", self::text(self::render("<pre>\n  a\n    b\n</pre>")));
    }

    public function testMixedContentKeepsItsOrder()
    {
        $result = self::render('<div>text <b>x</b><p>para</p> tail </div>');
        $this->assertSame("text x\npara\ntail", self::text($result));
        $this->assertSame('div', $result->getDocument()->body->firstElementChild->localName);
        $this->assertSame('para', $result->getDocument()->querySelector('p')->textContent);
    }

    public function testListMarkersKeepTheirOriginalNumbers()
    {
        $result = self::render('<ul><li>a</li><li>b</li></ul><ol start="3"><li>c</li><li>d</li></ol><ol><li>e</li></ol>');
        $lines = explode("\n", self::text($result));
        // Like Chrome, the discs are shapes, not text
        $this->assertSame(['a', 'b'], \array_slice($lines, 0, 2));
        $this->assertSame(['3. c', '4. d'], \array_slice($lines, 2, 2));
        $this->assertSame('1. e', $lines[4]);
    }

    private static function render(string $html): RenderingResult
    {
        return new HtmlRenderer()->render($html, new RenderingContext(640, 384, null, null, null, new FontStyle('monospace', 16, 16)));
    }

    private static function text(RenderingResult $result): string
    {
        $lines = [];
        foreach ($result->getDisplayList()->getOperations() as $operation) {
            if ('text' === $operation['type']) {
                $lines[(string) $operation['y']][] = $operation;
            }
        }
        ksort($lines, \SORT_NUMERIC);
        foreach ($lines as &$line) {
            usort($line, static fn (array $a, array $b): int => $a['x'] <=> $b['x']);
            $line = implode('', array_column($line, 'text'));
        }

        return implode("\n", $lines);
    }
}
