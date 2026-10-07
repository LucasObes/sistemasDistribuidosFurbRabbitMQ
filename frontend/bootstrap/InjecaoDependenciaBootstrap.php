<?php

declare(strict_types=1);

namespace app\bootstrap;

use app\services\AcademicApiService;
use app\services\CatalogService;
use app\services\EnrollmentService;
use app\services\HttpAcademicApiService;
use app\services\PublisherService;
use app\services\RabbitPublisherService;
use app\services\RedisService;
use app\services\RequestStoreService;
use app\services\UserApiService;
use app\services\HttpUserApiService;
use Predis\ClientInterface;
use Yii;
use yii\base\BootstrapInterface;

/** Registra os serviços utilizados pelas aplicações web e console. */
final class InjecaoDependenciaBootstrap implements BootstrapInterface
{
    public function bootstrap($app): void
    {
        Yii::$container
            ->setSingleton(ClientInterface::class, static fn(): ClientInterface => RedisService::connect())
            ->set(AcademicApiService::class, HttpAcademicApiService::class)
            ->set(UserApiService::class, HttpUserApiService::class)
            ->setSingleton(CatalogService::class, CatalogService::class)
            ->set(RequestStoreService::class, RequestStoreService::class)
            ->set(PublisherService::class, RabbitPublisherService::class)
            ->set(EnrollmentService::class, EnrollmentService::class);
    }
}
