<?php
namespace verbb\timber\integrations;

use verbb\timber\Timber;
use verbb\timber\helpers\LogFiles;
use verbb\timber\models\Settings;
use verbb\timber\utilities\LogUtility;

use Craft;
use craft\helpers\ArrayHelper;
use craft\helpers\ProjectConfig as ProjectConfigHelper;
use craft\mcp\McpActor;
use craft\mcp\SensitiveValues;
use craft\mcp\attributes\RequiresAdmin;
use craft\services\ProjectConfig;

use yii\helpers\Inflector;

use DateTimeImmutable;
use RuntimeException;
use Throwable;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;

/**
 * Read-only log tools for Craft's MCP server (Craft 5.12+). They are limited to admins, because entries can
 * hold request data, stack traces and other people's details that Timber's per-file permissions weren't
 * designed to hand to an AI client. Sensitive values are masked before anything leaves the server.
 */
class LogMcpTools
{
    // Constants
    // =========================================================================

    private const DEFAULT_LIMIT = 25;
    private const MAX_LIMIT = 100;
    private const DEFAULT_MESSAGE_LENGTH = 2000;
    private const MIN_MESSAGE_LENGTH = 100;
    private const MAX_MESSAGE_LENGTH = 20000;
    private const MAX_RESPONSE_CHARACTERS = 100_000;
    private const MAX_SOURCE_FILES = 10;
    private const MAX_CATEGORY_FACETS = 50;
    private const MERGE_BATCH = 1000;
    private const MAX_PAIR_DEPTH = 20;
    private const MIN_SECRET_LENGTH = 6;

    // Matches Service::MAX_PARSED_ENTRIES, the point where a parse stops keeping older entries.
    private const MAX_PARSED_ENTRIES = 100_000;


    // Properties
    // =========================================================================

    private static ?array $_savedSettings = null;

    private ?array $_knownSecrets = null;


    // Public Methods
    // =========================================================================

    public function __construct(
        private McpActor $_actor,
        private SensitiveValues $_sensitiveValues,
    ) {
    }

    #[McpTool(
        name: 'timber_logs_list',
        description: 'Lists the log files Timber can read, grouped by source (such as web, console or queue), newest first, with each file’s size and last-modified time. Pass a file or source to timber_logs_search.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresAdmin]
    public function listLogs(): array
    {
        $this->_requireAccess();

        $sources = [];

        foreach ($this->_files() as $file) {
            $sources[$file['source']][] = [
                'file' => $file['name'],
                'id' => $file['id'],
                'size' => $file['size'],
                'modified' => $file['modified'] !== null ? date(DATE_ATOM, $file['modified']) : null,
                'compressed' => $file['compressed'],
            ];
        }

        ksort($sources);

        $result = [];

        foreach ($sources as $source => $files) {
            $result[] = ['source' => (string)$source, 'files' => $files];
        }

        return ['sources' => $result];
    }

