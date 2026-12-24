<?php
namespace verbb\timber\helpers;

use yii\helpers\ArrayHelper;

use DateTimeImmutable;
use Exception;

use yii2mod\query\QueryProcessor;

class LogQueryProcessor extends QueryProcessor
{
    // Constants
    // =========================================================================

    private const MESSAGE_SORT_BYTES = 250;


    // Public Methods
    // =========================================================================

    public function process($query): array
    {
        // The parent keeps what it's given, and the query keeps this processor. Pass only the parts it reads, because
        // that loop would hold the whole log in memory until PHP next looks for unused objects.
        return parent::process((object)[
            'from' => $query->from,
            'where' => $query->where,
            'orderBy' => $query->orderBy,
            'limit' => $query->limit,
            'offset' => $query->offset,
            'primaryKeyName' => $query->primaryKeyName,
        ]);
    }


    // Protected Methods
    // =========================================================================

    protected function applyOrderBy(array $data, $orderBy): array
    {
        if (empty($orderBy) || (!array_key_exists('datetime', $orderBy) && !array_key_exists('message', $orderBy))) {
            return parent::applyOrderBy($data, $orderBy);
        }

        $columns = array_keys($orderBy);
        $directions = array_values($orderBy);

        // Entries that tie keep their given order. Logs are written oldest first, so reverse them for newest first.
        if (($orderBy['datetime'] ?? null) === SORT_DESC) {
            $data = array_reverse($data);
        }

        if (array_key_exists('datetime', $orderBy)) {
            $columns[array_search('datetime', $columns, true)] = static function(array $log): float {
                if (empty($log['datetime'])) {
                    return -INF;
                }

                try {
                    // Preserve the displayed timestamp while comparing offsets and fractions.
                    return (float)(new DateTimeImmutable($log['datetime']))->format('U.u');
                } catch (Exception) {
                    return -INF;
                }
            };
        }

        if (array_key_exists('message', $orderBy)) {
            // Compare the visible text without changing escaped response content. Decoding whole messages would hold
            // a second copy of the log in memory, so decode the start and settle ties with the text already held.
            $index = array_search('message', $columns, true);
            $start = static fn(array $log): string => htmlspecialchars_decode(mb_strcut($log['message'] ?? '', 0, self::MESSAGE_SORT_BYTES), ENT_QUOTES);
            array_splice($columns, $index, 1, [$start, 'message']);
            array_splice($directions, $index, 0, [$directions[$index]]);
        }

        ArrayHelper::multisort($data, $columns, $directions);

        return $data;
    }
}
