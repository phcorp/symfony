<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Gui\Render;

use Symfony\Component\Gui\Protocol\HostConnection;
use Symfony\Component\Tui\Render\FrameWriterInterface;
use Symfony\Component\Tui\Render\LineBufferInterface;

/**
 * Sends the frames of the native renderer to the host.
 *
 * @internal
 */
final class HostFrameWriter implements FrameWriterInterface
{
    private bool $closed = false;

    public function __construct(
        private readonly HostConnection $connection,
        private readonly NativeRenderer $renderer,
    ) {
    }

    public function getRenderer(): NativeRenderer
    {
        return $this->renderer;
    }

    public function writeFrame(LineBufferInterface $lines): void
    {
        $this->renderer->attach();
        if (!$lines instanceof PatchFrame) {
            return;
        }
        // Tui closes its writer when it stops, and writes with it again when it starts again
        $this->closed = false;

        if ($lines->ops) {
            $this->connection->send(['type' => 'patch', 'ops' => $lines->ops]);
        }
        if (false !== $lines->focus) {
            $this->connection->send(['type' => 'focus', 'node' => $lines->focus]);
        }
    }

    public function reset(): void
    {
        // Tui forces a full repaint on resize because a terminal screen cannot be trusted then; native
        // controls can, and drawing them again would lose what the user did in them (focus, selection,
        // scrolling): the next frame stays a diff
    }

    public function restart(): void
    {
        // Closing forgot the node tree: the next frame has it in full
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        if (null !== $rootId = $this->renderer->forgetTree()) {
            $this->connection->send(['type' => 'patch', 'ops' => [['op' => 'remove', 'id' => $rootId]]]);
        }
    }

    public function setScrollOffset(int $offset): void
    {
        // Native controls scroll themselves
    }

    public function getState(): array
    {
        return ['cursor_row' => 0, 'line_count' => 0];
    }

    public function onTerminalHeightChange(int $previousRows, int $rows): void
    {
    }
}
