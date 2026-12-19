<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Tests\Widget\Editor;

final class EditorBidiTest extends \PHPUnit\Framework\TestCase
{
    private \Symfony\Component\Tui\Widget\Editor\EditorRenderer $renderer;

    #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('intl')]
    public function testRightToLeftLinesAreDrawnInVisualOrder()
    {
        $lines = array_map(static fn (string $line) => rtrim(preg_replace('/\e\[[0-9;:]*m|\e[\]_][^\x07]*\x07/', '', $line)), $this->renderSimple(['abc', 'שלום (עולם) 12'], 0, 0, 40, 10));
        $this->assertSame('abc', $lines[1]);
        $this->assertSame('12 (םלוע) םולש', $lines[2], 'Each line in the direction of its first strong character, its brackets mirrored.');
    }

    protected function setUp(): void
    {
        $this->renderer = new \Symfony\Component\Tui\Widget\Editor\EditorRenderer();
    }

    private function renderSimple(array $docLines, int $cursorLine, int $cursorCol, int $columns, int $maxDisplayRows, bool $verticallyExpanded = false, bool $focused = false): array
    {
        $viewport = ['scroll_offset' => 0, 'visible_line_count' => \count($docLines), 'lines_above' => 0, 'lines_below' => 0];

        return $this->renderWithViewport($docLines, $viewport, $cursorLine, $cursorCol, $columns, $maxDisplayRows, $verticallyExpanded, $focused);
    }

    private function renderWithViewport(array $docLines, array $viewport, int $cursorLine, int $cursorCol, int $columns, int $maxDisplayRows, bool $verticallyExpanded = false, bool $focused = false): array
    {
        return $this->renderer->render($docLines, $viewport, $cursorLine, $cursorCol, $columns, $maxDisplayRows, $verticallyExpanded, $focused, \Symfony\Component\Tui\Style\CursorShape::Block, new \Symfony\Component\Tui\Style\Style());
    }
}
