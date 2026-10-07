<?php

use app\services\CatalogService;
use app\services\RequestStoreService;
use app\services\WeekScheduleService;
use yii\helpers\Html;
use yii\helpers\Url;
use yii\web\View;

/**
 * @var View $this
 * @var array<string, array{codigo: string, turma: string, nome: string, dia: string, horario: string,
 *     diaSemana: string, inicio: string, fim: string, creditos: int, area: string, vagas: int,
 *     ocupadas: int, disponiveis: int, preRequisitos: list<string>}> $catalog
 * @var string $token
 * @var list<array<string, mixed>> $history
 */

$this->title = 'Minha matrícula';
$week = WeekScheduleService::build($catalog);
$slots = WeekScheduleService::slots();
// Dia com turmas lado a lado ganha largura proporcional ao número de raias
$columnsTemplate = '58px';

foreach ($week['columns'] as $day) {
    $columnsTemplate .= ' minmax(' . (120 * $day['lanes']) . 'px, ' . $day['lanes'] . 'fr)';
}
?>
<div class="page-heading">
    <div>
        <span class="eyebrow">PLANEJE O SEU SEMESTRE</span>
        <h1>Minha matrícula<span class="heading-dot">.</span></h1>
        <p class="muted">Escolha as disciplinas que farão parte da sua próxima etapa.</p>
    </div>
    <div class="semester-card">
        <small>SEMESTRE LETIVO</small>
        <strong><?= Html::encode(Yii::$app->params['semestre']) ?></strong>
    </div>
</div>
<div class="notice">
    <span class="notice-symbol" aria-hidden="true">↗</span>
    <div>
        <strong>Você solicita. A universidade confirma.</strong>
        <p>
            Após o envio, sua grade será analisada.
            Acompanhe vagas, pré-requisitos e o resultado pelo protocolo.
        </p>
    </div>
</div>
<?= Html::beginForm(['site/submit'], 'post', ['id' => 'enrollment-form', 'data-draft' => $token]) ?>
<?= Html::hiddenInput('token', $token) ?>
<div class="enrollment-layout">
    <section class="catalog-panel" aria-label="Disciplinas disponíveis">
        <div class="section-heading">
            <h2>Disciplinas disponíveis</h2>
            <span class="count-pill"><?= count($catalog) ?> turmas</span>
        </div>
        <div class="catalog-tools">
            <label class="search-field">
                <span aria-hidden="true">⌕</span>
                <input
                    id="course-search"
                    type="search"
                    placeholder="Buscar por nome ou código"
                    aria-label="Buscar disciplinas"
                >
            </label>
            <label class="filter-label">
                <span class="sr-only">Área da disciplina</span>
                <select id="course-area">
                    <option value="">Todas as áreas</option>

                    <?php foreach (CatalogService::areas($catalog) as $area) : ?>
                        <option><?= Html::encode($area) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        </div>
        <p class="catalog-caption">
            Vagas informadas pelo Serviço Acadêmico · A vaga só é garantida no processamento.
            Escolher uma turma bloqueia as que chocam com ela no mesmo dia e as outras turmas da mesma disciplina.
        </p>
        <div class="week-scroll">
            <div
                class="week-grid"
                style="grid-template-columns: <?= Html::encode($columnsTemplate) ?>"
                role="group"
                aria-label="Grade semanal de turmas"
            >
                <div class="week-corner" aria-hidden="true"></div>

                <?php $column = 2; ?>
                <?php foreach ($week['columns'] as $day) : ?>
                    <div class="week-day-head" style="grid-column: <?= $column++ ?>">
                        <?= Html::encode($day['label']) ?>
                    </div>
                <?php endforeach; ?>
                <div class="week-times" aria-hidden="true">

                    <?php foreach ($slots as $slot) : ?>
                        <div class="week-time">
                            <strong><?= Html::encode($slot['start']) ?></strong>
                            <small><?= Html::encode($slot['end']) ?></small>
                        </div>
                    <?php endforeach; ?>
                </div>

                <?php $column = 2; ?>
                <?php foreach ($week['columns'] as $day) : ?>
                    <div
                        class="week-day"
                        style="grid-column: <?= $column++ ?>; --lanes: <?= $day['lanes'] ?>"
                        role="group"
                        aria-label="<?= Html::encode($day['label']) ?>"
                    >

                        <?php foreach ($slots as $index => $slot) : ?>
                            <div class="week-cell" style="grid-row: <?= $index + 1 ?>" aria-hidden="true"></div>
                        <?php endforeach; ?>

                        <?php foreach ($day['items'] as $item) : ?>
                            <?= $this->render('_course-card', [
                                'key' => $item['key'],
                                'course' => $catalog[$item['key']],
                                'compact' => true,
                                'style' => 'grid-row: ' . $item['rowStart'] . ' / ' . $item['rowEnd']
                                    . '; grid-column: ' . $item['lane']
                            ]) ?>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <?php if ($week['outside']) : ?>
            <h3 class="outside-title">Fora da grade semanal</h3>
            <p class="catalog-caption">Turmas aos sábados, fora das 18:00 às 22:00 ou ainda sem horário.</p>
            <div class="course-grid">

                <?php foreach ($week['outside'] as $key) : ?>
                    <?= $this->render('_course-card', [
                        'key' => $key,
                        'course' => $catalog[$key],
                        'compact' => false,
                        'style' => ''
                    ]) ?>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <p id="search-empty" class="empty-search" hidden>
            Nenhuma disciplina encontrada. Tente outro nome ou área.
        </p>
    </section>
    <aside class="summary-panel" aria-label="Resumo da grade">
        <div class="section-heading">
            <h2>Sua grade</h2>
            <span class="summary-icon" aria-hidden="true">▦</span>
        </div>
        <p class="muted small">Selecione as turmas na grade.</p>
        <div id="selection-empty" class="selection-empty">
            <span aria-hidden="true">＋</span>
            <strong>Comece a montar sua grade</strong>
            <p>Clique nas turmas da grade semanal para adicioná-las.</p>
        </div>
        <ul id="selected-courses" class="selected-courses" aria-live="polite"></ul>
        <div class="summary-totals">
            <div>
                <span>Disciplinas</span>
                <strong id="selected-count">0</strong>
            </div>
            <div>
                <span>Total de créditos</span>
                <strong id="selected-credits">0</strong>
            </div>
        </div>
        <button id="submit-enrollment" class="button primary" type="submit">
            Solicitar matrícula <span aria-hidden="true">→</span>
        </button>
        <p class="summary-footnote">
            O envio não garante as vagas.
            Você receberá um protocolo após a confirmação da solicitação.
        </p>
    </aside>
</div>
<?= Html::endForm() ?>

<?php if ($history) : ?>
    <?php $latest = $history[0]; ?>
    <a class="latest-request" href="<?= Url::to(['site/protocol', 'protocolo' => $latest['protocolo']]) ?>">
        <div>
            <span class="eyebrow">ÚLTIMA SOLICITAÇÃO</span>
            <strong><?= Html::encode($latest['protocolo']) ?></strong>
        </div>
        <span class="badge <?= Html::encode(strtolower($latest['status'])) ?>">
            <?= Html::encode(RequestStoreService::label($latest['status'])) ?>
        </span>
        <span aria-hidden="true">→</span>
    </a>
<?php endif; ?>
<noscript>
    <p class="notice">
        Selecione as disciplinas e envie o formulário. O resumo interativo precisa de JavaScript.
    </p>
</noscript>
