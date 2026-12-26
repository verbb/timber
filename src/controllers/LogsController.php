<?php
namespace verbb\timber\controllers;

use verbb\timber\Timber;
use verbb\timber\helpers\LogFiles;
use verbb\timber\helpers\LogRedactor;

use Craft;
use craft\helpers\App;
use craft\helpers\FileHelper;
use craft\helpers\StringHelper;
use craft\log\Dispatcher;
use craft\log\MonologTarget;
use craft\web\Controller;

use yii\base\Exception;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\Response;
use yii\web\ServerErrorHttpException;

use RuntimeException;
use Throwable;
use ZipArchive;

use Psr\Log\LogLevel;

class LogsController extends Controller
{
    // Constants
    // =========================================================================

    private const MAX_DOWNLOAD_FILES = 250;
    private const MAX_DOWNLOAD_BYTES = 1_073_741_824;
    private const ABANDONED_DOWNLOAD_AGE = 86_400;


    // Public Methods
    // =========================================================================

    public function actionIndex(): ?Response
    {
        $this->requireCpRequest();
        $this->requirePostRequest();
        $this->requirePermission('utility:timber-logs');

        $logFile = $this->request->getRequiredParam('file');
        $orderBy = $this->request->getParam('orderBy');
        $limit = $this->request->getParam('limit');
        $page = $this->request->getParam('page', 0);
        $search = $this->request->getParam('search');
        $levels = $this->request->getParam('levels');
        $categories = $this->request->getParam('categories');

        LogFiles::requireView($logFile);

        if (!LogFiles::isAccessibleLogPath($logFile)) {
            return $this->asFailure(Craft::t('timber', 'Invalid file.'));
        }

        $logFile = LogFiles::resolveCatalogPath($logFile);

        if ($logFile === null) {
            return $this->asFailure(Craft::t('timber', 'Invalid file.'));
        }

        /* @var \verbb\timber\models\Settings $settings */
        $settings = Timber::$plugin->getSettings();

        if ($settings->enableRealTimeUpdates) {
            $this->_skipInfoLogging();
        }

        $maxPage = $settings->getMaxPageSize();
        $limit = (int)($limit ?? $settings->getPageSize());
        $limit = max(1, min($limit, $maxPage));
        $page = max(0, (int)$page);

        $supportsLevel = false;
        $supportsCategory = false;

        try {
            $logQuery = Timber::$plugin->getService()->getLogs($logFile, true);
        } catch (RuntimeException $e) {
            throw new ServerErrorHttpException($e->getMessage(), 0, $e);
        }

        $redactor = LogRedactor::isRequiredFor(static::currentUser()) ? new LogRedactor() : null;

        // Checking every entry is slow for a large log, so it's left until an entry matches or is shown. The order of
        // the entries, or a search for bullets, would otherwise be based on the hidden values.
        $redactFirst = $redactor && (preg_match('/message|context/i', (string)json_encode($orderBy)) || (is_string($search) && str_contains($search, '•')));

        if ($redactFirst) {
            $logQuery->from(array_map($redactor->redactEntry(...), $logQuery->from));
        }

        $logQuery->orderBy($orderBy);

        // Parse/filter/sort once from the cached bounded window. The previous query
        // pipeline rescanned the entire in-memory log set for facets, count and page.
        $matchingLogs = $logQuery->all();

        // Generate file info for levels, categories and more.
        $logInfo = [
            'levels' => [],
            'categories' => [],
        ];
        // Every value in the file, whatever the search, so the viewer knows what “all” covers.
        $filterOptions = [
            'levels' => [],
            'categories' => [],
        ];
        $filteredLogs = [];
        $levels = is_array($levels) ? $levels : null;
        $categories = is_array($categories) ? $categories : null;

        foreach ($matchingLogs as $log) {
            foreach (['levels' => 'level', 'categories' => 'category'] as $type => $key) {
                if (($log[$key] ?? '') !== '') {
                    $filterOptions[$type][$log[$key]] = true;
                }
            }

            if (is_string($search) && $search !== '') {
                if (!$this->_matchesSearch($log, $search)) {
                    continue;
                }

                // Finding an entry by a hidden value would confirm what it is.
                if ($redactor && !$redactFirst && !$this->_matchesSearch($redactor->redactEntry($log), $search)) {
                    continue;
                }
            }

            $level = $log['level'] ?? null;
            $hasLevel = $level !== null && $level !== '';
            $supportsLevel = $supportsLevel || $hasLevel;

            if ($hasLevel) {
                if (!isset($logInfo['levels'][$level])) {
                    $logInfo['levels'][$level] = 0;
                }

                $logInfo['levels'][$level] += 1;
            }

            $category = $log['category'] ?? null;
            $hasCategory = $category !== null && $category !== '';
            $supportsCategory = $supportsCategory || $hasCategory;

            if ($hasCategory) {
                if (!isset($logInfo['categories'][$category])) {
                    $logInfo['categories'][$category] = 0;
                }

                $logInfo['categories'][$category] += 1;
            }

            if ($levels !== null && !in_array($level, $levels, true)) {
                continue;
            }

            if ($categories !== null && !in_array($category, $categories, true)) {
                continue;
            }

            $filteredLogs[] = $log;
        }

        ksort($logInfo['levels']);
        ksort($logInfo['categories']);

        $totalCount = count($filteredLogs);
        $offset = $page * $limit;
        $logs = array_slice($filteredLogs, $offset, $limit);

        if ($redactor && !$redactFirst) {
            $logs = array_map($redactor->redactEntry(...), $logs);
        }

        return $this->asJson([
            'logs' => $logs,
            'info' => $logInfo,
            'filterOptions' => array_map(static fn(array $values): array => array_map('strval', array_keys($values)), $filterOptions),
            'supportsLevel' => $supportsLevel,
            'supportsCategory' => $supportsCategory,
            'pagination' => [
                'page' => $page,
                'count' => count($logs),
                'totalCount' => $totalCount,
                'min' => $logs === [] ? 0 : $offset + 1,
                'max' => min($totalCount, $offset + $limit),
            ],
        ]);
    }

