<?php
use skeeks\cms\themes\unify\widgets\auth\AuthWidget;
use yii\helpers\Html;
use yii\helpers\Json;
use yii\web\View;

/** @var View $this */
\skeeks\cms\themes\unify\assets\components\UnifyThemeAuthAsset::register($this);
$this->registerJs(<<<JS
jQuery.ajaxPrefilter(function(options, original, xhr) {
    const url = new URL(options.url, location.href);
    if (url.origin === location.origin && url.pathname.startsWith('/cms/auth/')) {
        xhr.setRequestHeader('X-Skeeks-Modal', '$flow');
    }
});
JS
, View::POS_END);
$this->beginPage();
?>
<!doctype html>
<html lang="ru" class="<?= $dark ? 'dark' : 'light' ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Вход</title>
<?= Html::csrfMetaTags() ?>
<?php $this->head() ?>
<style>
html{--fg:#17202e;--accent:#007274;--line:#cbd5df;--field:#fff}
html.dark{color-scheme:dark;--fg:#edf3f7;--accent:#64dcdb;--line:#455366;--field:#101721}
html,body{background:transparent!important;color:var(--fg)!important;margin:0!important;padding:0!important}
body main{padding:.35rem .25rem;font:16px/1.5 system-ui,sans-serif}
main .form-control{font-size:16px!important;background:var(--field)!important;color:var(--fg)!important;border:1px solid var(--line)!important;border-radius:12px!important;min-height:46px}
main a,main .sx-trigger-action{color:var(--accent)!important}
main .btn[type=submit],main button[type=submit]{background:#64dcdb!important;color:#102129!important;border:0!important;border-radius:12px!important;font-weight:700;width:100%;min-height:46px}
main input{accent-color:var(--accent)}
main .form-group{margin-bottom:1rem}
</style>
</head>
<body>
<?php $this->beginBody() ?>
<main inert><?= AuthWidget::widget() ?></main>
<?php $this->endBody() ?>
<script>
const main = document.querySelector('main');
fetch(location.href, {headers:{'X-Skeeks-Probe':'1'}, cache:'no-store', redirect:'error'})
    .then(r=>r.json()).then(data=>{
        if (data.ready !== true) throw Error();
        main.removeAttribute('inert');
    }).catch(()=>{
        main.textContent='Браузер не сохранил сеанс. Войдите по ссылке под формой.';
        main.removeAttribute('inert');
    });
main.querySelectorAll('a[href]:not([href^="#"])').forEach(a=>{a.target='_blank';a.rel='noopener noreferrer'});
const size = () => window.parent.postMessage({type:'sx-login-size',flow:<?= Json::htmlEncode($flow) ?>,height:main.offsetHeight},<?= Json::htmlEncode($parent) ?>);
if (window.ResizeObserver) new ResizeObserver(size).observe(main);
size();
</script>
</body></html>
<?php $this->endPage() ?>
