<?php

declare(strict_types=1);

namespace app\services;

use app\models\User;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Predis\ClientInterface;

/**
 * Solicitações do portal no Redis. Chaves, todas com o prefixo:
 *   sequencia:{semestre}     contador do protocolo (INCR)
 *   solicitacao:{protocolo}  hash com a solicitação, o status e o resultado
 *   token:{token}            protocolo já reservado para o token do formulário (idempotência)
 *   aluno:{matricula}        sorted set com os protocolos do aluno, por data
 */
final class RequestStoreService
{
    // Só altera o status se o resultado ainda não chegou: uma confirmação de envio
    // atrasada não pode sobrescrever o resultado já projetado.
    private const MARK_SCRIPT = <<<'LUA'
        if redis.call('HGET', KEYS[1], 'resultado') == '' then
            redis.call('HSET', KEYS[1], 'status', ARGV[1])
        end
        return 0
        LUA;

    // Um resultado repetido não sobrescreve o primeiro.
    private const RESULT_SCRIPT = <<<'LUA'
        if redis.call('HGET', KEYS[1], 'resultado') == '' then
            redis.call('HSET', KEYS[1], 'status', ARGV[1], 'resultado', ARGV[2])
            return 1
        end
        return 0
        LUA;

    public function __construct(private ClientInterface $redis, private string $prefix = 'portal:')
    {
    }