    public function actionDownload(): Response
    {
        $this->requireCpRequest();
        $this->requirePostRequest();
        $this->requirePermission('utility:timber-logs');

        $logFile = $this->request->getRequiredParam('file');
        $currentUser = static::currentUser();

        if (!$currentUser || !$currentUser->can('timber-download')) {
            throw new ForbiddenHttpException(Craft::t('timber', 'User not authorized to download log.'));
        }

        LogFiles::requireView($logFile, $currentUser);

        if (!LogFiles::isAccessibleLogPath($logFile)) {
            throw new BadRequestHttpException(Craft::t('timber', 'The log file you’re trying to download does not exist.'));
        }

        $logFile = LogFiles::resolveCatalogPath($logFile);

        if ($logFile !== null && LogRedactor::isRequiredFor($currentUser)) {
            return $this->_sendRedactedLog($logFile);
        }

        if ($logFile === null || ($file = LogFiles::openForReading($logFile)) === false) {
            throw new ServerErrorHttpException(Craft::t('timber', 'Unable to read the log file. Check its permissions and try again.'));
        }

        $fileSize = fstat($file)['size'] ?? 0;

        return $this->response->sendStreamAsFile($file, basename($logFile), [
            'fileSize' => $fileSize,
            'mimeType' => 'text/plain',
        ]);
    }

