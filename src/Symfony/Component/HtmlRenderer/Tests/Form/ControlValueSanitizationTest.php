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

final class ControlValueSanitizationTest extends TestCase
{
    private const STYLE = '<style>:valid{color:green}:invalid{color:red}</style>';

    #[DataProvider('provideDefaultValues')]
    public function testDefaultValuesAreSanitizedWithoutChangingTheAttribute(string $type, string $value, string $expected, array $attributes = [])
    {
        $session = new HtmlRenderer()->createSession('<!DOCTYPE html><form><input name="field"></form>', new RenderingContext(400, 300));
        $document = $session->getDocument();
        $input = $document->querySelector('input');
        $input->setAttribute('type', $type);
        foreach ($attributes as $name => $attribute) {
            $input->setAttribute($name, $attribute);
        }
        $input->setAttribute('value', $value);

        $this->assertSame($expected, $session->getValue($input));
        $this->assertSame(['field' => $expected], $session->submit($document->querySelector('form'))?->values);
        $this->assertSame($value, $input->getAttribute('value'));
    }

    public static function provideDefaultValues(): iterable
    {
        yield 'text strips line breaks' => ['text', "x\ny\r\nz", 'xyz'];
        yield 'text keeps other whitespace' => ['text', " a\tb ", " a\tb "];
        yield 'unknown type uses text' => ['unknown', "x\ny", 'xy'];
        yield 'search strips line breaks' => ['search', "x\ry", 'xy'];
        yield 'tel strips line breaks' => ['tel', "1\n2", '12'];
        yield 'password strips line breaks' => ['password', "p\nw", 'pw'];
        yield 'url strips line breaks and outer whitespace' => ['url', " https://exa\nmple.org/ \t", 'https://example.org/'];
        yield 'email strips outer whitespace' => ['email', ' a@b.c ', 'a@b.c'];
        yield 'multiple email trims each address' => ['email', ' a@b.c , d@e.f ', 'a@b.c,d@e.f', ['multiple' => '']];
        yield 'invalid number' => ['number', 'abc', ''];
        yield 'number with whitespace' => ['number', ' 1', ''];
        yield 'number with trailing point' => ['number', '1.', ''];
        yield 'overflowing number' => ['number', '1e999', ''];
        yield 'valid number' => ['number', '-1.5e3', '-1.5e3'];
        yield 'invalid date' => ['date', '2024-02-30', ''];
        yield 'padded date' => ['date', ' 2024-01-01', ''];
        yield 'valid date' => ['date', '2024-02-29', '2024-02-29'];
        yield 'invalid time' => ['time', '24:00', ''];
        yield 'valid time' => ['time', '12:00:00.5', '12:00:00.5'];
        yield 'invalid month' => ['month', '2024-13', ''];
        yield 'lowercase week' => ['week', '2024-w01', ''];
        yield 'valid week' => ['week', '2020-W53', '2020-W53'];
        yield 'datetime normalized' => ['datetime-local', '2026-12-08 12:00:00.000', '2026-12-08T12:00'];
        yield 'datetime keeps significant seconds' => ['datetime-local', '2026-12-08T12:00:05.100', '2026-12-08T12:00:05.1'];
        yield 'invalid datetime' => ['datetime-local', '2026-12-08', ''];
        yield 'color lowercased' => ['color', '#ABCDEF', '#abcdef'];
        yield 'invalid color' => ['color', 'red', '#000000'];
        yield 'range clamped' => ['range', '150', '100'];
        yield 'range defaulted' => ['range', 'abc', '50'];
        yield 'hidden keeps line breaks' => ['hidden', "x\ny", "x\ny"];
    }

    #[DataProvider('provideUneditedLengths')]
    public function testLengthConstraintsIgnoreUneditedValues(string $markup)
    {
        $session = new HtmlRenderer()->createSession('<!DOCTYPE html>'.self::STYLE.'<form>'.$markup.'</form>', new RenderingContext(400, 300));
        $document = $session->getDocument();
        $control = $document->querySelector('input, textarea');

        $this->assertSame('green', $session->render()->getComputedStyle($control)['color']);
        $this->assertNotNull($session->submit($document->querySelector('form')));

        $session->setValue($control, $session->getValue($control), true);

        $this->assertSame('red', $session->render()->getComputedStyle($control)['color']);
        $this->assertNull($session->submit($document->querySelector('form')));
    }

