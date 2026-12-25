<?php

it('stops every tail process when the socket server isn’t running', function() {
    $prefix = Craft::getAlias('@storage/logs') . '/watch-' . bin2hex(random_bytes(4));
    $files = array_map(static fn(int $i): string => "$prefix-$i.log", range(1, 4));
    array_map(static fn(string $file) => file_put_contents($file, "2026-12-25 08:00:00 [web.INFO] [app] Entry\n"), $files);
    $output = tempnam(sys_get_temp_dir(), 'timber-watch-');

    $tails = static function() use ($prefix): array {
        exec('ps -axww -o pid=,args=', $lines);
        $lines = array_filter($lines, static fn(string $line): bool => str_contains($line, 'tail -n0 -F ' . $prefix));

        return array_map(static fn(string $line): int => (int)trim($line), array_values($lines));
    };

    $process = proc_open(
        [PHP_BINARY, dirname(__DIR__) . '/runtime/craft.php', 'timber/logs/watch'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $output, 'a'], 2 => ['file', $output, 'a']],
        $pipes,
    );

    try {
        $deadline = microtime(true) + 20;

        while (count($tails()) < count($files) && microtime(true) < $deadline) {
            usleep(100_000);
        }

        expect($tails())->toHaveCount(count($files), file_get_contents($output));

        // Change every log at once, so the others still have output to pass on when the first notice fails.
        do {
            array_map(static fn(string $file) => file_put_contents($file, "2026-12-25 08:00:01 [web.INFO] [app] More\n", FILE_APPEND), $files);
            usleep(200_000);
            $status = proc_get_status($process);
        } while ($status['running'] && microtime(true) < $deadline);

        expect($status['running'])->toBeFalse()
            ->and($status['exitcode'])->toBe(1)
            ->and($tails())->toBe([])
            ->and(substr_count(file_get_contents($output), 'Unable to connect to the realtime event server'))->toBe(1);
    } finally {
        proc_terminate($process);
        array_map(static fn(int $pid) => exec('kill ' . $pid), $tails());
        proc_close($process);
        array_map('unlink', [...$files, $output]);
    }
});
