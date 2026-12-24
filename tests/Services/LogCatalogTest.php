<?php

use verbb\timber\helpers\LogFiles;

it('discovers supported uncompressed dated rotations and groups their stems', function() {
    $directory = Craft::getAlias('@storage/logs') . '/catalog-fixture';
    mkdir($directory, 0777, true);
    $names = ['dated.log-20260916', 'dated.txt-20260916', 'dated.log.1', 'dated-2026-09-16.log'];
    foreach ($names as $name) file_put_contents($directory . '/' . $name, 'fixture');
    $catalog = new ReflectionProperty(LogFiles::class, 'allFiles');
    $catalog->setValue(null, null);
    try {
        $files = array_filter(LogFiles::findAll(), fn($file) => str_starts_with($file['path'], $directory . '/'));
        expect(array_column($files, 'stem'))->toHaveCount(4)->each->toBe('dated');
    } finally {
        craft\helpers\FileHelper::removeDirectory($directory);
        $catalog->setValue(null, null);
    }
});

it('keeps discovered symlink targets accessible with their original log format', function(bool $compressed) {
    $directory = Craft::getAlias('@storage/logs') . '/symlink-catalog-fixture';
    mkdir($directory . '/target', 0777, true);
    $target = $directory . '/target/access_log';
    $alias = $directory . '/linked.log' . ($compressed ? '.gz' : '');
    $data = "2026-09-17 10:00:00 [INFO] Linked log entry\n";
    file_put_contents($target, $compressed ? gzencode($data) : $data);
    symlink($target, $alias);
    try {
        $files = array_values(array_filter(LogFiles::findAll(true), fn($file) => str_starts_with($file['path'], $directory . '/')));
        expect($files)->toHaveCount(1);
        expect($files[0]['stem'])->toBe('linked');
        expect(LogFiles::isAccessibleLogPath($files[0]['path']))->toBeTrue();
        expect(LogFiles::isAccessibleLogPath($alias))->toBeTrue();
        expect(in_array($files[0]['path'], LogFiles::watchablePaths(), true))->toBe(!$compressed);
        $rows = verbb\timber\Timber::$plugin->getService()->getLogs($files[0]['path'])->all();
        expect($rows)->toHaveCount(1);
        expect($rows[0]['message'])->toContain('Linked log entry');
    } finally {
        unlink($alias);
        unlink($target);
        rmdir($directory . '/target');
        rmdir($directory);
        LogFiles::findAll(true);
    }
})->with(['plain' => false, 'gzip' => true]);

it('does not discover file or directory symlinks that escape the log root', function() {
    $logsDirectory = Craft::getAlias('@storage/logs') . '/escaping-symlink-fixture';
    $externalDirectory = sys_get_temp_dir() . '/timber-external-' . bin2hex(random_bytes(6));
    mkdir($logsDirectory, 0777, true);
    mkdir($externalDirectory, 0777, true);
    $externalFile = $externalDirectory . '/external.log';
    file_put_contents($externalFile, "2026-09-17 10:00:00 [INFO] External\n");
    symlink($externalFile, $logsDirectory . '/file-link.log');
    symlink($externalDirectory, $logsDirectory . '/directory-link');

    try {
        $paths = array_column(LogFiles::findAll(true), 'path');
        expect($paths)->not->toContain(realpath($externalFile));
    } finally {
        unlink($logsDirectory . '/file-link.log');
        unlink($logsDirectory . '/directory-link');
        unlink($externalFile);
        rmdir($logsDirectory);
        rmdir($externalDirectory);
        LogFiles::findAll(true);
    }
});

it('rejects a catalog path replaced by a symlink before it can be read', function() {
    $directory = Craft::getAlias('@storage/logs') . '/replacement-symlink-fixture';
    $external = sys_get_temp_dir() . '/timber-replacement-' . bin2hex(random_bytes(6)) . '.log';
    mkdir($directory, 0777, true);
    $catalogPath = $directory . '/replace.log';
    file_put_contents($catalogPath, "2026-09-17 10:00:00 [INFO] Safe\n");
    file_put_contents($external, "2026-09-17 10:00:00 [INFO] External\n");
    LogFiles::findAll(true);
    unlink($catalogPath);
    symlink($external, $catalogPath);

    try {
        expect(LogFiles::resolveCatalogPath($catalogPath))->toBeNull()
            ->and(LogFiles::openForReading($catalogPath))->toBeFalse()
            ->and(file_get_contents($external))->toContain('External');
    } finally {
        unlink($catalogPath);
        unlink($external);
        rmdir($directory);
        LogFiles::findAll(true);
    }
});

it('rejects a catalog path when an ancestor directory is replaced by a symlink', function() {
    $root = Craft::getAlias('@storage/logs') . '/ancestor-symlink-fixture';
    $nested = $root . '/nested';
    $moved = $root . '/moved';
    $external = sys_get_temp_dir() . '/timber-ancestor-' . bin2hex(random_bytes(6));
    mkdir($nested, 0777, true);
    mkdir($external, 0777, true);
    $catalogPath = $nested . '/replace.log';
    file_put_contents($catalogPath, "2026-09-17 10:00:00 [INFO] Safe\n");
    file_put_contents($external . '/replace.log', "2026-09-17 10:00:00 [INFO] External\n");
    LogFiles::findAll(true);
    rename($nested, $moved);
    symlink($external, $nested);

    try {
        expect(LogFiles::resolveCatalogPath($catalogPath))->toBeNull()
            ->and(LogFiles::openForReading($catalogPath))->toBeFalse()
            ->and(fn() => verbb\timber\Timber::$plugin->getService()->getLogs($catalogPath, true))->toThrow(RuntimeException::class)
            ->and(file_get_contents($external . '/replace.log'))->toContain('External');
    } finally {
        unlink($nested);
        unlink($moved . '/replace.log');
        rmdir($moved);
        rmdir($root);
        unlink($external . '/replace.log');
        rmdir($external);
        LogFiles::findAll(true);
    }
});

