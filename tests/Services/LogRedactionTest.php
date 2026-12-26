<?php

declare(strict_types=1);

use craft\elements\User;
use craft\services\UserPermissions;
use Tests\Support\AdminUser;
use Tests\Support\CpRequestContext;
use verbb\timber\Timber;
use verbb\timber\controllers\LogsController;
use verbb\timber\helpers\LogFiles;
use verbb\timber\helpers\LogRedactor;
use verbb\timber\utilities\LogUtility;
use yii\web\Response;

beforeEach(function(): void {
    $this->previousRequest = Craft::$app->getRequest();
    $this->previousResponse = Craft::$app->get('response', false);
    $this->edition = Craft::$app->getEdition();
    $this->logsDir = Craft::getAlias('@storage/logs');
    $this->stem = 'redact' . bin2hex(random_bytes(4));
    $this->written = [];

    Craft::$app->setEdition(Craft::Pro);
    CpRequestContext::activate();

    // Timber adds these for control panel requests and paid editions. Adding them twice would repeat the permissions.
    if (!in_array(LogUtility::class, Craft::$app->getUtilities()->getAllUtilityTypes(), true)) {
        (new ReflectionMethod(Timber::class, '_registerUtilities'))->invoke(Timber::$plugin);
    }

    if (!in_array('Timber', array_column((new UserPermissions())->getAllPermissions(), 'heading'), true)) {
        (new ReflectionMethod(Timber::class, '_registerPermissions'))->invoke(Timber::$plugin);
    }

    $this->write = function(string $name, string $contents): string {
        $path = $this->logsDir . '/' . $name;
        file_put_contents($path, $contents);
        $this->written[] = $path;
        (new ReflectionProperty(LogFiles::class, 'allFiles'))->setValue(null, null);

        return $path;
    };

    $this->line = static fn(string $message, int $second = 1): string => sprintf("2026-12-01 10:00:%02d [web.INFO] [app] %s\n", $second, $message);

    $this->run = function(string $action, array $params): Response {
        CpRequestContext::activate('actions/timber/logs/' . $action, 'POST', true);
        Craft::$app->set('response', new craft\web\Response());
        Craft::$app->getRequest()->setBodyParams($params);
        $controller = new LogsController('logs', Timber::$plugin);
        $controller->enableCsrfValidation = false;
        $buffers = ob_get_level();
        $response = $controller->runAction($action);

        // Craft closes output buffers before it sends a file, including the test runner's.
        while (ob_get_level() < $buffers) {
            ob_start();
        }

        return $response;
    };

    $this->messages = fn(string $path, array $params = []): array => array_map(
        static fn(array $log): string => trim(htmlspecialchars_decode($log['message'], ENT_QUOTES)),
        ($this->run)('index', ['file' => $path] + $params)->data['logs'],
    );

    $this->contents = static function(Response $response): string {
        rewind($response->stream[0]);

        return stream_get_contents($response->stream[0]);
    };

    $this->viewer = new User(['username' => $this->stem, 'email' => $this->stem . '@example.test']);
    expect(Craft::$app->getElements()->saveElement($this->viewer))->toBeTrue();
    Craft::$app->getUserPermissions()->saveUserPermissions($this->viewer->id, [
        'accessCp',
        'utility:timber-logs',
        'timber-viewLogs',
        'timber-download',
    ]);

    $this->asViewer = function(): void {
        Craft::$app->getUser()->setIdentity(User::find()->id($this->viewer->id)->status(null)->one());
    };
    ($this->asViewer)();
});

afterEach(function(): void {
    foreach ($this->written as $path) {
        @unlink($path);
    }

    Craft::$app->set('request', $this->previousRequest);
    Craft::$app->set('response', $this->previousResponse);
    Craft::$app->getUser()->setIdentity(null);
    Craft::$app->getElements()->deleteElement($this->viewer, true);
    Craft::$app->setEdition($this->edition);
    (new ReflectionProperty(LogFiles::class, 'allFiles'))->setValue(null, null);
});

