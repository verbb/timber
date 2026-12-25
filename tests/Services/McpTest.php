<?php

declare(strict_types=1);

use craft\mcp\CapabilityDiscovery;
use craft\services\Mcp;
use Mcp\Exception\ToolCallException;
use Tests\Support\AdminUser;
use Tests\Support\NonAdminUser;
use verbb\timber\Timber;
use verbb\timber\helpers\LogFiles;
use verbb\timber\integrations\LogMcpTools;

uses()->group('mcp');

beforeEach(function() {
    if (!class_exists(Mcp::class)) {
        $this->markTestSkipped('Craft’s MCP server needs Craft 5.12 or later.');
    }

    $this->logsDir = Craft::getAlias('@storage/logs');
    $this->source = 'mcp' . bin2hex(random_bytes(4));
    $this->written = [];
    $this->settings = clone Timber::$plugin->getSettings();
    $this->disabledUtilities = Craft::$app->getConfig()->getGeneral()->disabledUtilities;

    $this->write = function(string $name, string $contents, ?int $modified = null): string {
        $path = $this->logsDir . '/' . $name;
        file_put_contents($path, $contents);
        touch($path, $modified ?? time() - 60);
        $this->written[] = $path;
        (new ReflectionProperty(LogFiles::class, 'allFiles'))->setValue(null, null);

        return $path;
    };

    $this->saveSettings = function(array $settings): void {
        expect(Craft::$app->getPlugins()->savePluginSettings(Timber::$plugin, $settings))->toBeTrue();
        Craft::$app->getProjectConfig()->saveModifiedConfigData();
    };

    $this->tools = fn(): LogMcpTools => Craft::$app->get('mcp')->getCapabilityContainer()->get(LogMcpTools::class);
    $this->messages = fn(array $result): array => array_column($result['entries'], 'message');

    AdminUser::login();
});

afterEach(function() {
    foreach ($this->written ?? [] as $path) {
        @unlink($path);
    }

    if (isset($this->settings)) {
        Timber::$plugin->setSettings($this->settings->toArray());
        Craft::$app->getConfig()->getGeneral()->disabledUtilities = $this->disabledUtilities;
    }

    (new ReflectionProperty(LogFiles::class, 'allFiles'))->setValue(null, null);
});

it('offers the log tools only to admins with admin access, over HTTP and stdio', function() {
    $mcp = Craft::$app->get('mcp');
    $original = $mcp->tokenScopes;
    $discovery = new CapabilityDiscovery(Craft::$app->getConfig()->getGeneral(), $mcp->getCapabilityRegistry());
    $names = ['timber_logs_list', 'timber_logs_search'];

    try {
        $mcp->tokenScopes = [Mcp::SCOPE_ADMIN];
        expect($discovery->discover(CRAFT_BASE_PATH, [])->getTools())->toHaveKeys($names)
            ->and($discovery->discoverStdio(CRAFT_BASE_PATH, [])->getTools())->toHaveKeys($names);

        foreach ($names as $name) {
            expect($discovery->discover(CRAFT_BASE_PATH, [])->getTools()[$name]->tool->annotations->readOnlyHint)->toBeTrue();
        }

        // A read-only or read-write connection doesn't carry admin access.
        $mcp->tokenScopes = [Mcp::SCOPE_READ, Mcp::SCOPE_WRITE];
        expect($discovery->discover(CRAFT_BASE_PATH, [])->getTools())->not->toHaveKeys($names);

        $mcp->tokenScopes = [Mcp::SCOPE_ADMIN];
        NonAdminUser::login();
        expect($discovery->discover(CRAFT_BASE_PATH, [])->getTools())->not->toHaveKeys($names)
            ->and($discovery->discoverStdio(CRAFT_BASE_PATH, [])->getTools())->not->toHaveKeys($names)
            ->and($discovery->discoverPublic(CRAFT_BASE_PATH, [])->getTools())->not->toHaveKeys($names);
    } finally {
        $mcp->tokenScopes = $original;
    }
});

it('refuses direct calls from users who aren’t admins', function() {
    NonAdminUser::login();

    ($this->tools)()->listLogs();
})->throws(ToolCallException::class, 'Only admins');

it('refuses calls when the Logs utility is disabled', function() {
    Craft::$app->getConfig()->getGeneral()->disabledUtilities = ['timber-logs'];

    ($this->tools)()->listLogs();
})->throws(ToolCallException::class, 'utility is disabled');

