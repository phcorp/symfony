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

final class PasswordUserAgentChromeTest extends TestCase
{
    #[DataProvider('provideProfiles')]
    public function testDeviceChromeCannotReadThePasswordValue(string $userAgent, string $author, string $expected, int $width, int $height, int $resolution)
    {
        $session = new HtmlRenderer()->createSession('<style>'.$author.'</style><input id="p" type="PaSsWoRd" value="s3cr3t">', new RenderingContext($width, $height, null, null, null, null, ['resolution' => $resolution], $userAgent));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $password = $document->getElementById('p');
        $result = $session->render();
        $operations = $result->getDisplayList()->getOperations();
        $text = implode('', array_column(array_filter($operations, static fn (array $operation) => 'text' === $operation['type']), 'text'));
        $this->assertSame($expected, $text);
        $this->assertStringNotContainsString('s3cr3t', json_encode($operations, \JSON_THROW_ON_ERROR));
        $this->assertSame('s3cr3t', $session->getValue($password));
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($result, $session->render());
    }

    public static function provideProfiles(): iterable
    {
        $cases = [
            'prefix' => ['input::before{content:"> "}', '', '> ••••••'],
            'suffix' => ['input::after{content:" tail"}', '', '•••••• tail'],
            'variable' => ['input::before{content:var(--prompt)}', 'input{--prompt:attr(value)}', '••••••'],
            'author override' => ['input::before{content:"> "}', 'input::before{content:"VISIBLE"}', '••••••'],
            'bare attribute' => ['input::before{content:attr(value)}', '', '••••••'],
            'marker variable' => ['input::before{content:"> ";display:list-item;list-style-position:inside}input::before::marker{content:var(--prompt)}', 'input{--prompt:attr(value)}', '> ••••••'],
            'author marker' => ['input::before{content:"> ";display:list-item;list-style-position:inside}', 'input::before::marker{content:attr(value)}', '> ••••••'],
            'marker list style' => ['input::before{content:"> ";display:list-item;list-style-position:inside;list-style-type:var(--prompt)}', 'input{--prompt:attr(value)}', '> ••••••'],
        ];
        foreach (['before', 'after'] as $pseudo) {
            foreach (['value', 'VALUE'] as $attribute) {
                $cases[$pseudo.' '.$attribute] = ['input::'.$pseudo.'{content:"hint:" attr('.$attribute.')}', '', 'before' === $pseudo ? 'hint:••••••' : '••••••hint:'];
            }
        }
        foreach ($cases as $case => [$userAgent, $author, $expected]) {
            foreach (['mobile' => [390, 844], 'tablet' => [768, 1024], 'desktop' => [1440, 900]] as $viewport => [$width, $height]) {
                foreach ([1, 2] as $resolution) {
                    yield $case.' '.$viewport.' @'.$resolution => [$userAgent, $author, $expected, $width, $height, $resolution];
                }
            }
        }
    }
}