    #[DataProvider('provideUneditedLengths')]
    public function testLengthConstraintsIgnoreValuesSetByTheApplication(string $markup)
    {
        $session = new HtmlRenderer()->createSession('<!DOCTYPE html>'.self::STYLE.'<form>'.$markup.'</form>', new RenderingContext(400, 300));
        $document = $session->getDocument();
        $control = $document->querySelector('input, textarea');
        $session->setValue($control, $session->getValue($control), true);
        $this->assertSame('red', $session->render()->getComputedStyle($control)['color']);
        $session->setValue($control, $session->getValue($control));

        $this->assertSame('green', $session->render()->getComputedStyle($control)['color']);
        $this->assertNotNull($session->submit($document->querySelector('form')));
    }

    #[DataProvider('provideUneditedLengths')]
    public function testStaticRenderingIgnoresLengthConstraints(string $markup)
    {
        $result = new HtmlRenderer()->render('<!DOCTYPE html>'.self::STYLE.$markup, new RenderingContext(400, 300));

        $this->assertSame('green', $result->getComputedStyle($result->getDocument()->querySelector('input, textarea'))['color']);
    }

    public static function provideUneditedLengths(): iterable
    {
        yield 'maximum length' => ['<input name="a" maxlength="2" value="abcdef">'];
        yield 'minimum length' => ['<input name="a" minlength="5" value="ab">'];
        yield 'textarea maximum length' => ['<textarea name="a" maxlength="2">abcdef</textarea>'];
        yield 'textarea minimum length' => ['<textarea name="a" minlength="5">ab</textarea>'];
    }

    #[DataProvider('provideEditedValues')]
    public function testEditedValuesAreSanitizedOnRead(string $markup, string $typed, string $expected, bool $valid)
    {
        $session = new HtmlRenderer()->createSession('<!DOCTYPE html>'.self::STYLE.'<form>'.$markup.'</form>', new RenderingContext(400, 300));
        $document = $session->getDocument();
        $input = $document->querySelector('input');
        $session->setValue($input, $typed, true);

        $this->assertSame($expected, $session->getValue($input));
        $this->assertSame($typed, $session->getEditedValue($input));
        $this->assertSame($valid ? 'green' : 'red', $session->render()->getComputedStyle($input)['color']);
        $this->assertSame($valid ? ['field' => $expected] : null, $session->submit($document->querySelector('form'))?->values);
    }

    public static function provideEditedValues(): iterable
    {
        yield 'email outer whitespace' => ['<input type="email" name="field">', ' a@b.c ', 'a@b.c', true];
        yield 'text line break' => ['<input name="field">', "x\ny", 'xy', true];
        yield 'unparsable number' => ['<input type="number" name="field">', 'abc', '', false];
        yield 'unparsable date' => ['<input type="date" name="field">', '2024-02-30', '', false];
        yield 'number' => ['<input type="number" name="field">', '4', '4', true];
        yield 'unparsable color' => ['<input type="color" name="field">', 'blue', '#000000', false];
        yield 'color' => ['<input type="color" name="field">', '#AABBCC', '#aabbcc', true];
    }

    #[DataProvider('provideHugeYears')]
    public function testYearsBeyondTheDateRangeAreNotValid(string $type, string $value, string $huge)
    {
        $session = new HtmlRenderer()->createSession('<!DOCTYPE html>'.self::STYLE.'<form><input name="field"></form>', new RenderingContext(400, 300));
        $document = $session->getDocument();
        $input = $document->querySelector('input');
        $input->setAttribute('type', $type);
        $input->setAttribute('value', $huge);

        $this->assertSame('', $session->getValue($input));
        $this->assertSame(['field' => ''], $session->submit($document->querySelector('form'))?->values);

        $input->setAttribute('min', $huge);
        $input->setAttribute('step', '2');
        $session->setValue($input, $value, true);

        $this->assertSame(['field' => $value], $session->submit($document->querySelector('form'))?->values);
        $this->assertSame('green', $session->render()->getComputedStyle($input)['color']);

        $session->setValue($input, $huge, true);

        $this->assertNull($session->submit($document->querySelector('form')));
        $this->assertSame('red', $session->render()->getComputedStyle($input)['color']);
    }

