<?php

/** Explicit local smoke test: simulates ONE academic result for the given demo protocol. */

declare(strict_types=1);

use app\bootstrap\InjecaoDependenciaBootstrap;
use app\models\User;
use app\services\BrokerService;
use app\services\EnrollmentService;
use app\services\RequestStoreService;
use PhpAmqpLib\Message\AMQPMessage;

require __DIR__ . '/../vendor/autoload.php';

require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';

(new InjecaoDependenciaBootstrap())->bootstrap(null);

if (($argv[1] ?? '') === '--demo-request') {
    if (getenv('RABBITMQ_USER') !== 'portal') {
        throw new RuntimeException('Execute a solicitação de teste no frontend.');
    }

    // Aluno e catálogo reais: Serviço de Usuários e Serviço Acadêmico.
    // Sem matrícula no argumento, usa o aluno de demonstração.
    $matricula = $argv[2] ?? '2021000123';
    $student = User::findIdentity($matricula)
    ?? throw new RuntimeException('Aluno ' . $matricula . ' não encontrado no Serviço de Usuários.');
    $request = Yii::$container->get(EnrollmentService::class)->submit(
        $student,
        [
            'CCP0031:A',
            'MAT0045:B'
        ],
        bin2hex(random_bytes(32)),
        getenv('APP_SEMESTER') ?: '2026/2'
    );

    echo $request['protocolo'] . PHP_EOL;

    exit(0);
}

if (($argv[1] ?? '') !== '--demo-result' || !isset($argv[2])) {
    fwrite(
        STDERR,
        "Uso: php tests/broker.php --demo-request [MATRICULA] (frontend) "
        . "ou --demo-result MAT-2026-2-000001 (academic-simulator)\n"
        . "Cria dados SOMENTE para o aluno de demonstração.\n"
    );

    exit(1);
}

$store = Yii::$container->get(RequestStoreService::class);
$request = $store->find($argv[2], '2021000123');

if (!$request || $request['status'] !== 'AGUARDANDO') {
    throw new RuntimeException('O teste exige um protocolo pendente do aluno de demonstração.');
}

// This explicit simulator runs with the academic service credentials, never the Portal's.
$academicPassword = getenv('RABBITMQ_ACADEMICO_PASSWORD');

if (!is_string($academicPassword) || $academicPassword === '') {
    throw new RuntimeException('Execute o simulador com RABBITMQ_ACADEMICO_PASSWORD.');
}

putenv('RABBITMQ_USER=academico');

putenv('RABBITMQ_PASSWORD=' . $academicPassword);
$connection = BrokerService::connect();
$channel = $connection->channel();
$held = [];
$target = null;

try {
    // Do not acknowledge requests belonging to anyone else.

    for ($i = 0; $i < 100; $i++) {
        $message = $channel->basic_get('matricula.solicitacoes', false);

        if (!$message) {
            break;
        }

        if ($message->get('message_id') === $request['protocolo']) {
            $target = $message;
            break;
        }

        $held[] = $message;
    }

    foreach ($held as $message) {
        $message->nack(false, true);
    }

    if (!$target) {
        throw new RuntimeException('A solicitação não foi encontrada no broker.');
    }

    $payload = json_decode($target->getBody(), true, 512, JSON_THROW_ON_ERROR);

    if (
        (int) $target->get('delivery_mode') !== 2 || $target->getRoutingKey() !== 'matricula.solicitada'
        || $payload !== json_decode($request['payload'], true, 512, JSON_THROW_ON_ERROR)
    ) {
        throw new RuntimeException('Payload ou propriedades AMQP divergentes.');
    }

    $accepted = [$payload['disciplinas'][0]];
    $denied = array_map(
        static fn(array $item): array => $item + ['motivo' => 'SEM_VAGA'],
        array_slice(
            $payload['disciplinas'],
            1
        )
    );
    $result = [
        'protocolo' => $payload['protocolo'],
        'semestre' => $payload['semestre'],
        'aluno' => ['matricula' => $payload['aluno']['matricula']],
        'disciplinasEfetivadas' => $accepted,
        'disciplinasRecusadas' => $denied,
        'efetivadoEm' => (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format(DATE_ATOM)
    ];
    $confirmed = false;
    $returned = false;
    $channel->confirm_select();
    $channel->set_ack_handler(static function () use (&$confirmed): void {
        $confirmed = true;
    });

    $channel->set_nack_handler(static function (): void {
        throw new RuntimeException('NACK');
    });

    $channel->set_return_listener(static function () use (&$returned): void {
        $returned = true;
    });

    $channel->basic_publish(new AMQPMessage(json_encode($result, JSON_THROW_ON_ERROR), [
        'content_type' => 'application/json',
        'delivery_mode' => 2,
        'message_id' => $request['protocolo'],
    ]), 'matricula.eventos', 'matricula.efetivada', true);
    $channel->wait_for_pending_acks_returns(5.0);

    if (!$confirmed || $returned) {
        throw new RuntimeException('Resultado de teste não confirmado.');
    }

    $target->ack();
    $expected = $denied ? 'PARCIAL' : 'EFETIVADA';
    $deadline = microtime(true) + 10;

    do {
        if ($store->find($request['protocolo'])['status'] === $expected) {
            echo "OK: solicitação persistente, JSON, routing key, confirmação "
                . "e projeção do resultado $expected pelo worker.\n";

            exit(0);
        }

        usleep(100000);
    } while (microtime(true) < $deadline);

    throw new RuntimeException('O worker não projetou o resultado no prazo.');
} finally {
    $connection->close();
}
