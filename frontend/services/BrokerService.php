<?php

declare(strict_types=1);

namespace app\services;

use PhpAmqpLib\Connection\AMQPStreamConnection;
use RuntimeException;

final class BrokerService
{
    public static function connect(): AMQPStreamConnection
    {
        $password = getenv('RABBITMQ_PASSWORD');

        if (!is_string($password) || $password === '') {
            throw new RuntimeException('Defina RABBITMQ_PASSWORD no ambiente do serviço.');
        }

        return new AMQPStreamConnection(
            getenv('RABBITMQ_HOST') ?: 'rabbitmq',
            (int) (getenv('RABBITMQ_PORT') ?: 5672),
            getenv('RABBITMQ_USER') ?: 'portal',
            $password,
            getenv('RABBITMQ_VHOST') ?: 'matricula',
            false,
            'AMQPLAIN',
            null,
            'en_US',
            3.0,
            10.0,
            null,
            false,
            0
        );
    }
}
