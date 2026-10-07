<?php

declare(strict_types=1);

namespace app\services;

use RuntimeException;

/** Consulta síncrona ao Serviço Acadêmico (C#), dono do catálogo de disciplinas e vagas. */
final class HttpAcademicApiService implements AcademicApiService
{
    private string $baseUrl;

    public function __construct(?string $baseUrl = null)
    {
        $this->baseUrl = rtrim($baseUrl ?? (getenv('ACADEMICO_API_URL') ?: 'http://matricula-service:8080'), '/');
    }

    public function turmas(string $semester): array
    {
        $path = '/api/turmas?' . http_build_query(['semestre' => $semester]);
        $response = JsonHttpService::request('GET', $this->baseUrl . $path);

        if ($response['status'] !== 200) {
            throw new RuntimeException(
                'O Serviço Acadêmico respondeu HTTP ' . $response['status'] . ' para ' . $path . '.'
            );
        }

        if (!is_array($response['data']) || !array_is_list($response['data'])) {
            throw new RuntimeException('Resposta inesperada do catálogo acadêmico.');
        }

        return $response['data'];
    }
}
