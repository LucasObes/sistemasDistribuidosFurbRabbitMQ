<?php

use yii\helpers\Html;
use yii\web\View;

/**
 * @var View $this
 * @var string|null $error
 */

$this->title = 'Entrar';
$matricula = Yii::$app->request->post('matricula');
$matriculaValue = is_string($matricula) ? $matricula : '';
?>
<div class="login-page">
    <section class="login-story">
        <a class="brand" href="/">
            <span class="brand-mark">M</span>
            <span>campus<span class="brand-sub">PORTAL ACADÊMICO</span></span>
        </a>
        <div class="login-story-content">
            <span class="eyebrow light">UM NOVO SEMESTRE COMEÇA AQUI</span>
            <h1>Seu próximo passo.<br>Seu futuro.</h1>
            <p>Escolha suas disciplinas e acompanhe sua matrícula em um só lugar.</p>
            <div class="login-graphic" aria-hidden="true">
                <span>2026</span>
                <div class="graphic-line"></div>
                <strong>Conhecimento<br>em movimento.</strong>
            </div>
        </div>
        <small>Projeto acadêmico · Sistemas Distribuídos · FURB</small>
    </section>
    <section class="login-form-panel">
        <div class="login-form-content">
            <span class="eyebrow">PORTAL DE MATRÍCULA</span>
            <h2>Bem-vindo de volta.</h2>
            <p class="muted">
                Entre para montar sua grade do semestre <?= Html::encode(Yii::$app->params['semestre']) ?>.
            </p>

            <?php if ($error) : ?>
                <div class="flash error" role="alert"><?= Html::encode($error) ?></div>
            <?php endif; ?>
            <?= Html::beginForm(['site/login'], 'post', ['class' => 'login-form']) ?>
                <label for="matricula">Número de matrícula</label>
                <input
                    id="matricula"
                    name="matricula"
                    inputmode="numeric"
                    autocomplete="username"
                    value="<?= Html::encode($matriculaValue) ?>"
                    placeholder="Informe sua matrícula"
                    required
                    maxlength="20"
                >
                <label for="password">Senha</label>
                <input
                    id="password"
                    name="password"
                    type="password"
                    autocomplete="current-password"
                    placeholder="Informe sua senha"
                    required
                    maxlength="128"
                >
                <button class="button primary" type="submit">
                    Entrar no portal <span aria-hidden="true">→</span>
                </button>
            <?= Html::endForm() ?>
            <div class="demo-info">
                <strong>Acesso de demonstração</strong>
                <p>Matrícula: <code>2021000123</code><br>Senha padrão: <code>matricula123</code></p>
                <small>Aluno e disciplinas são dados de exemplo.</small>
            </div>
        </div>
    </section>
</div>
