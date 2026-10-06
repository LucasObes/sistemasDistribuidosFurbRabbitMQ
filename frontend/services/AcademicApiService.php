<?php

declare(strict_types=1);

namespace app\services;

interface AcademicApiService
{
    /**
     * Turmas do semestre, como devolvidas por GET /api/turmas do Serviço Acadêmico.
     *
     * @return list<array<string, mixed>>
     */
    public function turmas(string $semester): array;
}
