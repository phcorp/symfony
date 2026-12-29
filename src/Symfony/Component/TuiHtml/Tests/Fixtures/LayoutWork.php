<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Fixtures;

use Symfony\Component\HtmlRenderer\Layout\LayoutBudget;
use Symfony\Component\TuiHtml\Html\HtmlView;

/**
 * The work the layout of a view counted: a count to bound, which a loaded machine does not stretch like time.
 */
final class LayoutWork
{
    /**
     * The counts of the last layout of the document of the view.
     */
    public static function of(HtmlView $view): LayoutBudget
    {
        $session = $view->getSession();
        $budget = (new \ReflectionProperty($session, 'frame'))->getValue($session)?->budget;
        \assert($budget instanceof LayoutBudget);

        return $budget;
    }
}