    public static function provideHugeYears(): iterable
    {
        $year = '99999999999999999999';
        yield 'date' => ['date', '1970-01-03', $year.'-01-01'];
        yield 'month' => ['month', '1970-03', $year.'-01'];
        yield 'week' => ['week', '1970-W03', $year.'-W01'];
        yield 'datetime' => ['datetime-local', '1970-01-01T00:02', $year.'-01-01T00:00'];
        yield 'first year past the range' => ['date', '1970-01-03', '275761-01-01'];
    }

    #[DataProvider('provideSteps')]
    public function testStepMismatchBlocksSubmission(string $markup, ?string $typed, bool $valid)
    {
        $session = new HtmlRenderer()->createSession('<!DOCTYPE html>'.self::STYLE.'<form>'.$markup.'</form>', new RenderingContext(400, 300));
        $document = $session->getDocument();
        $input = $document->querySelector('input');
        if (null !== $typed) {
            $session->setValue($input, $typed, true);
        }

        $this->assertSame($valid, null !== $session->submit($document->querySelector('form')));
        $this->assertSame($valid ? 'green' : 'red', $session->render()->getComputedStyle($input)['color']);
    }

    public static function provideSteps(): iterable
    {
        yield 'number off the minimum base' => ['<input type="number" name="n" step="2" min="1" value="2">', null, false];
        yield 'number on the minimum base' => ['<input type="number" name="n" step="2" min="1" value="3">', null, true];
        yield 'number base from the value attribute' => ['<input type="number" name="n" step="2" value="1">', '2', false];
        yield 'number on the value attribute base' => ['<input type="number" name="n" step="2" value="1">', '5', true];
        yield 'number default step' => ['<input type="number" name="n">', '1.5', false];
        yield 'number any step' => ['<input type="number" name="n" step="any">', '1.5', true];
        yield 'number invalid step uses default' => ['<input type="number" name="n" step="-1">', '1.5', false];
        yield 'number decimal step' => ['<input type="number" name="n" step="0.1">', '0.3', true];
        yield 'number small decimal step' => ['<input type="number" name="n" step="0.01" min="0.1">', '0.37', true];
        yield 'date step' => ['<input type="date" name="d" step="2" min="2024-01-01">', '2024-01-02', false];
        yield 'date on step' => ['<input type="date" name="d" step="2" min="2024-01-01">', '2024-01-03', true];
        yield 'date default base' => ['<input type="date" name="d" step="7">', '1970-01-08', true];
        yield 'date off default base' => ['<input type="date" name="d" step="7">', '1970-01-09', false];
        yield 'time default step' => ['<input type="time" name="t">', '12:00:30', false];
        yield 'time minute' => ['<input type="time" name="t">', '12:01', true];
        yield 'time seconds step' => ['<input type="time" name="t" step="30">', '12:00:30', true];
        yield 'time millisecond step' => ['<input type="time" name="t" step="0.5">', '12:00:30.5', true];
        yield 'time millisecond mismatch' => ['<input type="time" name="t" step="0.5">', '12:00:30.25', false];
        yield 'month step' => ['<input type="month" name="m" step="2" min="2024-01">', '2024-02', false];
        yield 'month on step' => ['<input type="month" name="m" step="2" min="2024-01">', '2024-03', true];
        yield 'month default base' => ['<input type="month" name="m" step="12">', '2024-01', true];
        yield 'week default base' => ['<input type="week" name="w" step="2">', '1970-W02', false];
        yield 'week on default base' => ['<input type="week" name="w" step="2">', '1970-W03', true];
        yield 'datetime default step' => ['<input type="datetime-local" name="d">', '2026-12-08T12:00:30', false];
        yield 'datetime minute' => ['<input type="datetime-local" name="d">', '2026-12-08T12:01', true];
        yield 'datetime step from minimum' => ['<input type="datetime-local" name="d" step="3600" min="2026-12-08T00:30">', '2026-12-08T12:30', true];
        yield 'empty value has no mismatch' => ['<input type="number" name="n" step="2" min="1">', null, true];
        yield 'range snaps to its step' => ['<input type="range" name="r" step="2" min="1">', '4', true];
    }
}
