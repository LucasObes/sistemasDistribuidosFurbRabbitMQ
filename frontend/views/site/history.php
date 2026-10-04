<?php

use app\services\RequestStoreService;
use yii\helpers\Html;
use yii\helpers\Url;
use yii\web\View;

/**
 * @var View $this
 * @var list<array<string, mixed>> $history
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
        <table>
            <thead>
                <tr>
                    <th>Protocolo</th>
                    <th>Semestre</th>
                    <th>Solicitado em</th>
                    <th>Situação</th>
                    <th><span class="sr-only">Detalhes</span></th>
                </tr>
            </thead>
            <tbody>

                <?php foreach ($history as $item) : ?>
                    <tr>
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
                            <a
                                href="<?= Url::to(['site/protocol', 'protocolo' => $item['protocolo']]) ?>"
                                aria-label="Ver <?= Html::encode($item['protocolo']) ?>"
                            >↗</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
