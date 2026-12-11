<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Tests\Widget;

final class InputBidiTest extends \PHPUnit\Framework\TestCase
{
    #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('intl')]
    public function testRightToLeftTextIsDrawnInVisualOrder()
    {
        $input = new \Symfony\Component\Tui\Widget\InputWidget();
        $input->setValue('שלום world');
        $input->setFocused(true);
        $plain = static fn (string $line) => preg_replace('/\e\[[0-9;:]*m|\e[\]_][^\x07]*\x07/', '', $line);
        $line = $input->render(new \Symfony\Component\Tui\Render\RenderContext(20, 1))[0];
        $this->assertSame('>  world םולש', rtrim($plain($line)), 'From the right, its first strong character being Hebrew.');
        $this->assertLessThan(strpos($line, 'world'), strpos($line, \Symfony\Component\Tui\Ansi\AnsiUtils::CURSOR_MARKER_PREFIX), 'The cursor at its end, on the left.');
        $input->setValue('hello');
        $this->assertSame('> hello', rtrim($plain($input->render(new \Symfony\Component\Tui\Render\RenderContext(20, 1))[0])), 'Left to right text as is.');
    }
}
