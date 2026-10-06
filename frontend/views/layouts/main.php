<?php

use yii\helpers\Html;
use yii\helpers\Url;
use yii\web\View;

/**
 * @var View $this
 * @var string $content
 */

$this->registerCssFile('@web/css/portal.css');
$this->registerJsFile('@web/js/portal.js', ['defer' => true]);
$guest = Yii::$app->user->isGuest;
$active = Yii::$app->controller->action->id;
$enrollmentActive = in_array($active, ['index', 'submit'], true);
$historyActive = in_array($active, ['history', 'protocol'], true);
$this->beginPage();
?>
<!doctype html>
<html lang="pt-BR">
    <head>
        <meta charset="<?= Yii::$app->charset ?>">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="theme-color" content="#143d37">
        <?= Html::csrfMetaTags() ?>
        <title><?= Html::encode($this->title) ?> · Portal de Matrícula</title>
        <?php $this->head(); ?>
    </head>
    <body class="<?= $guest ? 'guest' : 'authenticated' ?>">
        <?php $this->beginBody(); ?>

        <?php if (!$guest) : ?>
            <aside class="sidebar">
                <a class="brand" href="<?= Url::to(['site/index']) ?>">
                    <span class="brand-mark">M</span>
                    <span>campus<span class="brand-sub">PORTAL ACADÊMICO</span></span>
                </a>
                <div class="sidebar-semester">
                    <span class="status-dot"></span>
                    Semestre <?= Html::encode(Yii::$app->params['semestre']) ?>
                </div>
                <span class="nav-label">ÁREA DO ALUNO</span>
                <nav aria-label="Menu principal">
                    <a
                        class="<?= $enrollmentActive ? 'active' : '' ?>"
                        href="<?= Url::to(['site/index']) ?>"
                    >
                        <span aria-hidden="true">▦</span> Minha matrícula
                    </a>
                    <a
                        class="<?= $historyActive ? 'active' : '' ?>"
                        href="<?= Url::to(['site/history']) ?>"
                    >
                        <span aria-hidden="true">≡</span> Minhas solicitações
                    </a>
                </nav>
                <div class="sidebar-note">
                    <span class="note-icon">i</span>
                    <strong>Sua matrícula, no seu tempo.</strong>
                    <p>Monte sua grade e acompanhe cada etapa pelo protocolo.</p>
                </div>
                <div class="sidebar-user">
                    <span class="avatar"><?= Html::encode(Yii::$app->user->identity->initials()) ?></span>
                    <div>
                        <strong><?= Html::encode(Yii::$app->user->identity->nome) ?></strong>
                        <small><?= Html::encode(Yii::$app->user->id) ?></small>
                    </div>
                    <?= Html::beginForm(['site/logout'], 'post') ?>
                    <button class="logout" title="Sair da conta" aria-label="Sair da conta">↗</button>
                    <?= Html::endForm() ?>
                </div>
            </aside>
        <?php endif; ?>
        <div class="page-shell">

            <?php if (!$guest) : ?>
                <header class="topbar">
                    <span>Ciência da Computação <span class="muted">/ Área do aluno</span></span>
                    <span class="demo-badge">Ambiente de demonstração</span>
                </header>
            <?php endif; ?>
            <main id="main-content">

                <?php foreach (Yii::$app->session->getAllFlashes() as $type => $message) : ?>
                    <div class="flash <?= Html::encode($type) ?>" role="alert">
                        <?= Html::encode($message) ?>
                    </div>
                <?php endforeach; ?>
                <?= $content ?>
            </main>

            <?php if (!$guest) : ?>
                <footer>
                    Portal de Matrícula · FURB
                    <span>Semestre <?= Html::encode(Yii::$app->params['semestre']) ?></span>
                </footer>
            <?php endif; ?>
        </div>
        <?php $this->endBody(); ?>
    </body>
</html>
<?php $this->endPage(); ?>