it('lists log files by source, newest first, without absolute paths', function() {
    ($this->write)("{$this->source}-2026-11-29.log", "2026-11-29 10:00:00 [web.INFO] [app] Older\n", time() - 7200);
    ($this->write)("{$this->source}-2026-11-30.log", "2026-11-30 10:00:00 [web.INFO] [app] Newer\n", time() - 60);

    $sources = array_column(($this->tools)()->listLogs()['sources'], null, 'source');
    $files = $sources[$this->source]['files'];

    expect(array_column($files, 'file'))->toBe(["{$this->source}-2026-11-30.log", "{$this->source}-2026-11-29.log"])
        ->and($files[0])->toHaveKeys(['id', 'size', 'modified', 'compressed'])
        ->and(json_encode($sources, JSON_UNESCAPED_SLASHES))->not->toContain($this->logsDir);
});

it('follows Timber’s excluded log files setting', function() {
    ($this->write)("{$this->source}.log", "2026-11-30 10:00:00 [web.INFO] [app] Hidden\n");
    Timber::$plugin->setSettings(['excludedLogFiles' => [$this->source]]);

    expect(array_column(($this->tools)()->listLogs()['sources'], 'source'))->not->toContain($this->source);

    ($this->tools)()->searchLogs(source: $this->source);
})->throws(ToolCallException::class, 'No log source');

it('applies settings saved since the last call, unless config overrides them', function(string $override) {
    ($this->write)("{$this->source}.log", "2026-11-30 10:00:00 [web.INFO] [app] Entry\n");
    $listed = fn(): bool => in_array($this->source, array_column(($this->tools)()->listLogs()['sources'], 'source'), true);
    $projectConfig = Craft::$app->getProjectConfig();
    $plugins = Craft::$app->getPlugins();
    $path = 'plugins.timber.settings.excludedLogFiles';
    $stored = $projectConfig->get($path);
    $pluginConfigs = $plugins->pluginConfigs ?? [];
    $configFile = Craft::$app->getPath()->getConfigPath() . '/timber.php';
    expect($configFile)->not->toBeFile();

    try {
        expect($listed())->toBeTrue();
        // A module can change settings in code, and saving a different one shouldn't undo that.
        Timber::$plugin->getSettings()->maxLogReadBytes = 2_000_000;

        if ($override === 'config/timber.php') {
            file_put_contents($configFile, "<?php\nreturn ['excludedLogFiles' => []];\n");
        } elseif ($override === 'pluginConfigs') {
            // These add to a saved list instead of replacing it, as they do when Craft loads the plugin.
            $plugins->pluginConfigs = ['timber' => ['settings' => ['excludedLogFiles' => ['another-log']]]];
        }

        // Only the project config changes, as when another process saves the settings.
        $projectConfig->set($path, [['stem' => $this->source]]);

        expect($listed())->toBe($override === 'config/timber.php')
            ->and(Timber::$plugin->getSettings()->maxLogReadBytes)->toBe(2_000_000);

        if ($override === 'pluginConfigs') {
            expect(Timber::$plugin->getSettings()->excludedStems())->toBe([$this->source, 'another-log']);
        }

        // A setting that's no longer saved goes back to its default.
        $projectConfig->remove($path);
        expect($listed())->toBeTrue();
    } finally {
        @unlink($configFile);
        $plugins->pluginConfigs = $pluginConfigs;
        $stored === null ? $projectConfig->remove($path) : $projectConfig->set($path, $stored);
        ($this->tools)()->listLogs();
    }
})->with(['nothing', 'config/timber.php', 'pluginConfigs']);

