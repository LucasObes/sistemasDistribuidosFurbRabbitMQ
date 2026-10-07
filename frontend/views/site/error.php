<?php

use yii\helpers\Html;
use yii\web\HttpException;
use yii\web\View;

/**
 * @var View $this
 * @var string $name
 * @var string $message
 * @var Throwable $exception
 */

$this->title = 'Não foi possível abrir esta página';
$errorMessage = $exception instanceof HttpException
    ? $message
    : 'Ocorreu uma falha temporária. Tente novamente em instantes.';
?>
<section class="empty-state">
    <span aria-hidden="true">!</span>
    <h1><?= Html::encode($this->title) ?></h1>
    <p class="muted"><?= Html::encode($errorMessage) ?></p>
    <?= Html::a('Voltar ao portal →', ['site/index'], ['class' => 'button primary']) ?>
</section>
