<?php

namespace skeeks\cms\oauth2;

use yii\base\Behavior;
use yii\web\ForbiddenHttpException;

/** Isolate a short login inside a partner page before the first component opens the CMS session. */
final class ModalSession extends Behavior
{
    public $flow;

    public function attach($app)
    {
        parent::attach($app);
        $flow = $_GET['sx_modal'] ?? $_SERVER['HTTP_X_SKEEKS_MODAL'] ?? null;
        if ($flow === null) {
            return;
        }
        $path = explode('?', $_SERVER['REQUEST_URI'] ?? '', 2)[0];
        $authorize = $path === '/cms/oauth/authorize' && isset($_GET['sx_modal']);
        $auth = preg_match('~^/cms/auth/(?:challenge|auth-by-(?:email|phone|callcheck-phone)(?:-password|-code|-sms-code)?|generate-(?:email|phone|callcheck-phone)-code)$~D', $path)
            && isset($_SERVER['HTTP_X_SKEEKS_MODAL']);
        if (!$authorize && !$auth) {
            return;
        }
        $request = $app->request;
        if (!$request->isSecureConnection || !is_string($flow) || !preg_match('/^[a-f0-9]{32}$/D', $flow)
            || $app->session->isActive || headers_sent()) {
            throw new ForbiddenHttpException();
        }
        $this->flow = $flow;
        $name = '__Host-sxModal' . $flow;
        $app->session->name = $name;
        $app->session->useStrictMode = true;
        $app->session->cookieParams = ['path' => '/', 'domain' => '', 'lifetime' => 900,
            'secure' => true, 'httponly' => true, 'samesite' => 'None'];
        $request->enableCsrfCookie = false;
        $app->user->enableAutoLogin = false;
        $app->user->idParam = '__modal_' . $flow;
        // PHP 7/8 session cookies do not all support Partitioned. Keep only the isolated
        // cookie in this response. Never send a persistent CMS identity from a frame.
        header_register_callback(static function () use ($name) {
            $last = null;
            foreach (headers_list() as $line) {
                if (stripos($line, 'Set-Cookie: ' . $name . '=') === 0) {
                    $last = $line;
                }
            }
            header_remove('Set-Cookie');
            if ($last !== null) {
                header($last . '; Partitioned', false);
            }
        });
        if ($auth && $app->session->get('modalFlow') !== $flow) {
            throw new ForbiddenHttpException();
        }
        $app->on(\yii\base\Module::EVENT_BEFORE_ACTION, static function ($event) use ($path) {
            if ($event->action->uniqueId !== ltrim($path, '/')) {
                throw new ForbiddenHttpException();
            }
        });
    }
}