it('hides sensitive values in the viewer from people who aren’t admins', function(): void {
    $path = ($this->write)("{$this->stem}.log", ($this->line)("\$_POST = ['password' => 'example-value', 'title' => '<b>Tom & \"Jo\"</b>']"));

    expect(($this->messages)($path))->toBe(["\$_POST = ['password' => '•••••••••••••', 'title' => '<b>Tom & \"Jo\"</b>']"]);

    // What the browser gets is still escaped.
    expect(($this->run)('index', ['file' => $path])->data['logs'][0]['message'])->toContain('&lt;b&gt;Tom &amp; &quot;Jo&quot;');

    AdminUser::login();
    expect(($this->messages)($path)[0])->toContain('example-value');
});

it('doesn’t find or count entries by a hidden value', function(): void {
    $path = ($this->write)("{$this->stem}.log", ($this->line)('password=example-value for Tom') . ($this->line)('An example for Jo', 2));

    expect(($this->messages)($path, ['search' => 'example-value']))->toBe([])
        ->and(($this->run)('index', ['file' => $path, 'search' => 'example-value'])->data['pagination']['totalCount'])->toBe(0)
        ->and(($this->run)('index', ['file' => $path, 'search' => 'example-value'])->data['info']['levels'])->toBe([])
        ->and(($this->messages)($path, ['search' => 'example']))->toBe(['An example for Jo'])
        ->and(($this->messages)($path, ['search' => 'for tom']))->toBe(['password=••••••••••••• for Tom'])
        ->and(($this->messages)($path, ['search' => '•']))->toBe(['password=••••••••••••• for Tom']);
});

it('doesn’t sort messages by a hidden value', function(string|array $orderBy): void {
    $path = ($this->write)("{$this->stem}.log", ($this->line)('password=zzzzzzzz 1') . ($this->line)('password=aaaaaaaa 2', 2));

    expect(($this->messages)($path, ['orderBy' => $orderBy]))->toBe(['password=•••••••• 1', 'password=•••••••• 2']);
})->with([['message asc'], [['message' => SORT_ASC]]]);

it('hides sensitive values in a downloaded log', function(): void {
    $path = ($this->write)("{$this->stem}.log", ($this->line)("Array\n(\n    [api_key] => example-value\n    [title] => Kept\n)") . 'no line end');
    $response = ($this->run)('download', ['file' => $path]);

    expect(($this->contents)($response))->toBe(($this->line)("Array\n(\n    [api_key] => •••••••••••••\n    [title] => Kept\n)") . 'no line end')
        ->and($response->getHeaders()->get('content-disposition'))->toContain("{$this->stem}.log");

    $copy = stream_get_meta_data($response->stream[0])['uri'];
    $response->trigger(Response::EVENT_AFTER_SEND);
    expect(is_file($copy))->toBeFalse();

    AdminUser::login();
    expect(($this->contents)(($this->run)('download', ['file' => $path])))->toBe(file_get_contents($path));
});

it('hides sensitive values in a downloaded archive, and keeps it an archive', function(): void {
    $path = ($this->write)("{$this->stem}.log.1.gz", gzencode(($this->line)('token=example-value one')) . gzencode(($this->line)('token=example-value two', 2)));

    expect(gzdecode(($this->contents)(($this->run)('download', ['file' => $path]))))
        ->toBe(($this->line)('token=••••••••••••• one') . ($this->line)('token=••••••••••••• two', 2));
});

it('hides sensitive values when downloading every log', function(): void {
    ($this->write)("{$this->stem}.log", ($this->line)('token=example-value'));
    ($this->write)("{$this->stem}.log.1.gz", gzencode(($this->line)('token=example-value archived')));

    $zipPath = tempnam(sys_get_temp_dir(), 'timber-test');
    file_put_contents($zipPath, ($this->contents)(($this->run)('download-all', [])));
    $zip = new ZipArchive();
    $zip->open($zipPath);

    try {
        expect($zip->getFromName("{$this->stem}.log"))->toBe(($this->line)('token=•••••••••••••'))
            ->and(gzdecode($zip->getFromName("{$this->stem}.log.1.gz")))->toBe(($this->line)('token=••••••••••••• archived'));
    } finally {
        $zip->close();
        unlink($zipPath);
    }
});

