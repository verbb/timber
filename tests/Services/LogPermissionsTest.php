<?php

use craft\elements\User;
use Tests\Support\CpRequestContext;
use verbb\timber\Timber;
use verbb\timber\controllers\LogsController;
use verbb\timber\helpers\LogFiles;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;

it('enforces real persisted file and action permissions for direct requests', function() {
    $previousRequest = Craft::$app->getRequest();
    $edition = Craft::$app->getEdition();
    Craft::$app->setEdition(Craft::Pro);
    CpRequestContext::activate();
    // Match CP boot: the normal console test bootstrap does not register utilities.
    $utilityRegistration = new ReflectionMethod(Timber::class, '_registerUtilities');
    $utilityRegistration->invoke(Timber::$plugin);
    $permissionRegistration = new ReflectionMethod(Timber::class, '_registerPermissions');
    $permissionRegistration->invoke(Timber::$plugin);
    $file = Craft::getAlias('@storage/logs') . '/permission-fixture.log';
    file_put_contents($file, "2026-09-16 08:00:00 [web.INFO] [app] Private fixture\n");
    $catalog = new ReflectionProperty(LogFiles::class, 'allFiles');
    $catalog->setValue(null, null);
    $user = new User(['username' => 'permission-fixture', 'email' => 'permission-fixture@example.test']);
    expect(Craft::$app->getElements()->saveElement($user))->toBeTrue();

    try {
        $cases = [
            [[], 'index', false],
            [['utility:timber-logs'], 'index', false],
            [['utility:timber-logs', LogFiles::viewPermission('other')], 'index', false],
            [['utility:timber-logs', LogFiles::viewPermission('permission-fixture')], 'index', true],
            [['utility:timber-logs', 'timber-viewLogs'], 'index', true],
            [['utility:timber-logs', 'timber-viewLogs'], 'download', false],
            [['utility:timber-logs', 'timber-viewLogs'], 'delete', false],
            [['utility:timber-logs', 'timber-download'], 'download', false],
            [['utility:timber-logs', 'timber-delete'], 'delete', false],
            [['utility:timber-logs', 'timber-viewLogs', 'timber-download'], 'download', true],
        ];
        foreach ($cases as [$permissions, $action, $allowed]) {
            Craft::$app->getUserPermissions()->saveUserPermissions($user->id, ['accessCp', ...$permissions]);
            expect(Craft::$app->getUserPermissions()->getPermissionsByUserId($user->id))->toContain('accesscp');
            Craft::$app->getUser()->setIdentity(User::find()->id($user->id)->status(null)->one());
            CpRequestContext::activate('actions/timber/logs/' . $action, 'POST', true);
            Craft::$app->getRequest()->setBodyParams(['file' => $file]);
            $canView = in_array('timber-viewLogs', $permissions, true) || in_array(LogFiles::viewPermission('permission-fixture'), $permissions, true);
            expect(in_array($file, array_column(LogFiles::visible(), 'path'), true))->toBe($canView);
            $controller = new LogsController('logs', Timber::$plugin);
            $controller->enableCsrfValidation = false;
            if ($allowed) {
                expect($controller->runAction($action))->toBeInstanceOf(yii\web\Response::class);
            } else {
                expect(fn() => $controller->runAction($action))->toThrow(ForbiddenHttpException::class);
            }
        }

        $missingFile = Craft::getAlias('@storage/logs') . '/missing-private.log';
        $oracleCases = [
            ['index', []],
            ['download', ['timber-download']],
            ['delete', ['timber-delete']],
        ];

        foreach ($oracleCases as [$action, $actionPermissions]) {
            Craft::$app->getUserPermissions()->saveUserPermissions($user->id, ['accessCp', 'utility:timber-logs', ...$actionPermissions]);
            Craft::$app->getUser()->setIdentity(User::find()->id($user->id)->status(null)->one());

            foreach ([$file, $missingFile] as $requestedFile) {
                CpRequestContext::activate('actions/timber/logs/' . $action, 'POST', true);
                Craft::$app->getRequest()->setBodyParams(['file' => $requestedFile]);
                $controller = new LogsController('logs', Timber::$plugin);
                $controller->enableCsrfValidation = false;

                expect(fn() => $controller->runAction($action))
                    ->toThrow(ForbiddenHttpException::class, 'User not authorized to view this log.');
            }
        }
    } finally {
        Craft::$app->set('request', $previousRequest);
        Craft::$app->getElements()->deleteElement($user, true);
        Craft::$app->setEdition($edition);
        unlink($file);
        $catalog->setValue(null, null);
    }
});

it('tells people who can view every log that one is gone, without showing which logs are excluded', function(Closure $permissions, bool $admin) {
    $previousRequest = Craft::$app->getRequest();
    $edition = Craft::$app->getEdition();
    Craft::$app->setEdition(Craft::Pro);
    $settings = Timber::$plugin->getSettings();
    $excluded = $settings->excludedLogFiles;
    $settings->excludedLogFiles = ['excluded-fixture'];
    $excludedFile = Craft::getAlias('@storage/logs') . '/excluded-fixture.log';
    $missingFile = Craft::getAlias('@storage/logs') . '/missing-fixture.log';
    file_put_contents($excludedFile, "2026-12-25 08:00:00 [web.INFO] [app] Excluded fixture\n");
    $catalog = new ReflectionProperty(LogFiles::class, 'allFiles');
    $catalog->setValue(null, null);
    CpRequestContext::activate();
    (new ReflectionMethod(Timber::class, '_registerUtilities'))->invoke(Timber::$plugin);
    (new ReflectionMethod(Timber::class, '_registerPermissions'))->invoke(Timber::$plugin);
    $user = new User(['username' => 'missing-fixture', 'email' => 'missing-fixture@example.test', 'admin' => $admin]);
    expect(Craft::$app->getElements()->saveElement($user))->toBeTrue();

    try {
        Craft::$app->getUserPermissions()->saveUserPermissions($user->id, ['accessCp', 'utility:timber-logs', 'timber-download', 'timber-delete', ...$permissions()]);
        Craft::$app->getUser()->setIdentity(User::find()->id($user->id)->status(null)->one());

        foreach (['index', 'download', 'delete'] as $action) {
            foreach ([$missingFile, $excludedFile] as $file) {
                CpRequestContext::activate('actions/timber/logs/' . $action, 'POST', true);
                Craft::$app->getRequest()->setBodyParams(['file' => $file]);
                $controller = new LogsController('logs', Timber::$plugin);
                $controller->enableCsrfValidation = false;

                expect(fn() => $controller->runAction($action))
                    ->toThrow(BadRequestHttpException::class, 'This log file is no longer available. It may have been deleted or rotated.');
            }
        }

        expect($excludedFile)->toBeFile();
    } finally {
        Craft::$app->set('request', $previousRequest);
        Craft::$app->getElements()->deleteElement($user, true);
        Craft::$app->setEdition($edition);
        $settings->excludedLogFiles = $excluded;
        unlink($excludedFile);
        $catalog->setValue(null, null);
    }
})->with([
    'an admin' => [fn() => [], true],
    'a user who can view all log files' => [fn() => ['timber-viewLogs'], false],
]);
