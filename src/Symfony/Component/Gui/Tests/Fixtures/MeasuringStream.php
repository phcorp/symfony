<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Gui\Tests\Fixtures;

use Symfony\Component\Gui\Protocol\FrameCodec;

/**
 * The application's end of a socket, which answers "measure" while the
 * application writes it, as it waits for the answer: each character is half
 * the size of the font wide.
 */
final class MeasuringStream
{
    /** @var resource|null */
    public $context;
    /** @var resource */
    private $socket;
    /** @var resource The end of the host */
    private $host;
    private \Closure $receive;
    private string $buffer = '';
    private string $answers = '';

    /**
     * @param resource $socket
     * @param resource $host
     * @param \Closure $receive Makes the host read what the socket holds
     *
     * @return resource
     */
    public static function wrap($socket, $host, \Closure $receive)
    {
        if (!\in_array('gui-measuring', stream_get_wrappers(), true)) {
            stream_wrapper_register('gui-measuring', self::class);
        }

        return fopen('gui-measuring://', 'r+', false, stream_context_create(['gui-measuring' => ['socket' => $socket, 'host' => $host, 'receive' => $receive]]));
    }

    public function stream_open(): bool
    {
        ['socket' => $this->socket, 'host' => $this->host, 'receive' => $this->receive] = stream_context_get_options($this->context)['gui-measuring'];

        return true;
    }

    /**
     * @return resource
     */
    public function stream_cast()
    {
        return $this->socket;
    }

    public function stream_set_option(int $option, int $value): bool
    {
        return \STREAM_OPTION_BLOCKING === $option && stream_set_blocking($this->socket, (bool) $value);
    }

    public function stream_read(int $length): string|false
    {
        $bytes = fread($this->socket, $length);
        $this->answer();

        return $bytes;
    }

    public function stream_write(string $bytes): int
    {
        $written = (int) @fwrite($this->socket, $bytes);
        $this->buffer .= substr($bytes, 0, $written);
        while (\strlen($this->buffer) >= 4 && \strlen($this->buffer) >= 4 + $length = unpack('N', $this->buffer)[1]) {
            $message = json_decode(substr($this->buffer, 4, $length), true, 512, \JSON_THROW_ON_ERROR);
            $this->buffer = substr($this->buffer, 4 + $length);
            if ('measure' === $message['type']) {
                $this->answers .= FrameCodec::encode(self::metrics($message));
            }
        }
        ($this->receive)();
        $this->answer();

        return $written;
    }

    public function stream_eof(): bool
    {
        return feof($this->socket);
    }

    public function stream_close(): void
    {
        fclose($this->socket);
    }

    /**
     * @param array{id: int, font: array{size: float}, texts: list<string>} $message
     *
     * @return array<string, mixed>
     */
    public static function metrics(array $message): array
    {
        $size = $message['font']['size'];

        return ['type' => 'metrics', 'id' => $message['id'], 'ascent' => 0.75 * $size, 'descent' => 0.25 * $size, 'lineGap' => 0, 'widths' => array_map(static fn (string $text): float => mb_strlen($text) * $size / 2, $message['texts'])];
    }

    /**
     * Writes what the socket takes: the rest goes once the application has read some.
     */
    private function answer(): void
    {
        if ('' !== $this->answers) {
            $this->answers = substr($this->answers, (int) fwrite($this->host, $this->answers));
        }
    }
}
