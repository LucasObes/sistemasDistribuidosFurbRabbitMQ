<?php

declare(strict_types=1);

namespace app\services;

use app\models\User;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use Throwable;

final class RequestStoreService
{
    private PDO $db;

    public function __construct(?string $path = null)
    {
        $path ??= dirname(__DIR__) . '/runtime/portal.sqlite';
        $this->db = new PDO(
            'sqlite:' . $path,
            null,
            null,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
            ]
        );
        $this->db->exec('PRAGMA busy_timeout=10000');
        $this->db->exec('PRAGMA journal_mode=WAL');
        $this->db->exec('CREATE TABLE IF NOT EXISTS requests (
            id INTEGER PRIMARY KEY AUTOINCREMENT, token TEXT UNIQUE NOT NULL, protocolo TEXT UNIQUE,
            aluno TEXT NOT NULL, semestre TEXT NOT NULL, payload TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT "ENVIO_PENDENTE", resultado TEXT, criado_em TEXT NOT NULL
        )');
    }

    public function reserve(User $user, array $keys, string $token, string $semester): array
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $token) || !preg_match('~^\d{4}/[12]$~D', $semester)) {
            throw new InvalidArgumentException('Identificador de solicitação ou semestre inválido.');
        }

        sort($keys);
        $courses = CatalogService::select($keys);
        $disciplines = array_map(
            static fn(array $item): array => [
                'codigo' => $item['codigo'],
                'turma' => $item['turma']
            ],
            $courses
        );
        $this->db->exec('BEGIN IMMEDIATE');

        try {
            $query = $this->db->prepare('SELECT * FROM requests WHERE token = ?');
            $query->execute([$token]);
            $existing = $query->fetch();

            if ($existing) {
                $message = json_decode($existing['payload'], true, 512, JSON_THROW_ON_ERROR);

                if (
                    $existing['aluno'] !== $user->matricula
                    || $message['disciplinas'] !== $disciplines
                    || $existing['semestre'] !== $semester
                ) {
                    throw new InvalidArgumentException(
                        'Esta solicitação já foi registrada com outra grade. Abra uma nova solicitação.'
                    );
                }

                $this->db->exec('COMMIT');

                return $existing;
            }

            $created = (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format(DATE_ATOM);
            $insert = $this->db->prepare(
                'INSERT INTO requests (token, aluno, semestre, payload, criado_em) VALUES (?, ?, ?, ?, ?)'
            );
            $insert->execute([
                $token,
                $user->matricula,
                $semester,
                '{}',
                $created
            ]);
            $id = (int) $this->db->lastInsertId();
            $protocol = 'MAT-' . str_replace('/', '-', $semester) . '-' . str_pad((string) $id, 6, '0', STR_PAD_LEFT);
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
            $update = $this->db->prepare('UPDATE requests SET protocolo = ?, payload = ? WHERE id = ?');
            $update->execute([
                $protocol,
                json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                $id
            ]);
            $this->db->exec('COMMIT');

            return $this->find($protocol, $user->matricula);
        } catch (Throwable $error) {
            $this->db->exec('ROLLBACK');
            throw $error;
        }
    }

    public function find(string $protocol, ?string $student = null): ?array
    {
        $query = $this->db->prepare(
            'SELECT * FROM requests WHERE protocolo = ?' . ($student !== null ? ' AND aluno = ?' : '')
        );
        $query->execute($student !== null ? [
            $protocol,
            $student
        ] : [$protocol]);

        return $query->fetch() ?: null;
    }

    public function history(string $student): array
    {
        $query = $this->db->prepare('SELECT * FROM requests WHERE aluno = ? ORDER BY id DESC LIMIT 100');
        $query->execute([$student]);

        return $query->fetchAll();
    }

    public function mark(string $protocol, string $status): void
    {
        $query = $this->db->prepare('UPDATE requests SET status = ? WHERE protocolo = ? AND resultado IS NULL');
        $query->execute([
            $status,
            $protocol
        ]);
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
        // A repeated final event does not overwrite an already projected result.
        $update = $this->db->prepare(
            'UPDATE requests SET status = ?, resultado = ? WHERE protocolo = ? AND resultado IS NULL'
        );
        $update->execute([
            $status,
            json_encode(
                $message,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
            ),
            $message['protocolo']
        ]);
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
            'PRE_REQUISITO' => 'Pré-requisito não atendido',
            'CHOQUE_HORARIO' => 'Conflito de horário',
            'PENDENCIA_FINANCEIRA' => 'Pendência financeira',
            default => $code,
        };
    }
}
