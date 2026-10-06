<?php

use yii\helpers\Html;
use yii\helpers\Url;
use yii\web\View;

/**
 * @var View $this
 * @var string|null $error
 */

$this->title = 'Criar conta';
$username = Yii::$app->request->post('usuario');
$email = Yii::$app->request->post('email');
?>
<div class="login-page">
    <section class="login-story">
        <a class="brand" href="/">
            <span class="brand-mark">M</span>
            <span>campus<span class="brand-sub">PORTAL ACADÊMICO</span></span>
        </a>
        <div class="login-story-content">
            <span class="eyebrow light">PRIMEIRO ACESSO</span>
            <h1>Crie sua conta.<br>Monte sua grade.</h1>
            <p>Você recebe um número de matrícula na hora e já pode solicitar disciplinas.</p>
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
            <h2>Criar conta.</h2>
            <p class="muted">
                Cadastre um aluno para o semestre <?= Html::encode(Yii::$app->params['semestre']) ?>.
            </p>

            <?php if ($error) : ?>
                <div class="flash error" role="alert"><?= Html::encode($error) ?></div>
            <?php endif; ?>
            <?= Html::beginForm(['site/register'], 'post', ['class' => 'login-form']) ?>
                <label for="usuario">Usuário</label>
                <input
                    id="usuario"
                    name="usuario"
                    autocomplete="username"
                    autocapitalize="none"
                    value="<?= Html::encode(is_string($username) ? $username : '') ?>"
                    placeholder="Ex.: maria.silva"
                    required
                    minlength="3"
                    maxlength="32"
                    pattern="[A-Za-z0-9][A-Za-z0-9._\-]{2,31}"
                    title="De 3 a 32 caracteres: letras, números, ponto, hífen ou sublinhado"
                >
                <label for="email">E-mail</label>
                <input
                    id="email"
                    name="email"
                    type="email"
                    autocomplete="email"
                    value="<?= Html::encode(is_string($email) ? $email : '') ?>"
                    placeholder="Para receber o resultado da matrícula"
                    required
                    maxlength="254"
                >
                <label for="password">Senha</label>
                <input
                    id="password"
                    name="password"
                    type="password"
                    autocomplete="new-password"
                    placeholder="No mínimo 6 caracteres"
                    required
                    minlength="6"
                    maxlength="128"
                >
                <label for="password_confirmation">Confirme a senha</label>
                <input
                    id="password_confirmation"
                    name="password_confirmation"
                    type="password"
                    autocomplete="new-password"
                    placeholder="Repita a senha"
                    required
                    minlength="6"
                    maxlength="128"
                >
                <button class="button primary" type="submit">
                    Criar conta <span aria-hidden="true">→</span>
                </button>
            <?= Html::endForm() ?>
            <p class="auth-switch">
                Já tem acesso? <a href="<?= Url::to(['site/login']) ?>">Entrar</a>
            </p>
        </div>
    </section>
</div>
