<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Text;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Text\LineBreaks;

final class PortableGraphemeTest extends TestCase
{
    #[DataProvider('provideClusters')]
    public function testLogicalBoundariesPreserveSourceClusters(string $text, array $clusters)
    {
        $this->assertSame($clusters, LineBreaks::graphemes($text));
        $this->assertSame(\count($clusters), LineBreaks::graphemeCount($text));
        $this->assertSame($text, implode('', LineBreaks::graphemes($text)));
        $this->assertSame('' === $text ? [] : [$text], LineBreaks::atomicTokens($clusters, [0 => true, \count($clusters) => true]));
    }

    public static function provideClusters(): iterable
    {
        yield ['', []];
        yield ['ab', ['a', 'b']];
        yield ["a\u{0301}b", ["a\u{0301}", 'b']];
        yield ['👩‍👩‍👧‍👦x', ['👩‍👩‍👧‍👦', 'x']];
        yield ['🇫🇷x', ['🇫🇷', 'x']];
        yield ["אב\u{200F}", ['א', 'ב', "\u{200F}"]];
        yield ["a\u{00AD}b", ['a', "\u{00AD}", 'b']];
    }

    public function testSoftHyphensDoNotConsumeAtomicSourceBoundaries()
    {
        $this->assertSame(["a\u{00AD}b"], LineBreaks::atomicTokens(['a', "\u{00AD}", 'b'], [0 => true, 2 => true]));
    }

    public function testInvalidUtf8CannotBecomeAnEmptyClusterList()
    {
        $this->expectException(\InvalidArgumentException::class);
        LineBreaks::graphemes("\xFF");
    }

    public function testInvalidUtf8CannotBecomeAnAtomicBoundary()
    {
        $this->expectException(\InvalidArgumentException::class);
        LineBreaks::graphemeCount("\xFF");
    }
}
