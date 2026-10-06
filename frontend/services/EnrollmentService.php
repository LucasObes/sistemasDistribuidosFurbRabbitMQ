<?php

declare(strict_types=1);

namespace app\services;

use app\models\User;
use Throwable;

final class EnrollmentService
{
    public function __construct(
        private RequestStoreService $store,
        private PublisherService $publisher,
        private CatalogService $catalog
    ) {
    }

    public function submit(User $user, array $keys, string $token, string $semester): array
    {
        sort($keys);
        $disciplines = array_map(
            static fn(array $item): array => [
                'codigo' => $item['codigo'],
                'turma' => $item['turma']
            ],
            $this->catalog->select($keys, $semester)
        );
        $request = $this->store->reserve($user, $disciplines, $token, $semester);

        if (!in_array($request['status'], ['ENVIO_PENDENTE', 'PUBLICACAO_INCERTA'], true)) {
            return $request;
        }

        try {
            $this->publisher->publish(json_decode($request['payload'], true, 512, JSON_THROW_ON_ERROR));
            $this->store->mark($request['protocolo'], 'AGUARDANDO');
        } catch (Throwable $error) {
            $this->store->mark($request['protocolo'], 'PUBLICACAO_INCERTA');
            throw $error;
        }

        return $this->store->find($request['protocolo'], $user->matricula);
    }
}
