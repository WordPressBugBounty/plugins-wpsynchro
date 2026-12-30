<?php

namespace WPSynchro\Database;

use RuntimeException;
use WPSynchro\Database\Exception\SerializedStringException;

class LocalSearchReplace
{
    public const STATE_OPTION = 'wpsynchro_local_search_replace';
    public const PREVIEW_LIMIT = 100;
    private const BATCH_SIZE = 25;
    private const CONTEXT_LENGTH = 50;

    private DatabaseHelperFunctions $database;
    private SerializedStringHandler $replacer;

    public function __construct()
    {
        $this->database = new DatabaseHelperFunctions();
        $this->replacer = new SerializedStringHandler();
    }

    public function getTables(): array
    {
        global $wpdb;
        $tables = $wpdb->get_results("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'", ARRAY_N);
        $this->checkQuery(__('Could not list database tables.', 'wpsynchro'));
        $names = array_filter(array_column($tables, 0), static function ($table) {
            return strpos($table, DatabaseSync::TMP_TABLE_PREFIX) !== 0;
        });
        sort($names, SORT_STRING);
        return $names;
    }

    public function advance(array &$run): void
    {
        $table = $run['tables'][$run['table_index']];
        if ($run['schema'] === null) {
            $run['schema'] = $this->getSchema($table);
        }

        $schema = $run['schema'];
        $key = $schema['key'];
        if (!$run['dry_run'] && $key === null && $schema['columns']) {
            $run['skipped_tables'][] = $table;
        } elseif ($schema['columns'] && $this->processBatch($table, $run)) {
            return;
        }

        $run['table_index']++;
        $run['schema'] = null;
        $run['offset'] = 0;
        $run['cursor'] = [];
        if ($run['table_index'] === count($run['tables'])) {
            $run['state'] = 'complete';
        }
    }

