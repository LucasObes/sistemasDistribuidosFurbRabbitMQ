<?php

declare(strict_types=1);

namespace app\controllers;

use app\models\User;
use app\services\CatalogService;
use app\services\EnrollmentService;
use app\services\RequestStoreService;
use InvalidArgumentException;
use Throwable;
use Yii;
use yii\base\Module;
use yii\filters\AccessControl;
use yii\filters\VerbFilter;
use yii\web\BadRequestHttpException;
use yii\web\Controller;
use yii\web\ErrorAction;
use yii\web\NotFoundHttpException;
use yii\web\Response;

final class SiteController extends Controller
{
    public function __construct(
        string $id,
        Module $module,
        private RequestStoreService $store,
        private EnrollmentService $enrollment,
        array $config = []
    ) {
        parent::__construct($id, $module, $config);
    }

    public function behaviors(): array
    {
        return [
            'access' => [
                'class' => AccessControl::class,
                'except' => [
                    'login',
                    'error',
                    'health'
                ],
                'rules' => [
                    [
                        'allow' => true,
                        'roles' => ['@']
                    ]
                ]
            ],
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => [
                    'submit' => ['POST'],
                    'logout' => ['POST'],
                    'health' => ['GET']
                ]
            ],
        ];
    }

    public function actions(): array
    {
        return ['error' => ['class' => ErrorAction::class]];
    }

    public function actionHealth(): Response
    {
        return $this->asJson(['status' => 'ok']);
    }

    public function actionLogin(): Response|string
    {
        if (!Yii::$app->user->isGuest) {
            return $this->goHome();
        }

        $error = null;

        if (Yii::$app->request->isPost) {
            $matricula = Yii::$app->request->post('matricula');
            $password = Yii::$app->request->post('password');
            $user = is_string($matricula) && is_string($password)
                ? User::authenticate(trim($matricula), $password)
                : null;

            if ($user) {
                Yii::$app->user->login($user);

                return $this->goHome();
            }

            $error = 'Matrícula ou senha incorreta.';
        }

        return $this->render('login', ['error' => $error]);
    }

    public function actionLogout(): Response
    {
        Yii::$app->user->logout();

        return $this->redirect(['site/login']);
    }

    public function actionIndex(): string
    {
        $token = Yii::$app->session->get('draftToken');

        if (!$token) {
            $token = bin2hex(random_bytes(32));
            Yii::$app->session->set('draftToken', $token);
        }

        $history = $this->store->history(Yii::$app->user->id);

        return $this->render(
            'index',
            [
                'catalog' => CatalogService::all(),
                'token' => $token,
                'history' => $history
            ]
        );
    }

    public function actionSubmit(): Response
    {
        $token = Yii::$app->request->post('token');
        $keys = Yii::$app->request->post('disciplinas', []);

        if (!is_string($token) || !is_array($keys)) {
            throw new BadRequestHttpException('Formulário inválido.');
        }

        $ownedToken = false;

        foreach ($this->store->history(Yii::$app->user->id) as $item) {
            if (hash_equals($item['token'], $token)) {
                $ownedToken = true;
                break;
            }
        }

        if (!$ownedToken && !hash_equals((string) Yii::$app->session->get('draftToken', ''), $token)) {
            throw new BadRequestHttpException('A sessão desta solicitação expirou. Reabra a página de matrícula.');
        }

        try {
            $request = $this->enrollment->submit(
                Yii::$app->user->identity,
                $keys,
                $token,
                Yii::$app->params['semestre']
            );

            if (Yii::$app->session->get('draftToken') === $token) {
                Yii::$app->session->remove('draftToken');
            }

            return $this->redirect([
                'site/protocol',
                'protocolo' => $request['protocolo']
            ]);
        } catch (InvalidArgumentException $error) {
            Yii::$app->session->setFlash('error', $error->getMessage());

            return $this->redirect(['site/index']);
        } catch (Throwable $error) {
            Yii::error($error, __METHOD__);
            Yii::$app->session->setFlash(
                'error',
                'Não foi possível confirmar o envio. Tente novamente pelo protocolo '
                . 'existente; a mesma solicitação será reutilizada.'
            );

            foreach ($this->store->history(Yii::$app->user->id) as $item) {
                if ($item['token'] === $token) {
                    return $this->redirect([
                        'site/protocol',
                        'protocolo' => $item['protocolo']
                    ]);
                }
            }

            return $this->redirect(['site/index']);
        }
    }

    public function actionHistory(): string
    {
        return $this->render('history', ['history' => $this->store->history(Yii::$app->user->id)]);
    }

    public function actionProtocol(string $protocolo): string
    {
        $request = $this->store->find($protocolo, Yii::$app->user->id);

        if (!$request) {
            throw new NotFoundHttpException('Protocolo não encontrado.');
        }

        return $this->render('protocol', ['request' => $request]);
    }
}