    #[McpTool(
        name: 'timber_logs_search',
        description: 'Searches and reads log entries from one log file, or from the most recently modified files of a source, newest first by default. Filter by level, category, date range and message text. Sensitive values are masked. Results are paged: when truncated is true, call again with nextOffset.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresAdmin]
    public function searchLogs(
        #[Schema(description: 'A file name or ID from timber_logs_list. Provide this or source.')]
        ?string $file = null,
        #[Schema(description: 'A source from timber_logs_list, such as web or queue, to search its 10 most recently modified files together. Provide this or file.')]
        ?string $source = null,
        #[Schema(description: 'Text to find in entry messages, ignoring case. Masked values can’t be searched for.')]
        ?string $query = null,
        #[Schema(description: 'Levels to include, such as error or warning, ignoring case. Leave out to include every level.', items: ['type' => 'string'])]
        ?array $levels = null,
        #[Schema(description: 'Categories to include, such as application, ignoring case. End a category with * to match a prefix, such as craft\\*.', items: ['type' => 'string'])]
        ?array $categories = null,
        #[Schema(description: 'Earliest entry time, such as 2026-11-30, 2026-11-30T14:00:00 or -24 hours. Times without an offset use the system time zone.')]
        ?string $from = null,
        #[Schema(description: 'Latest entry time. A date on its own includes the whole day.')]
        ?string $to = null,
        #[Schema(enum: ['newest', 'oldest'], description: 'Whether to return the newest or oldest matching entries first.')]
        string $order = 'newest',
        #[Schema(description: 'Maximum entries to return.', minimum: 1, maximum: 100)]
        int $limit = self::DEFAULT_LIMIT,
        #[Schema(description: 'Matching entries to skip, such as the nextOffset from a previous search.', minimum: 0)]
        int $offset = 0,
        #[Schema(description: 'Maximum characters returned for each message. Longer messages are cut and marked with messageTruncated.', minimum: 100, maximum: 20000)]
        int $messageLength = self::DEFAULT_MESSAGE_LENGTH,
    ): array {
        $this->_requireAccess();

        if (!in_array($order, ['newest', 'oldest'], true)) {
            throw new ToolCallException('Order must be newest or oldest.');
        }

        $newestFirst = $order === 'newest';
        $limit = max(1, min($limit, self::MAX_LIMIT));
        $offset = max(0, $offset);
        $messageLength = max(self::MIN_MESSAGE_LENGTH, min($messageLength, self::MAX_MESSAGE_LENGTH));
        $fromTime = $this->_time($from, 'from', false);
        $toTime = $this->_time($to, 'to', true);
        $query = $query !== null && trim($query) !== '' ? trim($query) : null;
        $levelFilter = $this->_filterValues($levels);
        $categoryFilter = $this->_filterValues($categories);

        [$files, $notSearched] = $this->_searchFiles($file, $source, $fromTime, $newestFirst);

        // One file is already in order. Several can cover the same period, so their entries are merged by time.
        $merging = count($files) > 1;
        $pageEnd = $offset + $limit;
        $matches = [];
        $searched = [];
        $levelCounts = [];
        $categoryCounts = [];
        $total = 0;

        foreach ($files as $logFile) {
            // Release the previous file's entries first, so a source search needs no more memory than its largest file.
            $logs = null;

            try {
                $logs = Timber::$plugin->getService()->getLogs($logFile['path'], true)->all();
            } catch (RuntimeException) {
                if (count($files) === 1) {
                    throw new ToolCallException("Couldn’t read {$logFile['name']}. Check its permissions and try again.");
                }

                $searched[] = ['file' => $logFile['name'], 'readable' => false, 'partial' => false];

                continue;
            }

            $searched[] = ['file' => $logFile['name'], 'readable' => true, 'partial' => $this->_isPartial($logFile, count($logs))];

            if ($newestFirst) {
                $logs = array_reverse($logs);
            }

            $times = $merging ? $this->_sortTimes($logs, $logFile['modified']) : [];

            foreach ($logs as $index => $log) {
                if (($fromTime !== null || $toTime !== null) && !$this->_inRange($log['datetime'] ?? null, $fromTime, $toTime)) {
                    continue;
                }

                // Search the masked text, so a search can't be used to confirm a secret.
                if ($query !== null && mb_stripos($this->_message($log), $query) === false) {
                    continue;
                }

                // Facets count before the level and category filters, so they show what else is available.
                $level = (string)($log['level'] ?? '');
                $category = (string)($log['category'] ?? '');

                if ($level !== '') {
                    $levelCounts[$level] = ($levelCounts[$level] ?? 0) + 1;
                }

                if ($category !== '') {
                    $categoryCounts[$category] = ($categoryCounts[$category] ?? 0) + 1;
                }

                if ($levelFilter !== null && !in_array(mb_strtolower($level), $levelFilter, true)) {
                    continue;
                }

                if ($categoryFilter !== null && !$this->_matchesCategory($category, $categoryFilter)) {
                    continue;
                }

                $total++;

                if ($merging || count($matches) < $pageEnd) {
                    $matches[] = ['log' => $log, 'file' => $logFile['name'], 'time' => $times[$index] ?? null];
                }

                // Later matches can only push entries off the page, so there's no need to hold them all. The batch
                // grows with the page, because sorting a deep page for every batch would be slow.
                if ($merging && count($matches) >= $pageEnd + max(self::MERGE_BATCH, $pageEnd)) {
                    $matches = $this->_sortMatches($matches, $newestFirst, $pageEnd);
                }
            }

            if ($merging) {
                $matches = $this->_sortMatches($matches, $newestFirst, $pageEnd);
            }
        }

        $entries = [];
        $characters = 0;

        foreach (array_slice($matches, $offset) as $match) {
            $entry = $this->_entry($match['log'], $match['file'], $messageLength);
            $length = mb_strlen($entry['message']) + mb_strlen($entry['context'] ?? '');

            // Always return at least one entry, then stop before the response gets too large for a client.
            if ($entries !== [] && $characters + $length > self::MAX_RESPONSE_CHARACTERS) {
                break;
            }

            $characters += $length;
            $entries[] = $entry;
        }

        $returned = $offset + count($entries);
        $nextOffset = $returned < $total ? $returned : null;

        ksort($levelCounts);
        arsort($categoryCounts);

        return [
            'entries' => $entries,
            'total' => $total,
            'offset' => $offset,
            'truncated' => $nextOffset !== null,
            'nextOffset' => $nextOffset,
            'levels' => $this->_facets($levelCounts, 'level'),
            'categories' => $this->_facets(array_slice($categoryCounts, 0, self::MAX_CATEGORY_FACETS, true), 'category'),
            'categoriesTruncated' => count($categoryCounts) > self::MAX_CATEGORY_FACETS,
            'files' => $searched,
            'filesNotSearched' => $notSearched,
        ];
    }


