<?php

declare(strict_types=1);

namespace app\services;

use InvalidArgumentException;
use RuntimeException;

/**
 * Serviço de Usuários (C#): dono do login, da senha e do e-mail do aluno.
 * Os arrays seguem a resposta da API: matricula, usuario, nome, email, curso, criadoEm.
 */
interface UserApiService
{
    /**
     * @throws InvalidArgumentException dado recusado pela API (usuário em uso, senha curta, ...)
     * @throws RuntimeException serviço indisponível
     */
    public function register(string $username, string $password, string $email): array;

    /** @return array<string, string>|null null para usuário ou senha incorretos */
    public function authenticate(string $username, string $password): ?array;

    /** @return array<string, string>|null null se a matrícula não existir */
    public function find(string $matricula): ?array;
}
