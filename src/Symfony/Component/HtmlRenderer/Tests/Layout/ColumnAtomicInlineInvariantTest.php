<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Layout;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingResult;

/**
 * Random multi-column boxes holding atomic inlines: each one is in exactly one column, the column of its line. And floats:
 * no line runs under one, and the lines of one that the columns break are in its piece in their column.
 */
final class ColumnAtomicInlineInvariantTest extends TestCase
{
    private const WIDTH = 240.0;

    public static function seeds(): iterable
    {
        for ($seed = 1; $seed <= 200; ++$seed) {
            yield 'seed '.$seed => [$seed];
        }
    }

    /**
     * Each page is rendered once and checked against every invariant.
     */
    #[DataProvider('seeds')]
    public function testColumnsKeepTheirInvariants(int $seed)
    {
        $page = self::page($seed);
        $result = (new HtmlRenderer())->render($page[0], new RenderingContext(400, 2000));
        $this->assertEachAtomicInlineIsInTheColumnOfItsLine($seed, $page, $result);
        $this->assertEachTextAndAtomicInlineIsInItsColumnAndInThePieceOfItsBlockThere($seed, $page, $result);
        $this->assertEachFloatIsInOneColumnThatHoldsIt($seed, $page, $result);
        $this->assertNoLineRunsUnderAFloat($seed, $result);
        $this->assertEachLineOfABrokenFloatIsInItsPieceInItsColumn($seed, $page, $result);
    }

    private function assertEachAtomicInlineIsInTheColumnOfItsLine(int $seed, array $page, RenderingResult $result): void
    {
        [, $count, $gap, $items] = $page;
        $document = $result->getDocument();
        $origin = $result->getBounds($document->getElementById('m'))[0]->x;
        $pitch = (self::WIDTH - $gap * ($count - 1)) / $count + $gap;
        $column = static fn (float $x): int => (int) floor(($x - $origin + .01) / $pitch);
        foreach ($items as [$id, $onLine]) {
            $boxes = $result->getBounds($document->getElementById($id));
            $this->assertCount(1, $boxes, \sprintf('seed %d: %s is in %d columns', $seed, $id, \count($boxes)));
            if ($onLine) {
                $marker = $result->getBounds($document->getElementById('k'.$id));
                $this->assertCount(1, $marker, \sprintf('seed %d: the line of %s is cut', $seed, $id));
                $this->assertSame($column($marker[0]->x), $column($boxes[0]->x), \sprintf('seed %d: %s is not in the column of its line', $seed, $id));
            }
        }
    }

    private function assertEachTextAndAtomicInlineIsInItsColumnAndInThePieceOfItsBlockThere(int $seed, array $page, RenderingResult $result): void
    {
        [, $count, $gap, $items] = $page;
        $document = $result->getDocument();
        $multicol = $result->getBounds($document->getElementById('m'))[0];
        $width = (self::WIDTH - $gap * ($count - 1)) / $count;
        $pitch = $width + $gap;
        foreach ($items as [$id, $onLine, $block]) {
            if (!$onLine) {
                continue;
            }
            foreach (['k'.$id, $id] as $part) {
                $box = $result->getBounds($document->getElementById($part))[0];
                $left = $multicol->x + floor(($box->x - $multicol->x + .01) / $pitch) * $pitch;
                $this->assertTrue($box->x >= $left - .01 && $box->x + $box->width <= $left + $width + .01, \sprintf('seed %d: %s is out of its column', $seed, $part));
                if (null === $block || 'k'.$id !== $part) {
                    continue;
                }
                // the text of a line is in the piece of its block in its column, unless that line overflows the column
                $middle = $box->y + $box->height / 2;
                $pieces = array_filter($result->getBounds($document->getElementById($block)), static fn ($piece): bool => $piece->x <= $box->x + .01 && $box->x < $piece->x + $piece->width);
                $this->assertCount(1, $pieces, \sprintf('seed %d: the block of %s has no piece in its column', $seed, $part));
                $piece = array_values($pieces)[0];
                $this->assertTrue($middle >= $piece->y - .01 && ($middle <= $piece->y + $piece->height + .01 || $middle > $multicol->y + $multicol->height), \sprintf('seed %d: %s is out of the piece of %s in its column', $seed, $part, $block));
            }
        }
    }

