<?php

use app\bootstrap\InjecaoDependenciaBootstrap;
use app\models\User;
use yii\log\FileTarget;

$key = getenv('APP_COOKIE_KEY') ?: trim((string) @file_get_contents(__DIR__ . '/../runtime/cookie.key'));

if ($key === '') {
    throw new RuntimeException('Inicie o portal pelo Docker para gerar a chave de cookies.');
}

return [
    'id' => 'portal-matricula',
    'name' => 'Portal de Matrícula',
    'basePath' => dirname(__DIR__),
    'language' => 'pt-BR',
    'timeZone' => 'America/Sao_Paulo',
    'bootstrap' => [InjecaoDependenciaBootstrap::class, 'log'],
    'components' => [
        'request' => ['cookieValidationKey' => $key],
        'user' => [
            'identityClass' => User::class,
            'enableAutoLogin' => false,
            'loginUrl' => ['site/login']
        ],
        'session' => [
            'timeout' => 3600,
            'cookieParams' => [
                'httpOnly' => true,
                'sameSite' => 'Lax'
            ]
        ],
        'errorHandler' => ['errorAction' => 'site/error'],
        'log' => [
            'targets' => [
                [
                    'class' => FileTarget::class,
                    'levels' => [
                        'error',
                        'warning'
                    ]
                ]
            ]
        ],
        'urlManager' => [
            'enablePrettyUrl' => true,
            'showScriptName' => false,
            'rules' => [
                '' => 'site/index',
                'entrar' => 'site/login',
                'sair' => 'site/logout',
                'solicitar' => 'site/submit',
                'solicitacoes' => 'site/history',
                'protocolo/<protocolo:[A-Z0-9-]+>' => 'site/protocol',
                'cadastro' => 'site/register',
                'health' => 'site/health',
            ],
        ],
    ],
    'params' => require __DIR__ . '/params.php',
];
