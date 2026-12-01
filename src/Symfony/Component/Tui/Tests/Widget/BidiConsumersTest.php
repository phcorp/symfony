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
use Symfony\Component\Tui\Style\CursorShape;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Widget\Editor\EditorRenderer;
use Symfony\Component\Tui\Widget\InputWidget;

final class BidiConsumersTest extends TestCase
{
    #[RequiresPhpExtension('intl')]
    public function testWrappedChunksKeepTheFullLogicalParagraphLevel()
    {
        $source = 'אבג 12 a';
        $lines = self::editor($source, 4);
        self::assertSame([' גבא', 'a 12'], \array_slice($lines, 1, 2));
        foreach ($lines as $line) {
            self::assertSame(4, AnsiUtils::visibleWidth($line));
        }
    }

    #[RequiresPhpExtension('intl')]
    public function testInputMirrorsPunctuationWithoutChangingItsLogicalValue()
    {
        $input = new InputWidget();
        $input->setValue('שלום (עולם) 12');
        self::assertSame('>  12 (םלוע) םולש', rtrim(AnsiUtils::stripAnsiCodes($input->render(new RenderContext(40, 1))[0])));
        self::assertSame('שלום (עולם) 12', $input->getValue());
    }

    public function testDisabledBidiLeavesBothConsumersInLogicalOrder()
    {
        Bidi::setEnabled(false);
        try {
            self::assertLogicalConsumers();
        } finally {
            Bidi::setEnabled(null);
        }
    }

    public function testAReorderingTerminalReceivesLogicalOrder()
    {
        $before = getenv('TERM_PROGRAM');
        putenv('TERM_PROGRAM=Apple_Terminal');
        Bidi::setEnabled(null);
        try {
            self::assertFalse(Bidi::isAvailable());
            self::assertLogicalConsumers();
        } finally {
            putenv(false === $before ? 'TERM_PROGRAM' : 'TERM_PROGRAM='.$before);
            Bidi::setEnabled(null);
        }
    }

    public function testUnavailableIntlKeepsTheExistingLogicalFallback()
    {
        if (class_exists(\IntlChar::class)) {
            self::markTestSkipped('This control runs on the actual no-Intl platform.');
        }
        Bidi::setEnabled(true);
        try {
            self::assertFalse(Bidi::isAvailable());
            self::assertLogicalConsumers();
        } finally {
            Bidi::setEnabled(null);
        }
    }

    private static function assertLogicalConsumers(): void
    {
        $input = new InputWidget();
        $input->setValue('שלום world');
        self::assertSame('> שלום world', rtrim(AnsiUtils::stripAnsiCodes($input->render(new RenderContext(20, 1))[0])));
        self::assertSame('שלום (עולם) 12', rtrim(self::editor('שלום (עולם) 12', 40)[1]));
        self::assertSame('שלום world', $input->getValue());
    }

    private static function editor(string $source, int $columns): array
    {
        return array_map(AnsiUtils::stripAnsiCodes(...), (new EditorRenderer())->render([$source], ['scroll_offset' => 0, 'visible_line_count' => 1, 'lines_above' => 0, 'lines_below' => 0], 0, 0, $columns, 10, false, false, CursorShape::Block, new Style()));
    }
}
