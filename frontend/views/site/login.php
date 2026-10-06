<?php

use yii\helpers\Html;
use yii\helpers\Url;
use yii\web\View;

/**
 * @var View $this
 * @var string|null $error
 */

$this->title = 'Entrar';
$username = Yii::$app->request->post('usuario');
$usernameValue = is_string($username) ? $username : '';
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
                <label for="usuario">Usuário</label>
                <input
                    id="usuario"
                    name="usuario"
                    autocomplete="username"
                    autocapitalize="none"
                    value="<?= Html::encode($usernameValue) ?>"
                    placeholder="Informe seu usuário"
                    required
                    maxlength="32"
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
            <p class="auth-switch">
                Ainda não tem acesso? <a href="<?= Url::to(['site/register']) ?>">Criar uma conta</a>
            </p>
            <div class="demo-info">
                <strong>Acesso de demonstração</strong>
                <p>Usuário: <code>2021000123</code><br>Senha padrão: <code>matricula123</code></p>
                <small>
                    Também existem <code>2021000999</code> (pendência financeira) e
                    <code>2022000777</code> (calouro), com a mesma senha.
                </small>
            </div>
        </div>
    </section>
</div>