it('checks a log in parts without missing a value, and leaves out lines that are too long to check', function(): void {
    $lines = '';

    for ($i = 0; $i < 30_000; $i++) {
        $lines .= ($this->line)("Request {$i} password=example-value " . str_repeat('x', 60));
    }

    $path = ($this->write)("{$this->stem}.log", $lines . 'password=example-value ' . str_repeat('y', 9_000_000) . "\n" . ($this->line)('Last entry'));
    $contents = ($this->contents)(($this->run)('download', ['file' => $path]));

    expect(str_contains($contents, 'example-value'))->toBeFalse()
        ->and(substr_count($contents, "\n"))->toBe(30_002)
        ->and(str_contains($contents, 'yyyy'))->toBeFalse()
        ->and($contents)->toEndWith("so it was left out.]\n" . ($this->line)('Last entry'));
});

it('recognizes where sensitive values are logged', function(string $text, string $expected): void {
    expect((new LogRedactor())->redact($text))->toBe($expected);
})->with([
    ['GET /account?code=ab12cd34&id=5', 'GET /account?code=••••••••&id=5'],
    ["'code' => '4/0AbCdEfGhIjKlMnOp'", "'code' => '•••••••••••••••••••'"],
    ['{"code":"INVALID_ARGUMENT_2"} code: 404', '{"code":"INVALID_ARGUMENT_2"} code: 404'],
    ['POST https://hooks.slack.com/services/T0/B0/example', 'POST https://hooks.slack.com/services/•••••••••••••'],
    ['https://discord.com/api/webhooks/123/example?wait=1', 'https://discord.com/api/webhooks/••••••••••••••••••'],
    ['DB_PASSWD=example', 'DB_PASSWD=•••••••'],
    ['REDIS_AUTH=example', 'REDIS_AUTH=•••••••'],
    ['MAILGUN_APIKEY=example', 'MAILGUN_APIKEY=•••••••'],
    ['passwd: example', 'passwd: •••••••'],
    ['{"body":"{\"apiKey\":\"example\",\"name\":\"Kept\"}"}', '{"body":"{\"apiKey\":\"•••••••\",\"name\":\"Kept\"}"}'],
    ['Author: Tom, authors=5, compass=north', 'Author: Tom, authors=5, compass=north'],
]);

it('hides the session cookie when a site has renamed it', function(): void {
    $config = Craft::$app->getConfig()->getGeneral();
    $name = $config->phpSessionName;
    $config->phpSessionName = 'acme';

    try {
        expect((new LogRedactor())->redact("'acme' => 'example', 'other' => 'example'"))->toBe("'acme' => '•••••••', 'other' => 'example'");
    } finally {
        $config->phpSessionName = $name;
    }
});

it('hides text it can’t check', function(): void {
    $limit = ini_get('pcre.backtrack_limit');
    $jit = ini_get('pcre.jit');
    ini_set('pcre.jit', '0');
    ini_set('pcre.backtrack_limit', '200');

    try {
        $text = (new LogRedactor())->redact("fine\n" . str_repeat('"password" ', 200) . "password=example\nfine");
    } finally {
        ini_set('pcre.backtrack_limit', $limit);
        ini_set('pcre.jit', $jit);
    }

    expect($text)->not->toContain('example')->toStartWith("fine\n")->toEndWith("\nfine");
});

it('warns about what logs can hold on each permission to view them', function(): void {
    // A log only has a permission of its own once its first file exists.
    ($this->write)("{$this->stem}.log", ($this->line)('Entry'));
    $groups = (new UserPermissions())->getAllPermissions();
    $permissions = array_column($groups, 'permissions', 'heading')['Timber'];

    expect($permissions['timber-viewLogs']['warning'])->toContain('sensitive values')
        ->and($permissions[LogFiles::viewPermission($this->stem)]['warning'])->toBe($permissions['timber-viewLogs']['warning']);
});