    private function getSchema(string $table): array
    {
        global $wpdb;
        $identifier = $this->database->quoteIdentifier($table);
        $columns = $wpdb->get_results("SHOW FULL COLUMNS FROM $identifier");
        $this->checkQuery(__('Could not read the table columns.', 'wpsynchro'));
        $indexes = $wpdb->get_results("SHOW KEYS FROM $identifier");
        $this->checkQuery(__('Could not read the table indexes.', 'wpsynchro'));
        $key = DatabaseHelperFunctions::findCursorKey($indexes, $columns);
        $key_names = $key ? array_column($key->columns, 'name') : [];
        $primary = [];
        foreach ($indexes as $index) {
            if ($index->Key_name === 'PRIMARY') {
                $primary[$index->Seq_in_index] = $index->Column_name;
            }
        }
        ksort($primary);
        $binary_primary = [];
        $editable = [];
        foreach ($columns as $column) {
            $type = strtolower(preg_split('/[\s(]+/', $column->Type)[0]);
            if (in_array($column->Field, $primary, true)) {
                if (in_array($type, ['binary', 'varbinary'], true)) {
                    $binary_primary[] = $column->Field;
                }
                continue;
            }
            if (
                in_array($type, ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext', 'json'], true)
                && !preg_match('/\b(?:VIRTUAL|STORED|PERSISTENT)\s+GENERATED\b/i', $column->Extra)
                && $column->Field !== 'guid'
                && !in_array($column->Field, $key_names, true)
            ) {
                $editable[] = $column->Field;
            }
        }

        $fields = array_values(array_unique(array_merge($key_names, $primary, $editable)));
        $has_option_name = in_array('option_name', array_column($columns, 'Field'), true);
        if ($has_option_name && !in_array('option_name', $fields, true)) {
            $fields[] = 'option_name';
        }
        return ['key' => $key, 'primary' => $primary, 'binary_primary' => $binary_primary, 'fields' => $fields, 'columns' => $editable];
    }

    /**
     * Return true if this table still has work left.
     */
    private function processBatch(string $table, array &$run): bool
    {
        $schema = $run['schema'];
        $key = $schema['key'];
        $key_columns = $key->columns ?? [];
        $deadline = microtime(true) + 2;
        $batch = $this->database->getDataFromDB(
            $table,
            $schema['fields'],
            $key->name ?? '',
            $key_columns,
            $run['cursor'],
            $run['offset'],
            1024 * 1024,
            self::BATCH_SIZE,
            0,
            true
        );
        if ($batch->errors) {
            throw new RuntimeException(__('Could not read rows from the table.', 'wpsynchro'));
        }

        $rules = array_map(static function (array $rule) {
            return (object) $rule;
        }, $run['rules']);
        foreach ($batch->data as $index => $row) {
            $cursor = $this->database->getCursorFromRow($key_columns, $row);
            if (($row->option_name ?? null) !== self::STATE_OPTION) {
                $this->processRow($table, $row, $cursor, $rules, $run);
            }
            $run['cursor'] = $cursor;
            $run['offset']++;
            $run['rows_scanned']++;
            if (microtime(true) >= $deadline && $index + 1 < count($batch->data)) {
                return true;
            }
        }

        return $batch->has_more_rows_in_table;
    }

    private function processRow(string $table, object $row, array $cursor, array $rules, array &$run): void
    {
        $changed = [];
        $previews = [];
        $remaining = self::PREVIEW_LIMIT - count($run['previews']);
        foreach ($run['schema']['columns'] as $column) {
            if ($row->$column === null) {
                continue;
            }
            $before = $after = (string) $row->$column;
            $matches = [];
            $observe = $remaining > 0 ? function (string $data, int $offset, string $match, string $replacement) use (&$matches, $remaining): bool {
                if (count($matches) >= $remaining) {
                    return false;
                }
                $matches[] = $this->previewMatch($data, $offset, $match, $replacement);
                return count($matches) < $remaining;
            } : null;
            try {
                $this->replacer->searchReplaceValue($after, $rules, $observe);
            } catch (SerializedStringException $exception) {
                $run['skipped_values']++;
                continue;
            }
            if ($before !== $after) {
                $changed[$column] = $after;
                $previews[$column] = $matches;
                $remaining -= count($matches);
            }
        }
        if (!$changed) {
            return;
        }

        $expected = $changed;
        if (!$run['dry_run']) {
            $changed = $this->updateRow($table, $row, $run['schema']['key']->columns, $cursor, $changed);
            if ($changed === null) {
                $run['conflicts']++;
                return;
            }
        }

        $primary_key = [];
        foreach ($run['schema']['primary'] ?? [] as $column) {
            $value = (string) $row->$column;
            if (in_array($column, $run['schema']['binary_primary'], true) || preg_match('//u', $value) !== 1) {
                $value = '0x' . bin2hex($value);
            }
            $primary_key[] = ['name' => $column, 'value' => $value];
        }
        foreach ($changed as $column => $after) {
            $before = (string) $row->$column;
            if ($before === $after) {
                continue;
            }
            $run['changed_values']++;
            // Only show rule matches as applied if they produced the value that was actually stored.
            if ($after === $expected[$column]) {
                foreach ($previews[$column] as $match) {
                    $run['previews'][] = ['table' => $table, 'column' => $column, 'primary_key' => $primary_key] + $match;
                }
            }
        }
    }

    private function updateRow(string $table, object $row, array $key, array $cursor, array $changed): ?array
    {
        global $wpdb;
        $table_sql = $this->database->quoteIdentifier($table);
        $key_sql = $this->database->getCursorCondition($key, $cursor, true);
        if ($key_sql === null || $key_sql === '') {
            throw new RuntimeException(__('Could not safely identify the row to update.', 'wpsynchro'));
        }

        $assignments = $originals = $fields = [];
        $charset = preg_replace('/[^a-z0-9_]/i', '', $wpdb->charset ?: 'utf8mb4');
        foreach ($changed as $column => $value) {
            $field = $this->database->quoteIdentifier($column);
            $fields[] = $field;
            $assignments[] = "$field = CONVERT(X'" . bin2hex($value) . "' USING $charset)";
            // A collation comparison can hide case-only changes made since the read.
            $originals[] = "CAST(CONVERT($field USING $charset) AS BINARY) = X'" . bin2hex($row->$column) . "'";
        }

        $updated = $wpdb->query("UPDATE $table_sql SET " . implode(', ', $assignments)
            . " WHERE $key_sql AND " . implode(' AND ', $originals) . ' LIMIT 1');
        if ($updated === false) {
            throw new RuntimeException(__('Could not update a row. Check column constraints and database permissions.', 'wpsynchro'));
        }
        if (!$updated) {
            return null;
        }

        // MySQL can normalize JSON and triggers can change the stored value.
        $stored = $wpdb->get_row('SELECT ' . implode(', ', $fields) . " FROM $table_sql WHERE $key_sql", ARRAY_A);
        if ($stored === null) {
            throw new RuntimeException(__('A row was written, but the new values could not be verified.', 'wpsynchro'));
        }
        return $stored;
    }

    private function previewMatch(string $data, int $offset, string $match, string $replacement): array
    {
        // Read at most 51 UTF-8 characters' worth of bytes on each side before clipping.
        $bytes = 4 * (self::CONTEXT_LENGTH + 1);
        $prefix = substr($data, max(0, $offset - $bytes), min($offset, $bytes));
        $suffix = substr($data, $offset + strlen($match), $bytes);
        return [
            'prefix' => $this->clip($prefix, self::CONTEXT_LENGTH, true),
            'before' => $this->clip($match, 360),
            'after' => $this->clip($replacement, 360),
            'suffix' => $this->clip($suffix, self::CONTEXT_LENGTH),
        ];
    }

    private function clip(string $text, int $length, bool $keep_end = false): string
    {
        // Stored values can contain invalid UTF-8, e.g. in serialized strings.
        $text = json_decode(json_encode($text, JSON_INVALID_UTF8_SUBSTITUTE));
        if (strlen($text) <= $length) {
            return $text;
        }
        $characters = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        if (count($characters) <= $length) {
            return $text;
        }
        return $keep_end ? '…' . implode('', array_slice($characters, -$length)) : implode('', array_slice($characters, 0, $length)) . '…';
    }

    private function checkQuery(string $message): void
    {
        global $wpdb;
        if ($wpdb->last_error !== '') {
            throw new RuntimeException($message);
        }
    }
}
