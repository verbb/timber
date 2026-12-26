<?php
namespace verbb\timber\helpers;

use Craft;
use craft\elements\User;

use yii\helpers\Inflector;

/**
 * Hides passwords, tokens and other sensitive values in log text, for people who can read logs without being
 * trusted with everything in them, and for AI clients. It recognizes patterns, so it can't catch everything.
 */
class LogRedactor
{
    // Constants
    // =========================================================================

    private const MAX_PAIR_DEPTH = 20;
    private const MIN_SECRET_LENGTH = 6;
    private const MIN_CODE_LENGTH = 16;


    // Properties
    // =========================================================================

    private ?array $_knownSecrets = null;


    // Static Methods
    // =========================================================================

    /** Admins can already get to everything a log could reveal, and need the full text to debug a site. */
    public static function isRequiredFor(?User $user): bool
    {
        return !$user?->admin;
    }


    // Public Methods
    // =========================================================================

    /**
     * Values under names that Craft treats as sensitive (its `sensitiveKeywords`) or that hold request credentials
     * are masked in JSON, PHP dumps, headers and pairs. Known secrets are masked wherever they appear.
     */
    public function redact(string $text): string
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
        $text = $this->_replace(
            '/\b((?:Proxy-)?Authorization|(?:Set-)?Cookie)([ \t]*:[ \t]*)([^\r\n]+)/i',
            fn(array $match): string => $match[1] . $match[2] . $this->_mask($match[3]),
            $text,
        );

        $text = $this->_replace(
            '/\b(Bearer[ \t]+)([A-Za-z0-9\-._~+\/]+=*)/',
            fn(array $match): string => $match[1] . $this->_mask($match[2]),
            $text,
        );

        // Passwords in URLs and DSNs, such as mysql://user:secret@host.
        $text = $this->_replace(
            '/\b([a-z][a-z0-9+.\-]*:\/\/[^\s:\/@]+:)([^\s@\/]+)(@)/i',
            fn(array $match): string => $match[1] . $this->_mask($match[2]) . $match[3],
            $text,
        );

        // Anyone with one of these addresses can post to it, so the path is the credential.
        $text = $this->_replace(
            '/\b(https?:\/\/(?:hooks\.slack\.com\/(?:services|workflows|triggers)|(?:\w+\.)?discord(?:app)?\.com\/api(?:\/v\d+)?\/webhooks|hooks\.zapier\.com\/hooks|[\w.\-]+\.webhook\.office\.com|hook\.[\w.\-]*make\.com)\/)([^\s\'"<>\\\\]+)/i',
            fn(array $match): string => $match[1] . $this->_mask($match[2]),
            $text,
        );

        // Sign-in and account links: ?code=value
        $text = $this->_replace(
            '/([?&]code=)([^\s&#\'"<>\\\\]+)/i',
            fn(array $match): string => $match[1] . $this->_mask($match[2]),
            $text,
        );

        // JSON: "apiKey": "value"
        $text = $this->_replace(
            '/"([^"\\\\\r\n]{1,100})"(\s*:\s*)"((?:[^"\\\\\r\n]|\\\\.)*)"/',
            fn(array $match): string => '"' . $match[1] . '"' . $match[2] . '"' . $this->_redactValue($match[1], $match[3]) . '"',
            $text,
        );

        // JSON held in a string: \"apiKey\":\"value\"
        $text = $this->_replace(
            '/(\\\\+")([\w.\- ]{1,100})\1(\s*:\s*)\1((?:(?!\1)[^\r\n])*)\1/',
            fn(array $match): string => $match[1] . $match[2] . $match[1] . $match[3] . $match[1] . $this->_redactValue($match[2], $match[4]) . $match[1],
            $text,
        );

        // PHP arrays: 'password' => 'value'
        $text = $this->_replace(
            '/([\'"])([^\'"\r\n]{1,100})\1(\s*=>\s*)([\'"])((?:\\\\.|(?!\4)[^\\\\\r\n])*)\4/',
            fn(array $match): string => $match[1] . $match[2] . $match[1] . $match[3] . $match[4] . $this->_redactValue($match[2], $match[5]) . $match[4],
            $text,
        );

        // print_r(): [password] => value
        $text = $this->_replace(
            '/\[([^\]\'"\r\n]{1,100})\](\s*=>[ \t]*)(?!Array\b)([^\r\n]+)/',
            fn(array $match): string => '[' . $match[1] . ']' . $match[2] . $this->_redactValue($match[1], $match[3]),
            $text,
        );

        return $this->_redactPairs($text);
    }

    /** The parser escapes messages for the control panel, so names and quotes have to be read as they were logged. */
    public function redactEscaped(string $text): string
    {
        return htmlspecialchars($this->redact(htmlspecialchars_decode($text, ENT_QUOTES)));
    }

    /** An entry as {@see LogParser} returns it. */
    public function redactEntry(array $log): array
    {
        $log['message'] = $this->redactEscaped((string)($log['message'] ?? ''));

        // Only custom parsers fill in context, which isn't escaped.
        if (is_string($log['context'] ?? null)) {
            $log['context'] = $this->redact($log['context']);
        }

        return $log;
    }


    // Private Methods
    // =========================================================================

    /** PHP gives up on some long text. Try each line then, and hide any that still can't be checked. */
    private function _replace(string $pattern, callable $callback, string $text): string
    {
        $result = preg_replace_callback($pattern, $callback, $text);

        if ($result !== null) {
            return $result;
        }

        $lines = preg_split('/(?<=\n)/', $text) ?: [$text];

        return implode('', array_map(
            fn(string $line): string => preg_replace_callback($pattern, $callback, $line)
                ?? $this->_mask(rtrim($line, "\r\n")) . (str_ends_with($line, "\n") ? "\n" : ''),
            $lines,
        ));
    }

    /** Query strings, headers and other pairs: token=value, X-Api-Key: value */
    private function _redactPairs(string $text, int $depth = 0): string
    {
        return $this->_replace(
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
        );
    }

    private function _redactValue(string $key, string $value): string
    {
        if ($value === '' || preg_match('/^•+$/u', $value)) {
            return $value;
        }

        $redacted = Craft::$app->getSecurity()->redactIfSensitive($key, $value);

        if ($redacted !== $value) {
            return (string)$redacted;
        }

        return $this->_isCredentialKey($key) || $this->_isOneTimeCode($key, $value) ? $this->_mask($value) : $value;
    }

    /**
     * Credentials that Craft's sensitive keywords don't name, such as Authorization headers, session and identity
     * cookies, CSRF values, and names that run words together. A site can name its session cookie anything.
     */
    private function _isCredentialKey(string $key): bool
    {
        return $key === Craft::$app->getConfig()->getGeneral()->phpSessionName
            || preg_match('/\b(authorization|auth|cookie|session|sessid|phpsessid|csrf|identity|credentials?|dsn|passwd|pwd|passphrase|\w*(?:apikey|secretkey|accesskey|privatekey|authkey))\b/', Inflector::camel2words($key, false));
    }

    /** One-time codes, from sign-in providers and account links, rather than an error or status code. */
    private function _isOneTimeCode(string $key, string $value): bool
    {
        return strtolower($key) === 'code'
            && strlen($value) >= self::MIN_CODE_LENGTH
            && preg_match('/^(?=.*\d)(?=.*[a-z])\S+$/', $value);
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
}