it('filters entries by level, category, text and date range', function() {
    ($this->write)("{$this->source}.log", implode("\n", [
        '2026-11-30 09:00:00 [web.INFO] [application] Started request',
        '2026-11-30 10:00:00 [web.ERROR] [craft\web\Application::handleRequest] Template not found',
        '2026-11-30 11:00:00 [web.WARNING] [craft\elements\Entry] Slow query',
        '2026-11-30 12:00:00 [web.ERROR] [application] Queue job failed',
        '2026-12-01 08:00:00 [web.ERROR] [application] Next day failure',
    ]) . "\n");

    $search = fn(array $args) => ($this->tools)()->searchLogs(...['file' => "{$this->source}.log", ...$args]);

    expect(($this->messages)($search(['levels' => ['error']])))->toBe(['Next day failure', 'Queue job failed', 'Template not found'])
        ->and(($this->messages)($search(['categories' => ['craft\*']])))->toBe(['Slow query', 'Template not found'])
        ->and(($this->messages)($search(['categories' => ['APPLICATION'], 'levels' => ['info']])))->toBe(['Started request'])
        ->and(($this->messages)($search(['query' => 'QUEUE'])))->toBe(['Queue job failed'])
        ->and(($this->messages)($search(['from' => '2026-11-30 10:30:00', 'to' => '2026-11-30'])))->toBe(['Queue job failed', 'Slow query'])
        ->and(($this->messages)($search(['order' => 'oldest', 'limit' => 2])))->toBe(['Started request', 'Template not found']);

    $result = $search(['to' => '2026-11-30', 'levels' => ['error']]);

    // Facets count every entry in range, so the client can see which other levels exist.
    expect($result['levels'])->toBe([
        ['level' => 'ERROR', 'count' => 2],
        ['level' => 'INFO', 'count' => 1],
        ['level' => 'WARNING', 'count' => 1],
    ])->and($result['entries'][0])->toMatchArray([
        'file' => "{$this->source}.log",
        'datetime' => '2026-11-30 12:00:00',
        'level' => 'ERROR',
        'category' => 'application',
        'channel' => 'web',
        'messageTruncated' => false,
    ]);
});

it('pages results and says when they were cut off', function() {
    $lines = [];

    for ($i = 1; $i <= 7; $i++) {
        $lines[] = "2026-11-30 10:00:0{$i} [web.INFO] [app] Entry {$i}";
    }

    ($this->write)("{$this->source}.log", implode("\n", $lines) . "\n");

    $first = ($this->tools)()->searchLogs(file: "{$this->source}.log", limit: 3);
    $last = ($this->tools)()->searchLogs(file: "{$this->source}.log", limit: 3, offset: 6);

    expect(($this->messages)($first))->toBe(['Entry 7', 'Entry 6', 'Entry 5'])
        ->and($first)->toMatchArray(['total' => 7, 'truncated' => true, 'nextOffset' => 3])
        ->and(($this->messages)($last))->toBe(['Entry 1'])
        ->and($last)->toMatchArray(['truncated' => false, 'nextOffset' => null]);
});

it('shortens long messages and stops before a response gets too large', function() {
    $long = str_repeat('x', 30000);
    ($this->write)("{$this->source}.log", implode("\n", array_map(
        fn(int $i) => "2026-11-30 10:00:0{$i} [web.INFO] [app] {$long}",
        range(1, 8),
    )) . "\n");

    $short = ($this->tools)()->searchLogs(file: "{$this->source}.log", limit: 1, messageLength: 500);

    expect(mb_strlen($short['entries'][0]['message']))->toBe(500)
        ->and($short['entries'][0]['messageTruncated'])->toBeTrue();

    $full = ($this->tools)()->searchLogs(file: "{$this->source}.log", limit: 8, messageLength: 20000);

    expect(count($full['entries']))->toBe(5)
        ->and($full)->toMatchArray(['total' => 8, 'truncated' => true, 'nextOffset' => 5]);
});

it('searches the newest files of a source together', function() {
    ($this->write)("{$this->source}-2026-11-28.log", "2026-11-28 10:00:00 [web.ERROR] [app] Oldest\n", time() - 10800);
    ($this->write)("{$this->source}-2026-11-29.log", "2026-11-29 10:00:00 [web.ERROR] [app] Middle\n", time() - 7200);
    ($this->write)("{$this->source}-2026-11-30.log", "2026-11-30 10:00:00 [web.ERROR] [app] Newest\n", time() - 60);

    $result = ($this->tools)()->searchLogs(source: $this->source);

    expect(($this->messages)($result))->toBe(['Newest', 'Middle', 'Oldest'])
        ->and(array_column($result['files'], 'file'))->toBe([
            "{$this->source}-2026-11-30.log",
            "{$this->source}-2026-11-29.log",
            "{$this->source}-2026-11-28.log",
        ])
        ->and($result['filesNotSearched'])->toBe([]);

    // A file last modified before the range starts is skipped without reading it.
    $recent = ($this->tools)()->searchLogs(source: $this->source, from: '@' . (time() - 3600));

    expect(array_column($recent['files'], 'file'))->toBe(["{$this->source}-2026-11-30.log"]);
});

