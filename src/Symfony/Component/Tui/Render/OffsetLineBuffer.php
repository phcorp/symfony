<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Render;

use Symfony\Component\Tui\Exception\OutOfBoundsException;

/**
 * Lines whose first ones are only counted, as they are already in the scrollback.
 *
 * @experimental
 *
 * @internal
 */
final class OffsetLineBuffer implements LineBufferInterface
{
    /**
     * @param list<string> $lines
     */
    public function __construct(
        private readonly int $offset,
        private readonly array $lines = [],
    ) {
    }

    public function count(): int
    {
        return $this->offset + \count($this->lines);
    }

    public function getLine(int $index): string
    {
        return $this->lines[$index - $this->offset] ?? throw new OutOfBoundsException(\sprintf('Line %d is not kept.', $index));
    }

    public function slice(int $offset, int $length): array
    {
        $lines = [];
        for ($i = $offset, $end = min(\count($this), $offset + $length); $i < $end; ++$i) {
            $lines[] = $this->getLine($i);
        }

        return $lines;
    }

    public function toArray(): array
    {
        return $this->slice(0, \count($this));
    }

    public function getMaxVisibleWidth(): int
    {
        return 0;
    }

    public function getIterator(): \Traversable
    {
        yield from $this->toArray();
    }
}
