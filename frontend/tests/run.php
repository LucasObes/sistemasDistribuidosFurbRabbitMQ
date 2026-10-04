<?php

declare(strict_types=1);

use app\models\User;
use app\services\CatalogService;
use app\services\EnrollmentService;
use app\services\PublisherService;
use app\services\RequestStoreService;

require __DIR__ . '/../vendor/autoload.php';

require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';

$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
    ++$checks;

    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $message);
    }
};

$rejects = static function (callable $action, string $message) use ($check): void {
    try {
        $action();
    } catch (InvalidArgumentException) {
        $check(true, $message);

        return;
    }

    $check(false, $message);
};

$publisher = new class implements PublisherService {
    public array $messages = [];
    public bool $fail = false;

    public function publish(array $message): void
    {
        $this->messages[] = $message;

        if ($this->fail) {
            throw new RuntimeException('BrokerService indisponível');
        }
    }
};

$store = new RequestStoreService(':memory:');
$service = new EnrollmentService($store, $publisher);
$student = new User();
$check(User::authenticate('2021000123', getenv('APP_DEMO_PASSWORD') ?: 'matricula123') instanceof User, 'login válido');
$check(User::authenticate('2021000123', 'senha-incorreta') === null, 'login inválido');
$check($student->validateAuthKey($student->getAuthKey()), 'sessão autenticada é renovável');
$check(!$student->validateAuthKey('invalid'), 'chave de sessão inválida');
$check(count(CatalogService::select(['CCP0031:A'])) === 1, 'catálogo');
$rejects(fn() => CatalogService::select([]), 'grade vazia');
$rejects(fn() => CatalogService::select(['INVALIDA:A']), 'turma inexistente');
$rejects(fn() => CatalogService::select([
    'CCP0031:A',
    'CCP0031:A'
]), 'turma repetida');
$rejects(fn() => CatalogService::select([['CCP0031:A']]), 'campo aninhado inválido');
$rejects(fn() => $store->reserve($student, ['CCP0031:A'], 'invalid', '2026/2'), 'token inválido');
$token = str_repeat('a', 64);
$request = $service->submit($student, [
    'CCP0031:A',
    'MAT0045:B'
], $token, '2026/2');
$check($request['status'] === 'AGUARDANDO', 'status após confirmação');
$check($request['protocolo'] === 'MAT-2026-2-000001', 'protocolo sequencial');
$check($publisher->messages[0]['aluno']['matricula'] === $student->matricula, 'aluno autenticado');
$check($publisher->messages[0]['aluno']['email'] === $student->email, 'e-mail para Java');
$repeat = $service->submit($student, [
    'MAT0045:B',
    'CCP0031:A'
], $token, '2026/2');
$check(
    $repeat['protocolo'] === $request['protocolo']
    && count($publisher->messages) === 1,
    'reenvio confirmado não republica'
);
$rejects(fn() => $service->submit($student, ['CCP0028:A'], $token, '2026/2'), 'mesmo token com outra grade');
$check($store->find($request['protocolo'], 'OUTRO-ALUNO') === null, 'isolamento por aluno');
$publisher->fail = true;

try {
    $service->submit($student, ['CCP0028:A'], str_repeat('b', 64), '2026/2');
} catch (RuntimeException) {
}

$pending = $store->history($student->matricula)[0];
$check($pending['status'] === 'PUBLICACAO_INCERTA', 'falha não indica sucesso');
$publisher->fail = false;
$retry = $service->submit($student, ['CCP0028:A'], str_repeat('b', 64), '2026/2');
$check($retry['protocolo'] === $pending['protocolo'] && $retry['status'] === 'AGUARDANDO', 'retry preserva protocolo');
$check($publisher->messages[1] === $publisher->messages[2], 'retry preserva mensagem e timestamp');
$result = [
    'protocolo' => $request['protocolo'],
    'semestre' => '2026/2',
    'aluno' => ['matricula' => $student->matricula],
    'disciplinasEfetivadas' => [
        [
            'codigo' => 'CCP0031',
            'turma' => 'A'
        ]
    ],
    'disciplinasRecusadas' => [
        [
            'codigo' => 'MAT0045',
            'turma' => 'B',
            'motivo' => 'SEM_VAGA'
        ]
    ],
    'efetivadoEm' => '2026-10-04T19:00:00-03:00'
];
$rejects(
    fn() => $store->result(
        array_replace(
            $result,
            ['semestre' => '2027/1']
        ),
        'matricula.efetivada'
    ),
    'semestre errado'
);
$rejects(
    fn() => $store->result(
        array_replace(
            $result,
            ['disciplinasRecusadas' => []]
        ),
        'matricula.efetivada'
    ),
    'resultado incompleto'
);
$rejects(fn() => $store->result($result, 'matricula.rejeitada'), 'routing key incompatível');
$store->result($result, 'matricula.efetivada');
$check($store->find($request['protocolo'])['status'] === 'PARCIAL', 'matrícula parcial');
$store->result($result, 'matricula.efetivada');
$check($store->find($request['protocolo'])['status'] === 'PARCIAL', 'resultado duplicado idempotente');
$store->mark($request['protocolo'], 'AGUARDANDO');
$check($store->find($request['protocolo'])['status'] === 'PARCIAL', 'confirmação tardia preserva resultado');
$full = [
    'protocolo' => $retry['protocolo'],
    'semestre' => '2026/2',
    'aluno' => ['matricula' => $student->matricula],
    'disciplinasEfetivadas' => [
        [
            'codigo' => 'CCP0028',
            'turma' => 'A'
        ]
    ],
    'disciplinasRecusadas' => [],
    'efetivadoEm' => date(DATE_ATOM)
];
$store->result($full, 'matricula.efetivada');
$check($store->find($retry['protocolo'])['status'] === 'EFETIVADA', 'matrícula integral');
$third = $service->submit($student, ['HUM0012:A'], str_repeat('c', 64), '2026/2');
$denied = [
    'protocolo' => $third['protocolo'],
    'semestre' => '2026/2',
    'aluno' => ['matricula' => $student->matricula],
    'disciplinasEfetivadas' => [],
    'disciplinasRecusadas' => [
        [
            'codigo' => 'HUM0012',
            'turma' => 'A',
            'motivo' => 'PENDENCIA_FINANCEIRA'
        ]
    ],
    'efetivadoEm' => date(DATE_ATOM)
];
$store->result($denied, 'matricula.rejeitada');
$check($store->find($third['protocolo'])['status'] === 'REJEITADA', 'matrícula rejeitada');
$check(count($store->history($student->matricula)) === 3, 'histórico sem duplicação');

echo "OK: $checks verificações de autenticação, validação, idempotência, falhas e resultados.\n";
