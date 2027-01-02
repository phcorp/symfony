<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Css;

/**
 * @internal
 */
final class RecordSharing
{
    private ?array $records = [];
    /** @var array<int, bool> Whether each record kept can be shared, found when another record first equals it */
    private array $shareable = [];
    private int $misses = 0;

    public function share(array $record, array $pseudos): ?array
    {
        if (null === $this->records) {
            return null;
        }
        $record = [$record, $pseudos];
        foreach ($this->records as $index => $candidate) {
            // Most records equal none before them, so only those that do are walked
            if ($candidate === $record && ($this->shareable[$index] ??= self::isShareable($candidate))) {
                return $candidate;
            }
        }
        // Counting in C turns away records too big to share before keeping them
        if (\count($record, \COUNT_RECURSIVE) <= 1024) {
            $this->records[] = $record;
        }
        if (++$this->misses >= 16) {
            $this->records = null;
        }

        return null;
    }

    private static function isShareable(array $record): bool
    {
        $cells = 1024;
        $bytes = 32768;

        return self::shareableRecord($record, $cells, $bytes);
    }

    private static function shareableRecord(array $values, int &$cells, int &$bytes, int $depth = 0): bool
    {
        if ($depth > 8 || \count($values) > $cells) {
            return false;
        }
        foreach ($values as $key => $value) {
            if (--$cells < 0 || null !== \ReflectionReference::fromArrayElement($values, $key)) {
                return false;
            }
            if (\is_string($key) && (\strlen($key) > 256 || ($bytes -= \strlen($key)) < 0)) {
                return false;
            }
            if (\is_array($value)) {
                if (!self::shareableRecord($value, $cells, $bytes, $depth + 1)) {
                    return false;
                }
            } elseif (\is_string($value)) {
                if (\strlen($value) > 4096 || ($bytes -= \strlen($value)) < 0) {
                    return false;
                }
            } elseif (!\is_int($value) && !\is_bool($value) && null !== $value) {
                return false;
            }
        }

        return true;
    }
}
