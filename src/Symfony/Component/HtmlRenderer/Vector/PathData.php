<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Vector;

/**
 * The commands, numbers and flags of SVG path data, read in order.
 *
 * @internal
 */
final class PathData
{
    private array $tokens;
    private int $index = 0;
    private int $count;

    public function __construct(string $data, private readonly float $maxLength)
    {
        preg_match_all('/([MmLlHhVvCcSsQqTtAaZz])|([+-]?(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?)/', $data, $tokens, \PREG_SET_ORDER);
        $this->tokens = $tokens;
        $this->count = \count($tokens);
    }

    public function valid(): bool
    {
        return $this->index < $this->count;
    }

    public function atStart(): bool
    {
        return 0 === $this->index;
    }

    /**
     * Reads a command letter, or returns null when a number comes next.
     *
     * @phpstan-impure
     */
    public function command(): ?string
    {
        if ('' !== ($this->tokens[$this->index][1] ?? '')) {
            return $this->tokens[$this->index++][1];
        }

        return null;
    }

    /** @phpstan-impure */
    public function number(): ?float
    {
        if ($this->index < $this->count && '' === ($this->tokens[$this->index][1] ?? '') && isset($this->tokens[$this->index][2])) {
            return max(-$this->maxLength, min($this->maxLength, (float) $this->tokens[$this->index++][2]));
        }

        return null;
    }

    /** @phpstan-impure */
    public function flag(): ?bool
    {
        // Flags may be written without a separator, like a 0 0 1 1 1 as "a0 011 1"
        if ($this->index >= $this->count || '' !== ($this->tokens[$this->index][1] ?? '') || !isset($this->tokens[$this->index][2])) {
            return null;
        }
        $token = &$this->tokens[$this->index][2];
        if ('0' === $token[0] || '1' === $token[0]) {
            $value = '1' === $token[0];
            $token = substr($token, 1);
            if ('' === $token) {
                ++$this->index;
            }

            return $value;
        }

        return null;
    }
}
