<?php
namespace verbb\timber\services;

use verbb\timber\Timber;
use verbb\timber\helpers\LogFiles;
use verbb\timber\helpers\LogParser;
use verbb\timber\helpers\LogQueryProcessor;

use Craft;
use craft\base\Component;

use yii2mod\query\ArrayQuery;

use Closure;
use RuntimeException;
use SplQueue;

class Service extends Component
{
    // Constants
    // =========================================================================

    private const MAX_PARSED_ENTRIES = 100_000;
    private const MAX_CACHED_READ_BYTES = 8_388_608;


    // Public Methods
    // =========================================================================

    public function getLogs(string $logFile, ?bool $requireCatalog = null): ArrayQuery
    {
        $requireCatalog ??= LogFiles::isCataloguedLogPath($logFile);

        if ($requireCatalog && LogFiles::resolveCatalogPath($logFile) === null) {
            throw new RuntimeException(Craft::t('timber', 'Unable to read the log file. Check its permissions and try again.'));
        }

        $maxBytes = Timber::$plugin?->getSettings()?->getMaxLogReadBytes() ?? 52_428_800;

        $compressed = LogFiles::isCompressed($logFile);
        $generation = $this->_fileGenerationToken($logFile, $requireCatalog);
        $cacheKey = md5(
            'timber.current:' . LogParser::VERSION . ':' . self::MAX_PARSED_ENTRIES . ':'
            . LogParser::cacheKeySuffix($logFile) . ':'
            . $logFile . ':'
            . $maxBytes . ':' . (int)$compressed
        );

        // Filesystem timestamps have second precision. Wait until both timestamps are
        // stable before caching, so rapid same-size edits cannot reuse an earlier parse.
        $modified = max(@filemtime($logFile) ?: 0, @filectime($logFile) ?: 0);
        $read = function() use ($logFile, $maxBytes, $requireCatalog) {
            $previous = $this->_requireCatalogRead;
            $this->_requireCatalogRead = $requireCatalog;

            try {
                return $this->readLogFile($logFile, $maxBytes);
            } finally {
                $this->_requireCatalogRead = $previous;
            }
        };
        $readBytes = $compressed ? $maxBytes : min(@filesize($logFile) ?: 0, $maxBytes);

        // Cache serialization duplicates the parsed window in memory. Large windows
        // are read directly; gzip eligibility uses its uncompressed read budget.
        if ($readBytes > self::MAX_CACHED_READ_BYTES || $modified >= time() - 1) {
            $logs = $read();
        } else {
            $cache = Craft::$app->getCache();
            $cached = $cache->get($cacheKey);

            if (is_array($cached) && ($cached['generation'] ?? null) === $generation) {
                $logs = $cached['logs'];
            } else {
                // Replace obsolete generations instead of retaining a parsed history.
                unset($cached);
                $logs = $read();
                $cache->set($cacheKey, ['generation' => $generation, 'logs' => $logs]);
            }
        }

        if (!is_array($logs)) {
            $logs = [];
        }

        return (new ArrayQuery(['queryProcessorClass' => LogQueryProcessor::class]))->from($logs);
    }

    /**
     * Whether a log holds more than Timber reads of it. An archive's uncompressed size isn't stored reliably, so
     * it's measured by reading up to the limit without keeping anything.
     */
    public function exceedsReadLimit(string $logFile): bool
    {
        $maxBytes = Timber::$plugin?->getSettings()?->getMaxLogReadBytes() ?? 52_428_800;

        if (!LogFiles::isCompressed($logFile)) {
            return (@filesize($logFile) ?: 0) > $maxBytes;
        }

        [$readLine, $close] = $this->openLogFile($logFile, $maxBytes);

        if ($readLine === null) {
            return false;
        }

        $bytesRead = 0;

        while ($bytesRead <= $maxBytes && ($chunk = $readLine(8193)) !== false) {
            $bytesRead += strlen($chunk);
        }

        $close();

        return $bytesRead > $maxBytes;
    }

