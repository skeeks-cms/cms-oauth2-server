<?php

return [
    'as oauthModal' => \skeeks\cms\oauth2\ModalSession::class,
    'modules' => [
        'cms' => [
            'controllerMap' => [
                'oauth' => \skeeks\cms\oauth2\controllers\OauthController::class,
                'admin-profile' => \skeeks\cms\oauth2\controllers\AdminProfileController::class,
            ],
        ],
    ],
    'components' => [
        'urlManager' => [
            'rules' => [
                '.well-known/oauth-authorization-server' => 'cms/oauth/authorization-server',
                '.well-known/oauth-authorization-server/<path:.+>' => 'cms/oauth/authorization-server',
                '.well-known/oauth-protected-resource' => 'cms/oauth/protected-resource',
                '.well-known/oauth-protected-resource/<path:.+>' => 'cms/oauth/protected-resource',
            ],
        ],
    ],
];
