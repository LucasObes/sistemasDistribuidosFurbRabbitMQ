<?php

declare(strict_types=1);

use app\bootstrap\InjecaoDependenciaBootstrap;
use app\commands\ResultsController;
use app\controllers\SiteController;
use app\models\User;
use app\services\AcademicApiService;
use app\services\CatalogService;
use app\services\EnrollmentService;
use app\services\HttpAcademicApiService;
use app\services\HttpUserApiService;
use app\services\PublisherService;
use app\services\RabbitPublisherService;
use app\services\RedisService;
use app\services\RequestStoreService;
use app\services\UserApiService;
use Predis\ClientInterface;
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

if (!(Yii::$container->get(AcademicApiService::class) instanceof HttpAcademicApiService)) {
    throw new RuntimeException('A interface AcademicApiService não foi registrada corretamente.');
}

if (!(Yii::$container->get(UserApiService::class) instanceof HttpUserApiService)) {
    throw new RuntimeException('A interface UserApiService não foi registrada corretamente.');
}

if (Yii::$container->get(ClientInterface::class) !== Yii::$container->get(ClientInterface::class)) {
    throw new RuntimeException('O cliente Redis deveria ser único por processo.');
}

$redis = RedisService::connect();
$prefix = 'teste-di:' . bin2hex(random_bytes(6)) . ':';

register_shutdown_function(static function () use ($redis, $prefix): void {
    $keys = $redis->keys($prefix . '*');

    if ($keys) {
        $redis->del($keys);
    }
});

$store = new RequestStoreService($redis, $prefix);
$publisher = new class implements PublisherService {
    public array $messages = [];

    public function publish(array $message): void
    {
        $this->messages[] = $message;
    }
};

$api = new class implements AcademicApiService {
    public function turmas(string $semester): array
    {
        return [
            [
                'disciplina' => 'CCP0031',
                'turma' => 'A',
                'nome' => 'Sistemas Distribuídos'
            ]
        ];
    }
};

Yii::$container->set(RequestStoreService::class, $store);
Yii::$container->set(PublisherService::class, $publisher);
Yii::$container->set(CatalogService::class, new CatalogService($api, $redis, $prefix));

$enrollment = Yii::$container->get(EnrollmentService::class);
$request = $enrollment->submit(
    User::fromApi([
        'matricula' => '2021000123',
        'usuario' => '2021000123',
        'nome' => 'Ana Souza',
        'email' => 'aluno@example.com',
        'curso' => 'CCO'
    ]),
    ['CCP0031:A'],
    str_repeat('d', 64),
    '2026/2'
);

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

echo "OK: bindings PublisherService, AcademicApiService, UserApiService e Redis, substituição de serviços, "
    . "EnrollmentService e controllers web/console por DI.\n";
