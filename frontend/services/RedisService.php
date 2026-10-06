<?php

declare(strict_types=1);

namespace app\services;

use Predis\Client;
use Predis\ClientInterface;

final class RedisService
{
    /** A conexão só é aberta no primeiro comando, então registrar o cliente no container não conecta. */
    public static function connect(): ClientInterface
    {
        $database = getenv('REDIS_DATABASE');
        $parameters = [
            'scheme' => 'tcp',
            'host' => getenv('REDIS_HOST') ?: 'redis',
            'port' => (int) (getenv('REDIS_PORT') ?: 6379),
            // Banco 1: o 0 é o cache do catálogo do Serviço Acadêmico
            'database' => is_string($database) && $database !== '' ? (int) $database : 1,
            'timeout' => 3.0,
            'read_write_timeout' => 10.0
        ];
        $password = getenv('REDIS_PASSWORD');

        if (is_string($password) && $password !== '') {
            $parameters['password'] = $password;
        }

        return new Client($parameters);
    }
}
