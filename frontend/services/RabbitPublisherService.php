<?php

declare(strict_types=1);

namespace app\services;

use PhpAmqpLib\Message\AMQPMessage;
use RuntimeException;

final class RabbitPublisherService implements PublisherService
{
    public function publish(array $message): void
    {
        $connection = BrokerService::connect();

        try {
            $channel = $connection->channel();
            $confirmed = false;
            $returned = false;
            $channel->set_ack_handler(static function () use (&$confirmed): void {
                $confirmed = true;
            });

            $channel->set_nack_handler(static function (): void {
                throw new RuntimeException('Publicação recusada pelo broker.');
            });

            $channel->set_return_listener(static function () use (&$returned): void {
                $returned = true;
            });

            $channel->confirm_select();
            $amqpMessage = new AMQPMessage(
                json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                [
                    'content_type' => 'application/json',
                    'delivery_mode' => 2,
                    'message_id' => $message['protocolo'],
                    'type' => 'matricula.solicitada',
                    'timestamp' => time(),
                ]
            );
            $channel->basic_publish($amqpMessage, 'matricula.eventos', 'matricula.solicitada', true);
            $channel->wait_for_pending_acks_returns(5.0);

            if (!$confirmed || $returned) {
                throw new RuntimeException('A mensagem não foi confirmada ou não encontrou fila de destino.');
            }
        } finally {
            $connection->close();
        }
    }
}
