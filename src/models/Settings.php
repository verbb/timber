<?php
namespace verbb\timber\models;

use craft\base\Model;

class Settings extends Model
{
    // Static Methods
    // =========================================================================

    private static function _normalizeStemList(mixed $value): array
    {
        if ($value === null || $value === '' || $value === []) {
            return [];
        }

        if (is_string($value)) {
            $value = preg_split('/[\r\n,]+/', $value) ?: [];
        }

        if (!is_array($value)) {
            return [];
        }

        $stems = [];

        foreach ($value as $row) {
            if (is_string($row)) {
                $stem = trim($row);
            } elseif (is_array($row)) {
                $stem = trim((string)($row['stem'] ?? $row[0] ?? ''));
            } else {
                continue;
            }

            if ($stem === '') {
                continue;
            }

            $stems[] = $stem;
        }

        return array_values(array_unique($stems));
    }

    private static function _stemRows(array $stems): array
    {
        return array_map(static fn(string $stem): array => ['stem' => $stem], $stems);
    }


    // Properties
    // =========================================================================

    public int $paginationLimit = 100;
    /** Absolute ceiling for a single page request (PERF-01). */
    public int $maxPaginationLimit = 500;
    /**
     * Max uncompressed bytes to parse from a log file. Larger files use a tail window
     * so memory tracks this budget, not full disk size (PERF-01).
     */
    public int $maxLogReadBytes = 52428800;
    public int $socketPort = 8085;
    public bool $enableRealTimeUpdates = false;
    public mixed $includedLogFiles = null;
    public mixed $excludedLogFiles = [];


    // Public Methods
    // =========================================================================

    public function includedStems(): array
    {
        return self::_normalizeStemList($this->includedLogFiles);
    }

    public function excludedStems(): array
    {
        return self::_normalizeStemList($this->excludedLogFiles);
    }

    public function getIncludedLogFileRows(): array
    {
        return self::_stemRows($this->includedStems());
    }

    public function getExcludedLogFileRows(): array
    {
        return self::_stemRows($this->excludedStems());
    }

    /** Effective page size, as older versions could save 0. */
    public function getPageSize(): int
    {
        return max(1, min($this->paginationLimit ?: 100, $this->getMaxPageSize()));
    }

    /** Effective page size ceiling for HTTP requests. */
    public function getMaxPageSize(): int
    {
        return max(1, min($this->maxPaginationLimit, 2000));
    }

    /** Bytes budget for a single parse of one log file. */
    public function getMaxLogReadBytes(): int
    {
        return max(1_048_576, $this->maxLogReadBytes);
    }


    // Protected Methods
    // =========================================================================

    protected function defineRules(): array
    {
        $rules = parent::defineRules();

        $rules[] = [['paginationLimit', 'socketPort'], 'required'];
        $rules[] = [['paginationLimit', 'socketPort'], 'integer', 'min' => 1];
        $rules[] = ['socketPort', 'integer', 'max' => 65535];
        $rules[] = [['maxPaginationLimit', 'maxLogReadBytes'], 'integer', 'min' => 0];

        return $rules;
    }

}
