<?php

namespace skeeks\cms\oauth2\controllers;

use skeeks\cms\backend\BackendAction;
use skeeks\cms\oauth2\services\OauthConnectionService;
use Yii;
use yii\filters\VerbFilter;
use yii\helpers\ArrayHelper;

class AdminProfileController extends \skeeks\cms\controllers\AdminProfileController
{
    public function behaviors()
    {
        return ArrayHelper::merge(parent::behaviors(), [
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => [
                    'revoke-oauth-connection' => ['post'],
                    'revoke-all-oauth-connections' => ['post'],
                ],
            ],
        ]);
    }

    public function actions()
    {
        return ArrayHelper::merge(parent::actions(), [
            'connected-apps' => [
                'class' => BackendAction::class,
                'name' => 'Подключённые приложения',
                'icon' => 'fas fa-plug',
                'permissionNames' => [],
                'callback' => [$this, 'actionConnectedApps'],
                'priority' => 20,
                'isVisible' => true,
            ],
            'revoke-oauth-connection' => [
                'class' => BackendAction::class,
                'name' => 'Отозвать подключение',
                'permissionNames' => [],
                'callback' => [$this, 'actionRevokeOauthConnection'],
                'isVisible' => false,
            ],
            'revoke-all-oauth-connections' => [
                'class' => BackendAction::class,
                'name' => 'Отозвать все OAuth-подключения',
                'permissionNames' => [],
                'callback' => [$this, 'actionRevokeAllOauthConnections'],
                'isVisible' => false,
            ],
        ]);
    }

    public function actionConnectedApps()
    {
        return $this->render('@skeeks/cms/oauth2/views/admin-profile/connected-apps', [
            'connections' => $this->connectionService()->getActiveConnections(Yii::$app->user->id),
        ]);
    }

    public function actionRevokeOauthConnection()
    {
        $clientId = (int)Yii::$app->request->post('client_id');
        $count = $clientId > 0
            ? $this->connectionService()->revokeConnection(Yii::$app->user->id, $clientId)
            : 0;

        Yii::$app->session->setFlash(
            $count > 0 ? 'success' : 'warning',
            $count > 0 ? 'Подключение отозвано.' : 'Активное подключение не найдено.'
        );
        return $this->redirect(['/cms/admin-profile/connected-apps']);
    }

    public function actionRevokeAllOauthConnections()
    {
        $count = $this->connectionService()->revokeAll(Yii::$app->user->id);
        Yii::$app->session->setFlash(
            $count > 0 ? 'success' : 'info',
            $count > 0 ? 'Все OAuth-подключения отозваны.' : 'Активных OAuth-подключений нет.'
        );
        return $this->redirect(['/cms/admin-profile/connected-apps']);
    }

    protected function connectionService(): OauthConnectionService
    {
        return new OauthConnectionService();
    }
}