    /**
     * Like Chrome, a float is whole in one column, which no break cuts: its margin box ends above the bottom of the columns,
     * unless it starts at the top of its column or is taller than the columns.
     */
    private function assertEachFloatIsInOneColumnThatHoldsIt(int $seed, array $page, RenderingResult $result): void
    {
        [, $count, $gap, $items] = $page;
        $document = $result->getDocument();
        $multicol = $result->getBounds($document->getElementById('m'))[0];
        $width = (self::WIDTH - $gap * ($count - 1)) / $count;
        $pitch = $width + $gap;
        $this->assertNotEmpty($items);
        foreach ($items as [$id, , , $shift]) {
            if (null === $shift) {
                continue;
            }
            $boxes = $result->getBounds($document->getElementById($id));
            $this->assertCount(1, $boxes, \sprintf('seed %d: %s is in %d columns', $seed, $id, \count($boxes)));
            $box = $boxes[0];
            $left = $multicol->x + floor(($box->x - $multicol->x + .01) / $pitch) * $pitch;
            $this->assertTrue($box->x >= $left - .01 && $box->x + $box->width <= $left + $width + .01, \sprintf('seed %d: %s is out of its column', $seed, $id));
            // where its margin box is in its column, which the relative offset of its block does not move
            preg_match_all('/margin-(top|bottom):(-?\d+)px/', $document->getElementById($id)->getAttribute('style'), $margins, \PREG_SET_ORDER);
            $margins = array_column($margins, 2, 1) + ['top' => 0, 'bottom' => 0];
            $top = $box->y - $margins['top'] - $shift - $multicol->y;
            $bottom = max($top, $box->y + $box->height + $margins['bottom'] - $shift - $multicol->y);
            $this->assertTrue($bottom <= $multicol->height + .01 || $top <= .01 || $box->height > $multicol->height, \sprintf('seed %d: %s runs past the bottom of its column', $seed, $id));
        }
    }

    /**
     * Like Chrome, the lines beside a float leave its margin box alone in each column, where the columns break it apart from
     * the flow, and where a float that no break cuts overflows its column, which leaves the next one to the lines.
     */
    private function assertNoLineRunsUnderAFloat(int $seed, RenderingResult $result): void
    {
        $document = $result->getDocument();
        $floats = $lines = [];
        $walk = static function (\Dom\Node $node, bool $moved) use (&$walk, &$floats, &$lines, $result): void {
            foreach ($node->childNodes as $child) {
                if ($child instanceof \Dom\Text && '' !== trim($child->textContent) && !$moved) {
                    array_push($lines, ...$result->getBounds($child));
                } elseif ($child instanceof \Dom\Element) {
                    $style = $child->getAttribute('style') ?? '';
                    // a relative offset moves lines and floats apart from the exclusions
                    $relative = $moved || str_contains($style, 'position:');
                    if (str_contains($style, 'float:') && !$relative) {
                        preg_match_all('/margin-(top|bottom):(-?\d+)px/', $style, $margins, \PREG_SET_ORDER);
                        $margins = array_column($margins, 2, 1) + ['top' => 0, 'bottom' => 0];
                        foreach ($result->getBounds($child) as $piece) {
                            $floats[] = [$child->getAttribute('id'), $piece->x, $piece->y - min(0, (int) $margins['top']), $piece->x + $piece->width, $piece->y + $piece->height + min(0, (int) $margins['bottom'])];
                        }
                    } else {
                        $walk($child, $relative);
                    }
                }
            }
        };
        $walk($document->getElementById('m'), false);
        $under = [];
        foreach ($lines as $line) {
            foreach ($floats as [$id, $left, $top, $right, $bottom]) {
                if ($line->x < $right - .01 && $line->x + $line->width > $left + .01 && $line->y < $bottom - .01 && $line->y + $line->height > $top + .01) {
                    $under[] = \sprintf('a line at %.2f, %.2f runs under %s', $line->x, $line->y, $id);
                }
            }
        }
        $this->assertSame([], $under, 'seed '.$seed);
    }

