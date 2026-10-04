<?php

use app\services\CatalogService;
use app\services\RequestStoreService;
use yii\helpers\Html;
use yii\helpers\Url;
use yii\web\View;

/**
 * @var View $this
 * @var array{id: int, token: string, protocolo: string, aluno: string, semestre: string,
 *     payload: string, status: string, resultado: ?string, criado_em: string} $request
 */

$this->title = $request['protocolo'];
$payload = json_decode($request['payload'], true);
$result = $request['resultado'] ? json_decode($request['resultado'], true) : null;
$pending = in_array($request['status'], ['ENVIO_PENDENTE', 'PUBLICACAO_INCERTA'], true);
$catalog = CatalogService::all();
$accepted = [];
$rejected = [];

foreach ($result['disciplinasEfetivadas'] ?? [] as $item) {
    $accepted[$item['codigo'] . ':' . $item['turma']] = true;
}

foreach ($result['disciplinasRecusadas'] ?? [] as $item) {
    $rejected[$item['codigo'] . ':' . $item['turma']] = $item['motivo'];
}

if ($pending) {
    $statusIcon = '!';
    $statusTitle = 'Ainda precisamos confirmar o envio.';
    $statusDescription = 'O envio não foi confirmado. Reenvie a mesma solicitação abaixo '
        . 'para manter o protocolo e evitar criar um novo pedido.';
} elseif ($result) {
    $statusIcon = '✓';
    $statusTitle = 'A análise da sua grade foi concluída.';
    $statusDescription = 'Confira abaixo as disciplinas aceitas e os motivos das recusas.';
} else {
    $statusIcon = '◷';
    $statusTitle = 'Solicitação recebida. Agora é com a universidade.';
    $statusDescription = 'Sua solicitação está na fila de análise. '
        . 'Atualize esta página para consultar o resultado.';
}
?>
<a class="back-link" href="<?= Url::to(['site/history']) ?>">← Minhas solicitações</a>
<div class="page-heading">
    <div>
        <span class="eyebrow">ACOMPANHAMENTO DA MATRÍCULA</span>
        <h1>Sua solicitação<span class="heading-dot">.</span></h1>
        <p class="muted">
            Protocolo <strong class="protocol-inline"><?= Html::encode($request['protocolo']) ?></strong>
        </p>
    </div>
    <span class="badge <?= Html::encode(strtolower($request['status'])) ?>">
        <?= Html::encode(RequestStoreService::label($request['status'])) ?>
    </span>
</div>
<section class="protocol-status">
    <span class="protocol-status-icon" aria-hidden="true"><?= Html::encode($statusIcon) ?></span>
    <div>
        <h2><?= Html::encode($statusTitle) ?></h2>
        <p class="muted"><?= Html::encode($statusDescription) ?></p>
    </div>
</section>
<div class="protocol-layout">
    <section class="table-panel">
        <div class="section-heading">
            <h2>Grade solicitada</h2>
            <span class="count-pill"><?= count($payload['disciplinas']) ?> disciplinas</span>
        </div>
        <table>
            <thead>
                <tr>
                    <th>Disciplina</th>
                    <th>Turma</th>
                    <th>Situação</th>
                </tr>
            </thead>
            <tbody>

                <?php foreach ($payload['disciplinas'] as $course) : ?>
                    <?php
                    $key = $course['codigo'] . ':' . $course['turma'];
                    $courseDetails = $catalog[$key] ?? null;
                    ?>
                    <tr>
                        <td>
                            <strong><?= Html::encode($courseDetails['nome'] ?? $course['codigo']) ?></strong>
                            <small><?= Html::encode($course['codigo']) ?></small>
                        </td>
                        <td><?= Html::encode($course['turma']) ?></td>
                        <td>

                            <?php if (isset($accepted[$key])) : ?>
                                <span class="badge efetivada">Efetivada</span>
                            <?php elseif (isset($rejected[$key])) : ?>
                                <span class="badge rejeitada">Recusada</span>
                                <small><?= Html::encode(RequestStoreService::reason($rejected[$key])) ?></small>
                            <?php else : ?>
                                <span class="muted">
                                    <?= $pending ? 'Envio pendente' : 'Aguardando análise' ?>
                                </span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </section>
    <aside class="details-panel">
        <h2>Detalhes do pedido</h2>
        <dl>
            <dt>Aluno</dt>
            <dd><?= Html::encode(Yii::$app->user->identity->nome) ?></dd>
            <dt>Matrícula</dt>
            <dd><?= Html::encode($request['aluno']) ?></dd>
            <dt>Semestre</dt>
            <dd><?= Html::encode($request['semestre']) ?></dd>
            <dt>Solicitado em</dt>
            <dd><?= Html::encode((new DateTimeImmutable($request['criado_em']))->format('d/m/Y · H:i')) ?></dd>
        </dl>

        <?php if ($pending) : ?>
            <?= Html::beginForm(['site/submit'], 'post') ?>
            <?= Html::hiddenInput('token', $request['token']) ?>

            <?php foreach ($payload['disciplinas'] as $item) : ?>
                <?= Html::hiddenInput('disciplinas[]', $item['codigo'] . ':' . $item['turma']) ?>
            <?php endforeach; ?>
            <button class="button primary" type="submit">Tentar envio novamente →</button>
            <?= Html::endForm() ?>
        <?php else : ?>
            <a
                class="button secondary"
                href="<?= Url::to(['site/protocol', 'protocolo' => $request['protocolo']]) ?>"
            >Atualizar situação ↻</a>
        <?php endif; ?>
    </aside>
</div>
