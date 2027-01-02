<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Symfony\Component\Gui\Command\BuildCommand;

return static function (ContainerConfigurator $container) {
    $container->services()
        ->set('console.command.gui_build', BuildCommand::class)
            ->args([
                service('gui.config'),
                param('kernel.project_dir'),
            ])
            ->tag('console.command')
    ;
};
