<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Exception;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Exception\ExceptionInterface as HtmlRendererExceptionInterface;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\TuiHtml\Exception\ExceptionInterface;
use Symfony\Component\TuiHtml\Exception\InvalidArgumentException;
use Symfony\Component\TuiHtml\Exception\LengthException;
use Symfony\Component\TuiHtml\Exception\LogicException;
use Symfony\Component\TuiHtml\Exception\RenderException;
use Symfony\Component\TuiHtml\Exception\UnexpectedValueException;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Style\CellSize;

final class ExceptionInterfaceTest extends TestCase
{
    public function testComponentExceptionsExtendSplAndImplementOnlyTheInterfaceOfTheComponent()
    {
        foreach ([InvalidArgumentException::class => \InvalidArgumentException::class, LengthException::class => \LengthException::class, LogicException::class => \LogicException::class, UnexpectedValueException::class => \UnexpectedValueException::class, RenderException::class => \RuntimeException::class] as $class => $spl) {
            $this->assertContains(ExceptionInterface::class, class_implements($class), $class);
            $this->assertNotContains(HtmlRendererExceptionInterface::class, class_implements($class), $class);
            $this->assertContains($spl, class_parents($class), $class);
        }
    }

    public function testThrownExceptionsAreThoseOfTheComponent()
    {
        try {
            new CellSize(0, 0);
            $this->fail('A cell has a size.');
        } catch (ExceptionInterface $e) {
            $this->assertInstanceOf(InvalidArgumentException::class, $e);
        }
        try {
            (new DisplayListRenderer())->render(new DisplayList([['type' => 'pop-mask']]), 1, 1);
            $this->fail('A mask group closes the group it opened.');
        } catch (ExceptionInterface $e) {
            $this->assertInstanceOf(UnexpectedValueException::class, $e);
        }
    }
}
