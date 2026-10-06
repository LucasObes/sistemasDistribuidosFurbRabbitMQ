<?php

declare(strict_types=1);

namespace app\models;

use app\services\UserApiService;
use Yii;
use yii\base\BaseObject;
use yii\web\Application as WebApplication;
use yii\web\IdentityInterface;

/**
 * Aluno autenticado. A identidade é do Serviço de Usuários (C#); o portal só guarda uma
 * cópia na sessão, para não consultar a API a cada página.
 */
final class User extends BaseObject implements IdentityInterface
{
    public const SESSION_KEY = 'usuario';

    public string $matricula = '';
    public string $usuario = '';
    public string $nome = '';
    public string $curso = 'CCO';
    public string $email = '';

    public static function fromApi(array $data): self
    {
        return new self([
            'matricula' => (string) $data['matricula'],
            'usuario' => (string) $data['usuario'],
            'nome' => (string) $data['nome'],
            'curso' => (string) $data['curso'],
            'email' => (string) $data['email']
        ]);
    }

    public function toArray(): array
    {
        return [
            'matricula' => $this->matricula,
            'usuario' => $this->usuario,
            'nome' => $this->nome,
            'curso' => $this->curso,
            'email' => $this->email
        ];
    }

    public static function findIdentity($id): ?self
    {
        $session = Yii::$app instanceof WebApplication ? Yii::$app->session : null;
        $cached = $session?->get(self::SESSION_KEY);

        if (is_array($cached) && ($cached['matricula'] ?? null) === (string) $id) {
            return self::fromApi($cached);
        }

        $data = self::api()->find((string) $id);

        if ($data === null) {
            return null;
        }

        $user = self::fromApi($data);
        $user->remember();

        return $user;
    }

    public static function findIdentityByAccessToken($token, $type = null): ?self
    {
        return null;
    }

    public static function authenticate(string $username, string $password): ?self
    {
        $data = self::api()->authenticate($username, $password);

        return $data === null ? null : self::fromApi($data);
    }

    /** Guarda a identidade na sessão; chamado no login e no cadastro. */
    public function remember(): void
    {
        if (Yii::$app instanceof WebApplication) {
            Yii::$app->session->set(self::SESSION_KEY, $this->toArray());
        }
    }

    public function getId(): string
    {
        return $this->matricula;
    }

    public function getAuthKey(): string
    {
        $secret = Yii::$app instanceof WebApplication ? Yii::$app->request->cookieValidationKey : 'portal-matricula';

        return hash_hmac('sha256', $this->matricula, $secret);
    }

    public function validateAuthKey($authKey): bool
    {
        return is_string($authKey) && hash_equals($this->getAuthKey(), $authKey);
    }

    /** Iniciais para o avatar: "Ana Souza" vira "AS". */
    public function initials(): string
    {
        $words = preg_split('/[\s._-]+/u', trim($this->nome), -1, PREG_SPLIT_NO_EMPTY) ?: ['?'];
        $letters = array_map(static fn(string $word): string => mb_substr($word, 0, 1), array_slice($words, 0, 2));

        return mb_strtoupper(implode('', $letters));
    }

    private static function api(): UserApiService
    {
        return Yii::$container->get(UserApiService::class);
    }
}