    public function actionDownloadAll(): Response
    {
        $this->requireCpRequest();
        $this->requirePostRequest();
        $this->requirePermission('utility:timber-logs');

        $currentUser = static::currentUser();

        if (!$currentUser || !$currentUser->can('timber-download')) {
            throw new ForbiddenHttpException(Craft::t('timber', 'User not authorized to download log.'));
        }

        $files = LogFiles::visible($currentUser);

        if ($files === []) {
            throw new BadRequestHttpException(Craft::t('timber', 'No log files are available to download.'));
        }

        $totalBytes = array_sum(array_column($files, 'size'));

        if (count($files) > self::MAX_DOWNLOAD_FILES || $totalBytes > self::MAX_DOWNLOAD_BYTES) {
            throw new BadRequestHttpException(Craft::t('timber', 'The selected logs are too large to download together. Download individual files instead.'));
        }

        // Compressing a large set can take longer than PHP allows, and a timeout would leave its copies behind.
        App::maxPowerCaptain();

        $tempPath = Craft::$app->getPath()->getTempPath();
        $this->_removeAbandonedDownloads($tempPath);

        $zipPath = $tempPath . '/timber-logs-' . StringHelper::UUID() . '.zip';
        $zip = new ZipArchive();
        $zipOpened = false;
        $stagedPaths = [];
        $redact = LogRedactor::isRequiredFor($currentUser);

        try {
            if ($zip->open($zipPath, ZipArchive::CREATE) !== true) {
                throw new Exception('Cannot create zip at ' . $zipPath);
            }

            $zipOpened = true;

            $archiveNames = [];
            $copiedBytes = 0;

            foreach ($files as $file) {
                $path = LogFiles::resolveCatalogPath($file['path']);
                $source = $path === null ? false : LogFiles::openForReading($path);

                if ($source === false) {
                    throw new ServerErrorHttpException(Craft::t('timber', 'Unable to read “{file}”. Check its permissions and try again.', ['file' => basename($file['path'])]));
                }

                $stagedPath = tempnam($tempPath, 'timber-log-');

                if ($stagedPath === false) {
                    fclose($source);

                    throw new Exception('Cannot stage log for archive: ' . basename($file['path']));
                }

                $stagedPaths[] = $stagedPath;

                $remainingBytes = self::MAX_DOWNLOAD_BYTES - $copiedBytes;

                if ($redact) {
                    fclose($source);
                    $copied = Timber::$plugin->getService()->copyRedactedLog($path, $stagedPath, $remainingBytes) ?? $remainingBytes + 1;
                } else {
                    if (($staged = @fopen($stagedPath, 'wb')) === false) {
                        fclose($source);

                        throw new Exception('Cannot stage log for archive: ' . basename($file['path']));
                    }

                    $copied = stream_copy_to_stream($source, $staged, $remainingBytes + 1);
                    fclose($source);
                    fclose($staged);
                }

                if ($copied === false || ($copiedBytes += $copied) > self::MAX_DOWNLOAD_BYTES) {
                    throw new Exception('Log archive exceeded its size limit while being created.');
                }

                $basename = basename($path);
                $name = $basename;
                $suffix = 2;

                // Recursive and event-added logs can share a basename. ZIP entries must
                // remain unique, including on case-insensitive extraction filesystems.
                while (isset($archiveNames[strtolower($name)])) {
                    $name = $suffix++ . '-' . $basename;
                }

                $archiveNames[strtolower($name)] = true;

                // Libzip defers reads until close(), so archive the private snapshot
                // rather than reopening the authorized path later.
                if (!$zip->addFile($stagedPath, $name)) {
                    throw new Exception('Cannot add log to zip: ' . $basename);
                }
            }

            if (!$zip->close()) {
                throw new Exception('Cannot finish zip at ' . $zipPath);
            }

            $zipOpened = false;
        } catch (Throwable $e) {
            if ($zipOpened) {
                $zip->close();
            }

            FileHelper::unlink($zipPath);

            throw $e;
        } finally {
            foreach ($stagedPaths as $stagedPath) {
                FileHelper::unlink($stagedPath);
            }
        }

        $response = $this->response->sendFile($zipPath, 'logs.zip');
        $response->on(Response::EVENT_AFTER_SEND, static function() use ($zipPath): void {
            FileHelper::unlink($zipPath);
        });

        return $response;
    }

    public function actionDelete(): Response
    {
        $this->requireCpRequest();
        $this->requirePostRequest();
        $this->requirePermission('utility:timber-logs');

        $logFile = $this->request->getRequiredParam('file');
        $currentUser = static::currentUser();

        if (!$currentUser || !$currentUser->can('timber-delete')) {
            throw new ForbiddenHttpException(Craft::t('timber', 'User not authorized to delete log.'));
        }

        LogFiles::requireView($logFile, $currentUser);

        if (!LogFiles::isAccessibleLogPath($logFile)) {
            throw new BadRequestHttpException(Craft::t('timber', 'The log file you’re trying to delete does not exist.'));
        }

        $logFile = LogFiles::resolveCatalogPath($logFile);

        if ($logFile === null) {
            throw new BadRequestHttpException(Craft::t('timber', 'The log file you’re trying to delete does not exist.'));
        }

        if (!LogFiles::delete($logFile)) {
            $this->response->setStatusCode(500);

            return $this->asJson([
                'success' => false,
                'message' => Craft::t('timber', 'Unable to delete the log file. Check its directory permissions and try again.'),
            ]);
        }

        return $this->asJson(['success' => true]);
    }

