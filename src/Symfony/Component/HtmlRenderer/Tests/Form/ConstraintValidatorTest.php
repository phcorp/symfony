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
use Symfony\Component\HtmlRenderer\Form\ConstraintValidator;
use Symfony\Component\HtmlRenderer\Form\ControlState;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ConstraintValidatorTest extends TestCase
{
    public function testDisabledFieldsetExemptsOnlyItsFirstLegend()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><fieldset disabled><legend><input id="allowed"></legend><input id="disabled"><legend><input id="also-disabled"></legend></fieldset>');
        $this->assertFalse(ControlState::isDisabled($document->getElementById('allowed')));
        $this->assertTrue(ControlState::isDisabled($document->getElementById('disabled')));
        $this->assertTrue(ControlState::isDisabled($document->getElementById('also-disabled')));
    }

    public function testTextConstraintsUseDocumentAttributes()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><input type="email" required multiple>');
        $element = $document->querySelector('input');
        $this->assertSame([false, null], ConstraintValidator::text($element, 'email', ''));
        $this->assertSame([false, null], ConstraintValidator::text($element, 'email', 'invalid'));
        $this->assertSame([true, null], ConstraintValidator::text($element, 'email', 'a@example.org,b@example.org'));
    }

    public function testDateAndNumberRangesPreserveValidationRules()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><input min="2024-01-01" max="2024-12-31">');
        $element = $document->querySelector('input');
        $this->assertSame([true, true], ConstraintValidator::text($element, 'date', '2024-02-29'));
        $this->assertSame([false, null], ConstraintValidator::text($element, 'date', '2024-02-30'));
        $this->assertSame([false, false], ConstraintValidator::text($element, 'date', '2025-01-01'));
    }

    #[DataProvider('providePatternConstraints')]
    public function testPatternConstraintsApplyOnlyToSupportedInputs(string $markup, string $value, bool $valid)
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html>'.$markup);
        $this->assertSame([$valid, null], ConstraintValidator::control($document->querySelector('input, textarea'), $value));
    }

    public static function providePatternConstraints(): iterable
    {
        yield 'empty pattern rejects nonempty text' => ['<input pattern="">', 'hello', false];
        yield 'empty pattern accepts optional empty text' => ['<input pattern="">', '', true];
        yield 'invalid pattern ignored' => ['<input pattern="[">', 'hello', true];
        yield 'number ignores pattern' => ['<input type="number" pattern="[A-Z]+">', '12', true];
        yield 'date ignores pattern' => ['<input type="date" pattern="[A-Z]+">', '2026-12-08', true];
        yield 'textarea ignores input type' => ['<textarea type="email"></textarea>', 'hello', true];
        yield 'textarea ignores pattern' => ['<textarea pattern="[A-Z]+"></textarea>', 'hello', true];
        yield 'unknown input type uses text' => ['<input type="unknown" pattern="[A-Z]+">', 'hello', false];
        yield 'search uses pattern' => ['<input type="search" pattern="[A-Z]+">', 'hello', false];
        yield 'telephone uses pattern' => ['<input type="tel" pattern="[0-9]+">', 'hello', false];
        yield 'email uses pattern' => ['<input type="email" pattern=".+@example.org">', 'a@example.net', false];
        yield 'URL uses pattern' => ['<input type="url" pattern="https://.+">', 'http://example.org', false];
        yield 'password uses pattern' => ['<input type="password" pattern="[A-Z]+">', 'hello', false];
    }

    #[DataProvider('provideLengthConstraints')]
    public function testLengthConstraintsApplyOnlyToTextControls(string $markup, string $value, bool $valid)
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html>'.$markup);
        $this->assertSame([$valid, null], ConstraintValidator::control($document->querySelector('input, textarea'), $value));
    }

    public static function provideLengthConstraints(): iterable
    {
        yield 'number ignores minlength' => ['<input type="number" minlength="3">', '12', true];
        yield 'number ignores maxlength' => ['<input type="number" maxlength="1">', '12', true];
        yield 'date ignores length' => ['<input type="date" maxlength="1">', '2026-12-08', true];
        yield 'textarea uses minlength' => ['<textarea minlength="3"></textarea>', 'ab', false];
        yield 'textarea uses maxlength' => ['<textarea maxlength="1"></textarea>', 'ab', false];
        yield 'text uses minlength' => ['<input minlength="3">', 'ab', false];
        yield 'text uses maxlength' => ['<input maxlength="1">', 'ab', false];
        yield 'unknown input type uses text' => ['<input type="unknown" minlength="3">', 'ab', false];
        foreach (['input', 'textarea'] as $tag) {
            $end = 'textarea' === $tag ? '</textarea>' : '';
            yield $tag.' supplementary character meets minimum' => ['<'.$tag.' minlength="2">'.$end, '😀', true];
            yield $tag.' supplementary character exceeds maximum' => ['<'.$tag.' maxlength="1">'.$end, '😀', false];
            yield $tag.' supplementary character fits maximum' => ['<'.$tag.' maxlength="2">'.$end, '😀', true];
            yield $tag.' combining sequence uses two units' => ['<'.$tag.' minlength="2">'.$end, "e\u{0301}", true];
        }
    }

    #[DataProvider('provideTimeRanges')]
    #[DataProvider('provideExtendedYearRanges')]
    public function testTemporalRangesUseNormalizedFields(string $type, string $min, string $max, string $value, bool $valid)
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><input>');
        $element = $document->querySelector('input');
        $element->setAttribute('type', $type);
        $element->setAttribute('min', $min);
        $element->setAttribute('max', $max);
        $element->setAttribute('step', 'any');
        $this->assertSame([$valid, $valid], ConstraintValidator::control($element, $value));
    }

    public static function provideTimeRanges(): iterable
    {
        yield 'minimum with seconds' => ['time', '12:00:00', '', '12:00', true];
        yield 'maximum without seconds' => ['time', '', '12:00', '12:00:00', true];
        yield 'minimum with milliseconds' => ['time', '12:00:00.000', '', '12:00', true];
        yield 'maximum without milliseconds' => ['time', '', '12:00:00', '12:00:00.000', true];
        yield 'minimum with padded fraction' => ['time', '12:00:00.100', '', '12:00:00.1', true];
        yield 'maximum with short fraction' => ['time', '', '12:00:00.1', '12:00:00.100', true];
        yield 'below minimum' => ['time', '12:00:00.1', '', '12:00:00.099', false];
        yield 'above maximum' => ['time', '', '12:00:00.1', '12:00:00.101', false];
        yield 'overnight early' => ['time', '23:00', '01:00', '00:30', true];
        yield 'overnight late' => ['time', '23:00', '01:00', '23:30', true];
        yield 'overnight lower endpoint' => ['time', '23:00', '01:00', '23:00', true];
        yield 'overnight upper endpoint' => ['time', '23:00', '01:00', '01:00', true];
        yield 'outside overnight range' => ['time', '23:00', '01:00', '12:00', false];
        yield 'datetime minimum with seconds' => ['datetime-local', '2026-12-08T12:00:00', '', '2026-12-08T12:00', true];
        yield 'datetime maximum without seconds' => ['datetime-local', '', '2026-12-08T12:00', '2026-12-08T12:00:00', true];
        yield 'datetime range does not wrap' => ['datetime-local', '2026-12-08T23:00', '2026-12-08T01:00', '2026-12-08T00:30', false];
    }

    public static function provideExtendedYearRanges(): iterable
    {
        foreach (['date' => '-01-01', 'month' => '-01', 'week' => '-W01', 'datetime-local' => '-01-01T12:00'] as $type => $suffix) {
            yield $type.' above four-digit minimum' => [$type, '9999'.$suffix, '', '10000'.$suffix, true];
            yield $type.' below five-digit minimum' => [$type, '10000'.$suffix, '', '9999'.$suffix, false];
            yield $type.' below five-digit maximum' => [$type, '', '10000'.$suffix, '9999'.$suffix, true];
            yield $type.' above four-digit maximum' => [$type, '', '9999'.$suffix, '10000'.$suffix, false];
            yield $type.' padded minimum' => [$type, '02026'.$suffix, '', '2026'.$suffix, true];
            yield $type.' padded maximum' => [$type, '', '02026'.$suffix, '2026'.$suffix, true];
            yield $type.' six-digit year' => [$type, '99999'.$suffix, '', '100000'.$suffix, true];
        }
        yield 'valid week 53 minimum' => ['week', '2020-W53', '', '2020-W52', false];
        yield 'valid week 53 maximum' => ['week', '', '2020-W53', '2021-W01', false];
    }

    #[DataProvider('provideInvalidWeekBounds')]
    public function testInvalidWeekBoundsAreIgnored(string $min, string $max, string $value)
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><input type="week">');
        $element = $document->querySelector('input');
        $element->setAttribute('min', $min);
        $element->setAttribute('max', $max);

        $this->assertSame([true, null], ConstraintValidator::control($element, $value));
    }

    public static function provideInvalidWeekBounds(): iterable
    {
        yield 'invalid week 53 minimum' => ['2021-W53', '', '2021-W52'];
        yield 'invalid week 53 maximum' => ['', '2021-W53', '2022-W01'];
        yield 'extended invalid week 53 minimum' => ['40000-W53', '', '40000-W52'];
        yield 'extended invalid week 53 maximum' => ['', '40000-W53', '40001-W01'];
    }

    #[DataProvider('provideCalendarDates')]
    public function testCalendarDatesUseTheGregorianCycle(string $type, string $value, bool $valid)
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><input>');
        $element = $document->querySelector('input');
        $element->setAttribute('type', $type);

        $this->assertSame([$valid, null], ConstraintValidator::control($element, $value));
    }

    public static function provideCalendarDates(): iterable
    {
        yield 'extended leap year' => ['date', '40000-02-29', true];
        yield 'extended common century' => ['date', '40100-02-29', false];
        yield 'extended ordinary leap year' => ['date', '40004-02-29', true];
        yield 'extended common year' => ['date', '40001-02-29', false];
        yield 'invalid month' => ['date', '40000-13-01', false];
        yield 'invalid day' => ['date', '40000-04-31', false];
        yield 'extended leap datetime' => ['datetime-local', '40000-02-29T12:00', true];
        yield 'extended common datetime' => ['datetime-local', '40100-02-29T12:00', false];
        yield 'zero date year' => ['date', '0000-01-01', false];
        yield 'zero datetime year' => ['datetime-local', '0000-01-01T12:00', false];
        yield 'zero month year' => ['month', '0000-01', false];
        yield 'zero week year' => ['week', '0000-W01', false];
        yield 'ordinary year with week 53' => ['week', '2015-W53', true];
        yield 'leap year without week 53' => ['week', '2016-W53', false];
        yield 'leap year with week 53' => ['week', '2020-W53', true];
        yield 'ordinary year without week 53' => ['week', '2021-W53', false];
        yield 'later year with week 53' => ['week', '2026-W53', true];
        yield 'common century without week 53' => ['week', '2100-W53', false];
        yield 'leap century without week 53' => ['week', '2400-W53', false];
        yield 'extended year without week 53' => ['week', '40000-W53', false];
        yield 'extended year with week 53' => ['week', '40004-W53', true];
        yield 'padded year without week 53' => ['week', '02021-W53', false];
        yield 'padded year with week 53' => ['week', '02020-W53', true];
        yield 'last ordinary week' => ['week', '2021-W52', true];
        yield 'week 54 is invalid' => ['week', '2020-W54', false];
    }

    #[DataProvider('provideSessionConstraints')]
    public function testSessionSubmissionAndValidityStyleFollowConstraints(string $markup, string $value, bool $valid)
    {
        $session = new HtmlRenderer()->createSession('<style>:valid{color:green}:invalid{color:red}</style><form>'.$markup.'</form>', new RenderingContext(400, 300));
        $document = $session->getDocument();
        $element = $document->querySelector('input, textarea');
        $session->setValue($element, $value, true);

        $this->assertSame($valid, null !== $session->submit($document->querySelector('form')));
        $this->assertSame($valid ? 'green' : 'red', $session->render()->getComputedStyle($element)['color']);
    }

    public static function provideSessionConstraints(): iterable
    {
        yield 'overflowed minimum' => ['<input type="number" min="1e999">', '1', true];
        yield 'overflowed maximum' => ['<input type="number" max="-1e999">', '1', true];
        yield 'overflowed number' => ['<input type="number">', '1e999', false];
        yield 'empty pattern' => ['<input pattern="">', 'hello', false];
        yield 'number ignores pattern' => ['<input type="number" pattern="[A-Z]+">', '12', true];
        yield 'textarea ignores pattern' => ['<textarea pattern="[A-Z]+"></textarea>', 'hello', true];
        yield 'number ignores minlength' => ['<input type="number" minlength="3">', '12', true];
        yield 'equivalent times' => ['<input type="time" min="12:00:00">', '12:00', true];
        yield 'equivalent date times' => ['<input type="datetime-local" max="2026-12-08T12:00">', '2026-12-08T12:00:00', true];
        yield 'overnight range' => ['<input type="time" min="23:00" max="01:00">', '00:30', true];
        yield 'outside overnight range' => ['<input type="time" min="23:00" max="01:00">', '12:00', false];
        yield 'extended year above minimum' => ['<input type="date" min="9999-01-01">', '10000-01-01', true];
        yield 'extended year below minimum' => ['<input type="date" min="10000-01-01">', '9999-01-01', false];
        yield 'extended year below maximum' => ['<input type="date" max="10000-01-01">', '9999-01-01', true];
        yield 'six-digit year' => ['<input type="date" min="99999-01-01">', '100000-01-01', true];
        yield 'invalid week' => ['<input type="week" required>', '2021-W53', false];
        yield 'valid week 53' => ['<input type="week" required>', '2020-W53', true];
        yield 'invalid week minimum' => ['<input type="week" min="2021-W53">', '2021-W52', true];
        yield 'invalid week maximum' => ['<input type="week" max="2021-W53">', '2022-W01', true];
    }
}
