<?php

declare(strict_types=1);

use app\models\User;
use app\services\AcademicApiService;
use app\services\CatalogService;
use app\services\EnrollmentService;
use app\services\PublisherService;
use app\services\RedisService;
use app\services\RequestStoreService;
use app\services\UserApiService;
use app\services\WeekScheduleService;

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

$api = new class implements AcademicApiService {
    public bool $offline = false;

    public function turmas(string $semester): array
    {
        if ($this->offline) {
            throw new RuntimeException('Serviço Acadêmico indisponível');
        }

        $turma = static fn(string $codigo, string $turma, string $dia, int $ocupadas): array => [
            'disciplina' => $codigo,
            'nome' => 'Disciplina ' . $codigo,
            'turma' => $turma,
            'semestre' => $semester,
            'creditos' => 4,
            'area' => 'Computação',
            'preRequisitos' => [],
            'diaSemana' => $dia,
            'horaInicio' => '19:00',
            'horaFim' => '20:40',
            'vagas' => 10,
            'ocupadas' => $ocupadas,
            'vagasDisponiveis' => 10 - $ocupadas
        ];

        return [
            $turma('CCP0031', 'A', 'Monday', 8),
            $turma('MAT0045', 'B', 'Tuesday', 10),
            $turma('CCP0028', 'A', 'Thursday', 3),
            $turma('HUM0012', 'A', 'Saturday', 0)
        ];
    }
};

// Redis real com um prefixo único, apagado no fim: não toca nas solicitações do portal.
$redis = RedisService::connect();
$prefix = 'teste:' . bin2hex(random_bytes(6)) . ':';

register_shutdown_function(static function () use ($redis, $prefix): void {
    $keys = $redis->keys($prefix . '*');

    if ($keys) {
        $redis->del($keys);
    }
});

$catalog = new CatalogService($api, $redis, $prefix);
$store = new RequestStoreService($redis, $prefix);
$service = new EnrollmentService($store, $publisher, $catalog);

// Serviço de Usuários simulado: só o aluno de demonstração, com a senha de demonstração
$users = new class implements UserApiService {
    public const STUDENT = [
        'matricula' => '2021000123',
        'usuario' => '2021000123',
        'nome' => 'Ana Souza',
        'email' => 'aluno@example.com',
        'curso' => 'CCO'
    ];

    public function register(string $username, string $password, string $email): array
    {
        if ($username === self::STUDENT['usuario']) {
            throw new InvalidArgumentException('Este usuário já está em uso. Escolha outro.');
        }

        return ['matricula' => '2026000004', 'usuario' => $username, 'nome' => $username, 'email' => $email]
        + self::STUDENT;
    }

    public function authenticate(string $username, string $password): ?array
    {
        return $username === self::STUDENT['usuario'] && $password === 'matricula123' ? self::STUDENT : null;
    }

    public function find(string $matricula): ?array
    {
        return $matricula === self::STUDENT['matricula'] ? self::STUDENT : null;
    }
};

Yii::$container->set(UserApiService::class, $users);
$student = User::authenticate('2021000123', 'matricula123');
$check($student instanceof User && $student->email === 'aluno@example.com', 'login válido');
$check(User::authenticate('2021000123', 'senha-incorreta') === null, 'login inválido');
$check(User::authenticate('inexistente', 'matricula123') === null, 'usuário inexistente');
$check(User::findIdentity('2021000123')?->nome === 'Ana Souza', 'identidade buscada na API');
$check(User::findIdentity('9999999999') === null, 'identidade inexistente');
$check($student->initials() === 'AS', 'iniciais do avatar');
$newcomer = User::fromApi($users->register('maria.silva', 'segredo', 'maria@example.com'));
$check($newcomer->matricula === '2026000004' && $newcomer->usuario === 'maria.silva', 'cadastro devolve a matrícula');
$rejects(fn() => $users->register('2021000123', 'segredo', 'x@example.com'), 'usuário em uso');
$check($student->validateAuthKey($student->getAuthKey()), 'sessão autenticada é renovável');
$check(!$student->validateAuthKey('invalid'), 'chave de sessão inválida');
$check(count($catalog->select(['CCP0031:A'], '2026/2')) === 1, 'catálogo');
$check($catalog->all('2026/2')['CCP0031:A']['dia'] === 'Segunda-feira', 'dia da semana em português');
$check($catalog->all('2026/2')['MAT0045:B']['disponiveis'] === 0, 'vagas disponíveis da API');
$check(CatalogService::areas($catalog->all('2026/2')) === ['Computação'], 'áreas do catálogo');
$check(!$catalog->isStale('2026/2'), 'catálogo vindo da API');
$api->offline = true;
$offline = new CatalogService($api, $redis, $prefix);
$check(count($offline->all('2026/2')) === 4 && $offline->isStale('2026/2'), 'última cópia com a API fora do ar');
$rejects(fn() => $offline->select(['INVALIDA:A'], '2026/2'), 'cópia também valida a grade');

try {
    $offline->all('2027/1');
    $check(false, 'sem cópia, a falha da API aparece');
} catch (RuntimeException) {
    $check(true, 'sem cópia, a falha da API aparece');
}

