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

use Symfony\Component\Gui\Application;
use Symfony\Component\Gui\Config\AppConfig;

return static function (ContainerConfigurator $container) {
    $container->services()
        ->set('gui.config', AppConfig::class)
            ->args([
                param('.gui.config'),
                param('kernel.project_dir'),
            ])
        ->alias(AppConfig::class, 'gui.config')

        // Connects to the host that started the process, if any, when first used
        ->set('gui.application', Application::class)
            ->lazy()
            ->args([
                null,
                tagged_iterator('gui.widget_mapper'),
            ])
        ->alias(Application::class, 'gui.application')
    ;
};
