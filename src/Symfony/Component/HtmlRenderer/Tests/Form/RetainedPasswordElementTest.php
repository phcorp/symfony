<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Form;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class RetainedPasswordElementTest extends TestCase
{
    #[DataProvider('provideViewports')]
    public function testOriginalPasswordKeepsItsValueOutOfGeneratedContent(int $width, int $height, int $resolution)
    {
        $session = new HtmlRenderer()->createSession('<style>input::before { content: attr(value) }</style><input type="password" id="p" aria-label="Password" value="s3cr3t">', new RenderingContext($width, $height, null, null, null, null, ['resolution' => $resolution]));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $password = $document->getElementById('p');
        $result = $session->render();
        $this->assertSame('password', $password->getAttribute('type'));
        $this->assertSame('s3cr3t', $session->getValue($password));
        $text = implode('', array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation) => 'text' === $operation['type']), 'text'));
        $this->assertStringContainsString('••••••', $text);
        $this->assertStringNotContainsString('s3cr3t', $text);
        $this->assertStringNotContainsString('s3cr3t', json_encode($result->getDisplayList()->getOperations(), \JSON_THROW_ON_ERROR));
        $this->assertArrayNotHasKey('value', $result->getComputedStyle($password));
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($password, $document->getElementById('p'));
    }

    #[DataProvider('providePseudoControls')]
    public function testPasswordPseudoElementsStayAbsentWithAppearanceAndCaseChanges(string $pseudo, string $type, string $appearance, int $width, int $height, int $resolution)
    {
        $session = new HtmlRenderer()->createSession('<style>input{appearance:'.$appearance.'}input::'.$pseudo.'{content:attr(value) "VISIBLE"}</style><input id="p" type="'.$type.'" value="s3cr3t">', new RenderingContext($width, $height, null, null, null, null, ['resolution' => $resolution]));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $password = $document->getElementById('p');
        $result = $session->render();
        $this->assertSame([], $result->getBounds($password, $pseudo));
        $text = implode('', array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation) => 'text' === $operation['type']), 'text'));
        $this->assertSame('••••••', $text);
        $this->assertSame('s3cr3t', $session->getValue($password));
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($result, $session->render());
    }

    public function testNoStyleReadsThePasswordValue()
    {
        foreach ([
            'input::scroll-button(up){content:attr(value)}',
            'input{--p:attr(value)}input::scroll-button(up){content:var(--p)}',
            'input{--p:"x" attr(value)}input::scroll-button(*){content:var(--p) "!"}',
            'input{--p:attr(value type(*))}input::scroll-button(down){content:var(--p)}',
            'input{--p:attr(value);display:block;overflow:auto}input::before{content:var(--p)}',
        ] as $css) {
            $session = new HtmlRenderer()->createSession('<style>'.$css.'</style><div><input type="PassWord" id="p" value="s3cr3t"></div>', new RenderingContext(400, 200));
            $result = $session->render();
            $password = $session->getDocument()->getElementById('p');
            $text = implode('', array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation) => 'text' === $operation['type']), 'text'));
            $this->assertStringNotContainsString('s3cr3t', $text, $css);
            $this->assertStringNotContainsString('s3cr3t', json_encode($result->getComputedStyle($password), \JSON_THROW_ON_ERROR), $css);
            $this->assertSame('s3cr3t', $session->getValue($password));
        }
    }

    public static function providePseudoControls(): iterable
    {
        foreach (['before', 'after'] as $pseudo) {
            foreach (['password', 'PaSsWoRd'] as $type) {
                foreach (['auto', 'none'] as $appearance) {
                    foreach (self::provideViewports() as $viewport => [$width, $height, $resolution]) {
                        yield $pseudo.' '.$type.' '.$appearance.' '.$viewport => [$pseudo, $type, $appearance, $width, $height, $resolution];
                    }
                }
            }
        }
    }

    public static function provideViewports(): iterable
    {
        foreach (['mobile' => [390, 844], 'tablet' => [768, 1024], 'desktop' => [1440, 900]] as $viewport => [$width, $height]) {
            foreach ([1, 2] as $resolution) {
                yield $viewport.' @'.$resolution => [$width, $height, $resolution];
            }
        }
    }
}
