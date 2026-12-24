<?php

use Tests\Support\AdminUser;
use Tests\Support\CpRequestContext;
use verbb\timber\Timber;
use verbb\timber\helpers\LogQueryProcessor;
use yii2mod\query\ArrayQuery;
use verbb\timber\controllers\LogsController;
use verbb\timber\helpers\LogFiles;

it('sorts displayed message text before pagination while retaining escaped output', function() {
    $file = Craft::getAlias('@storage/logs') . '/message-sorting-fixture.log';
    $messages = ['&alpha', '"beta', "'gamma", '<delta>'];
    file_put_contents($file, implode('', array_map(fn($message) => "2026-09-17 12:00:00 [INFO] $message\n", $messages)));
    $catalog = new ReflectionProperty(LogFiles::class, 'allFiles');
    $catalog->setValue(null, null);
    try {
        AdminUser::login();
        foreach ([['message asc', 0, ['"beta', '&alpha']], ['message asc', 1, ["'gamma", '<delta>']], ['message desc', 0, ['<delta>', "'gamma"]]] as [$orderBy, $page, $expected]) {
            CpRequestContext::activate('actions/timber/logs/index', 'POST', true);
            Craft::$app->getRequest()->setBodyParams(['file' => $file, 'orderBy' => $orderBy, 'limit' => 2, 'page' => $page]);
            $controller = new LogsController('logs', Timber::$plugin);
            $controller->enableCsrfValidation = false;
            $data = $controller->runAction('index')->data;
            expect(array_map(fn($row) => trim(htmlspecialchars_decode($row['message'], ENT_QUOTES)), $data['logs']))->toBe($expected);
            expect($data['pagination']['totalCount'])->toBe(4);
            expect(implode('', array_column($data['logs'], 'message')))->not->toContain('<delta>');
        }
    } finally {
        unlink($file);
        $catalog->setValue(null, null);
    }
});

it('groups messages that share a long start', function(string $orderBy, string $expected) {
    $start = 'INSERT INTO "craft_elements_sites" ' . str_repeat('"column", ', 60);
    $logs = [];

    foreach (['b', 'a', 'b', 'a'] as $i => $value) {
        $logs[] = ['datetime' => "2026-12-24 10:00:0{$i}", 'message' => htmlspecialchars($start . $value, ENT_QUOTES)];
    }

    $rows = (new ArrayQuery(['queryProcessorClass' => LogQueryProcessor::class]))->from($logs)->orderBy($orderBy)->all();

    expect(implode(' ', array_map(fn(array $row) => substr($row['message'], -1) . substr($row['datetime'], -1), $rows)))->toBe($expected);
})->with([
    ['message asc, datetime desc', 'a3 a1 b2 b0'],
    ['message desc, datetime asc', 'b0 b2 a1 a3'],
    ['datetime desc, message asc', 'a3 b2 a1 b0'],
]);

it('releases a log as soon as its query is finished with', function() {
    $query = (new ArrayQuery(['queryProcessorClass' => LogQueryProcessor::class]))
        ->from([['id' => 1, 'level' => 'Error'], ['id' => 2, 'level' => 'Info'], ['id' => 3, 'level' => 'Error']])
        ->where(['or', ['level' => 'Error'], ['level' => 'Debug']])
        ->orderBy('id desc')
        ->limit(1);
    $reference = WeakReference::create($query);
    gc_disable();

    try {
        expect($query->all())->toBe([['id' => 3, 'level' => 'Error']]);
        unset($query);
        expect($reference->get())->toBeNull();
    } finally {
        gc_enable();
        gc_collect_cycles();
    }
});
