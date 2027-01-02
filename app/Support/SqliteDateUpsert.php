<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/**
 * SQLite often stores date columns as "Y-m-d H:i:s". Eloquent updateOrCreate
 * with a plain "Y-m-d" key then misses the row and hits the unique index.
 */
class SqliteDateUpsert
{
    /**
     * @param  class-string<Model>  $model
     * @param  array<string, mixed>  $keys  must include the date column
     * @param  array<string, mixed>  $values
     */
    public static function updateOrCreate(string $model, array $keys, array $values, string $dateColumn): Model
    {
        $dateValue = $keys[$dateColumn] ?? null;
        unset($keys[$dateColumn]);

        $date = Carbon::parse((string) $dateValue)->toDateString();

        $query = $model::query();
        foreach ($keys as $column => $value) {
            $query->where($column, $value);
        }
        $query->whereDate($dateColumn, $date);

        $existing = $query->first();

        if ($existing) {
            $existing->update($values);

            return $existing->fresh();
        }

        return $model::query()->create(array_merge($keys, [$dateColumn => $date], $values));
    }

    /**
     * Bulk date-safe upsert for a single scope (e.g. one company's 500 daily price bars).
     * Replaces N individual SELECT+UPDATE transactions with 1 SELECT + 1 chunked UPSERT
     * inside a single transaction, while preserving existing SQLite "Y-m-d H:i:s" date keys.
     *
     * @param  class-string<Model>  $model
     * @param  array<string, mixed>  $scopeKeys  Shared key columns (e.g. ['company_id' => 1])
     * @param  array<int, array<string, mixed>>  $rows  Each row must contain $dateColumn
     * @param  array<int, string>  $updateColumns  Columns to overwrite on conflict
     */
    public static function bulkUpsertByDate(
        string $model,
        array $scopeKeys,
        array $rows,
        string $dateColumn,
        array $updateColumns,
    ): int {
        if (empty($rows)) {
            return 0;
        }

        /** @var Model $instance */
        $instance = new $model;
        $connection = $instance->getConnection();
        $table = $instance->getTable();
        $now = now()->toDateTimeString();

        return (int) $connection->transaction(function () use ($connection, $table, $scopeKeys, $rows, $dateColumn, $updateColumns, $now) {
            // Read existing raw date strings once so we match exact stored format ("Y-m-d" vs "Y-m-d 00:00:00")
            $existingDates = $connection->table($table)
                ->where($scopeKeys)
                ->pluck($dateColumn)
                ->all();

            $dateMap = [];
            foreach ($existingDates as $raw) {
                $rawStr = (string) $raw;
                $dateMap[substr($rawStr, 0, 10)] = $rawStr;
            }

            // Deduplicate incoming rows by Y-m-d (last wins)
            $deduped = [];
            foreach ($rows as $row) {
                $ymd = Carbon::parse((string) $row[$dateColumn])->toDateString();
                $storedDate = $dateMap[$ymd] ?? $ymd;
                $deduped[$ymd] = array_merge($scopeKeys, $row, [
                    $dateColumn => $storedDate,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $payload = array_values($deduped);
            $uniqueBy = array_merge(array_keys($scopeKeys), [$dateColumn]);
            $updateCols = array_values(array_unique(array_merge($updateColumns, ['updated_at'])));

            // SQLite has a 999-parameter bind limit on older builds; 100 rows * ~8 cols stays safely below it
            foreach (array_chunk($payload, 100) as $chunk) {
                $connection->table($table)->upsert($chunk, $uniqueBy, $updateCols);
            }

            return count($payload);
        });
    }
}