    public function getLogsFromString(string $logFile, string $data): array
    {
        $logs = [];
        $key = -1;
        $lineStart = LogParser::lineStartPattern($logFile);

        foreach (preg_split('/(?<=\n)/', $data, -1, PREG_SPLIT_NO_EMPTY) as $line) {
            if (preg_match($lineStart, $line)) {
                $key++;
                $logs[$key] = $line;
            } elseif ($key >= 0) {
                $logs[$key] .= $line;
            } elseif ($line !== '') {
                $key = 0;
                $logs[$key] = $line;
            }
        }

        return $this->parseLogEntries($logs, $logFile);
    }


    // Protected Methods
    // =========================================================================

    protected function readLogFile(string $logFile, ?int $maxBytes = null): array|false
    {
        $maxBytes ??= Timber::$plugin?->getSettings()?->getMaxLogReadBytes() ?? 52_428_800;
        [$readLine, $close] = $this->openLogFile($logFile, $maxBytes);

        if ($readLine === null) {
            throw new RuntimeException(Craft::t('timber', 'Unable to read the log file. Check its permissions and try again.'));
        }

        $entries = new SplQueue();
        $entry = '';
        $lineStart = LogParser::lineStartPattern($logFile);
        $bytesRead = 0;
        $compressed = LogFiles::isCompressed($logFile);

        while ($bytesRead < $maxBytes) {
            // fgets allocates its requested length even for a short line. Assemble
            // physical lines from small chunks while retaining the hard byte cap.
            $line = '';
            $remaining = $maxBytes - $bytesRead;

            do {
                $chunk = $readLine(min(8193, $remaining + 1));

                if ($chunk === false) {
                    break;
                }

                $line .= $chunk;
                $remaining -= strlen($chunk);
            } while ($remaining > 0 && !str_ends_with($chunk, "\n"));

            if ($line === '') {
                break;
            }

            $bytesRead += strlen($line);

            if (preg_match($lineStart, $line) && $entry !== '') {
                $entries->enqueue(LogParser::parseEntry($entry, $logFile));
                $entry = '';

                if ($entries->count() >= self::MAX_PARSED_ENTRIES) {
                    if ($compressed) {
                        break;
                    }

                    // Plain logs retain the newest entries in the byte window.
                    if ($entries->count() > self::MAX_PARSED_ENTRIES) {
                        $entries->dequeue();
                    }
                }
            }

            $entry .= $line;
        }

        $close();

        if ($entry !== '') {
            $entries->enqueue(LogParser::parseEntry($entry, $logFile));

            if ($entries->count() > self::MAX_PARSED_ENTRIES) {
                $entries->dequeue();
            }
        }

        $logs = [];

        // Transfer parsed entries without retaining a second raw copy of the window.
        while (!$entries->isEmpty()) {
            $logs[] = $entries->dequeue();
        }

        return $logs ?: false;
    }

    protected function parseLogEntries(array $logs, string $logFile): array
    {
        foreach ($logs as $key => $log) {
            $logs[$key] = LogParser::parseEntry($log, $logFile);
        }

        return $logs;
    }

    protected function openLogFile(string $logFile, int $maxBytes = 0): array
    {
        $compressed = LogFiles::isCompressed($logFile);
        $handle = LogFiles::openForReading($logFile, $this->_requireCatalogRead);

        if ($handle === false) {
            return [null, static fn() => null];
        }

        if ($compressed) {
            // Gzip has no cheap tail seek — stream from the start and let readLogFile
            // stop at the byte budget (prefer truncated head over OOM on huge archives).
            return [
                $this->_gzipLineReader($handle),
                static fn() => fclose($handle),
            ];
        }

        $size = fstat($handle)['size'] ?? 0;

        // Uncompressed oversized files: parse a tail window so newest entries win.
        if ($maxBytes > 0 && $size > $maxBytes) {
            fseek($handle, $size - $maxBytes - 1);

            // Only discard a partial line; the window may start on a complete entry.
            if (fread($handle, 1) !== "\n") {
                fgets($handle);
            }
        }

        return [
            static fn(int $length) => fgets($handle, $length),
            static fn() => fclose($handle),
        ];
    }