it('finds logs created after the first call in the same process', function() {
    ($this->write)("{$this->source}-2026-11-29.log", "2026-11-29 10:00:00 [web.INFO] [app] Yesterday\n", time() - 7200);

    $tools = ($this->tools)();
    expect(($this->messages)($tools->searchLogs(source: $this->source)))->toBe(['Yesterday']);

    // Written directly, because the `write` helper resets the catalogue that a long-running server keeps.
    $path = $this->logsDir . "/{$this->source}-2026-11-30.log";
    $this->written[] = $path;
    file_put_contents($path, "2026-11-30 10:00:00 [web.INFO] [app] Today\n");

    expect(($this->messages)($tools->searchLogs(source: $this->source)))->toBe(['Today', 'Yesterday'])
        ->and(($this->messages)($tools->searchLogs(file: basename($path))))->toBe(['Today']);
});

it('marks a file as partial when it holds more than the read limit', function() {
    Timber::$plugin->setSettings(['maxLogReadBytes' => 1_048_576]);
    $lines = array_map(fn(int $i) => sprintf("2026-11-30 10:%02d:%02d [web.INFO] [app] Entry %d %s\n", intdiv($i, 60), $i % 60, $i, str_repeat('x', 1000)), range(1, 1500));

    ($this->write)("{$this->source}-large.log", implode('', $lines));
    ($this->write)("{$this->source}-large.log.1.gz", gzencode(implode('', $lines)));
    ($this->write)("{$this->source}-small.log.1.gz", gzencode(implode('', array_slice($lines, 0, 5))));

    $partial = fn(string $name) => ($this->tools)()->searchLogs(file: $this->source . $name, limit: 1)['files'][0]['partial'];

    expect($partial('-large.log'))->toBeTrue()
        ->and($partial('-large.log.1.gz'))->toBeTrue()
        ->and($partial('-small.log.1.gz'))->toBeFalse();
});

it('merges entries by time when files in a source overlap', function() {
    foreach (['a', 'b'] as $folder) {
        @mkdir("{$this->logsDir}/{$this->source}-{$folder}");
    }

    try {
        ($this->write)("{$this->source}-a/{$this->source}.log", "2026-11-30 09:00:00 [web.INFO] [app] A 09:00\n2026-11-30 17:59:00 [web.INFO] [app] A 17:59\n", time() - 120);
        ($this->write)("{$this->source}-b/{$this->source}.log", "2026-11-30 08:00:00 [web.INFO] [app] B 08:00\n2026-11-30 18:00:00 [web.INFO] [app] B 18:00\n", time() - 60);

        $search = fn(array $args = []) => ($this->tools)()->searchLogs(...['source' => $this->source, ...$args]);

        expect(($this->messages)($search()))->toBe(['B 18:00', 'A 17:59', 'A 09:00', 'B 08:00'])
            ->and(($this->messages)($search(['order' => 'oldest'])))->toBe(['B 08:00', 'A 09:00', 'A 17:59', 'B 18:00'])
            ->and(($this->messages)($search(['limit' => 2])))->toBe(['B 18:00', 'A 17:59'])
            ->and(($this->messages)($search(['limit' => 2, 'offset' => 1])))->toBe(['A 17:59', 'A 09:00'])
            ->and($search(['limit' => 2, 'offset' => 1]))->toMatchArray(['total' => 4, 'truncated' => true, 'nextOffset' => 3]);

        // Enough entries to merge in batches, alternating between the files.
        foreach (['a' => 0, 'b' => 1] as $folder => $odd) {
            $lines = array_map(fn(int $i) => date('Y-m-d H:i:s', 1_790_000_000 + $i * 2 + $odd) . ' [web.INFO] [app] Entry ' . ($i * 2 + $odd), range(0, 1499));
            ($this->write)("{$this->source}-{$folder}/{$this->source}.log", implode("\n", $lines) . "\n", time() - 60);
        }

        expect(($this->messages)($search(['limit' => 3])))->toBe(['Entry 2999', 'Entry 2998', 'Entry 2997'])
            ->and(($this->messages)($search(['limit' => 3, 'offset' => 1500])))->toBe(['Entry 1499', 'Entry 1498', 'Entry 1497'])
            ->and(($this->messages)($search(['limit' => 3, 'order' => 'oldest'])))->toBe(['Entry 0', 'Entry 1', 'Entry 2']);
    } finally {
        foreach (['a', 'b'] as $folder) {
            @unlink("{$this->logsDir}/{$this->source}-{$folder}/{$this->source}.log");
            @rmdir("{$this->logsDir}/{$this->source}-{$folder}");
        }
    }
});

