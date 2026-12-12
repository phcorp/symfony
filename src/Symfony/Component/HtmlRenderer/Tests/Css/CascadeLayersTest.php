<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Css;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Resource\FilesystemResourceLoader;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

final class CascadeLayersTest extends TestCase
{
    public function testUnlayeredRulesWinWhateverTheSpecificity()
    {
        $this->assertSame('red', $this->color('@layer base { #x.a.b { color: blue } } p { color: red }'));
    }

    public function testLaterLayersWin()
    {
        $this->assertSame('green', $this->color('@layer one { #x { color: blue } } @layer two { p { color: green } }'));
    }

    public function testTheFirstMentionSetsTheOrder()
    {
        // two is declared before one: one comes later, and wins
        $this->assertSame('blue', $this->color('@layer two, one; @layer one { p { color: blue } } @layer two { #x { color: green } }'));
    }

    public function testImportantReversesTheOrder()
    {
        $this->assertSame('blue', $this->color('@layer one { p { color: blue !important } } @layer two { p { color: green !important } } p { color: red !important }'));
    }

    public function testTheRulesOfALayerWinOverItsSublayers()
    {
        $this->assertSame('blue', $this->color('@layer a { p { color: blue } @layer b { #x { color: green } } }'));
        $this->assertSame('yellow', $this->color('@layer a.b { #x { color: green } } @layer c { p { color: yellow } } @layer a { p { color: blue } }'), 'c comes after a, sublayers included.');
    }

    public function testAnonymousLayersAreEachTheirOwn()
    {
        $this->assertSame('green', $this->color('@layer { #x { color: blue } } @layer { p { color: green } }'));
    }

    public function testImportIntoALayer()
    {
        $dir = sys_get_temp_dir().'/tui-layers-'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir.'/theme.css', '#x { color: blue }');
        try {
            $loader = new FilesystemResourceLoader([$dir]);
            $this->assertSame('green', $this->color('@import "theme.css" layer(theme); p { color: green }', new ResourceLoader($loader->load(...))));
        } finally {
            unlink($dir.'/theme.css');
            rmdir($dir);
        }
    }

    public function testTheUserAgentStylesComeBeforeLayeredAuthorStyles()
    {
        // The user agent stylesheet makes headings bold: an author layer, however early, undoes it
        $session = new HtmlRenderer()->createSession('<style>@layer reset { h1 { font-weight: normal } }</style><h1 id="x">Title</h1>', new RenderingContext(400, 200));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $result = $session->render();
        $this->assertSame('400', $result->getComputedStyle($document->getElementById('x'))['font-weight']);
        $this->assertSame($source, $document->saveHtml());
    }

    private function color(string $css, ?ResourceLoader $loader = null): ?string
    {
        $html = '<p id="x" class="a b">text</p>';
        $session = new HtmlRenderer()->createSession('<style>'.$css.'</style>'.$html, new RenderingContext(400, 200, null, $loader));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $result = $session->render();
        $this->assertSame($source, $document->saveHtml());

        return $result->getComputedStyle($document->getElementById('x'))['color'] ?? null;
    }
}
