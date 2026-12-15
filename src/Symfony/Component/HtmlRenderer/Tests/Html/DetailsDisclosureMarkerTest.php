<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Html;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class DetailsDisclosureMarkerTest extends TestCase
{
    #[DataProvider('defaultCases')]
    public function testDefaultDisclosureUsesAnInsideMarker(bool $open, bool $explicit)
    {
        $html = '<style>body,p{margin:0;font:16px/16px monospace}</style><details id="d"'.($open ? ' open' : '').'>'.($explicit ? '<summary>Summary</summary>' : '').'<p>Body</p></details>';
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(160, 96, null, null, null, new FontStyle('monospace', 16, 16), [], ''));
        $source = $session->getDocument()->saveHtml();
        $result = $session->render();
        $operations = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $marker = array_values(array_filter($operations, static fn (array $operation): bool => ($open ? '▾ ' : '▸ ') === $operation['text']));
        $text = array_values(array_filter($operations, static fn (array $operation): bool => ($explicit ? 'Summary' : 'Details') === $operation['text']));
        $this->assertCount(1, $marker);
        $this->assertSame([0.0, 0.0], [$marker[0]['x'], $marker[0]['y']]);
        $this->assertCount(1, $text);
        $this->assertSame([16.0, 0.0], [$text[0]['x'], $text[0]['y']]);
        $details = $session->getDocument()->getElementById('d');
        if ($explicit) {
            $this->assertSame('inside', $result->getComputedStyle($details->querySelector('summary'))['list-style-position']);
        }
        $this->assertSame($open ? 32.0 : 16.0, $result->getBounds($details)[0]->height);
        $this->assertSame($source, $session->getDocument()->saveHtml());
    }

    #[DataProvider('authorCases')]
    public function testAuthorRulesAffectExplicitSummaryAndRespectTheFallbackBoundary(bool $explicit, string $rule, bool $hasMarker, float $textX, ?float $markerX)
    {
        $html = '<style>body,p{margin:0;font:16px/16px monospace}'.$rule.'</style><details id="d" open>'.($explicit ? '<summary>Summary</summary>' : '').'<p>Body</p></details>';
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(160, 96, null, null, null, new FontStyle('monospace', 16, 16), [], ''));
        $result = $session->render();
        $operations = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $markers = array_values(array_filter($operations, static fn (array $operation): bool => '▾ ' === $operation['text']));
        $this->assertCount($hasMarker ? 1 : 0, $markers);
        if ($hasMarker) {
            $this->assertSame($markerX, $markers[0]['x']);
        }
        $text = array_values(array_filter($operations, static fn (array $operation): bool => ($explicit ? 'Summary' : 'Details') === $operation['text']));
        $this->assertSame($textX, $text[0]['x']);
    }

    public function testExplicitMarkerContentAndStyleArePreserved()
    {
        $session = (new HtmlRenderer())->createSession('<style>body{margin:0;font:16px/16px monospace}summary::marker{content:"+";color:red}</style><details open><summary>Summary</summary></details>', new RenderingContext(160, 96, null, null, null, new FontStyle('monospace', 16, 16), [], ''));
        $operations = array_values(array_filter($session->render()->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $this->assertSame(['+', 'Summary'], array_column($operations, 'text'));
        $this->assertSame([0.0, 8.0], array_column($operations, 'x'));
        $this->assertSame('#ff0000', $operations[0]['color']);
    }

    public static function defaultCases(): iterable
    {
        foreach ([false, true] as $open) {
            foreach ([false, true] as $explicit) {
                yield ($open ? 'open' : 'closed').' '.($explicit ? 'explicit' : 'fallback') => [$open, $explicit];
            }
        }
    }

    public static function authorCases(): iterable
    {
        foreach ([false, true] as $explicit) {
            yield 'outside '.($explicit ? 'explicit' : 'fallback') => [$explicit, 'summary{list-style-position:outside}', true, $explicit ? 0.0 : 16.0, $explicit ? -16.0 : 0.0];
            yield 'none '.($explicit ? 'explicit' : 'fallback') => [$explicit, 'summary{list-style:none}', !$explicit, $explicit ? 0.0 : 16.0, $explicit ? null : 0.0];
            yield 'block '.($explicit ? 'explicit' : 'fallback') => [$explicit, 'summary{display:block}', !$explicit, $explicit ? 0.0 : 16.0, $explicit ? null : 0.0];
        }
    }
}
