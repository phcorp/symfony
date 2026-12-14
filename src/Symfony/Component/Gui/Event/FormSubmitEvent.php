<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Gui\Event;

use Symfony\Component\Gui\Html\HtmlWidget;
use Symfony\Component\Tui\Event\AbstractEvent;

/**
 * Dispatched when a form of an HTML document is submitted, with the values of its controls.
 *
 * @experimental
 */
final class FormSubmitEvent extends AbstractEvent
{
    /**
     * @param array<int|string, string|list<string>> $values    By control name, like $_POST: a name ending with [] collects a list
     * @param \Dom\Element|null                      $submitter The button that submitted it, if any
     * @param string                                 $action    The action of the form, or the formaction of its button
     * @param 'get'|'post'|'dialog'                  $method    The method of the form, or the formmethod of its button
     */
    public function __construct(
        HtmlWidget $target,
        private readonly \Dom\Element $form,
        private readonly array $values,
        private readonly ?\Dom\Element $submitter = null,
        private readonly string $action = '',
        private readonly string $method = 'get',
    ) {
        parent::__construct($target);
    }

    public function getForm(): \Dom\Element
    {
        return $this->form;
    }

    /**
     * @return array<int|string, string|list<string>>
     */
    public function getValues(): array
    {
        return $this->values;
    }

    public function getSubmitter(): ?\Dom\Element
    {
        return $this->submitter;
    }

    public function getAction(): string
    {
        return $this->action;
    }

    /**
     * @return 'get'|'post'|'dialog'
     */
    public function getMethod(): string
    {
        return $this->method;
    }
}
