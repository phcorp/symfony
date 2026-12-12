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
    private int $misses = 0;

    public function share(array $record, array $pseudos): ?array
    {
        if (null === $this->records) {
            return null;
        }
        $record = [$record, $pseudos];
        $shared = null;
        foreach ($this->records as $candidate) {
            if ($candidate === $record) {
                $shared = $candidate;
                break;
            }
        }
        if (null === $shared) {
            $cells = 1024;
            $bytes = 32768;
            // Counting in C turns away records too big to share before walking them for references
            if (\count($record, \COUNT_RECURSIVE) <= $cells && self::shareableRecord($record, $cells, $bytes)) {
                if (\count($this->records) < 16) {
                    $this->records[] = $record;
                    ++$this->misses;
                }
            } else {
                ++$this->misses;
            }
        }
        if ($this->misses >= 16) {
            $this->records = null;
        }

        return $shared;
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
