<?php

declare(strict_types=1);

use app\services\BrokerService;
use PhpAmqpLib\Exception\AMQPProtocolChannelException;
use PhpAmqpLib\Message\AMQPMessage;

require __DIR__ . '/../vendor/autoload.php';

require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';

if (getenv('RABBITMQ_USER') !== 'portal') {
    throw new RuntimeException('Execute este teste no container frontend com o usuário portal.');
}

$checks = 0;

foreach (
    [
        'leitura',
        'resultado'
    ] as $operation
) {
    $connection = BrokerService::connect();
    $denied = false;

    try {
        $channel = $connection->channel();

        if ($operation === 'leitura') {
            $channel->basic_get('matricula.notificacoes', true);
        } else {
            $channel->confirm_select();
            $channel->basic_publish(
                new AMQPMessage(
                    '{}',
                    ['delivery_mode' => 2]
                ),
                'matricula.eventos',
                'matricula.efetivada',
                true
            );
            $channel->wait_for_pending_acks_returns(5.0);
        }
    } catch (AMQPProtocolChannelException $error) {
        if ($error->getCode() !== 403) {
            throw $error;
        }

        $denied = true;
    } finally {
        $connection->close();
    }

    if (!$denied) {
        throw new RuntimeException('O usuário portal recebeu acesso indevido: ' . $operation);
    }

    ++$checks;
}

echo "OK: $checks verificações de acesso real; portal não consome notificações nem publica resultados.\n";
