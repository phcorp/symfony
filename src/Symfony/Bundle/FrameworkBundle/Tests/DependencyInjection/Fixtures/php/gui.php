<?php

return function (Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator $container) {
    $container->services()->alias('test_gui_config', 'gui.config')->public();
    $container->extension('framework', [
        'gui' => [
            'app' => [
                'name' => 'Acme Notes',
                'id' => 'com.acme.notes',
                'version' => '%env(GUI_VERSION)%',
            ],
            'runtime' => [
                'mode' => 'system',
            ],
        ],
    ]);
};
