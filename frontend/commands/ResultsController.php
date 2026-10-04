<?php

declare(strict_types=1);

namespace app\commands;

use app\services\BrokerService;
use app\services\RequestStoreService;
use InvalidArgumentException;
use JsonException;
use PhpAmqpLib\Message\AMQPMessage;
use Throwable;
use yii\base\Module;
use yii\console\Controller;

final class ResultsController extends Controller
{
    public function __construct(
        string $id,
        Module $module,
        private RequestStoreService $store,
        array $config = []
    ) {
        parent::__construct($id, $module, $config);
    }

    public function actionListen(): int
    {
        $connection = BrokerService::connect();
        $channel = $connection->channel();
        $channel->basic_qos(0, 1, false);
        $store = $this->store;
        $channel->basic_consume(
            'matricula.portal.resultados',
            '',
            false,
            false,
            false,
            false,
            static function (AMQPMessage $message) use ($store): void {
                try {
                    $data = json_decode($message->getBody(), true, 512, JSON_THROW_ON_ERROR);

                    if (!is_array($data)) {
                        throw new InvalidArgumentException('JSON de resultado inválido.');
                    }

                    $store->result($data, $message->getRoutingKey());
                    $message->ack();
                } catch (InvalidArgumentException | JsonException $error) {
                    fwrite(STDERR, 'Resultado inválido enviado à DLQ: ' . $error->getMessage() . PHP_EOL);
                    $message->reject(false);
                } catch (Throwable $error) {
                    // RabbitMQ 4.3 accounts for reject, delays retry and moves failures to the DLQ.
                    $message->reject(true);

                    fwrite(STDERR, 'Nova tentativa de resultado: ' . $error->getMessage() . PHP_EOL);
                }
            }
        );
        $this->stdout("Acompanhando resultados de matrícula.\n");

        try {
            while ($channel->is_consuming()) {
                $channel->wait();
            }
        } finally {
            $connection->close();
        }

        return 0;
    }
}