it('masks sensitive values in log messages', function() {
    $_SERVER['TIMBER_MCP_TEST_API_KEY'] = 'sk-live-0123456789';

    ($this->write)("{$this->source}.log", implode("\n", [
        '2026-11-30 10:00:01 [web.INFO] [app] Payload {"apiKey":"abc123secret","name":"Visible"}',
        "2026-11-30 10:00:02 [web.INFO] [app] \$_POST = ['password' => 'hunter2', 'title' => 'Visible']",
        '2026-11-30 10:00:03 [web.INFO] [app] Request https://example.test/hook?token=t0k3nvalue&page=2',
        '2026-11-30 10:00:04 [web.INFO] [app] Authorization: Bearer eyJhbGciOiJIUzI1NiJ9.payload',
        '2026-11-30 10:00:05 [web.INFO] [app] Connecting to mysql://craft:dbpa55word@db:3306/craft',
        '2026-11-30 10:00:06 [web.INFO] [app] Provider rejected sk-live-0123456789 for this request',
        "2026-11-30 10:00:07 [web.INFO] [app] Array\n(\n    [client_secret] => s3cr3t-value\n    [CraftSessionId] => abcdef123456\n    [handle] => visible\n)",
        '2026-11-30 10:00:08 [web.INFO] [app] Header X-Api-Key: header-secret-value sent',
    ]) . "\n");

    $result = ($this->tools)()->searchLogs(file: "{$this->source}.log", order: 'oldest');
    $output = implode("\n", ($this->messages)($result));

    foreach (['abc123secret', 'hunter2', 't0k3nvalue', 'eyJhbGciOiJIUzI1NiJ9', 'dbpa55word', 'sk-live-0123456789', 's3cr3t-value', 'abcdef123456', 'header-secret-value'] as $secret) {
        expect($output)->not->toContain($secret);
    }

    expect($result['entries'][0]['message'])->toBe('Payload {"apiKey":"' . str_repeat('•', strlen('abc123secret')) . '","name":"Visible"}')
        ->and($result['entries'][1]['message'])->toContain("'title' => 'Visible'")
        ->and($result['entries'][2]['message'])->toContain('&page=2')
        ->and($result['entries'][4]['message'])->toContain('mysql://craft:')
        ->and($result['entries'][6]['message'])->toContain('[handle] => visible');

    // Searching for a masked value finds nothing, so a search can't confirm a secret.
    expect(($this->tools)()->searchLogs(file: "{$this->source}.log", query: 'hunter2')['total'])->toBe(0);
});

it('keeps method names and line numbers readable in stack traces', function() {
    $trace = implode("\n", [
        'Unexpected token in /var/www/vendor/twig/twig/src/TokenStream.php:77',
        'Stack trace:',
        "#0 /var/www/modules/Foo.php(12): craft\\helpers\\Session::get('x')",
        '#1 /var/www/modules/Bar.php(33): modules\\auth\\Token::refresh()',
        '#2 templates/account/reset-password.twig:4',
    ]);
    ($this->write)("{$this->source}.log", "2026-11-30 10:00:00 [web.ERROR] [app] {$trace}\n2026-11-30 10:00:01 [web.ERROR] [app] Token: abc123secret, session:98765432\n");

    $result = ($this->tools)()->searchLogs(file: "{$this->source}.log", order: 'oldest');

    expect($result['entries'][0]['message'])->toBe($trace)
        ->and($result['entries'][1]['message'])->toBe('Token: ' . str_repeat('•', 12) . ', session:' . str_repeat('•', 8))
        ->and(($this->tools)()->searchLogs(file: "{$this->source}.log", query: 'Session::get')['total'])->toBe(1);
});

