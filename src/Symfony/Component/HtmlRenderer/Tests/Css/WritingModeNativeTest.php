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
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class WritingModeNativeTest extends TestCase
{
    #[DataProvider('nativeCases')]
    public function testWritingModeGrammarAndComputedValuesMatchNative(array $scene, array $record)
    {
        [$width, $height, $dpr] = $record['viewport'];
        $session = new HtmlRenderer()->createSession($scene['html'], new RenderingContext($width, $height, null, null, null, null, ['resolution' => $dpr]));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $target = $document->querySelector($scene['selector']);
        self::assertNotNull($target);
        $result = $session->render();
        $style = $result->getComputedStyle($target);
        if (isset($scene['pseudo'])) {
            $resolver = new StyleResolver();
            $resolver->resolve($document, $width, $height);
            $style = $resolver->getPseudoStyle($target, substr($scene['pseudo'], 2)) + array_intersect_key($style, ['writing-mode' => true, 'direction' => true]);
        }
        self::assertSame($record['styles']['writing-mode'], $style['writing-mode'] ?? 'horizontal-tb');
        self::assertSame($record['styles']['direction'], $style['direction'] ?? 'ltr');
        self::assertSame($source, $document->saveHtml());
        self::assertSame($target, $document->querySelector($scene['selector']));
    }

    #[DataProvider('mutationCases')]
    public function testInvalidMutationsRestoreInheritanceWithoutReplacingTheDocument(array $scene, array $record)
    {
        [$width, $height] = $record['viewport'];
        $session = new HtmlRenderer()->createSession($scene['html'], new RenderingContext($width, $height));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $target = $document->getElementById('target');
        $parent = $target->parentElement;
        $style = static fn (): string => $session->render()->getComputedStyle($target)['writing-mode'] ?? 'horizontal-tb';
        self::assertSame($record['styles']['writing-mode'], $style());
        $target->setAttribute('style', 'writing-mode:VERTICAL-RL');
        self::assertSame('vertical-rl', $style());
        $target->setAttribute('style', $scene['declarations']);
        self::assertSame($record['styles']['writing-mode'], $style());
        $parent->setAttribute('style', 'writing-mode:horizontal-tb');
        self::assertSame('horizontal-tb', $style());
        $parent->setAttribute('style', 'writing-mode:'.$scene['parentMode']);
        self::assertSame($record['styles']['writing-mode'], $style());
        $result = $session->render();
        self::assertSame($result, $session->render());
        self::assertSame($source, $document->saveHtml());
        self::assertSame($target, $document->getElementById('target'));
    }

    public static function mutationCases(): iterable
    {
        foreach (self::nativeCases() as $name => [$scene, $record]) {
            if ('invalid-inherits' === $scene['name']) {
                yield $name => [$scene, $record];
            }
        }
    }

    #[DataProvider('userAgentCases')]
    public function testSubstitutedOriginResetsKeepTheUserAgentWritingMode(array $viewport, string $mode, string $keyword, string $expected)
    {
        [$width, $height] = $viewport;
        $html = '<!doctype html><div style="writing-mode:vertical-lr"><div id="target" style="writing-mode:var(--missing,'.$keyword.')">Text</div></div>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext($width, $height, null, null, null, null, [], '#target{writing-mode:'.$mode.'}'));
        $document = $session->getDocument();
        $target = $document->getElementById('target');
        $source = $document->saveHtml();
        $style = $session->render()->getComputedStyle($target);
        self::assertSame($expected, $style['writing-mode'] ?? 'horizontal-tb');
        self::assertSame($source, $document->saveHtml());
        self::assertSame($target, $document->getElementById('target'));
    }

    public static function userAgentCases(): iterable
    {
        foreach ([[390, 844, 1], [390, 844, 2], [768, 1024, 1], [768, 1024, 2], [1440, 900, 1], [1440, 900, 2]] as $viewport) {
            foreach (['vertical-rl' => 'vertical-rl', 'initial' => 'horizontal-tb', 'unset' => 'vertical-lr', 'inherit' => 'vertical-lr'] as $mode => $expected) {
                foreach (['revert', 'revert-layer'] as $keyword) {
                    yield $mode.' '.$keyword.' '.implode('x', $viewport) => [$viewport, $mode, $keyword, $expected];
                }
            }
        }
    }

    public static function nativeCases(): iterable
    {
        $data = json_decode(file_get_contents(__DIR__.'/../Fixtures/WritingModeNativeCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        $scenes = array_column($data['scenes'], null, 'name');
        foreach ($data['records'] as $record) {
            yield $record['name'].' '.implode('x', $record['viewport']) => [$scenes[$record['name']], $record];
        }
    }
}
