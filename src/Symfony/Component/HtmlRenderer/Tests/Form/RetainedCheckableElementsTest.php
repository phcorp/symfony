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
use Symfony\Component\HtmlRenderer\Form\ControlState;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class RetainedCheckableElementsTest extends TestCase
{
    #[DataProvider('provideViewports')]
    public function testOriginalCheckboxKeepsItsValueAndSeparateLiveCheckedState(int $width, int $height, int $resolution)
    {
        $session = new HtmlRenderer()->createSession('<input type="checkbox" id="c" value="yes" checked aria-label="Agree">', new RenderingContext($width, $height, null, null, null, null, ['resolution' => $resolution]));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $checkbox = $document->getElementById('c');
        self::assertInstanceOf(\Dom\Element::class, $checkbox);
        self::assertTrue($session->isChecked($checkbox));
        self::assertSame('yes', $session->getValue($checkbox));
        self::assertSame([$checkbox], iterator_to_array($document->querySelectorAll('input[type="checkbox"]:checked'), false));
        $session->activate($checkbox);
        self::assertFalse($session->isChecked($checkbox));
        self::assertSame('yes', $session->getValue($checkbox));
        self::assertTrue($checkbox->hasAttribute('checked'));
        self::assertSame($source, $document->saveHtml());
    }

    #[DataProvider('provideViewports')]
    public function testOriginalRadioNamesKeepIndependentGroups(int $width, int $height, int $resolution)
    {
        $session = new HtmlRenderer()->createSession(<<<'HTML'
            <input type="radio" name="size" value="s" id="s" aria-label="Small">
            <input type="radio" name="size" value="l" id="l" aria-label="Large" checked>
            <input type="radio" name="other" value="x" id="x" aria-label="Other" checked>
            HTML, new RenderingContext($width, $height, null, null, null, null, ['resolution' => $resolution]));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $small = $document->getElementById('s');
        $large = $document->getElementById('l');
        $other = $document->getElementById('x');
        self::assertInstanceOf(\Dom\Element::class, $small);
        $groups = array_values(ControlState::radioGroups($document));
        self::assertCount(2, $groups);
        self::assertSame([$small, $large], $groups[0]['elements']);
        self::assertSame([$other], $groups[1]['elements']);
        $session->activate($small);
        self::assertTrue($session->isChecked($small));
        self::assertFalse($session->isChecked($large));
        self::assertTrue($session->isChecked($other));
        self::assertSame($source, $document->saveHtml());
    }

    #[DataProvider('provideViewports')]
    public function testOriginalRadioGroupsStaySeparateAcrossDocumentsFromOneRenderer(int $width, int $height, int $resolution)
    {
        $renderer = new HtmlRenderer();
        $context = new RenderingContext($width, $height, null, null, null, null, ['resolution' => $resolution]);
        $firstSession = $renderer->createSession('<input type="radio" name="n" id="a" aria-label="a" checked>', $context);
        $secondSession = $renderer->createSession('<input type="radio" name="n" id="b" aria-label="b" checked>', $context);
        $first = $firstSession->getDocument()->getElementById('a');
        $second = $secondSession->getDocument()->getElementById('b');
        $firstSource = $firstSession->getDocument()->saveHtml();
        $secondSource = $secondSession->getDocument()->saveHtml();
        $groups = array_values(ControlState::radioGroups([$first, $second]));
        self::assertCount(2, $groups);
        self::assertSame($firstSession->getDocument(), $groups[0]['owner']);
        self::assertSame($secondSession->getDocument(), $groups[1]['owner']);
        self::assertNotSame($groups[0]['owner'], $groups[1]['owner']);
        self::assertTrue($firstSession->isChecked($first));
        $secondSession->setChecked($second, false);
        self::assertFalse($secondSession->isChecked($second));
        self::assertTrue($firstSession->isChecked($first));
        $secondSession->activate($second);
        self::assertTrue($secondSession->isChecked($second));
        self::assertTrue($firstSession->isChecked($first));
        self::assertSame($firstSource, $firstSession->getDocument()->saveHtml());
        self::assertSame($secondSource, $secondSession->getDocument()->saveHtml());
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