it('still masks credentials beside method names and colons', function(string $message, string $expected) {
    ($this->write)("{$this->source}.log", "2026-11-30 10:00:00 [web.ERROR] [app] {$message}\n");

    expect(($this->messages)(($this->tools)()->searchLogs(file: "{$this->source}.log")))->toBe([$expected])
        ->and(($this->tools)()->searchLogs(file: "{$this->source}.log", query: 'S3CRETval')['total'])->toBe(0);
})->with([
    ['modules\auth\Client::request: token=S3CRETval', 'modules\auth\Client::request: token=•••••••••'],
    ['Client::request: password=S3CRETval, retrying', 'Client::request: password=•••••••••, retrying'],
    ['Client::login: apiKey: S3CRETval', 'Client::login: apiKey: •••••••••'],
    ['Token::login: https://x.test/?token=S3CRETval&a=1', 'Token::login: https://x.test/?token=•••••••••&a=1'],
    ['Token::refresh(secret=S3CRETval)', 'Token::refresh(secret=•••••••••)'],
    ['password=:S3CRETval', 'password=••••••••••'],
    ['password: :S3CRETval', 'password: ••••••••••'],
]);

it('masks the rest of a very long run of colons', function() {
    ($this->write)("{$this->source}.log", '2026-11-30 10:00:00 [web.ERROR] [app] ' . str_repeat('a::', 50_000) . "S3CRETval
");

    [$message] = ($this->messages)(($this->tools)()->searchLogs(file: "{$this->source}.log"));

    expect($message)->toStartWith(str_repeat('a::', 21) . '•')
        ->and(($this->tools)()->searchLogs(file: "{$this->source}.log", query: 'S3CRETval')['total'])->toBe(0);
});

it('lists and searches logs over the mcp/serve stdio server', function() {
    ($this->write)("{$this->source}.log", "2026-11-30 10:00:00 [web.ERROR] [app] Payment failed for password=stdio-secret-value\n");
    $admin = AdminUser::findAdmin();

    $process = proc_open(
        [PHP_BINARY, dirname(__DIR__) . '/runtime/craft.php', 'mcp/serve', '--user=' . $admin->id],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );

    expect($process)->toBeResource();

    $id = 0;
    $output = '';

    // Send a request and wait for its response, as a client would.
    $send = function(string $method, ?array $params = null) use ($pipes, &$id, &$output): ?array {
        $request = ['jsonrpc' => '2.0', 'id' => ++$id, 'method' => $method];

        if ($params !== null) {
            $request['params'] = $params;
        }

        fwrite($pipes[0], json_encode($request) . "\n");
        $deadline = microtime(true) + 60;

        while (microtime(true) < $deadline && ($line = fgets($pipes[1])) !== false) {
            $output .= $line;
            $message = json_decode($line, true);

            if (($message['id'] ?? null) === $id) {
                return $message;
            }
        }

        return null;
    };

    try {
        $initialized = $send('initialize', [
            'protocolVersion' => '2025-06-18',
            'capabilities' => (object)[],
            'clientInfo' => ['name' => 'timber-tests', 'version' => '1.0.0'],
        ]);
        fwrite($pipes[0], json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']) . "\n");

        // Craft lists its tools 20 at a time.
        $toolNames = [];
        $cursor = null;

        do {
            $page = $send('tools/list', $cursor !== null ? ['cursor' => $cursor] : null);
            $toolNames = [...$toolNames, ...array_column($page['result']['tools'] ?? [], 'name')];
            $cursor = $page['result']['nextCursor'] ?? null;
        } while ($cursor !== null && count($toolNames) < 500);

        $called = $send('tools/call', [
            'name' => 'timber_logs_search',
            'arguments' => ['file' => "{$this->source}.log", 'levels' => ['error']],
        ]);

        // Exclude the log from another process, as the settings screen would, while the session stays open.
        ($this->saveSettings)(['excludedLogFiles' => [$this->source]]);
        $excluded = $send('tools/call', ['name' => 'timber_logs_list', 'arguments' => (object)[]]);
        ($this->saveSettings)(['excludedLogFiles' => []]);
        $restored = $send('tools/call', ['name' => 'timber_logs_list', 'arguments' => (object)[]]);
    } finally {
        fclose($pipes[0]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
    }

    expect($initialized)->not->toBeNull("No response from mcp/serve.\n{$output}\n{$errors}")
        ->and($called)->not->toBeNull("No tool result from mcp/serve.\n{$output}\n{$errors}");

    $result = $called['result']['structuredContent'] ?? json_decode($called['result']['content'][0]['text'], true);

    expect($toolNames)->toContain('timber_logs_list', 'timber_logs_search')
        ->and($called['result']['isError'] ?? false)->toBeFalse()
        ->and($result['entries'][0]['message'])->toBe('Payment failed for password=' . str_repeat('•', strlen('stdio-secret-value')))
        ->and(json_encode($called))->not->toContain('stdio-secret-value')
        ->and(json_encode($excluded))->toContain('sources')->not->toContain($this->source)
        ->and(json_encode($restored))->toContain($this->source);
});

it('rejects unknown files and invalid arguments', function(array $args, string $message) {
    expect(fn() => ($this->tools)()->searchLogs(...$args))->toThrow(ToolCallException::class, $message);
})->with([
    'no file or source' => [[], 'Provide either a file or a source'],
    'both file and source' => [['file' => 'web.log', 'source' => 'web'], 'Provide either a file or a source'],
    'unknown file' => [['file' => '../../config/general.php'], 'No log file'],
    'invalid date' => [['source' => 'web', 'from' => 'not a date'], 'Couldn’t read the from time'],
    'invalid order' => [['source' => 'web', 'order' => 'random'], 'Order must be'],
]);

it('includes the whole day for a to date in any format, but keeps an explicit midnight', function(string $to, int $total) {
    $day = new DateTimeImmutable('yesterday');
    $file = $this->source . '-to.log';
    ($this->write)($file, "{$day->format('Y-m-d')} 00:00:00 [web.INFO] [app] Start\n{$day->format('Y-m-d')} 23:59:59 [web.INFO] [app] End\n");
    $to = preg_replace_callback('/\{(.+?)\}/', fn(array $match) => $day->format($match[1]), $to);

    expect(($this->tools)()->searchLogs(file: $file, from: $day->format('Y-m-d'), to: $to)['total'])->toBe($total);
})->with([
    'ISO date' => ['{Y-m-d}', 2],
    'named day' => ['yesterday', 2],
    'weekday' => ['last {l}', 2],
    'slashes' => ['{Y/m/d}', 2],
    'compact date' => ['{Ymd}', 2],
    'written date' => ['{j F Y}', 2],
    'written date with its weekday' => ['{D, j M Y}', 2],
    'date with an offset' => ['{Y-m-d}{P}', 2],
    'midnight' => ['{Y-m-d} 00:00:00', 1],
    'ISO midnight' => ['{Y-m-d}T00:00', 1],
    'compact midnight' => ['{Ymd}000000', 1],
    'midnight with dots' => ['{Y-m-d} 00.00', 1],
    '12am' => ['{Y-m-d} 12am', 1],
    'named midnight' => ['yesterday midnight', 1],
    'hours from a named day' => ['today -24 hours', 1],
]);

it('includes the whole day for a to date that has no midnight', function() {
    $timeZone = date_default_timezone_get();
    $file = $this->source . '-dst.log';
    ($this->write)($file, "2026-09-06 12:00:00 [web.INFO] [app] Noon\n");
    // Clocks went from 00:00 to 01:00 here on this day.
    date_default_timezone_set('America/Santiago');

    try {
        expect(($this->tools)()->searchLogs(file: $file, from: '2026-09-06', to: '2026-09-06')['total'])->toBe(1);
    } finally {
        date_default_timezone_set($timeZone);
    }
});

it('masks known secrets that contain one another', function() {
    putenv('TIMBER_TEST_SHORT_KEY=abcdefgh1234');
    putenv('TIMBER_TEST_LONG_KEY=xyz-abcdefgh1234-xyz');
    ($this->write)("{$this->source}.log", "2026-11-30 10:00:00 [web.INFO] [app] Long xyz-abcdefgh1234-xyz and short abcdefgh1234 end\n");

    try {
        expect(($this->messages)(($this->tools)()->searchLogs(file: "{$this->source}.log")))
            ->toBe(['Long ' . str_repeat('•', 20) . ' and short ' . str_repeat('•', 12) . ' end']);
    } finally {
        putenv('TIMBER_TEST_SHORT_KEY');
        putenv('TIMBER_TEST_LONG_KEY');
    }
});
