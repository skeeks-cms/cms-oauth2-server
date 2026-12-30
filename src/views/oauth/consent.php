<?php
/**
 * The consent screen (controllers\OauthController::actionAuthorize).
 *
 * Standalone on purpose: no site or cabinet layout, no asset bundles, counters
 * or widgets. The response carries a Content-Security-Policy that allows only
 * the inline style and script of this file (by nonce), so nothing else can run
 * next to the "allow" button. Follows the light/dark choice of the cabinets.
 *
 * @var yii\web\View $this
 * @var string $nonce
 * @var string|null $notice
 * @var string $clientName   the name the client sent about itself, normalized
 * @var array $target        ['host' => string, 'loopback' => bool]
 * @var string $siteHost
 * @var string $siteName
 * @var \yii\web\IdentityInterface $user
 * @var array $scopeGroups
 * @var array $scopeSummary
 * @var int $scopeCount
 * @var int $idleDays
 * @var bool $renewable
 * @var bool $remembers
 * @var string $consentRequest
 * @var string $formAction
 * @var array|null $ownApp   the short screen of an own application (services\OauthOwnAppService::match), null — the strict screen
 */

use yii\helpers\Html;

$request = Yii::$app->request;
$userName = trim((string)($user->displayName ?? ''));
$userEmail = trim((string)($user->email ?? ''));
$userLogin = trim((string)($user->email ?? '')) ?: trim((string)($user->username ?? ''));
if ($userName === '') {
    $userName = $userLogin;
    $userLogin = '';
}
$plural = function (int $n, string $one, string $few, string $many): string {
    $n10 = $n % 10;
    $n100 = $n % 100;
    if ($n10 === 1 && $n100 !== 11) { return $one; }
    if ($n10 >= 2 && $n10 <= 4 && ($n100 < 12 || $n100 > 14)) { return $few; }
    return $many;
};
?><!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title><?= Html::encode($ownApp ? $ownApp['title'] : 'Доступ для приложения') ?> — <?= Html::encode($siteHost) ?></title>
    <script nonce="<?= Html::encode($nonce) ?>">
        (function (root) {
            // The same stored choice as the cabinets; the system preference only when nothing is stored.
            try {
                var mode = window.localStorage.getItem('sx-theme-mode');
                if (mode === 'light' || mode === 'dark') { root.setAttribute('data-sx-theme', mode); }
            } catch (e) {}
        })(document.documentElement);
    </script>
    <style nonce="<?= Html::encode($nonce) ?>">
        :root {
            color-scheme: light;
            --sx-oauth-bg: #f3f4f6; --sx-oauth-surface: #ffffff; --sx-oauth-border: #e2e5ea;
            --sx-oauth-text: #1c2026; --sx-oauth-muted: #5b6472; --sx-oauth-soft: #f6f7f9;
            --sx-oauth-accent: #1f6feb; --sx-oauth-accent-text: #ffffff;
            --sx-oauth-warn-bg: #fff7e6; --sx-oauth-warn-text: #7a4a00; --sx-oauth-warn-border: #f3d9a4;
            --sx-oauth-change-bg: #fdecea; --sx-oauth-change-text: #a3261a;
            --sx-oauth-read-bg: #eaf1ff; --sx-oauth-read-text: #1d4fa8;
            --sx-oauth-shadow: 0 6px 28px rgba(16, 24, 40, .08);
        }
        :root[data-sx-theme="dark"] {
            color-scheme: dark;
            --sx-oauth-bg: #0f1216; --sx-oauth-surface: #191d23; --sx-oauth-border: #2b313a;
            --sx-oauth-text: #e7eaee; --sx-oauth-muted: #a0a8b4; --sx-oauth-soft: #20252d;
            --sx-oauth-accent: #4c8dff; --sx-oauth-accent-text: #0b1220;
            --sx-oauth-warn-bg: #2e2410; --sx-oauth-warn-text: #f6d488; --sx-oauth-warn-border: #55431a;
            --sx-oauth-change-bg: #3b1916; --sx-oauth-change-text: #ffb3a8;
            --sx-oauth-read-bg: #17263f; --sx-oauth-read-text: #a9c7ff;
            --sx-oauth-shadow: none;
        }
        @media (prefers-color-scheme: dark) {
            :root:not([data-sx-theme]) {
                color-scheme: dark;
                --sx-oauth-bg: #0f1216; --sx-oauth-surface: #191d23; --sx-oauth-border: #2b313a;
                --sx-oauth-text: #e7eaee; --sx-oauth-muted: #a0a8b4; --sx-oauth-soft: #20252d;
                --sx-oauth-accent: #4c8dff; --sx-oauth-accent-text: #0b1220;
                --sx-oauth-warn-bg: #2e2410; --sx-oauth-warn-text: #f6d488; --sx-oauth-warn-border: #55431a;
                --sx-oauth-change-bg: #3b1916; --sx-oauth-change-text: #ffb3a8;
                --sx-oauth-read-bg: #17263f; --sx-oauth-read-text: #a9c7ff;
                --sx-oauth-shadow: none;
            }
        }
        *, *::before, *::after { box-sizing: border-box; }
        body {
            margin: 0; min-height: 100vh; padding: 24px 16px; display: flex; justify-content: center; align-items: flex-start;
            font: 15px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            background: var(--sx-oauth-bg); color: var(--sx-oauth-text);
        }
        .sx-oauth-consent { width: 100%; max-width: 560px; background: var(--sx-oauth-surface); border: 1px solid var(--sx-oauth-border); border-radius: 16px; box-shadow: var(--sx-oauth-shadow); }
        .sx-oauth-consent__header { padding: 24px 28px 0; }
        .sx-oauth-consent__site { margin: 0 0 6px; color: var(--sx-oauth-muted); font-size: 13px; overflow-wrap: anywhere; }
        .sx-oauth-consent__title { margin: 0; font-size: 22px; line-height: 1.25; font-weight: 650; }
        .sx-oauth-consent__body { padding: 20px 28px 4px; display: grid; gap: 18px; }
        .sx-oauth-consent__notice { margin: 0; padding: 10px 14px; border-radius: 10px; background: var(--sx-oauth-warn-bg); color: var(--sx-oauth-warn-text); border: 1px solid var(--sx-oauth-warn-border); }
        .sx-oauth-consent__label { margin: 0 0 4px; font-size: 12px; letter-spacing: .04em; text-transform: uppercase; color: var(--sx-oauth-muted); }
        .sx-oauth-consent__value { margin: 0; font-size: 16px; font-weight: 600; overflow-wrap: anywhere; }
        .sx-oauth-consent__hint { margin: 4px 0 0; font-size: 13px; color: var(--sx-oauth-muted); overflow-wrap: anywhere; }
        .sx-oauth-consent__target { padding: 16px 18px; border-radius: 12px; background: var(--sx-oauth-soft); border: 1px solid var(--sx-oauth-border); }
        .sx-oauth-consent__host { margin: 0; font-size: 26px; line-height: 1.2; font-weight: 700; overflow-wrap: anywhere; word-break: break-word; }
        .sx-oauth-consent__warning { margin: 12px 0 0; padding: 10px 14px; border-radius: 10px; font-size: 14px; background: var(--sx-oauth-warn-bg); color: var(--sx-oauth-warn-text); border: 1px solid var(--sx-oauth-warn-border); }
        .sx-oauth-consent__facts { display: grid; gap: 14px; grid-template-columns: 1fr 1fr; }
        .sx-oauth-consent__rights { border-top: 1px solid var(--sx-oauth-border); padding-top: 18px; }
        .sx-oauth-consent__summary { margin: 0 0 12px; }
        .sx-oauth-scope-group { margin: 0 0 14px; }
        .sx-oauth-scope-group__title { margin: 0 0 6px; font-size: 14px; font-weight: 650; }
        .sx-oauth-scope-list { margin: 0; padding: 0; list-style: none; display: grid; gap: 6px; }
        .sx-oauth-scope { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; gap: 4px 12px; padding: 7px 12px; border-radius: 8px; background: var(--sx-oauth-soft); }
        .sx-oauth-scope__title { overflow-wrap: anywhere; }
        .sx-oauth-scope__actions { display: flex; flex-wrap: wrap; gap: 4px; }
        .sx-oauth-tag { display: inline-block; padding: 1px 8px; border-radius: 999px; font-size: 12px; line-height: 1.6; white-space: nowrap; background: var(--sx-oauth-read-bg); color: var(--sx-oauth-read-text); }
        .sx-oauth-tag--changes { background: var(--sx-oauth-change-bg); color: var(--sx-oauth-change-text); }
        .sx-oauth-own { display: grid; gap: 14px; padding: 16px 18px; border-radius: 12px; background: var(--sx-oauth-soft); border: 1px solid var(--sx-oauth-border); }
        .sx-oauth-own__row { min-width: 0; }
        .sx-oauth-own__text { display: grid; gap: 10px; }
        .sx-oauth-own__text p { margin: 0; }
        .sx-oauth-own__note { color: var(--sx-oauth-muted); font-size: 14px; }
        .sx-oauth-link { appearance: none; margin: 6px 0 0; padding: 0; border: 0; background: none; color: var(--sx-oauth-accent); font: inherit; font-size: 14px; text-decoration: underline; text-underline-offset: 2px; cursor: pointer; text-align: left; }
        .sx-oauth-link:focus-visible { outline: 3px solid var(--sx-oauth-accent); outline-offset: 2px; border-radius: 4px; }
        .sx-oauth-consent__term { margin: 0; font-size: 14px; color: var(--sx-oauth-muted); }
        .sx-oauth-consent__term a { color: inherit; }
        .sx-oauth-consent__footer { position: sticky; bottom: 0; padding: 16px 28px 22px; background: var(--sx-oauth-surface); border-top: 1px solid var(--sx-oauth-border); margin-top: 18px; border-radius: 0 0 16px 16px; }
        .sx-oauth-consent__actions { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
        .sx-oauth-button { appearance: none; width: 100%; min-height: 46px; padding: 10px 16px; border-radius: 10px; border: 1px solid var(--sx-oauth-border); background: var(--sx-oauth-surface); color: var(--sx-oauth-text); font: 600 15px/1.3 inherit; cursor: pointer; }
        .sx-oauth-button--primary { border-color: var(--sx-oauth-accent); background: var(--sx-oauth-accent); color: var(--sx-oauth-accent-text); }
        .sx-oauth-button:focus-visible { outline: 3px solid var(--sx-oauth-accent); outline-offset: 2px; }
        @media (max-width: 520px) {
            body { padding: 0; }
            .sx-oauth-consent { border-radius: 0; border-left: 0; border-right: 0; min-height: 100vh; }
            .sx-oauth-consent__footer { border-radius: 0; }
            .sx-oauth-consent__header { padding: 20px 18px 0; }
            .sx-oauth-consent__body { padding: 16px 18px 4px; }
            .sx-oauth-consent__footer { padding: 14px 18px 18px; }
            .sx-oauth-consent__facts { grid-template-columns: 1fr; }
            .sx-oauth-consent__host { font-size: 22px; }
        }
    </style>
</head>
<body>
<main class="sx-oauth-consent">
    <header class="sx-oauth-consent__header">
        <p class="sx-oauth-consent__site"><?= Html::encode($siteName !== '' && $siteName !== $siteHost ? $siteName.' · '.$siteHost : $siteHost) ?></p>
        <h1 class="sx-oauth-consent__title"><?= $ownApp ? Html::encode($ownApp['title']) : 'Разрешить приложению работать от вашего имени?' ?></h1>
    </header>

    <form method="post" action="<?= Html::encode($formAction) ?>" autocomplete="off">
        <?= Html::hiddenInput($request->csrfParam, $request->getCsrfToken()) ?>
        <?= Html::hiddenInput('consent_request', $consentRequest) ?>

        <div class="sx-oauth-consent__body">
            <?php if ($notice): ?>
                <p class="sx-oauth-consent__notice"><?= Html::encode($notice) ?></p>
            <?php endif; ?>

            <?php if ($ownApp): ?>
            <section class="sx-oauth-own">
                <div class="sx-oauth-own__row">
                    <p class="sx-oauth-consent__label">Вы входите как</p>
                    <p class="sx-oauth-consent__value"><?= Html::encode($userName) ?></p>
                    <?php /* Only an address the person knows as theirs: a login made by the system says nothing to them. */ ?>
                    <?php if ($userEmail !== '' && $userEmail !== $userName): ?>
                        <p class="sx-oauth-consent__hint"><?= Html::encode($userEmail) ?></p>
                    <?php endif; ?>
                    <button type="submit" form="sx-oauth-switch" name="decision" value="switch" class="sx-oauth-link">Войти под другой учётной записью</button>
                </div>
                <div class="sx-oauth-own__row">
                    <p class="sx-oauth-consent__label">Сайт</p>
                    <p class="sx-oauth-consent__value"><?= Html::encode($ownApp['site']) ?></p>
                </div>
            </section>
            <section class="sx-oauth-own__text">
                <?php foreach ($ownApp['access'] as $line): ?>
                    <p><?= Html::encode($line) ?></p>
                <?php endforeach; ?>
                <?php foreach ($ownApp['notes'] as $line): ?>
                    <p class="sx-oauth-own__note"><?= Html::encode($line) ?></p>
                <?php endforeach; ?>
            </section>
            <?php if ($ownApp['revoke'] !== ''): ?>
                <p class="sx-oauth-consent__term"><?= Html::encode($ownApp['revoke']) ?></p>
            <?php endif; ?>
            <?php else: ?>
            <section class="sx-oauth-consent__target">
                <p class="sx-oauth-consent__label">Куда уйдёт ключ доступа</p>
                <?php if ($target['loopback']): ?>
                    <p class="sx-oauth-consent__host">Приложение на этом компьютере</p>
                    <p class="sx-oauth-consent__hint">Ключ получит программа, запущенная на вашем устройстве (<?= Html::encode($target['host']) ?>). Разрешайте, если вы сами только что начали подключение в этой программе.</p>
                <?php else: ?>
                    <p class="sx-oauth-consent__host"><?= Html::encode($target['host']) ?></p>
                    <p class="sx-oauth-consent__warning">Ключ получит сервис по этому адресу. Разрешайте, только если вы знаете этот адрес и сами только что начали подключение в приложении. Перешли по ссылке из письма или сообщения — откажите.</p>
                <?php endif; ?>
            </section>

            <div class="sx-oauth-consent__facts">
                <section>
                    <p class="sx-oauth-consent__label">Приложение называет себя</p>
                    <p class="sx-oauth-consent__value"><?= Html::encode($clientName) ?></p>
                    <p class="sx-oauth-consent__hint">Название прислало само приложение, оно не проверено.</p>
                </section>
                <section>
                    <p class="sx-oauth-consent__label">От чьего имени</p>
                    <p class="sx-oauth-consent__value"><?= Html::encode($userName) ?></p>
                    <p class="sx-oauth-consent__hint"><?= Html::encode(($userLogin !== '' ? $userLogin.' · ' : '').'сайт '.$siteHost) ?></p>
                </section>
            </div>

            <section class="sx-oauth-consent__rights">
                <p class="sx-oauth-consent__label">Что сможет приложение</p>
                <p class="sx-oauth-consent__summary">
                    Действовать на сайте <?= Html::encode($siteHost) ?> как вы, в пределах ваших прав:
                    <?php if ($scopeSummary['changes']): ?>
                        изменять данные или отправлять сообщения — <?= (int)$scopeSummary['changes'] ?> <?= $plural((int)$scopeSummary['changes'], 'раздел', 'раздела', 'разделов') ?><?= $scopeSummary['read_only'] ? ',' : '.' ?>
                    <?php endif; ?>
                    <?php if ($scopeSummary['read_only']): ?>
                        только просматривать — <?= (int)$scopeSummary['read_only'] ?> <?= $plural((int)$scopeSummary['read_only'], 'раздел', 'раздела', 'разделов') ?>.
                    <?php endif; ?>
                </p>
                <?php foreach ($scopeGroups as $group): ?>
                    <div class="sx-oauth-scope-group">
                        <h2 class="sx-oauth-scope-group__title"><?= Html::encode($group['title']) ?></h2>
                        <ul class="sx-oauth-scope-list">
                            <?php foreach ($group['items'] as $item): ?>
                                <li class="sx-oauth-scope">
                                    <span class="sx-oauth-scope__title"><?= Html::encode($item['title']) ?></span>
                                    <span class="sx-oauth-scope__actions">
                                        <?php foreach ($item['actions'] as $action): ?>
                                            <span class="sx-oauth-tag<?= $action['changes'] ? ' sx-oauth-tag--changes' : '' ?>"><?= Html::encode($action['title']) ?></span>
                                        <?php endforeach; ?>
                                        <?php if (!$item['actions']): ?>
                                            <span class="sx-oauth-tag sx-oauth-tag--changes">особое право</span>
                                        <?php endif; ?>
                                    </span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endforeach; ?>
            </section>

            <p class="sx-oauth-consent__term">
                <?php if ($renewable): ?>
                    Доступ действует, пока приложение им пользуется: если оно не обращается к сайту <?= (int)$idleDays ?> <?= $plural((int)$idleDays, 'день', 'дня', 'дней') ?>, доступ прекращается сам.
                <?php else: ?>
                    Доступ действует <?= (int)$idleDays ?> <?= $plural((int)$idleDays, 'день', 'дня', 'дней') ?>.
                <?php endif; ?>
                Отозвать его можно в любой момент: профиль → «Подключённые приложения».
                <?php if ($remembers): ?>
                    Повторное подключение этой же программы с теми же правами пройдёт без этого вопроса.
                <?php endif; ?>
            </p>
            <?php endif; ?>
        </div>

        <footer class="sx-oauth-consent__footer">
            <div class="sx-oauth-consent__actions">
                <button type="submit" name="decision" value="deny" class="sx-oauth-button"><?= $ownApp ? 'Отмена' : 'Отказать' ?></button>
                <button type="submit" name="decision" value="allow" class="sx-oauth-button sx-oauth-button--primary"><?= $ownApp ? 'Продолжить' : 'Разрешить' ?></button>
            </div>
        </footer>
    </form>
    <?php if ($ownApp): ?>
        <?php /* A form of its own, after the main one: the button "another account" is never what Enter presses. The decision is the button's own value: a hidden field would be sent by a client that copies the hidden fields of the page. */ ?>
        <form method="post" action="<?= Html::encode($formAction) ?>" id="sx-oauth-switch" autocomplete="off">
            <?= Html::hiddenInput($request->csrfParam, $request->getCsrfToken()) ?>
            <?= Html::hiddenInput('consent_request', $consentRequest) ?>
        </form>
    <?php endif; ?>
</main>
<?php if (!empty($flow)): ?>
<script nonce="<?= Html::encode($nonce) ?>">
window.parent.postMessage({type:'sx-login-size',flow:<?= \yii\helpers\Json::htmlEncode($flow) ?>,height:document.querySelector('main').offsetHeight},<?= \yii\helpers\Json::htmlEncode($parentOrigin) ?>);
</script>
<?php endif ?>
</body>
</html>
