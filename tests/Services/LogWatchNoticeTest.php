<?php

use craft\log\Dispatcher;
use craft\log\MonologTarget;
use Psr\Log\LogLevel;
use Tests\Support\AdminUser;
use Tests\Support\CpRequestContext;
use verbb\timber\Timber;
use verbb\timber\controllers\LogsController;
use verbb\timber\helpers\LogFiles;
use yii\log\Logger;

it('keeps its own Info entries out of the web log when real-time updates are on', function(bool $enabled, array $written) {
    $previousRequest = Craft::$app->getRequest();
    $settings = Timber::$plugin->getSettings();
    $previous = $settings->enableRealTimeUpdates;
    $settings->enableRealTimeUpdates = $enabled;
    $log = Craft::$app->getLog();
    $targets = $log->targets;
    $name = 'notice-' . bin2hex(random_bytes(4));
    // As Craft configures it in dev mode.
    $target = new MonologTarget(['name' => $name, 'level' => LogLevel::INFO, 'logContext' => false]);
    $log->targets = [Dispatcher::TARGET_WEB => $target] + $targets;
    $file = Craft::getAlias('@storage/logs') . "/$name-fixture.log";
    file_put_contents($file, "2026-12-25 08:00:00 [web.INFO] [app] Entry\n");
    (new ReflectionProperty(LogFiles::class, 'allFiles'))->setValue(null, null);

    try {
        AdminUser::login();
        CpRequestContext::activate('actions/timber/logs', 'POST', true);
        Craft::$app->getRequest()->setBodyParams(['file' => $file]);
        $controller = new LogsController('logs', Timber::$plugin);
        $controller->enableCsrfValidation = false;
        expect($controller->runAction('index')->data['logs'])->toHaveCount(1);

        $target->collect([
            ['info entry', Logger::LEVEL_INFO, 'fixture', time(), [], 0],
            ['warning entry', Logger::LEVEL_WARNING, 'fixture', time(), [], 0],
            ['error entry', Logger::LEVEL_ERROR, 'fixture', time(), [], 0],
            ['critical entry', LogLevel::CRITICAL, 'fixture', time(), [], 0],
        ], true);

        $contents = implode('', array_map('file_get_contents', glob(Craft::getAlias('@storage/logs') . "/$name-2*.log")));
        preg_match_all('/(\w+) entry/', $contents, $matches);
        expect($matches[1])->toBe($written);
    } finally {
        $log->targets = $targets;
        $settings->enableRealTimeUpdates = $previous;
        Craft::$app->set('request', $previousRequest);
        array_map('unlink', glob(Craft::getAlias('@storage/logs') . "/$name-*.log"));
        (new ReflectionProperty(LogFiles::class, 'allFiles'))->setValue(null, null);
    }
})->with([
    'real-time updates on' => [true, ['warning', 'error', 'critical']],
    'real-time updates off' => [false, ['info', 'warning', 'error', 'critical']],
]);
