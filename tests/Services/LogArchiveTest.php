<?php

use Tests\Support\AdminUser;
use Tests\Support\CpRequestContext;
use verbb\timber\Timber;
use verbb\timber\controllers\LogsController;
use verbb\timber\helpers\LogFiles;

it('downloads every visible file when different directories share a filename', function() {
    $directory = Craft::getAlias('@storage/logs') . '/archive-fixture';
    mkdir($directory . '/one', 0777, true);
    mkdir($directory . '/two', 0777, true);
    file_put_contents($directory . '/one/same.log', 'first file');
    file_put_contents($directory . '/two/same.log', 'second file');
    $catalog = new ReflectionProperty(LogFiles::class, 'allFiles');
    $catalog->setValue(null, null);
    $settings = Timber::$plugin->getSettings();
    $included = $settings->includedLogFiles;
    $settings->includedLogFiles = ['same'];
    $bufferLevel = ob_get_level();

    try {
        AdminUser::login();
        CpRequestContext::activate('actions/timber/logs/download-all', 'POST', true);
        $controller = new LogsController('logs', Timber::$plugin);
        $controller->enableCsrfValidation = false;
        // Craft clears one buffer before a download; give it one owned by this test.
        ob_start();
        $response = $controller->runAction('download-all');
        $stream = $response->stream;
        $path = stream_get_meta_data(is_array($stream) ? $stream[0] : $stream)['uri'];
        $zip = new ZipArchive();
        expect($zip->open($path))->toBeTrue();
        $contents = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $contents[] = $zip->getFromIndex($i);
        }
        $zip->close();
        expect($contents)->toHaveCount(2)->toContain('first file', 'second file');
    } finally {
        while (ob_get_level() > $bufferLevel) {
            ob_end_clean();
        }
        $settings->includedLogFiles = $included;
        $catalog->setValue(null, null);
        craft\helpers\FileHelper::removeDirectory($directory);
        if (isset($path)) {
            @unlink($path);
        }
    }
});

it('removes files left by abandoned downloads, but not recent or unrelated ones', function() {
    $temp = Craft::$app->getPath()->getTempPath();
    $log = Craft::getAlias('@storage/logs') . '/abandoned-fixture.log';
    file_put_contents($log, "2026-12-25 08:00:00 [web.INFO] [app] Entry\n");
    (new ReflectionProperty(LogFiles::class, 'allFiles'))->setValue(null, null);
    $abandoned = ['timber-log-aB3dE6', 'timber-logs-11111111-1111-4111-8111-111111111111.zip', 'timber-logs-11111111-1111-4111-8111-111111111111.zip.x7Yz12'];
    $kept = ['timber-log-recent', 'timber-logs-recent.zip', '22222222-2222-4222-8222-222222222222.zip', 'timber-logarithm', 'other.log'];
    $outside = sys_get_temp_dir() . '/timber-outside-' . bin2hex(random_bytes(4));
    file_put_contents($outside, 'outside');
    touch($outside, time() - 90_000);
    symlink($outside, $temp . '/timber-log-link');
    mkdir($temp . '/timber-log-folder');

    foreach ([...$abandoned, ...$kept] as $name) {
        file_put_contents($temp . '/' . $name, 'fixture');
        touch($temp . '/' . $name, str_contains($name, 'recent') ? time() - 82_800 : time() - 90_000);
    }

    $bufferLevel = ob_get_level();

    try {
        AdminUser::login();
        CpRequestContext::activate('actions/timber/logs/download-all', 'POST', true);
        $controller = new LogsController('logs', Timber::$plugin);
        $controller->enableCsrfValidation = false;
        ob_start();
        $stream = $controller->runAction('download-all')->stream;
        $path = stream_get_meta_data(is_array($stream) ? $stream[0] : $stream)['uri'];

        expect(basename($path))->toStartWith('timber-logs-')->toEndWith('.zip')
            ->and($path)->toBeFile()
            ->and($outside)->toBeFile()
            ->and(is_link($temp . '/timber-log-link'))->toBeTrue()
            ->and($temp . '/timber-log-folder')->toBeDirectory();

        foreach ($abandoned as $name) {
            expect(file_exists($temp . '/' . $name))->toBeFalse($name);
        }

        foreach ($kept as $name) {
            expect(file_exists($temp . '/' . $name))->toBeTrue($name);
        }
    } finally {
        while (ob_get_level() > $bufferLevel) {
            ob_end_clean();
        }

        foreach ([...$abandoned, ...$kept, 'timber-log-link'] as $name) {
            @unlink($temp . '/' . $name);
        }

        rmdir($temp . '/timber-log-folder');
        unlink($outside);
        unlink($log);
        (new ReflectionProperty(LogFiles::class, 'allFiles'))->setValue(null, null);

        if (isset($path)) {
            @unlink($path);
        }
    }
});

it('reads every member of a gzip archive, as zcat does', function(Closure $build, int $expected) {
    $path = Craft::getAlias('@storage/logs') . '/members-' . bin2hex(random_bytes(4)) . '.log.1.gz';
    $line = static fn(int $i): string => sprintf("2026-12-21 10:%02d:%02d [web.INFO] [app] Entry %d %s\n", intdiv($i, 60), $i % 60, $i, str_repeat(chr(65 + $i % 26), $i * 97 % 20_000));
    file_put_contents($path, $build($line));

    try {
        $logs = Timber::$plugin->getService()->getLogs($path, false)->all();

        expect($logs)->toHaveCount($expected);

        foreach ($logs as $i => $log) {
            expect(trim($log['message']))->toBe(trim(substr($line($i), strpos($line($i), 'Entry'))));
        }
    } finally {
        unlink($path);
    }
})->with([
    'one member' => [fn(Closure $line) => gzencode(implode('', array_map($line, range(0, 299)))), 300],
    'a member per entry' => [fn(Closure $line) => implode('', array_map(fn(int $i) => gzencode($line($i)), range(0, 299))), 300],
    'an entry split across members' => [fn(Closure $line) => gzencode(substr($line(0), 0, 30)) . gzencode(substr($line(0), 30) . $line(1)), 2],
    'an empty member' => [fn(Closure $line) => gzencode($line(0)) . gzencode('') . gzencode($line(1)), 2],
    'a damaged second member' => [fn(Closure $line) => gzencode($line(0) . $line(1)) . "\x1f\x8bjunkjunkjunk", 2],
    'padding after the last member' => [fn(Closure $line) => gzencode($line(0)) . str_repeat("\0", 512), 1],
]);
