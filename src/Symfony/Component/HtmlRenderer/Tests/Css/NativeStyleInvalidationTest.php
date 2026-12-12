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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingResult;
use Symfony\Component\HtmlRenderer\RenderSession;

final class NativeStyleInvalidationTest extends TestCase
{
    private const BASE_CSS = '.boxed { display: inline-block; border-style: solid; border-width: 0 }';
    private const VALUES = ['block', 'inline', 'inline-block', 'inline-flex', 'inline-grid', 'flex', 'grid', 'table', 'inline-table', 'table-cell', 'list-item', 'flow-root', 'contents', 'none', 'inherit', 'absolute', 'fixed', 'left', 'right', 'inline-start', 'column', 'auto', 'scroll', 'hidden', '10ch', '2', '1px solid', 'solid', 'thick', 'rect(0 0 0 0)', 'inset(1px)', 'nearest', '"x"'];

    private static ?RenderSession $retained = null;
    private static array $retainedElements = [];
    private static ?string $originalBodyHash = null;

    public static function tearDownAfterClass(): void
    {
        self::$retainedElements = [];
        self::$retained = null;
        self::$originalBodyHash = null;
    }

    public static function provideCandidates(): iterable
    {
        $names = json_decode(file_get_contents(__DIR__.'/../Fixtures/build-properties-original-candidates.json'), true, 512, \JSON_THROW_ON_ERROR);
        $additional = json_decode(file_get_contents(__DIR__.'/../Fixtures/build-properties-additional-candidates.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ([...$names, ...$additional] as $property) {
            yield $property => [$property];
        }
    }

    #[DataProvider('provideCandidates')]
    public function testNativeRuleMutationMatchesIndependentFreshRendering(string $property)
    {
        $body = '';
        $css = '';
        foreach (self::VALUES as $i => $value) {
            $body .= '<div class="v'.$i.'"><span class="v'.$i.'">x</span> <p class="v'.$i.'">y</p><span class="v'.$i.'" style="display: inline-block">z</span><span class="v'.$i.'" style="display: inline-flex">w</span><b class="v'.$i.'" style="position: absolute">v</b><span class="v'.$i.' boxed">u</span><span class="v'.$i.'" style="display: inline-block; border: 1px solid">t</span></div>';
            $css .= '.v'.$i.' { '.$property.': '.$value.' } @media (min-width: 1px) { .v'.$i.' { '.$property.': '.$value.' } } .v'.$i.':hover { '.$property.': '.$value.' }';
        }
        if (null === self::$retained) {
            // A viewport taller than the document: scroll-initial-target scrolls only the first frame of a fresh session
            self::$retained = new HtmlRenderer()->createSession('<!DOCTYPE html><style>'.self::BASE_CSS.'</style>'.$body, new RenderingContext(640, 8000));
            $document = self::$retained->getDocument();
            self::$retainedElements = iterator_to_array($document->querySelectorAll('body *'));
            self::$originalBodyHash = hash('sha256', $document->saveHtml($document->body));
        }
        $session = self::$retained;
        $document = $session->getDocument();
        $before = $session->render();
        $document->querySelector('style')->textContent = self::BASE_CSS.$css;
        $actual = $session->render();
        $fresh = new HtmlRenderer()->createSession('<!DOCTYPE html><style>'.self::BASE_CSS.$css.'</style>'.$body, new RenderingContext(640, 8000));
        $expected = $fresh->render();
        self::assertSame($document, $session->getDocument());
        self::assertSame(self::$retainedElements, iterator_to_array($document->querySelectorAll('body *')));
        self::assertSame(self::$originalBodyHash, hash('sha256', $document->saveHtml($document->body)));
        self::assertNotSame($before, $actual);
        self::assertSame($actual, $session->render());
        self::assertEquals(self::snapshot($expected), self::snapshot($actual));
    }

    private static function snapshot(RenderingResult $result): array
    {
        $elements = [];
        foreach ($result->getDocument()->querySelectorAll('body *') as $element) {
            $elements[] = [$result->getComputedStyle($element), $result->getBounds($element)];
        }

        return [$elements, $result->getDisplayList()->getOperations()];
    }
}
