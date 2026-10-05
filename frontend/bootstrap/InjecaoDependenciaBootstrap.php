<?php

declare(strict_types=1);

namespace app\bootstrap;

use app\services\EnrollmentService;
use app\services\PublisherService;
use app\services\RabbitPublisherService;
use app\services\RequestStoreService;
use Yii;
use yii\base\BootstrapInterface;

/** Registra os serviços utilizados pelas aplicações web e console. */
final class InjecaoDependenciaBootstrap implements BootstrapInterface
{
    public function bootstrap($app): void
    {
        Yii::$container
            ->set(RequestStoreService::class, RequestStoreService::class)
            ->set(PublisherService::class, RabbitPublisherService::class)
            ->set(EnrollmentService::class, EnrollmentService::class);
    }
}
