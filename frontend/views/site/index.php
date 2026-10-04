<?php

use app\services\RequestStoreService;
use yii\helpers\Html;
use yii\helpers\Url;
use yii\web\View;

/**
 * @var View $this
 * @var array<string, array{codigo: string, turma: string, nome: string, dia: string,
 *     horario: string, creditos: int, vagas: int, area: string}> $catalog
 * @var string $token
 * @var list<array<string, mixed>> $history
 */

$this->title = 'Minha matrícula';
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
                    <option>Computação</option>
                    <option>Matemática</option>
                    <option>Formação geral</option>
                </select>
            </label>
        </div>
        <p class="catalog-caption">Catálogo de demonstração · As vagas serão verificadas no processamento.</p>
        <div class="course-grid">

            <?php foreach ($catalog as $key => $course) : ?>
                <label
                    class="course-card"
                    data-search="<?= Html::encode(mb_strtolower($course['nome'] . ' ' . $course['codigo'])) ?>"
                    data-area="<?= Html::encode($course['area']) ?>"
                >
                    <div class="course-card-top">
                        <span class="course-code">
                            <?= Html::encode($course['codigo']) ?>
                            <span>· Turma <?= Html::encode($course['turma']) ?></span>
                        </span>
                        <input
                            type="checkbox"
                            name="disciplinas[]"
                            value="<?= Html::encode($key) ?>"
                            data-credits="<?= $course['creditos'] ?>"
                            data-name="<?= Html::encode($course['nome']) ?>"
                            aria-label="Selecionar <?= Html::encode($course['nome']) ?>"
                        >
                    </div>
                    <h3><?= Html::encode($course['nome']) ?></h3>
                    <div class="course-schedule">
                        <span aria-hidden="true">◷</span>
                        <span>
                            <?= Html::encode($course['dia']) ?>
                            <small><?= Html::encode($course['horario']) ?></small>
                        </span>
                    </div>
                    <div class="course-card-bottom">
                        <span><?= $course['creditos'] ?> créditos</span>
                        <span class="vacancies">
                            <span class="status-dot"></span><?= $course['vagas'] ?> vagas estimadas
                        </span>
                    </div>
                </label>
            <?php endforeach; ?>
        </div>
        <p id="search-empty" class="empty-search" hidden>
            Nenhuma disciplina encontrada. Tente outro nome ou área.
        </p>
    </section>
    <aside class="summary-panel" aria-label="Resumo da grade">
        <div class="section-heading">
            <h2>Sua grade</h2>
            <span class="summary-icon" aria-hidden="true">▦</span>
        </div>
        <p class="muted small">Um semestre que combina com você.</p>
        <div id="selection-empty" class="selection-empty">
            <span aria-hidden="true">＋</span>
            <strong>Comece a montar sua grade</strong>
            <p>Selecione as disciplinas ao lado para visualizar seu resumo.</p>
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