    private function assertEachLineOfABrokenFloatIsInItsPieceInItsColumn(int $seed, array $page, RenderingResult $result): void
    {
        [, , , , $floats] = $page;
        $document = $result->getDocument();
        $misplaced = [];
        foreach ($floats as [$id, $lines]) {
            $pieces = $result->getBounds($document->getElementById($id));
            for ($line = 0; $line < $lines; ++$line) {
                $marker = $result->getBounds($document->getElementById($id.'k'.$line));
                if (1 !== \count($marker)) {
                    $misplaced[] = \sprintf('line %d of %s is in %d places', $line, $id, \count($marker));
                    continue;
                }
                // below the top of its piece, past which a line that no break of the float fits overflows its column
                $middle = $marker[0]->y + $marker[0]->height / 2;
                if (1 !== \count(array_filter($pieces, static fn ($piece): bool => $piece->x <= $marker[0]->x + .01 && $marker[0]->x < $piece->x + $piece->width && $middle >= $piece->y - .01))) {
                    $misplaced[] = \sprintf('line %d of %s is out of its pieces', $line, $id);
                }
            }
        }
        $this->assertSame([], $misplaced, 'seed '.$seed);
    }

    /**
     * The page, its column count and gap, and its atomic inlines: each with whether it is on a line after its marker, the
     * id of its block, and for a float the relative offset of that block; and its floats that the columns break, with their
     * number of lines.
     *
     * @return array{string, int, float, list<array{string, bool, ?string, ?float}>, list<array{string, int}>}
     */
    private static function page(int $seed): array
    {
        $random = new Randomizer(new Mt19937($seed));
        $pick = static fn (array $values): mixed => $values[$random->getInt(0, \count($values) - 1)];
        $count = $random->getInt(2, 3);
        $gap = (float) $pick([0, 10]);
        $height = $pick(['', 'height:'.$random->getInt(30, 120).'px;column-fill:auto;', 'height:'.$random->getInt(30, 120).'px;', 'max-height:'.$random->getInt(30, 120).'px;', 'max-height:'.$random->getInt(30, 120).'px;column-fill:auto;']);
        $image = static fn (string $id, int $size, string $style): string => '<img id="'.$id.'" alt="" width="20" height="'.$size.'" style="'.$style.'" src="data:image/svg+xml,%3Csvg xmlns=%27http://www.w3.org/2000/svg%27 width=%2720%27 height=%27'.$size.'%27/%3E">';
        $items = $floats = [];
        $blocks = '';
        for ($block = $random->getInt(1, 3); $block > 0; --$block) {
            $wrap = $pick(['p', 'div', 'relative', 'none']);
            $blockId = 'none' === $wrap ? null : 'b'.$block;
            $content = '';
            for ($token = $random->getInt(3, 14); $token > 0; --$token) {
                // the last token of a page holding no atomic inline yet is one
                $kind = 1 === $block && 1 === $token && !$items ? 9 : $random->getInt(0, 10);
                $id = 'a'.\count($items);
                if ($kind < 4) {
                    $content .= $pick(['ab ', 'word ', 'cd ef ', 'x ']);
                } elseif ($kind < 5) {
                    $content .= '<br>';
                } elseif ($kind < 6) {
                    // out of the flow of the lines, in an inline box
                    // some taller than the columns, some whose margins move them out of their margin box
                    $style = $pick(['float:left', 'float:right', 'position:absolute', 'float:left;margin-top:6px', 'float:left;margin-top:-30px', 'float:right;margin-bottom:-20px']);
                    $content .= '<span>'.$image($id, $pick([$random->getInt(8, 40), $random->getInt(8, 40), 300]), $style).'</span>';
                    $items[] = [$id, false, $blockId, str_starts_with($style, 'float') ? 0.0 : null];
                } else {
                    $size = $random->getInt(8, 70);
                    $style = 'margin-top:'.$pick(['0', '5px', '-8px', '10%', '-5%', '20px']).';margin-bottom:'.$pick(['0', '6px', '-12px', '8%', '-4%']).';vertical-align:'.$pick(['baseline', 'top', 'bottom', 'middle']).';'.$pick(['', '', 'position:relative;top:-6px;', 'position:relative;top:7px;']);
                    $atomic = match ($pick(['block', 'table', 'image', 'link', 'ruby'])) {
                        'block' => '<span id="'.$id.'" style="display:inline-block;width:20px;height:'.$size.'px;'.$style.'">i</span>',
                        'table' => '<span id="'.$id.'" style="display:inline-table;width:20px;height:'.$size.'px;'.$style.'"><span style="display:table-cell">t</span></span>',
                        'image' => $image($id, $size, $style),
                        'link' => '<a href="#">'.$image($id, $size, $style).'</a>',
                        'ruby' => '<ruby id="'.$id.'" style="'.$style.'">r<rt>t</rt></ruby>',
                    };
                    $wrapper = $pick(['', '', 'position:relative;top:5px;', 'position:relative;top:-9px;', 'overflow:hidden;']);
                    $content .= '<span style="white-space:nowrap;'.$wrapper.'"><b id="k'.$id.'">k</b>'.$atomic.'</span> ';
                    $items[] = [$id, true, $blockId, null];
                }
            }
            // a float between blocks, which a column that it does not fit in pushes to the next one, like those on lines, or
            // a scroll container, which no break cuts either, also when it is taller than the columns
            if ($random->getInt(0, 3) < 1) {
                $id = 'a'.\count($items);
                $style = $pick(['float:left', 'float:right;margin-top:4px', 'float:left;margin-bottom:6px']);
                $blocks .= $random->getInt(0, 2) ? $image($id, $random->getInt(8, 60), $style) : '<div id="'.$id.'" style="'.$style.';width:20px;height:'.$pick([$random->getInt(8, 60), 300]).'px;overflow:hidden">s<br>s</div>';
                $items[] = [$id, false, null, 0.0];
            } elseif ($random->getInt(0, 2) < 1) {
                // or a float that the columns break, also an empty one or one that would be an inline-block, some starting with a
                // padding, some with lines of their own orphans
                $id = 'f'.\count($floats);
                $lines = $pick([0, $random->getInt(1, 3), $random->getInt(2, 12)]);
                $markers = implode('<br>', \array_map(static fn (int $line): string => '<b id="'.$id.'k'.$line.'">k</b>', $lines ? range(0, $lines - 1) : []));
                $style = $pick(['float:left', 'float:right', 'float:left;display:inline-block', 'float:left;padding-top:'.$random->getInt(4, 40).'px', 'float:right;orphans:3;widows:3']).';width:20px;background:#ccc'.($lines ? '' : ';height:'.$random->getInt(20, 200).'px');
                $blocks .= '<span id="'.$id.'" style="'.$style.'">'.$markers.'</span>';
                $floats[] = [$id, $lines];
            }
            $top = 'relative' === $wrap ? $pick(['-15px', '12px', '30px']) : '0';
            // the floats of a block move with its relative offset
            foreach ($items as $index => $item) {
                if ($item[2] === $blockId && null !== $item[3] && null !== $blockId) {
                    $items[$index][3] = (float) $top;
                }
            }
            $blocks .= match ($wrap) {
                'p' => '<p id="'.$blockId.'" style="margin:0;background:#eee">'.$content.'</p>',
                'div' => '<div id="'.$blockId.'" style="background:#eee">'.$content.'</div>',
                'relative' => '<div id="'.$blockId.'" style="position:relative;top:'.$top.';background:#eee">'.$content.'</div>',
                'none' => $content,
            };
        }

        return ['<!doctype html><style>body{margin:0;font:16px/18px monospace}</style><div id="m" style="width:'.self::WIDTH.'px;columns:'.$count.';column-gap:'.$gap.'px;'.$height.'">'.$blocks.'</div>', $count, $gap, $items, $floats];
    }
}