    // Private Methods
    // =========================================================================

    private function _requireAccess(): void
    {
        // RequiresAdmin keeps these tools out of other users' discovery. Check again in case they're called directly.
        if (!$this->_actor->user()->admin) {
            throw new ToolCallException('Only admins can read logs through MCP.');
        }

        if (in_array(LogUtility::id(), Craft::$app->getConfig()->getGeneral()->disabledUtilities, true)) {
            throw new ToolCallException('The Logs utility is disabled, so logs can’t be read through MCP.');
        }
    }

    /**
     * Apply settings saved since this process, or its last call, read them. Craft reloads the project config between
     * calls, but not a plugin's settings. Only settings that were saved differently change, so any a module has set in
     * code are left alone.
     */
    private function _refreshSettings(): void
    {
        $handle = Timber::$plugin->id;
        $saved = ProjectConfigHelper::unpackAssociativeArrays(
            Craft::$app->getProjectConfig()->get(ProjectConfig::PATH_PLUGINS . '.' . $handle . '.settings') ?? []
        );
        $previous = self::$_savedSettings ?? Craft::$app->getPlugins()->getStoredPluginInfo($handle)['settings'] ?? [];
        self::$_savedSettings = $saved;

        if ($saved === $previous) {
            return;
        }

        $defaults = (new Settings())->getAttributes();
        $before = array_merge($defaults, $this->_withConfigOverrides($previous));
        $after = array_merge($defaults, $this->_withConfigOverrides($saved));

        Timber::$plugin->setSettings(array_filter(
            array_intersect_key($after, $defaults),
            static fn(mixed $value, string $name): bool => $value !== $before[$name],
            ARRAY_FILTER_USE_BOTH,
        ));
    }

    /** Settings from `config/timber.php` and `pluginConfigs` win over saved ones, as when Craft loads the plugin. */
    private function _withConfigOverrides(array $settings): array
    {
        $handle = Timber::$plugin->id;
        $settings = array_merge($settings, Craft::$app->getConfig()->getConfigFromFile($handle));

        return ArrayHelper::merge($settings, Craft::$app->getPlugins()->pluginConfigs[$handle]['settings'] ?? []);
    }

    /**
     * Files the acting user can see after Timber's include and exclude settings, newest first. Clients refer to
     * files by their path within the logs folder (or base name for files added elsewhere), never an absolute path.
     */
    private function _files(): array
    {
        $alias = Craft::getAlias('@storage/logs', false);
        $logsDir = is_string($alias) ? realpath($alias) : false;
        $logsDir = $logsDir !== false ? rtrim(str_replace('\\', '/', $logsDir), '/') . '/' : null;
        // An `mcp/serve` process outlives the settings and catalogue it first read, so check for changes each time.
        $this->_refreshSettings();
        $stems = array_column(LogFiles::findAll(true), 'stem', 'path');
        $files = [];

        foreach (LogFiles::visible($this->_actor->user()) as $file) {
            $path = $file['path'];
            $normalized = str_replace('\\', '/', $path);
            $modified = @filemtime($path);

            $files[] = [
                'path' => $path,
                'name' => $logsDir !== null && str_starts_with($normalized, $logsDir) ? substr($normalized, strlen($logsDir)) : basename($path),
                'id' => $file['id'],
                'source' => $stems[$path] ?? LogFiles::stem($path),
                'size' => $file['size'],
                'modified' => $modified !== false ? $modified : null,
                'compressed' => LogFiles::isCompressed($path),
            ];
        }

        usort($files, static fn(array $a, array $b): int => [$b['modified'] ?? 0, $a['name']] <=> [$a['modified'] ?? 0, $b['name']]);

        return $files;
    }

