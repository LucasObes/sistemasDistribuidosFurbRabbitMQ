<?php

declare(strict_types=1);

namespace app\controllers;

use app\models\User;
use app\services\CatalogService;
use app\services\EnrollmentService;
use app\services\RequestStoreService;
use app\services\UserApiService;
use InvalidArgumentException;
use RuntimeException;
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
        private CatalogService $catalog,
        private UserApiService $users,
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
                    'register',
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
            $username = Yii::$app->request->post('usuario');
            $password = Yii::$app->request->post('password');

            try {
                $user = is_string($username) && is_string($password)
                    ? User::authenticate(trim($username), $password)
                    : null;
            } catch (RuntimeException $failure) {
                Yii::warning($failure->getMessage(), __METHOD__);
                $user = null;
                $error = 'O serviço de login está indisponível no momento. Tente novamente em instantes.';
            }

            if ($user) {
                $this->signIn($user);

                return $this->goHome();
            }

            $error ??= 'Usuário ou senha incorretos.';
        }

        return $this->render('login', ['error' => $error]);
    }

    public function actionRegister(): Response|string
    {
        if (!Yii::$app->user->isGuest) {
            return $this->goHome();
        }

        $error = null;

        if (Yii::$app->request->isPost) {
            $username = Yii::$app->request->post('usuario');
            $email = Yii::$app->request->post('email');
            $password = Yii::$app->request->post('password');
            $confirmation = Yii::$app->request->post('password_confirmation');

            if (!is_string($username) || !is_string($email) || !is_string($password) || !is_string($confirmation)) {
                throw new BadRequestHttpException('Formulário inválido.');
            }

            if (!hash_equals($password, $confirmation)) {
                $error = 'A confirmação não confere com a senha.';
            } else {
                try {
                    // As regras de usuário, e-mail e senha são do Serviço de Usuários
                    $user = User::fromApi($this->users->register(trim($username), $password, trim($email)));
                    $this->signIn($user);
                    Yii::$app->session->setFlash(
                        'success',
                        'Cadastro concluído. Sua matrícula é ' . $user->matricula . '.'
                    );

                    return $this->goHome();
                } catch (InvalidArgumentException $refused) {
                    $error = $refused->getMessage();
                } catch (RuntimeException $failure) {
                    Yii::warning($failure->getMessage(), __METHOD__);
                    $error = 'O cadastro está indisponível no momento. Tente novamente em instantes.';
                }
            }
        }

        return $this->render('register', ['error' => $error]);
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
        $catalog = $this->catalog(Yii::$app->params['semestre']);

        if ($catalog === null) {
            Yii::$app->session->setFlash(
                'error',
                'O catálogo de disciplinas está indisponível no momento. Tente novamente em instantes.'
            );
        } elseif ($this->catalog->isStale(Yii::$app->params['semestre'])) {
            Yii::$app->session->setFlash(
                'warning',
                'O Serviço Acadêmico está fora do ar: as vagas exibidas podem estar desatualizadas. '
                . 'Sua solicitação será analisada assim que ele voltar.'
            );
        }

        return $this->render(
            'index',
            [
                'catalog' => $catalog ?? [],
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
        $history = $this->store->history(Yii::$app->user->id);
        // Nomes e horários das turmas, por semestre, para a lista expandida de cada solicitação
        $catalogs = [];

        foreach (array_unique(array_column($history, 'semestre')) as $semester) {
            $catalogs[$semester] = $this->catalog((string) $semester) ?? [];
        }

        return $this->render('history', ['history' => $history, 'catalogs' => $catalogs]);
    }

    public function actionProtocol(string $protocolo): string
    {
        $request = $this->store->find($protocolo, Yii::$app->user->id);

        if (!$request) {
            throw new NotFoundHttpException('Protocolo não encontrado.');
        }

        return $this->render(
            'protocol',
            [
                'request' => $request,
                'catalog' => $this->catalog($request['semestre']) ?? []
            ]
        );
    }

    /** O catálogo vem do Serviço Acadêmico; fora do ar, as telas mostram só os códigos. */
    private function catalog(string $semester): ?array
    {
        try {
            return $this->catalog->all($semester);
        } catch (RuntimeException $error) {
            Yii::warning($error->getMessage(), __METHOD__);

            return null;
        }
    }

    private function signIn(User $user): void
    {
        Yii::$app->user->login($user);
        // Depois do login: ele regenera o id da sessão, mas mantém os dados
        $user->remember();
    }
}
