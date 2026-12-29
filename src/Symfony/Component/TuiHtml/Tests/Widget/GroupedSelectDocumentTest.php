<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Widget;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Event\KeyboardEvent;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;

final class GroupedSelectDocumentTest extends TestCase
{
    public function testGroupLabelsPaintWithoutBecomingKeyboardChoices()
    {
        $view = (new HtmlBuilder())->build('<style>html,body{margin:0;padding:0}select{width:20ch;height:10lh;border:0;padding:0;margin:0}</style><select size="10"><optgroup label="Compiled"><option value="rust" selected>Rust</option><option value="go">Go</option></optgroup><optgroup label="Interpreted"><option value="php">PHP</option></optgroup><option value="sh">Shell</option></select>');
        $session = $view->getSession();
        $select = $session->getDocument()->querySelector('select');
        $source = $session->getDocument()->saveHtml();
        $lines = \array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), $view->getRoot()->render(new RenderContext(24, 12)));
        $this->assertSame(['Compiled', '→ Rust', '  Go', 'Interpreted', '  PHP', '  Shell'], \array_slice($lines, 0, 6));
        $this->assertSame(['rust'], $session->getSelectedValues($select));
        $session->focus($select);
        $session->handleKey(new KeyboardEvent('ArrowDown'));
        $this->assertSame(['go'], $session->getSelectedValues($select));
        $session->handleKey(new KeyboardEvent('ArrowDown'));
        $this->assertSame(['php'], $session->getSelectedValues($select));
        $this->assertSame($source, $session->getDocument()->saveHtml());
    }
}
