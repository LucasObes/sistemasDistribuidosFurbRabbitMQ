<?php

declare(strict_types=1);

namespace app\services;

use InvalidArgumentException;
use RuntimeException;

final class HttpUserApiService implements UserApiService
{
    private string $baseUrl;

    public function __construct(?string $baseUrl = null)
    {
        $this->baseUrl = rtrim($baseUrl ?? (getenv('USUARIOS_API_URL') ?: 'http://usuario-service:8080'), '/');
    }

    public function register(string $username, string $password, string $email): array
    {
        $response = JsonHttpService::request('POST', $this->baseUrl . '/api/usuarios', [
            'usuario' => $username,
            'senha' => $password,
            'email' => $email
        ]);

        return match ($response['status']) {
            201 => $this->user($response['data']),
            400, 409 => throw new InvalidArgumentException(
                is_string($response['data']['mensagem'] ?? null) ? $response['data']['mensagem'] : 'Cadastro recusado.'
            ),
            default => throw $this->unexpected($response['status'])
        };
    }

    public function authenticate(string $username, string $password): ?array
    {
        $response = JsonHttpService::request('POST', $this->baseUrl . '/api/autenticacao', [
            'usuario' => $username,
            'senha' => $password
        ]);

        return match ($response['status']) {
            200 => $this->user($response['data']),
            400, 401 => null,
            default => throw $this->unexpected($response['status'])
        };
    }

    public function find(string $matricula): ?array
    {
        $response = JsonHttpService::request('GET', $this->baseUrl . '/api/usuarios/' . rawurlencode($matricula));

        return match ($response['status']) {
            200 => $this->user($response['data']),
            404 => null,
            default => throw $this->unexpected($response['status'])
        };
    }

    private function user(mixed $data): array
    {
        foreach (['matricula', 'usuario', 'nome', 'email', 'curso'] as $field) {
            if (!is_string($data[$field] ?? null)) {
                throw new RuntimeException('Resposta inesperada do Serviço de Usuários.');
            }
        }

        return $data;
    }

    private function unexpected(int $status): RuntimeException
    {
        return new RuntimeException('O Serviço de Usuários respondeu HTTP ' . $status . '.');
    }
}