    /** @param list<array{codigo: string, turma: string}> $disciplines grade já validada no catálogo */
    public function reserve(User $user, array $disciplines, string $token, string $semester): array
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $token) || !preg_match('~^\d{4}/[12]$~D', $semester)) {
            throw new InvalidArgumentException('Identificador de solicitação ou semestre inválido.');
        }

        $existing = $this->findByToken($token);

        if ($existing) {
            return $this->sameRequest($existing, $user, $disciplines, $semester);
        }

        $id = (int) $this->redis->incr($this->key('sequencia:' . $semester));
        $protocol = 'MAT-' . str_replace('/', '-', $semester) . '-' . str_pad((string) $id, 6, '0', STR_PAD_LEFT);
        $now = new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo'));
        $created = $now->format(DATE_ATOM);
        $message = [
            'protocolo' => $protocol,
            'semestre' => $semester,
            'aluno' => [
                'matricula' => $user->matricula,
                'curso' => $user->curso,
                'email' => $user->email
            ],
            'disciplinas' => $disciplines,
            'solicitadoEm' => $created,
        ];
        $requestKey = $this->key('solicitacao:' . $protocol);
        $this->redis->hmset($requestKey, [
            'id' => $id,
            'token' => $token,
            'protocolo' => $protocol,
            'aluno' => $user->matricula,
            'semestre' => $semester,
            'payload' => json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'status' => 'ENVIO_PENDENTE',
            'resultado' => '',
            'criado_em' => $created
        ]);

        // O hash é gravado antes do token: quem encontrar o token sempre encontra a solicitação.
        if (!$this->redis->set($this->key('token:' . $token), $protocol, 'NX')) {
            $this->redis->del([$requestKey]);

            return $this->sameRequest($this->findByToken($token), $user, $disciplines, $semester);
        }

        $this->redis->zadd($this->key('aluno:' . $user->matricula), [$protocol => (float) $now->format('U.u')]);

        return $this->find($protocol, $user->matricula);
    }

    public function find(string $protocol, ?string $student = null): ?array
    {
        $request = $this->redis->hgetall($this->key('solicitacao:' . $protocol));

        if (!$request || ($student !== null && $request['aluno'] !== $student)) {
            return null;
        }

        return self::normalize($request);
    }

    public function findByToken(string $token): ?array
    {
        $protocol = $this->redis->get($this->key('token:' . $token));

        return is_string($protocol) ? $this->find($protocol) : null;
    }

    public function history(string $student): array
    {
        $protocols = $this->redis->zrevrange($this->key('aluno:' . $student), 0, 99);

        if (!$protocols) {
            return [];
        }

        $requests = $this->redis->pipeline(function ($pipe) use ($protocols): void {
            foreach ($protocols as $protocol) {
                $pipe->hgetall($this->key('solicitacao:' . $protocol));
            }
        });

        return array_values(array_map(self::normalize(...), array_filter($requests)));
    }

    public function mark(string $protocol, string $status): void
    {
        $this->redis->eval(self::MARK_SCRIPT, 1, $this->key('solicitacao:' . $protocol), $status);
    }

    public function result(array $message, string $routingKey): void
    {
        if (
            !in_array($routingKey, [
                'matricula.efetivada',
                'matricula.rejeitada'
            ], true)
            || !is_string($message['protocolo'] ?? null)
        ) {
            throw new InvalidArgumentException('Evento de resultado inválido.');
        }

        $request = $this->find($message['protocolo']);

        if (
            !$request
            || ($message['aluno']['matricula'] ?? null) !== $request['aluno']
            || ($message['semestre'] ?? null) !== $request['semestre']
        ) {
            throw new InvalidArgumentException('O resultado não corresponde a uma solicitação deste portal.');
        }

        $accepted = $message['disciplinasEfetivadas'] ?? null;
        $rejected = $message['disciplinasRecusadas'] ?? null;

        if (
            !is_array($accepted) || !is_array($rejected) || !is_string($message['efetivadoEm'] ?? null)
            || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D', $message['efetivadoEm'])
        ) {
            throw new InvalidArgumentException('Campos obrigatórios do resultado ausentes ou inválidos.');
        }

        $items = [];

        foreach (array_merge($accepted, $rejected) as $item) {
            if (!is_array($item) || !is_string($item['codigo'] ?? null) || !is_string($item['turma'] ?? null)) {
                throw new InvalidArgumentException('Disciplina inválida no resultado.');
            }

            $items[] = $item['codigo'] . ':' . $item['turma'];
        }

        foreach ($rejected as $item) {
            if (!is_string($item['motivo'] ?? null) || trim($item['motivo']) === '') {
                throw new InvalidArgumentException('Informe o motivo da recusa.');
            }
        }

        $payload = json_decode($request['payload'], true, 512, JSON_THROW_ON_ERROR);
        $expected = array_map(
            static fn(array $item): string => $item['codigo'] . ':' . $item['turma'],
            $payload['disciplinas']
        );

        sort($items);

        sort($expected);

        if ($items !== $expected || ($routingKey === 'matricula.rejeitada') !== (count($accepted) === 0)) {
            throw new InvalidArgumentException('O resultado precisa contemplar exatamente a grade solicitada.');
        }

        $status = count($accepted) === 0 ? 'REJEITADA' : (count($rejected) > 0 ? 'PARCIAL' : 'EFETIVADA');
        $this->redis->eval(
            self::RESULT_SCRIPT,
            1,
            $this->key('solicitacao:' . $message['protocolo']),
            $status,
            json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
        );
    }

    /**
     * Situação de cada disciplina pedida, na ordem da solicitação: efetivada, recusada
     * (com o motivo) ou pendente, enquanto o resultado não chega.
     *
     * @return list<array{codigo: string, turma: string, chave: string, situacao: string, motivo: ?string}>
     */
    public static function outcomes(array $request): array
    {
        $payload = json_decode((string) $request['payload'], true);
        $result = $request['resultado'] ? json_decode((string) $request['resultado'], true) : null;
        $accepted = [];
        $rejected = [];

        foreach ($result['disciplinasEfetivadas'] ?? [] as $item) {
            $accepted[$item['codigo'] . ':' . $item['turma']] = true;
        }

        foreach ($result['disciplinasRecusadas'] ?? [] as $item) {
            $rejected[$item['codigo'] . ':' . $item['turma']] = (string) ($item['motivo'] ?? '');
        }

        $outcomes = [];

        foreach ($payload['disciplinas'] ?? [] as $course) {
            $key = $course['codigo'] . ':' . $course['turma'];
            $outcomes[] = [
                'codigo' => $course['codigo'],
                'turma' => $course['turma'],
                'chave' => $key,
                'situacao' => isset($accepted[$key]) ? 'EFETIVADA' : (isset($rejected[$key]) ? 'RECUSADA' : 'PENDENTE'),
                'motivo' => $rejected[$key] ?? null
            ];
        }

        return $outcomes;
    }

    public static function label(string $status): string
    {
        return match ($status) {
            'ENVIO_PENDENTE' => 'Envio pendente',
            'PUBLICACAO_INCERTA' => 'Envio sem confirmação',
            'AGUARDANDO' => 'Em processamento',
            'EFETIVADA' => 'Matrícula efetivada',
            'PARCIAL' => 'Matrícula parcial',
            'REJEITADA' => 'Solicitação rejeitada',
            default => $status,
        };
    }

    public static function reason(string $code): string
    {
        return match ($code) {
            'SEM_VAGA' => 'Turma sem vagas',
            'PRE_REQUISITO_PENDENTE' => 'Pré-requisito não atendido',
            'CHOQUE_HORARIO' => 'Conflito de horário',
            'DISCIPLINA_REPETIDA' => 'Disciplina já matriculada no semestre',
            'PENDENCIA_FINANCEIRA' => 'Pendência financeira',
            'TURMA_INEXISTENTE' => 'Turma não oferecida no semestre',
            default => $code,
        };
    }

    private function sameRequest(?array $existing, User $user, array $disciplines, string $semester): array
    {
        $message = $existing ? json_decode($existing['payload'], true, 512, JSON_THROW_ON_ERROR) : null;

        if (
            !$existing
            || $existing['aluno'] !== $user->matricula
            || $message['disciplinas'] !== $disciplines
            || $existing['semestre'] !== $semester
        ) {
            throw new InvalidArgumentException(
                'Esta solicitação já foi registrada com outra grade. Abra uma nova solicitação.'
            );
        }

        return $existing;
    }

    private function key(string $suffix): string
    {
        return $this->prefix . $suffix;
    }

    private static function normalize(array $request): array
    {
        $request['id'] = (int) $request['id'];
        $request['resultado'] = $request['resultado'] === '' ? null : $request['resultado'];

        return $request;
    }
}