    private function _searchFiles(?string $file, ?string $source, ?float $fromTime, bool $newestFirst): array
    {
        $file = trim((string)$file);
        $source = trim((string)$source);

        if (($file === '') === ($source === '')) {
            throw new ToolCallException('Provide either a file or a source from timber_logs_list.');
        }

        $files = $this->_files();

        if ($file !== '') {
            $matches = array_values(array_filter($files, static fn(array $candidate): bool => $candidate['id'] === $file || $candidate['name'] === $file));

            if ($matches === []) {
                throw new ToolCallException("No log file “{$file}” is available. Call timber_logs_list to see the files you can read.");
            }

            if (count($matches) > 1) {
                throw new ToolCallException("More than one log file is named “{$file}”. Use its id from timber_logs_list instead.");
            }

            return [$matches, []];
        }

        $matches = array_values(array_filter($files, static fn(array $candidate): bool => $candidate['source'] === $source));

        if ($matches === []) {
            throw new ToolCallException("No log source “{$source}” is available. Call timber_logs_list to see the sources you can read.");
        }

        // Logs are appended to, so a file last modified before the range starts has no matching entries.
        if ($fromTime !== null) {
            $matches = array_values(array_filter($matches, static fn(array $candidate): bool => $candidate['modified'] === null || $candidate['modified'] >= floor($fromTime)));
        }

        $searched = array_slice($matches, 0, self::MAX_SOURCE_FILES);
        $notSearched = array_column(array_slice($matches, self::MAX_SOURCE_FILES), 'name');

        return [$newestFirst ? $searched : array_reverse($searched), $notSearched];
    }

    /**
     * Whether Timber parsed only part of a file. Large plain files are read from the end within the read
     * budget and archives from the start, and a parse keeps at most MAX_PARSED_ENTRIES entries.
     */
    private function _isPartial(array $file, int $entryCount): bool
    {
        return $entryCount >= self::MAX_PARSED_ENTRIES || Timber::$plugin->getService()->exceedsReadLimit($file['path']);
    }

    private function _entry(array $log, string $file, int $messageLength): array
    {
        $message = $this->_message($log);
        $truncated = mb_strlen($message) > $messageLength;

        $entry = [
            'file' => $file,
            'datetime' => $log['datetime'] ?? null,
            'level' => $log['level'] ?? null,
            'category' => $log['category'] ?? null,
            'channel' => $log['channel'] ?? null,
            'message' => $truncated ? mb_substr($message, 0, $messageLength) : $message,
            'messageTruncated' => $truncated,
        ];

        // Only custom parsers fill in context.
        $context = $log['context'] ?? null;

        if (is_string($context) && $context !== '') {
            $entry['context'] = mb_substr($this->_redact($context), 0, $messageLength);
        }

        return $entry;
    }

    private function _message(array $log): string
    {
        // The parser escapes messages for the control panel. Clients get the text as it was logged.
        return $this->_redact(rtrim(htmlspecialchars_decode((string)($log['message'] ?? ''), ENT_QUOTES)));
    }