$api->offline = false;

// Grade semanal: faixas de uma hora entre 18:00 e 22:00, de segunda a sexta
$slotCourse = static fn(string $day, string $start, string $end, string $code = 'X'): array => [
    'codigo' => $code,
    'nome' => $code,
    'diaSemana' => $day,
    'inicio' => $start,
    'fim' => $end
];
$week = WeekScheduleService::build([
    'A:1' => $slotCourse('Monday', '18:00', '20:00', 'A'),
    'B:1' => $slotCourse('Monday', '19:00', '21:00', 'B'),
    'C:1' => $slotCourse('Monday', '20:00', '22:00', 'C'),
    'D:1' => $slotCourse('Wednesday', '19:00', '20:40', 'D'),
    'E:1' => $slotCourse('Saturday', '08:00', '10:00', 'E'),
    'F:1' => $slotCourse('Friday', '21:00', '22:30', 'F'),
    'G:1' => $slotCourse('', '', '', 'G')
]);
$monday = array_column($week['columns']['Monday']['items'], null, 'key');
$check(count(WeekScheduleService::slots()) === 4, 'quatro faixas de horário');
$check(array_keys($week['columns']) === array_keys(WeekScheduleService::DAYS), 'colunas de segunda a sexta');
$check($monday['A:1']['rowStart'] === 1 && $monday['A:1']['rowEnd'] === 3, 'turma de 18 às 20 ocupa duas faixas');
$check($week['columns']['Wednesday']['items'][0]['rowEnd'] === 4, 'turma até 20:40 ocupa a faixa das 20');
$check(
    $week['columns']['Monday']['lanes'] === 2 && $monday['B:1']['lane'] === 2 && $monday['C:1']['lane'] === 1,
    'turmas sobrepostas lado a lado, raia reaproveitada'
);
$check($week['outside'] === ['E:1', 'F:1', 'G:1'], 'sábado, depois das 22:00 e sem horário ficam fora da grade');
$check(
    WeekScheduleService::conflicts($slotCourse('Monday', '18:00', '20:00'), $slotCourse('Monday', '19:00', '21:00')),
    'choque de horário'
);
$check(
    !WeekScheduleService::conflicts($slotCourse('Monday', '18:00', '20:00'), $slotCourse('Monday', '20:00', '22:00')),
    'aula que começa quando a outra termina não choca'
);
$check(
    !WeekScheduleService::conflicts($slotCourse('Monday', '18:00', '20:00'), $slotCourse('Tuesday', '18:00', '20:00')),
    'dias diferentes não chocam'
);

// O servidor recusa o que a tela bloqueia: choque de horário e duas turmas da mesma disciplina
$clashApi = new class implements AcademicApiService {
    public function turmas(string $semester): array
    {
        $turma = static fn(string $codigo, string $turma, string $inicio, string $fim): array => [
            'disciplina' => $codigo,
            'nome' => 'Disciplina ' . $codigo,
            'turma' => $turma,
            'diaSemana' => 'Wednesday',
            'horaInicio' => $inicio,
            'horaFim' => $fim
        ];

        return [
            $turma('CCP0021', 'A', '19:00', '21:00'),
            $turma('MAT0030', 'A', '19:00', '21:00'),
            $turma('MAT0030', 'B', '21:00', '22:00')
        ];
    }
};

$clashCatalog = new CatalogService($clashApi, $redis, $prefix . 'choque:');
$rejects(fn() => $clashCatalog->select(['CCP0021:A', 'MAT0030:A'], '2026/2'), 'choque de horário recusado');
$rejects(fn() => $clashCatalog->select(['MAT0030:A', 'MAT0030:B'], '2026/2'), 'duas turmas da mesma disciplina');
$check(count($clashCatalog->select(['CCP0021:A', 'MAT0030:B'], '2026/2')) === 2, 'horários encostados são aceitos');
$rejects(fn() => $catalog->select([], '2026/2'), 'grade vazia');
$rejects(fn() => $catalog->select(['INVALIDA:A'], '2026/2'), 'turma inexistente');
$rejects(fn() => $catalog->select([
    'CCP0031:A',
    'CCP0031:A'
], '2026/2'), 'turma repetida');
$rejects(fn() => $catalog->select([['CCP0031:A']], '2026/2'), 'campo aninhado inválido');
$rejects(
    fn() => $store->reserve($student, [['codigo' => 'CCP0031', 'turma' => 'A']], 'invalid', '2026/2'),
    'token inválido'
);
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
$outcomes = array_column(RequestStoreService::outcomes($store->find($request['protocolo'])), null, 'chave');
$check(
    $outcomes['CCP0031:A']['situacao'] === 'EFETIVADA'
    && $outcomes['MAT0045:B']['situacao'] === 'RECUSADA'
    && $outcomes['MAT0045:B']['motivo'] === 'SEM_VAGA',
    'situação de cada turma do protocolo'
);
$check(
    array_column(RequestStoreService::outcomes($pending), 'situacao') === ['PENDENTE'],
    'turma sem resultado fica pendente'
);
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

echo "OK: $checks verificações de autenticação, catálogo, validação, idempotência, falhas e resultados.\n";
