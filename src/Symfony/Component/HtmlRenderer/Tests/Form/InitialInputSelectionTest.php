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

final class InitialInputSelectionTest extends TestCase
{
    #[DataProvider('nativeCases')]
    public function testParsedAndReplacedInputSelectionsMatchChrome(array $record)
    {
        [$width, $height, $dpr] = $record['viewport'];
        $session = new HtmlRenderer()->createSession('<input id="t" type="'.$record['type'].'" value="abc">', new RenderingContext($width, $height, null, null, null, null, ['resolution' => $dpr]));
        $input = $session->getDocument()->getElementById('t');
        $source = $session->getDocument()->saveHtml();
        $this->assertSame($record['initial'], $session->getTextSelection($input));
        $session->focus($input);
        $this->assertSame($record['focused'], $session->getTextSelection($input));
        $session->setValue($input, 'replacement');
        $this->assertSame($record['replaced'], $session->getTextSelection($input));
        $this->assertSame('replacement', $session->getValue($input));
        $this->assertSame($source, $session->getDocument()->saveHtml());
    }

    public static function nativeCases(): iterable
    {
        $fixture = json_decode(file_get_contents(__DIR__.'/../Fixtures/InitialInputSelectionNativeCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($fixture['records'] as $record) {
            yield $record['type'].' '.implode('x', $record['viewport']) => [$record];
        }
    }
}