    /**
     * Masks credentials in free-form log text. Values under keys Craft considers sensitive (its
     * `sensitiveKeywords`, through SensitiveValues) or that hold request credentials are masked in JSON, PHP
     * array dumps, `print_r()` output, headers and `key=value` pairs. Known secret values, such as sensitive
     * environment variables and the database password, are masked wherever they appear.
     */
    private function _redact(string $text): string
    {
        if ($text === '') {
            return $text;
        }

        $secrets = $this->_knownSecrets();

        if ($secrets !== []) {
            // strtr() tries every length up to the longest secret, which is slow with a private key among them.
            $text = str_replace(array_keys($secrets), $secrets, $text);
        }

        // Authorization and cookie headers: mask the rest of the line, as schemes like Bearer come before the credential.
        $text = preg_replace_callback(
            '/\b((?:Proxy-)?Authorization|(?:Set-)?Cookie)([ \t]*:[ \t]*)([^\r\n]+)/i',
            fn(array $match): string => $match[1] . $match[2] . $this->_mask($match[3]),
            $text,
        ) ?? $text;

        $text = preg_replace_callback(
            '/\b(Bearer[ \t]+)([A-Za-z0-9\-._~+\/]+=*)/',
            fn(array $match): string => $match[1] . $this->_mask($match[2]),
            $text,
        ) ?? $text;

        // Passwords in URLs and DSNs, such as mysql://user:secret@host.
        $text = preg_replace_callback(
            '/\b([a-z][a-z0-9+.\-]*:\/\/[^\s:\/@]+:)([^\s@\/]+)(@)/i',
            fn(array $match): string => $match[1] . $this->_mask($match[2]) . $match[3],
            $text,
        ) ?? $text;

        // JSON: "apiKey": "value"
        $text = preg_replace_callback(
            '/"([^"\\\\\r\n]{1,100})"(\s*:\s*)"((?:[^"\\\\\r\n]|\\\\.)*)"/',
            fn(array $match): string => '"' . $match[1] . '"' . $match[2] . '"' . $this->_redactValue($match[1], $match[3]) . '"',
            $text,
        ) ?? $text;

        // PHP arrays: 'password' => 'value'
        $text = preg_replace_callback(
            '/([\'"])([^\'"\r\n]{1,100})\1(\s*=>\s*)([\'"])((?:\\\\.|(?!\4)[^\\\\\r\n])*)\4/',
            fn(array $match): string => $match[1] . $match[2] . $match[1] . $match[3] . $match[4] . $this->_redactValue($match[2], $match[5]) . $match[4],
            $text,
        ) ?? $text;

        // print_r(): [password] => value
        $text = preg_replace_callback(
            '/\[([^\]\'"\r\n]{1,100})\](\s*=>[ \t]*)(?!Array\b)([^\r\n]+)/',
            fn(array $match): string => '[' . $match[1] . ']' . $match[2] . $this->_redactValue($match[1], $match[3]),
            $text,
        ) ?? $text;

        return $this->_redactPairs($text);
    }

    /** Query strings, headers and other pairs: token=value, X-Api-Key: value */
    private function _redactPairs(string $text, int $depth = 0): string
    {
        return preg_replace_callback(
            '/(?<![\w\-])([A-Za-z_][\w.\-]{0,99})([ \t]*[=:][ \t]*)(?![=>\/])("[^"\r\n]*"|\'[^\'\r\n]*\'|[^\s&,;\'"<>)\]}]+)/',
            function(array $match) use ($depth): string {
                $value = $match[3];

                if ($match[2] === ':') {
                    // A second colon is a static call, such as Token::refresh(). Its arguments can still hold pairs.
                    // Real calls don't nest this way, so mask the rest if it goes on, before it exhausts the stack.
                    if ($value[0] === ':') {
                        $rest = substr($value, 1);

                        return $match[1] . '::' . ($depth < self::MAX_PAIR_DEPTH ? $this->_redactPairs($rest, $depth + 1) : $this->_mask($rest));
                    }

                    // Keep line numbers in stack traces, such as Session.php:153.
                    if (preg_match('/\.(?:php|twig|html?|js|ts|css)$/i', $match[1]) && preg_match('/^\d+(?::\d+)?[.:]?$/', $value)) {
                        return $match[0];
                    }
                }

                $quote = in_array($value[0], ['"', "'"], true) ? $value[0] : '';
                $inner = $quote !== '' ? substr($value, 1, -1) : $value;

                return $match[1] . $match[2] . $quote . $this->_redactValue($match[1], $inner) . $quote;
            },
            $text,
        ) ?? $text;
    }

    private function _redactValue(string $key, string $value): string
    {
        if ($value === '' || preg_match('/^•+$/u', $value)) {
            return $value;
        }

        $redacted = $this->_sensitiveValues->redact($value, $key);

        if ($redacted !== $value) {
            return (string)$redacted;
        }

        return $this->_isCredentialKey($key) ? $this->_mask($value) : $value;
    }

    /**
     * Request credentials that Craft's sensitive keywords don't name, such as Authorization headers, session
     * and identity cookies, and CSRF values.
     */
    private function _isCredentialKey(string $key): bool
    {
        return (bool)preg_match('/\b(authorization|cookie|session|sessid|phpsessid|csrf|identity|credentials?|dsn)\b/', Inflector::camel2words($key, false));
    }

