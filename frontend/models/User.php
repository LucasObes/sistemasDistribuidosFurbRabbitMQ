<?php

declare(strict_types=1);

namespace app\models;

use yii\base\BaseObject;
use yii\web\IdentityInterface;

/** Identidade local de demonstracao. Substituir pelo login institucional na integracao. */
final class User extends BaseObject implements IdentityInterface
{
    public string $matricula = '2021000123';
    public string $nome = 'Lucas Obes';
    public string $curso = 'CCO';
    public string $email = 'aluno@example.com';

    public function init(): void
    {
        parent::init();
        // example.com nunca entrega e-mail: defina APP_DEMO_EMAIL para receber de verdade
        $this->email = getenv('APP_DEMO_EMAIL') ?: $this->email;
    }

    public static function findIdentity($id): ?self
    {
        return (string) $id === '2021000123' ? new self() : null;
    }

    public static function findIdentityByAccessToken($token, $type = null): ?self
    {
        return null;
    }

    public function getId(): string
    {
        return $this->matricula;
    }

    public function getAuthKey(): string
    {
        return hash_hmac('sha256', $this->matricula, getenv('APP_DEMO_PASSWORD') ?: 'matricula123');
    }

    public function validateAuthKey($authKey): bool
    {
        return is_string($authKey) && hash_equals($this->getAuthKey(), $authKey);
    }

    public static function authenticate(string $matricula, string $password): ?self
    {
        return $matricula === '2021000123' && hash_equals(getenv('APP_DEMO_PASSWORD') ?: 'matricula123', $password)
            ? new self()
            : null;
    }
}
