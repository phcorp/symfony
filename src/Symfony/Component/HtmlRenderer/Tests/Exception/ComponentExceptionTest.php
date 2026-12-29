<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Exception;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Exception\ExceptionInterface;
use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Exception\LengthException;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

class ComponentExceptionTest extends TestCase
{
    public function testAnInvalidViewportThrowsAnExceptionOfTheComponent()
    {
        try {
            new RenderingContext(0, 100);
            $this->fail('An empty viewport must be refused.');
        } catch (\InvalidArgumentException $e) {
            $this->assertInstanceOf(InvalidArgumentException::class, $e);
            $this->assertInstanceOf(ExceptionInterface::class, $e);
        }
    }

    public function testADocumentOverTheSizeLimitThrowsAnExceptionOfTheComponent()
    {
        try {
            (new HtmlRenderer(16))->createSession('<p>'.str_repeat('x', 64).'</p>', new RenderingContext(100, 100))->render();
            $this->fail('A document over the size limit must be refused.');
        } catch (\LengthException $e) {
            $this->assertInstanceOf(LengthException::class, $e);
            $this->assertInstanceOf(ExceptionInterface::class, $e);
        }
    }
}
