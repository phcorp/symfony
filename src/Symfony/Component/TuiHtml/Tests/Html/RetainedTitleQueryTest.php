<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Html;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\DataProvider\DensityCasesTrait;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedTitleQueryTest extends TestCase
{
    use DensityCasesTrait;

    private const HTML = '<style>
  .row { display: flex }
  button:hover { color: red }
  .row:hover { font-weight: bold }
</style>
<main>
  <p id="intro" title="The introduction">Intro</p>
  <div class="row" title="Actions"><button id="save">Save</button><button id="off" disabled>Off</button></div>
  <label><input type="checkbox" id="box"> Box</label>
  <details id="more"><summary>More</summary><p>Hidden</p></details>
</main>';
    private array $mounted = [];

    #[DataProvider('densities')]
    public function testTitlesComposeTheNativeCellQueryWithTheClosestSourceAncestor(Density $density)
    {
        [$view] = $this->mount(self::HTML, $density, 50, 12);
        $titleAt = static fn (int $row, int $column): ?string => $view->getElementAt($row, $column)?->closest('[title]')?->getAttribute('title');
        $cache = $view->getRoot()->getDrawnLines();
        $this->assertNotNull($cache);
        $this->assertSame('The introduction', $titleAt(0, 0));
        $this->assertSame('Actions', $titleAt(1, 2));
        $this->assertNull($titleAt(50, 0));
        $this->assertSame($view->getById('save'), $view->getElementAt(1, 2));
        $save = $view->getById('save');
        $save->setAttribute('title', '');
        $this->assertSame('', $titleAt(1, 2));
        $save->setAttribute('title', 'Save now');
        $this->assertSame('Save now', $titleAt(1, 2));
        $save->removeAttribute('title');
        $this->assertSame('Actions', $titleAt(1, 2));
        $this->assertSame($cache, $view->getRoot()->getDrawnLines());
    }

    protected function tearDown(): void
    {
        foreach ($this->mounted as [$view, $tui]) {
            $view->unmount();
            $tui->stop();
        }
    }

    private function mount(string $html, Density $density, int $columns = 40, int $rows = 8): array
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $view->getRoot()->setMediaContext(new MediaContext(ColorScheme::Dark, $density));
        $tui = new Tui(null, new VirtualTerminal($columns, $rows));
        $view->mount($tui);
        $this->mounted[] = [$view, $tui];
        $tui->start();
        $tui->processRender();

        return [$view, $tui];
    }
}
