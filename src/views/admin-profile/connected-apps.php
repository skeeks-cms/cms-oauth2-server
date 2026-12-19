<?php

use skeeks\cms\oauth2\models\CmsOauthClient;
use skeeks\cms\oauth2\services\OauthClientService;
use skeeks\cms\oauth2\services\OauthScopeDescriber;
use yii\helpers\Html;

$server = Yii::$app->get('oauth2Server');
$describer = new OauthScopeDescriber($server->getScopeLabels());
$clientService = new OauthClientService(['server' => $server]);

/* @var $this yii\web\View */
/* @var $connections array */
?>

<div class="sx-oauth-connections" style="max-width: 70rem;">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
        <div>
            <h3 class="mb-1">Подключённые приложения</h3>
            <div class="text-muted">Приложения, которым вы разрешили работать от вашего имени.</div>
        </div>

        <?php if ($connections) : ?>
            <?= Html::beginForm(['/cms/admin-profile/revoke-all-oauth-connections'], 'post', [
                'class' => 'mt-2',
                'onsubmit' => "return confirm('Отозвать все OAuth-подключения? Все приложения потеряют доступ и потребуют повторной авторизации.');",
            ]) ?>
                <?= Html::submitButton('Отозвать все подключения', ['class' => 'btn btn-outline-danger']) ?>
            <?= Html::endForm() ?>
        <?php endif; ?>
    </div>

    <?php if (!$connections) : ?>
        <div class="alert alert-light border">У вас нет активных OAuth-подключений.</div>
    <?php endif; ?>

    <?php foreach ($connections as $connection) : ?>
        <?php $client = $connection['client']; ?>
        <div class="card mb-3">
            <div class="card-body">
                <div class="d-flex flex-wrap justify-content-between align-items-start">
                    <div class="pr-3">
                        <h4 class="mb-1"><?= Html::encode($clientService->normalizeName($client->name, 60) ?: 'OAuth-приложение') ?></h4>
                        <?php if ($connection['targets']) : ?>
                            <div class="mb-2">
                                <strong>Ключ получает:</strong> <?= Html::encode(implode(', ', $connection['targets'])) ?>
                                <span class="text-muted">· название прислало само приложение</span>
                            </div>
                        <?php endif; ?>
                        <div class="text-muted mb-2">
                            Последнее обновление доступа: <?= Yii::$app->formatter->asDatetime($connection['last_issued_at']) ?>
                            · Активных сессий: <?= (int)$connection['session_count'] ?>
                        </div>

                        <div class="small text-muted mb-2">
                            <?php if ($connection['last_used_at']) : ?>
                                Последнее использование: <?= Yii::$app->formatter->asDatetime($connection['last_used_at']) ?> ·
                            <?php endif; ?>
                            <?php if ($connection['access_expires_at']) : ?>
                                Ключ действует до: <?= Yii::$app->formatter->asDatetime($connection['access_expires_at']) ?>
                            <?php else : ?>
                                Действующего ключа нет
                            <?php endif; ?>
                            <?php if ($connection['refresh_expires_at']) : ?>
                                · Автообновление до: <?= Yii::$app->formatter->asDatetime($connection['refresh_expires_at']) ?>
                            <?php else : ?>
                                · Автообновление недоступно
                            <?php endif; ?>
                            <?php if ($connection['consent_expires_at']) : ?>
                                · Повторное подключение без вопроса до: <?= Yii::$app->formatter->asDatetime($connection['consent_expires_at']) ?>
                            <?php endif; ?>
                        </div>

                        <div class="mb-2">
                            <?php if ($client->scope_mode === CmsOauthClient::SCOPE_MODE_FIXED) : ?>
                                <span class="badge badge-secondary">Фиксированные разрешения</span>
                            <?php else : ?>
                                <span class="badge badge-info">Актуальные разрешения сервиса</span>
                            <?php endif; ?>
                        </div>

                        <?php if ($connection['resources']) : ?>
                            <div class="small mb-1">
                                <strong>Ресурс:</strong> <?= Html::encode(implode(', ', $connection['resources'])) ?>
                            </div>
                        <?php endif; ?>

                        <?php if ($connection['scopes']) : ?>
                            <details class="small">
                                <summary>Выданные разрешения (<?= count($connection['scopes']) ?>)</summary>
                                <?php foreach ($describer->describe($connection['scopes']) as $group) : ?>
                                    <div class="mt-2">
                                        <strong><?= Html::encode($group['title']) ?>:</strong>
                                        <?= Html::encode(implode('; ', array_map(function ($item) {
                                            $actions = array_column($item['actions'], 'title');
                                            return $item['title'].($actions ? ' — '.implode(', ', $actions) : '');
                                        }, $group['items']))) ?>
                                    </div>
                                <?php endforeach; ?>
                            </details>
                        <?php endif; ?>
                    </div>

                    <div class="mt-2">
                        <?= Html::beginForm(['/cms/admin-profile/revoke-oauth-connection'], 'post', [
                            'onsubmit' => "return confirm('Отозвать это подключение? Приложению потребуется повторная авторизация.');",
                        ]) ?>
                            <?= Html::hiddenInput('client_id', (int)$client->id) ?>
                            <?= Html::submitButton('Отозвать', ['class' => 'btn btn-danger']) ?>
                        <?= Html::endForm() ?>
                    </div>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>
