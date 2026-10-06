<?php

use app\services\WeekScheduleService;
use yii\helpers\Html;
use yii\web\View;

/**
 * Card de uma turma: na grade semanal (compacto, posicionado pelo $style) ou na lista
 * das turmas fora da grade.
 *
 * @var View $this
 * @var string $key valor enviado pelo formulário, "CODIGO:TURMA"
 * @var array{codigo: string, turma: string, nome: string, dia: string, horario: string, diaSemana: string,
 *     inicio: string, fim: string, creditos: int, area: string, vagas: int, disponiveis: int,
 *     preRequisitos: list<string>} $course
 * @var bool $compact
 * @var string $style
 */

$full = $course['disponiveis'] === 0;
$when = trim($course['dia'] . ' ' . $course['horario']);
?>
<label
    class="course-card<?= $compact ? ' slot-card' : '' ?><?= $full ? ' is-full' : '' ?>"
    style="<?= Html::encode($style) ?>"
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
            data-code="<?= Html::encode($course['codigo']) ?>"
            data-turma="<?= Html::encode($course['turma']) ?>"
            data-day="<?= Html::encode($course['diaSemana']) ?>"
            data-start="<?= WeekScheduleService::minutes($course['inicio']) ?? '' ?>"
            data-end="<?= WeekScheduleService::minutes($course['fim']) ?? '' ?>"
            data-when="<?= Html::encode($when) ?>"
            aria-label="Selecionar <?= Html::encode($course['nome'] . ', turma ' . $course['turma'] . ', ' . $when) ?>"
        >
    </div>
    <h3><?= Html::encode($course['nome']) ?></h3>

    <?php if ($compact) : ?>
        <small class="slot-time"><?= Html::encode($course['horario']) ?></small>
    <?php else : ?>
        <div class="course-schedule">
            <span aria-hidden="true">◷</span>
            <span>
                <?= Html::encode($course['dia']) ?>
                <small><?= Html::encode($course['horario']) ?></small>
            </span>
        </div>
    <?php endif; ?>

    <?php if ($course['preRequisitos']) : ?>
        <small class="course-prereq">
            Pré-requisito: <?= Html::encode(implode(', ', $course['preRequisitos'])) ?>
        </small>
    <?php endif; ?>
    <div class="course-card-bottom">
        <span><?= $course['creditos'] ?> créditos</span>
        <span class="vacancies<?= $full ? ' full' : '' ?>">
            <span class="status-dot"></span>
            <?= $full ? 'Turma lotada' : $course['disponiveis'] . ' de ' . $course['vagas'] . ' vagas' ?>
        </span>
    </div>
    <small class="conflict-note" hidden></small>
</label>
