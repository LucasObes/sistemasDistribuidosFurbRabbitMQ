<?php

use app\bootstrap\InjecaoDependenciaBootstrap;

return [
    'id' => 'portal-console',
    'basePath' => dirname(__DIR__),
    'controllerNamespace' => 'app\commands',
    'bootstrap' => [InjecaoDependenciaBootstrap::class],
    'timeZone' => 'America/Sao_Paulo',
    'params' => require __DIR__ . '/params.php',
];
