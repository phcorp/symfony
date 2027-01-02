<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Paint;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderSession;

class ClippedAwayPaintingTest extends TestCase
{
    public function testContentScrolledOutOfViewIsNotPainted()
    {
        $session = $this->session('<div id="port" style="height:40px;overflow:auto">'.$this->paragraphs(20).'</div>');
        $texts = $this->texts($session);
        $this->assertContains('Paragraph 1', $texts);
        $this->assertNotContains('Paragraph 20', $texts);
        $session->scroll($session->getDocument()->getElementById('port'), 0, 1000);
        $texts = $this->texts($session);
        $this->assertNotContains('Paragraph 1', $texts);
        $this->assertContains('Paragraph 20', $texts);
    }

    public function testBackgroundsOutOfViewAreNotPainted()
    {
        $session = $this->session('<div style="height:40px;overflow:hidden"><p style="background:#00f">Shown</p><p style="height:200px"></p><p style="background:#f00">Hidden</p></div>');
        $rectangles = array_values(array_filter($this->operations($session), static fn (array $operation): bool => 'rectangle' === $operation['type']));
        $this->assertCount(1, $rectangles);
        $this->assertSame(8.0, (float) $rectangles[0]['y']);
    }

    public function testContentOutOfViewOnOneAxisOnlyIsPainted()
    {
        $session = $this->session('<div style="height:40px;overflow-x:clip;overflow-y:visible"><p style="height:200px"></p><p>Below</p></div>');
        $this->assertContains('Below', $this->texts($session));
    }

    public function testShadowsReachingIntoViewArePainted()
    {
        $session = $this->session('<div style="height:40px;overflow:hidden"><p style="height:200px"></p><p style="box-shadow:0 -200px #f00;text-shadow:0 -200px #f00">Shadowed</p></div>');
        $types = array_column($this->operations($session), 'type');
        $this->assertContains('box-shadow', $types);
        $this->assertContains('Shadowed', $this->texts($session));
    }

    public function testTransformedContentMovedIntoViewIsPainted()
    {
        $session = $this->session('<div style="height:40px;overflow:hidden"><p style="height:200px"></p><p style="transform:translateY(-200px)">Moved</p></div>');
        $this->assertContains('Moved', $this->texts($session));
    }

    public function testGlyphsTallerThanTheirLineReachingIntoViewArePainted()
    {
        $session = $this->session('<div style="height:40px;overflow:hidden"><p style="height:44px"></p><p style="line-height:0;font-size:40px">Reaching</p></div>');
        $this->assertContains('Reaching', $this->texts($session));
    }

    public function testTextRaisedIntoViewByItsBaselineShiftIsPainted()
    {
        $session = $this->session('<div style="height:40px;overflow:hidden"><p style="height:70px"></p><p>Low <span style="vertical-align:50px">Raised</span></p></div>');
        $texts = $this->texts($session);
        $this->assertContains('Raised', $texts);
        $this->assertNotContains('Low ', $texts);
    }

    public function testMarkersOfItemsOutOfViewArePaintedAsBefore()
    {
        $session = $this->session('<ul style="height:40px;overflow:hidden">'.str_repeat('<li>Item</li>', 10).'</ul>');
        // Like Chrome, the discs are shapes, which are left out with the items out of view
        $markers = array_filter($this->operations($session), static fn (array $operation): bool => 'rectangle' === $operation['type']);
        $this->assertCount(2, $markers);
    }

    private function session(string $html): RenderSession
    {
        return (new HtmlRenderer())->createSession('<!doctype html><style>p{margin:0}</style>'.$html, new RenderingContext(200, 300));
    }

    private function paragraphs(int $count): string
    {
        return implode('', \array_map(static fn (int $index): string => '<p>Paragraph '.$index.'</p>', range(1, $count)));
    }

    private function operations(RenderSession $session): array
    {
        return $session->render()->getDisplayList()->getOperations();
    }

    /** @return list<string> */
    private function texts(RenderSession $session): array
    {
        return array_values(array_column(array_filter($this->operations($session), static fn (array $operation): bool => 'text' === $operation['type']), 'text'));
    }
}