    public function actionDeleteAll(): Response
    {
        $this->requireCpRequest();
        $this->requirePostRequest();
        $this->requirePermission('utility:timber-logs');

        $currentUser = static::currentUser();

        if (!$currentUser || !$currentUser->can('timber-delete')) {
            throw new ForbiddenHttpException(Craft::t('timber', 'User not authorized to delete log.'));
        }

        $deleted = [];
        $failed = false;

        foreach (LogFiles::visible($currentUser) as $file) {
            if (!$file['deletable']) {
                continue;
            }

            $path = LogFiles::resolveCatalogPath($file['path']);

            if ($path === null || !LogFiles::delete($path)) {
                $failed = true;
            } else {
                $deleted[] = $path;
            }
        }

        if ($failed) {
            $this->response->setStatusCode(500);

            return $this->asJson([
                'success' => false,
                'deleted' => $deleted,
                'message' => Craft::t('timber', 'Some log files could not be deleted. Check their directory permissions and try again.'),
            ]);
        }

        return $this->asJson(['success' => true, 'deleted' => $deleted]);
    }


    // Private Methods
    // =========================================================================

    private function _matchesSearch(array $log, string $search): bool
    {
        // The parser stores escaped HTML; users search the text they actually see.
        return mb_stripos(htmlspecialchars_decode($log['message'], ENT_QUOTES), $search) !== false;
    }

    private function _sendRedactedLog(string $logFile): Response
    {
        App::maxPowerCaptain();

        $tempPath = Craft::$app->getPath()->getTempPath();
        $this->_removeAbandonedDownloads($tempPath);
        $copyPath = $tempPath . '/timber-log-' . StringHelper::UUID();

        try {
            $copied = Timber::$plugin->getService()->copyRedactedLog($logFile, $copyPath, self::MAX_DOWNLOAD_BYTES);
        } catch (Throwable $e) {
            FileHelper::unlink($copyPath);

            throw new ServerErrorHttpException(Craft::t('timber', 'Unable to read the log file. Check its permissions and try again.'), 0, $e);
        }

        if ($copied === null) {
            FileHelper::unlink($copyPath);

            throw new BadRequestHttpException(Craft::t('timber', 'This log is too large to download with its sensitive values hidden. Ask an admin to download it.'));
        }

        $file = @fopen($copyPath, 'rb');

        if ($file === false) {
            throw new ServerErrorHttpException(Craft::t('timber', 'Unable to read the log file. Check its permissions and try again.'));
        }

        $response = $this->response->sendStreamAsFile($file, basename($logFile), [
            'fileSize' => fstat($file)['size'] ?? 0,
            'mimeType' => 'text/plain',
        ]);
        $response->on(Response::EVENT_AFTER_SEND, static function() use ($copyPath): void {
            FileHelper::unlink($copyPath);
        });

        return $response;
    }

    /**
     * In dev mode, Craft adds Info entries to the web log for every request. With that log open, loading it would
     * change it, and the notice for real-time updates would come straight back. Warnings and errors are still logged.
     */
    private function _skipInfoLogging(): void
    {
        $target = Craft::$app->getLog()->targets[Dispatcher::TARGET_WEB] ?? null;

        if (!$target instanceof MonologTarget) {
            return;
        }

        $target->setLevels(array_keys(array_filter(
            $target->getLevels(),
            static fn(string $level): bool => !in_array($level, [LogLevel::NOTICE, LogLevel::INFO, LogLevel::DEBUG], true),
        )));
    }

    /**
     * A “Download all logs” request that's cut off, such as by a server timeout or a cancelled download, can't remove
     * its own files. Leave recent ones, as another download could still be using them.
     */
    private function _removeAbandonedDownloads(string $tempPath): void
    {
        foreach (@scandir($tempPath) ?: [] as $name) {
            $path = $tempPath . '/' . $name;

            if (preg_match('/^timber-logs?-/', $name) && is_file($path) && !is_link($path)
                && (@filemtime($path) ?: time()) < time() - self::ABANDONED_DOWNLOAD_AGE) {
                FileHelper::unlink($path);
            }
        }
    }
}