    private function _knownSecrets(): array
    {
        if ($this->_knownSecrets !== null) {
            return $this->_knownSecrets;
        }

        $values = [];

        foreach ([$_SERVER, $_ENV, getenv()] as $variables) {
            foreach ($variables as $key => $value) {
                if (is_string($key) && is_string($value) && $this->_redactValue($key, $value) !== $value) {
                    $values[] = $value;
                }
            }
        }

        $values[] = Craft::$app->getConfig()->getDb()->password;
        $values[] = Craft::$app->getConfig()->getGeneral()->securityKey;

        $secrets = [];

        // Short values such as a local "db" password would mask ordinary words, so they rely on key matching.
        foreach ($values as $value) {
            if (is_string($value) && mb_strlen($value) >= self::MIN_SECRET_LENGTH) {
                $secrets[$value] = $this->_mask($value);
            }
        }

        // Replace the longest first, in case one secret contains another.
        uksort($secrets, static fn(int|string $a, int|string $b): int => strlen((string)$b) <=> strlen((string)$a));

        return $this->_knownSecrets = $secrets;
    }

    private function _mask(string $value): string
    {
        return str_repeat('•', mb_strlen($value));
    }

    private function _time(?string $value, string $name, bool $endOfDay): ?float
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        try {
            $date = new DateTimeImmutable(trim($value));
        } catch (Throwable) {
            throw new ToolCallException("Couldn’t read the {$name} time “{$value}”. Use a date such as 2026-11-30, a time such as 2026-11-30T14:00:00, or a relative time such as -24 hours.");
        }

        // Compare with the start of the day, which isn't midnight where clocks go forward then.
        if ($endOfDay && $date == $date->setTime(0, 0) && !$this->_hasTime($value)) {
            $date = $date->setTime(23, 59, 59, 999999);
        }

        return (float)$date->format('U.u');
    }

    /** Whether a date that PHP can read was written with a time, such as `2026-11-30 00:00` or `today +2 hours`. */
    private function _hasTime(string $value): bool
    {
        // PHP gives named days an hour of 0, the same as a written midnight.
        $value = preg_replace('/\b(?:yesterday|today|tomorrow|(?:mon|tues?|wed(?:nes)?|thu(?:rs?)?|fri|sat(?:ur)?|sun)(?:day)?)\b/i', '', $value);
        $parsed = date_parse($value);
        $relative = $parsed['relative'] ?? [];

        return $parsed['hour'] !== false || ($relative['hour'] ?? 0) || ($relative['minute'] ?? 0) || ($relative['second'] ?? 0);
    }

    private function _inRange(mixed $datetime, ?float $from, ?float $to): bool
    {
        $time = $this->_entryTime($datetime);

        return $time !== null && ($from === null || $time >= $from) && ($to === null || $time <= $to);
    }

    private function _entryTime(mixed $datetime): ?float
    {
        if (!is_string($datetime) || $datetime === '') {
            return null;
        }

        try {
            return (float)(new DateTimeImmutable($datetime))->format('U.u');
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * A time for each entry, for merging files. Entries without a readable date stay beside the entry they
     * follow, and a file with no dates at all is placed by its modified time.
     */
    private function _sortTimes(array $logs, ?int $modified): array
    {
        $times = [];
        $first = null;
        $time = null;

        foreach ($logs as $index => $log) {
            $time = $this->_entryTime($log['datetime'] ?? null) ?? $time;
            $first ??= $time;
            $times[$index] = $time;
        }

        return array_map(static fn(?float $value): float => $value ?? $first ?? (float)$modified, $times);
    }

    /** Sorting is stable, so entries from the same moment keep their order within each file. */
    private function _sortMatches(array $matches, bool $newestFirst, int $length): array
    {
        usort($matches, static fn(array $a, array $b): int => $newestFirst ? $b['time'] <=> $a['time'] : $a['time'] <=> $b['time']);

        return array_slice($matches, 0, $length);
    }

    private function _filterValues(?array $values): ?array
    {
        $values = array_values(array_filter(
            array_map(static fn(mixed $value): string => is_scalar($value) ? mb_strtolower(trim((string)$value)) : '', $values ?? []),
            static fn(string $value): bool => $value !== '',
        ));

        return $values !== [] ? $values : null;
    }

    private function _matchesCategory(string $category, array $filters): bool
    {
        $category = mb_strtolower($category);

        foreach ($filters as $filter) {
            if (str_ends_with($filter, '*') ? str_starts_with($category, substr($filter, 0, -1)) : $category === $filter) {
                return true;
            }
        }

        return false;
    }

    private function _facets(array $counts, string $key): array
    {
        $facets = [];

        foreach ($counts as $value => $count) {
            $facets[] = [$key => (string)$value, 'count' => $count];
        }

        return $facets;
    }
}
