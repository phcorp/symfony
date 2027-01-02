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

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Ansi\Bidi;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Widget\InputWidget;

final class InputBidiTest extends TestCase
{
    protected function setUp(): void
    {
        // Whatever terminal runs the tests
        Bidi::setEnabled(true);
    }

    protected function tearDown(): void
    {
        Bidi::setEnabled(null);
    }

    #[RequiresPhpExtension('intl')]
    public function testRightToLeftTextIsDrawnInVisualOrder()
    {
        $input = new InputWidget();
        $input->setValue('שלום world');
        $input->setFocused(true);
        $plain = static fn (string $line) => preg_replace('/\e\[[0-9;:]*m|\e[\]_][^\x07]*\x07/', '', $line);
        $line = $input->render(new RenderContext(20, 1))[0];
        $this->assertSame('>  world םולש', rtrim($plain($line)), 'From the right, its first strong character being Hebrew.');
        $this->assertLessThan(strpos($line, 'world'), strpos($line, AnsiUtils::CURSOR_MARKER_PREFIX), 'The cursor at its end, on the left.');
        $input->setValue('hello');
        $this->assertSame('> hello', rtrim($plain($input->render(new RenderContext(20, 1))[0])), 'Left to right text as is.');
    }
}