it('skips folders it cannot open instead of failing', function() {
    // Outside the project, because some shared mounts don't enforce permissions.
    $dir = sys_get_temp_dir() . '/timber-unreadable-' . bin2hex(random_bytes(4));
    $original = Craft::getAlias('@storage/logs');
    $catalog = new ReflectionProperty(LogFiles::class, 'allFiles');
    mkdir($dir . '/lost+found', 0755, true);
    file_put_contents($dir . '/web.log', "Readable\n");
    chmod($dir . '/lost+found', 0000);

    try {
        if (is_readable($dir . '/lost+found')) {
            $this->markTestSkipped('This user can open any folder.');
        }

        Craft::setAlias('@storage/logs', $dir);

        expect(array_map('basename', array_column(LogFiles::findAll(true), 'path')))->toBe(['web.log'])
            ->and(LogFiles::discoverStems())->toBe(['web']);

        chmod($dir, 0000);
        expect(LogFiles::findAll(true))->toBe([]);
    } finally {
        chmod($dir, 0755);
        chmod($dir . '/lost+found', 0755);
        unlink($dir . '/web.log');
        rmdir($dir . '/lost+found');
        rmdir($dir);
        Craft::setAlias('@storage/logs', $original);
        $catalog->setValue(null, null);
    }
});

it('marks the same files as deletable as the delete action allows', function() {
    $dir = Craft::getAlias('@storage/logs');
    $prefix = 'deletable' . bin2hex(random_bytes(4));
    $catalog = new ReflectionProperty(LogFiles::class, 'allFiles');
    mkdir("{$dir}/{$prefix}");
    file_put_contents("{$dir}/{$prefix}.log", "Entry\n");
    file_put_contents("{$dir}/{$prefix}/{$prefix}.log", "Entry\n");

    try {
        LogFiles::findAll(true);
        $user = craft\elements\User::find()->admin()->status(null)->one();
        $files = array_values(array_filter(LogFiles::visible($user), fn(array $file) => str_contains($file['path'], $prefix)));

        expect(array_column($files, 'deletable'))->toEqualCanonicalizing([true, false])
            ->and(array_column($files, 'deletable'))->toBe(array_map(fn(array $file) => LogFiles::canDelete($file['path']), $files));
    } finally {
        unlink("{$dir}/{$prefix}/{$prefix}.log");
        unlink("{$dir}/{$prefix}.log");
        rmdir("{$dir}/{$prefix}");
        $catalog->setValue(null, null);
    }
});

it('keeps a log’s own name when a link such as current.log points to it', function(string $target, string $link, string $stem) {
    $dir = Craft::getAlias('@storage/logs');
    $prefix = 'link' . bin2hex(random_bytes(4));
    $catalog = new ReflectionProperty(LogFiles::class, 'allFiles');
    file_put_contents("{$dir}/{$prefix}-{$target}", "Entry\n");
    symlink("{$prefix}-{$target}", "{$dir}/{$prefix}-{$link}");

    try {
        $files = array_values(array_filter(LogFiles::findAll(true), fn(array $file) => str_contains($file['path'], $prefix)));

        expect($files)->toHaveCount(1)
            ->and(basename($files[0]['path']))->toBe("{$prefix}-{$target}")
            ->and($files[0]['stem'])->toBe("{$prefix}-{$stem}")
            ->and($files[0]['watchable'])->toBeTrue();
    } finally {
        unlink("{$dir}/{$prefix}-{$link}");
        unlink("{$dir}/{$prefix}-{$target}");
        $catalog->setValue(null, null);
    }
})->with([
    'dated log' => ['web-2026-12-24.log', 'current.log', 'web'],
    'link that sorts last' => ['web-2026-12-24.log', 'zz.log', 'web'],
    'rotated name' => ['access.log-20261224', 'access.log', 'access'],
    'target that isn’t a log name' => ['access_log', 'apache.log', 'apache'],
]);

it('finds logs that logrotate rotates hourly', function() {
    $dir = Craft::getAlias('@storage/logs');
    $stem = 'hourly' . bin2hex(random_bytes(4));
    $names = ["{$stem}.log-2026122415", "{$stem}.log-2026122414.gz", "{$stem}.log-20261223"];
    $catalog = new ReflectionProperty(LogFiles::class, 'allFiles');

    foreach ($names as $name) {
        file_put_contents("{$dir}/{$name}", str_ends_with($name, '.gz') ? gzencode("Entry\n") : "Entry\n");
    }

    try {
        $files = array_filter(LogFiles::findAll(true), fn(array $file) => $file['stem'] === $stem);
        expect(array_map('basename', array_column($files, 'path')))->toEqualCanonicalizing($names);
    } finally {
        foreach ($names as $name) {
            unlink("{$dir}/{$name}");
        }

        $catalog->setValue(null, null);
    }
});
