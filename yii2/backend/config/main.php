<?php

use dektrium\user\filters\BackendFilter;
use dektrium\user\models\User;
use kartik\tree\Module;
use mdm\admin\components\AccessControl;
use mdm\admin\controllers\AssignmentController;

$params = array_merge(
    require __DIR__ . '/../../common/config/params.php',
    require __DIR__ . '/params.php'
);

return [
    'id' => 'app-backend',
    'name' => 'Штаб',
    'language' => 'ru-RU',

    'basePath' => dirname(__DIR__),
    'controllerNamespace' => 'backend\controllers',
    'controllerMap' => \common\modules\world\admin\WorldEntityCatalog::controllers(),
    'bootstrap' => ['log', 'admin', 'exchange', 'games', 'forum', 'world', \common\services\user\ActivityBootstrap::class],
    'modules' => [
        'user' => [
            'class' => 'dektrium\user\Module',
            'modelMap' => ['LoginForm' => \backend\models\user\LoginForm::class],
            // Match API login: legacy accounts may have no confirmed_at value.
            'enableConfirmation' => false,
            'enableUnconfirmedLogin' => true,
//            'admins' => ['admin'],
            'adminPermission' => 'p-admin',
            // following line will restrict access to profile, recovery, registration and settings controllers from backend
            'as backend' => BackendFilter::class,
        ],
        'admin' => [
            'class' => \mdm\admin\Module::class,
            'layout' => 'left-menu',
            'defaultRoute' => 'assignment',
            'controllerMap' => [
                'assignment' => [
                    'class' => AssignmentController::class,
                    'userClassName' => User::class,
                    'idField' => 'id',
                ],
            ],
        ],
        'redirect' => [
            'class' => fedornabilkin\redirect\Module::class,
//            'frontendHost' => 'http://ablaki.ru',
        ],
        'binds' => [
            'class' => fedornabilkin\binds\Module::class,
        ],
        'treemanager' => [
            'class' => Module::class,
            'dataStructure' => [
                'keyAttribute' => 'id',
            ],
        ],
    ],
    'components' => [
        'request' => [
            'csrfParam' => '_csrf-backend',
            'cookieValidationKey' => 'zrBj4r-V6wTo1eEnPlGYqOdvhXAhGQJW',
        ],
        'user' => [
            'identityClass' => \common\models\user\User::class,
            'enableAutoLogin' => true,
            'identityCookie' => ['name' => '_identity-backend', 'httpOnly' => true],
        ],
        'session' => [
            // this is the name of the session cookie used for login on the backend
            'name' => 'advanced-backend',
        ],
        'errorHandler' => [
            'errorAction' => 'site/error',
        ],

        'urlManager' => [
            'enablePrettyUrl' => true,
            'showScriptName' => false,
            'rules' => [
                'login-key/<key:[\w\-]+>' => 'site/login-key',
            ],
        ],
        'view' => [
            'theme' => [
                'pathMap' => [
                    '@app/views' => '@app/views/admin',
                ],
            ],
        ],

    ],
    'as access' => [
        'class' => AccessControl::class,
        'allowActions' => [
            'referral-contest/index', // Controller checks p-admin for every action.
            'auth-settings/index', // Controller requires p-admin and retains CSRF protection.
            'entity-lookup/index',
            'entity-lookup/cells',
            'user/security/logout',
            'user/security/login',
            'user/logout',
            'user/login',
            'site/login-key',
//            'debug/*',
//            'site/*',
        ]
    ],
    'params' => $params,
];
