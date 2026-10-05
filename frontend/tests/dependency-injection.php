<?php

declare(strict_types=1);

use app\bootstrap\InjecaoDependenciaBootstrap;
use app\commands\ResultsController;
use app\controllers\SiteController;
use app\models\User;
use app\services\EnrollmentService;
use app\services\PublisherService;
use app\services\RabbitPublisherService;
use app\services\RequestStoreService;
use yii\base\Module;
use yii\console\Request as ConsoleRequest;
use yii\console\Response as ConsoleResponse;
use yii\web\Request as WebRequest;
use yii\web\Response as WebResponse;

require __DIR__ . '/../vendor/autoload.php';

require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';

(new InjecaoDependenciaBootstrap())->bootstrap(null);

if (!(Yii::$container->get(PublisherService::class) instanceof RabbitPublisherService)) {
    throw new RuntimeException('A interface PublisherService não foi registrada corretamente.');
}

$store = new RequestStoreService(':memory:');
$publisher = new class implements PublisherService {
    public array $messages = [];

    public function publish(array $message): void
    {
        $this->messages[] = $message;
    }
};

Yii::$container->set(RequestStoreService::class, $store);
Yii::$container->set(PublisherService::class, $publisher);

$enrollment = Yii::$container->get(EnrollmentService::class);
$request = $enrollment->submit(new User(), ['CCP0031:A'], str_repeat('d', 64), '2026/2');

if ($store->find($request['protocolo'])['status'] !== 'AGUARDANDO' || count($publisher->messages) !== 1) {
    throw new RuntimeException('EnrollmentService não recebeu o repositório e o publicador registrados no container.');
}

$module = new Module('test');
$webController = Yii::$container->get(SiteController::class, ['site', $module], [
    'request' => new WebRequest(),
    'response' => new WebResponse(['charset' => 'UTF-8']),
]);
$consoleController = Yii::$container->get(ResultsController::class, ['results', $module], [
    'request' => new ConsoleRequest(),
    'response' => new ConsoleResponse(),
]);

if ($webController->id !== 'site' || $consoleController->id !== 'results') {
    throw new RuntimeException('Os controllers não foram construídos pelo container.');
}

echo "OK: binding PublisherService, substituição de serviços, EnrollmentService e controllers web/console por DI.\n";
