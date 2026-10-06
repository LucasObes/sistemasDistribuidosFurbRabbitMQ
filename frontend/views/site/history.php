<?php

use app\services\RequestStoreService;
use yii\helpers\Html;
use yii\helpers\Url;
use yii\web\View;

/**
 * @var View $this
 * @var list<array<string, mixed>> $history
 * @var array<string, array<string, array{nome: string, dia: string, horario: string}>> $catalogs
 *     catálogo de cada semestre do histórico, para nome e horário das turmas
 */

$this->title = 'Minhas solicitações';
?>
<div class="page-heading">
    <div>
        <span class="eyebrow">CADA ETAPA, EM UM SÓ LUGAR</span>
        <h1>Minhas solicitações<span class="heading-dot">.</span></h1>
        <p class="muted">Consulte seus protocolos e acompanhe a análise da sua grade.</p>
    </div>
    <a class="button primary" href="<?= Url::to(['site/index']) ?>">
        Nova solicitação <span>＋</span>
    </a>
</div>

<?php if (!$history) : ?>
    <section class="empty-state">
        <span aria-hidden="true">≡</span>
        <h2>Seu semestre começa com uma escolha.</h2>
        <p class="muted">Você ainda não enviou uma solicitação de matrícula.</p>
        <a class="button primary" href="<?= Url::to(['site/index']) ?>">Montar minha grade →</a>
    </section>
<?php else : ?>
    <div class="table-panel">
        <table class="history-table">
            <thead>
                <tr>
                    <th>Protocolo</th>
                    <th>Semestre</th>
                    <th>Solicitado em</th>
                    <th>Situação</th>
                    <th><span class="sr-only">Turmas</span></th>
                    <th><span class="sr-only">Detalhes</span></th>
                </tr>
            </thead>
            <tbody>

                <?php foreach ($history as $item) : ?>
                    <?php
                    $outcomes = RequestStoreService::outcomes($item);
                    $catalog = $catalogs[$item['semestre']] ?? [];
                    $detailsId = 'turmas-' . $item['protocolo'];
                    $pending = in_array($item['status'], ['ENVIO_PENDENTE', 'PUBLICACAO_INCERTA'], true);
                    $counts = array_count_values(array_column($outcomes, 'situacao'));
                    ?>
                    <tr class="history-row">
                        <td>
                            <a
                                class="protocol-link"
                                href="<?= Url::to(['site/protocol', 'protocolo' => $item['protocolo']]) ?>"
                            >
                                <?= Html::encode($item['protocolo']) ?>
                            </a>
                        </td>
                        <td><?= Html::encode($item['semestre']) ?></td>
                        <td>
                            <?= Html::encode((new DateTimeImmutable($item['criado_em']))->format('d/m/Y H:i')) ?>
                        </td>
                        <td>
                            <span class="badge <?= Html::encode(strtolower($item['status'])) ?>">
                                <?= Html::encode(RequestStoreService::label($item['status'])) ?>
                            </span>
                        </td>
                        <td>
                            <button
                                class="details-toggle"
                                type="button"
                                aria-expanded="false"
                                aria-controls="<?= Html::encode($detailsId) ?>"
                                data-details-toggle
                                hidden
                            >
                                <span class="details-label">Ver turmas</span>
                                <span class="details-count">(<?= count($outcomes) ?>)</span>
                                <span class="details-chevron" aria-hidden="true">▾</span>
                            </button>
                        </td>
                        <td>
                            <a
                                href="<?= Url::to(['site/protocol', 'protocolo' => $item['protocolo']]) ?>"
                                aria-label="Ver <?= Html::encode($item['protocolo']) ?>"
                            >↗</a>
                        </td>
                    </tr>
                    <tr class="history-details" id="<?= Html::encode($detailsId) ?>" hidden>
                        <td colspan="6">
                            <p class="outcome-summary">
                                <?= $counts['EFETIVADA'] ?? 0 ?> efetivada(s) ·
                                <?= $counts['RECUSADA'] ?? 0 ?> recusada(s) ·
                                <?= $counts['PENDENTE'] ?? 0 ?> aguardando
                            </p>
                            <ul class="outcome-list">

                                <?php foreach ($outcomes as $outcome) : ?>
                                    <?php
                                    $course = $catalog[$outcome['chave']] ?? null;
                                    $state = strtolower($outcome['situacao']);
                                    $reason = RequestStoreService::reason((string) $outcome['motivo']);
                                    ?>
                                    <li class="outcome <?= Html::encode($state) ?>">
                                        <span class="outcome-icon" aria-hidden="true">
                                            <?= match ($outcome['situacao']) {
                                                'EFETIVADA' => '✓',
                                                'RECUSADA' => '✕',
                                                default => '◷'
                                            } ?>
                                        </span>
                                        <div class="outcome-course">
                                            <strong><?= Html::encode($course['nome'] ?? $outcome['codigo']) ?></strong>
                                            <small>
                                                <?= Html::encode($outcome['codigo']) ?>
                                                · Turma <?= Html::encode($outcome['turma']) ?>

                                                <?php if ($course && $course['horario'] !== '') : ?>
                                                    · <?= Html::encode($course['dia'] . ' ' . $course['horario']) ?>
                                                <?php endif; ?>
                                            </small>
                                        </div>
                                        <div class="outcome-status">

                                            <?php if ($outcome['situacao'] === 'EFETIVADA') : ?>
                                                <span class="badge efetivada">Efetivada</span>
                                            <?php elseif ($outcome['situacao'] === 'RECUSADA') : ?>
                                                <span class="badge rejeitada">Recusada</span>
                                                <small><?= Html::encode($reason) ?></small>
                                            <?php else : ?>
                                                <span class="badge aguardando">
                                                    <?= $pending ? 'Envio pendente' : 'Aguardando análise' ?>
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
