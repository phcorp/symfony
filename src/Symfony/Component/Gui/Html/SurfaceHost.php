<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Gui\Html;

use Symfony\Component\Gui\Exception\LogicException;
use Symfony\Component\Gui\Protocol\HostConnection;

/**
 * What the surfaces of a window share: the fonts of the host, its
 * capabilities, and the images it has.
 *
 * @internal
 */
final class SurfaceHost
{
    /** The bytes of images no surface draws anymore that the host keeps, for when one draws them again */
    private const MAX_UNUSED_BYTES = 64 * 1024 * 1024;

    public readonly HostTextMeasurer $textMeasurer;
    public readonly HostLayoutMetrics $layoutMetrics;
    /** The pixels of the screen in a pixel of a surface */
    public readonly float $scale;
    /** Whether the main pointer is a finger */
    public readonly bool $touch;
    private bool $dark;
    /** @var array<string, int> The size of each image the host has, the last drawn last */
    private array $images = [];
    /** @var \WeakMap<HtmlWidget, array<string, array{string, string}>> */
    private \WeakMap $used;

    public function __construct(
        private readonly HostConnection $connection,
    ) {
        $hello = $connection->getHello();
        $scale = $hello['scale'] ?? 1;
        $this->scale = (\is_int($scale) || \is_float($scale)) && $scale > 0 ? (float) $scale : 1.0;
        $this->dark = 'dark' === ($hello['appearance'] ?? null);
        $this->touch = $connection->hasCapability('touch');
        $this->textMeasurer = new HostTextMeasurer($connection);
        $this->layoutMetrics = new HostLayoutMetrics($this->scale);
        $this->used = new \WeakMap();
        $connection->on('appearance', function (array $message): void {
            $this->dark = 'dark' === ($message['value'] ?? null);
        });
    }

    public function isDark(): bool
    {
        return $this->dark;
    }

    public function hasCapability(string $capability): bool
    {
        return $this->connection->hasCapability($capability);
    }

    /**
     * @throws LogicException When the host cannot draw documents
     */
    public function checkSurface(): void
    {
        if (!$this->connection->hasCapability('surface')) {
            throw new LogicException('The host of this window does not draw HTML documents: it does not list "surface" in its capabilities. Build the application again with the current hosts.');
        }
    }

    /**
     * Sends the images a widget draws that the host does not have, and takes back those nothing draws anymore.
     *
     * @param array<string, array{string, string}> $images The type and the bytes of each, by id
     */
    public function useImages(HtmlWidget $widget, array $images): void
    {
        $this->used[$widget] = $images;
        foreach ($images as $id => [$mime, $data]) {
            if (!isset($this->images[$id])) {
                $this->connection->send(['type' => 'resource', 'id' => $id, 'mime' => $mime, 'data' => base64_encode($data)]);
            }
            unset($this->images[$id]);
            $this->images[$id] = \strlen($data);
        }

        $used = [];
        foreach ($this->used as $others) {
            $used += $others;
        }
        $unused = array_diff_key($this->images, $used);
        $bytes = array_sum($unused);
        foreach ($unused as $id => $size) {
            if ($bytes <= self::MAX_UNUSED_BYTES) {
                break;
            }
            $bytes -= $size;
            unset($this->images[$id]);
            $this->connection->send(['type' => 'resource', 'id' => (string) $id, 'data' => null]);
        }
    }
}