    // Private Methods
    // =========================================================================

    /**
     * An fgets() for gzip that reads every member, as `zcat` does. Appending to an archive or joining several
     * adds members, and PHP's `zlib.inflate` stream filter stops after the first. This decodes through the
     * already verified descriptor, because reopening with gzopen() would create another path-resolution race
     * after authorization.
     *
     * @param resource $handle
     */
    private function _gzipLineReader($handle): Closure
    {
        $inflate = null;
        $member = 0;
        $input = '';
        $buffer = '';
        $offset = 0;
        $ended = false;

        $decodeMore = static function() use ($handle, &$inflate, &$member, &$input, &$buffer, &$offset, &$ended): bool {
            while (!$ended) {
                if (strlen($input) < 2 && !feof($handle)) {
                    $input .= (string)fread($handle, 8192);
                }

                if ($input === '') {
                    // Local files only return nothing at the end.
                    break;
                }

                if ($inflate === null) {
                    // Archives can end with padding, which isn't another member.
                    if ($member > 0 && !str_starts_with($input, "\x1f\x8b")) {
                        break;
                    }

                    $inflate = inflate_init(ZLIB_ENCODING_GZIP);
                    $member++;
                }

                $consumed = inflate_get_read_len($inflate);
                // Bad data raises a warning, which Craft throws in dev mode. Once a member has been read, keep its entries.
                $output = $member > 1 ? @inflate_add($inflate, $input) : inflate_add($inflate, $input);

                if ($output === false) {
                    break;
                }

                if (inflate_get_status($inflate) === ZLIB_STREAM_END) {
                    $input = substr($input, inflate_get_read_len($inflate) - $consumed);
                    $inflate = null;
                } else {
                    $input = '';
                }

                if ($output !== '') {
                    $buffer = substr($buffer, $offset) . $output;
                    $offset = 0;

                    return true;
                }
            }

            $ended = true;

            return false;
        };

        return static function(int $length) use ($decodeMore, &$buffer, &$offset): string|false {
            while (true) {
                $wanted = min($length - 1, strlen($buffer) - $offset);
                $lineLength = strcspn($buffer, "\n", $offset, $wanted);

                if ($lineLength < $wanted) {
                    $lineLength++;
                } elseif ($wanted < $length - 1 && $decodeMore()) {
                    continue;
                }

                if ($lineLength === 0) {
                    return false;
                }

                $offset += $lineLength;

                return substr($buffer, $offset - $lineLength, $lineLength);
            }
        };
    }

    /**
     * Identity for stable-file cache keys, including replacement and metadata changes.
     * Samples head/tail rather than hashing the whole file.
     */
    private function _fileGenerationToken(string $logFile, bool $requireCatalog): string
    {
        $fh = LogFiles::openForReading($logFile, $requireCatalog);

        if ($fh === false) {
            return 'unreadable';
        }

        $stat = fstat($fh) ?: [];
        $size = $stat['size'] ?? 0;
        $mtime = $stat['mtime'] ?? 0;
        $ctime = $stat['ctime'] ?? 0;
        $inode = $stat['ino'] ?? 0;
        $sample = '';

        if ($size > 0) {
            $sample .= (string)fread($fh, 256);

            if ($size > 512) {
                fseek($fh, $size - 256);
                $sample .= (string)fread($fh, 256);
            }
        }

        fclose($fh);

        return $mtime . ':' . $ctime . ':' . $inode . ':' . $size . ':' . md5($sample);
    }


    // Properties
    // =========================================================================

    private bool $_requireCatalogRead = false;
}
