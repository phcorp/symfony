<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Layout;

/** @internal */
final class MarginStrut
{
    public readonly float $positive;
    public readonly float $negative;
    /** The largest positive margin of those the HTML style sheet marks quirky, which a quirky container drops in quirks mode */
    public private(set) float $quirky = 0.0;

    public function __construct(float ...$margins)
    {
        $this->positive = max(0.0, 0.0, ...$margins);
        $this->negative = min(0.0, 0.0, ...$margins);
    }

    public static function from(float $margin): self
    {
        static $zero = new self();

        return 0.0 === $margin ? $zero : new self($margin);
    }

    /**
     * A quirky margin, like those the HTML style sheet gives paragraphs, headings and lists: a negative one is not.
     */
    public static function quirky(float $margin): self
    {
        if ($margin <= 0.0) {
            return self::from($margin);
        }
        $strut = new self();
        $strut->quirky = $margin;

        return $strut;
    }

    public function merge(self $other): self
    {
        if ($other->positive <= $this->positive && $other->negative >= $this->negative && $other->quirky <= $this->quirky) {
            return $this;
        }
        if ($this->positive <= $other->positive && $this->negative >= $other->negative && $this->quirky <= $other->quirky) {
            return $other;
        }
        $merged = new self($this->positive, $this->negative, $other->positive, $other->negative);
        $merged->quirky = max($this->quirky, $other->quirky);

        return $merged;
    }

    /**
     * The margins that a quirky container keeps at its start and at its end.
     */
    public function withoutQuirks(): self
    {
        return 0.0 === $this->quirky ? $this : new self($this->positive, $this->negative);
    }

    public function value(): float
    {
        return max($this->positive, $this->quirky) + $this->negative;
    }
}
