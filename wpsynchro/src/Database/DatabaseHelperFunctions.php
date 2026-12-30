<?php

namespace WPSynchro\Database;

/**
 * Database helper functions
 */
class DatabaseHelperFunctions
{
    /**
     * Run a finalization batch, stopping before replacing a live table if its staging table is missing.
     */
    public function executeFinalizeQueries(array $queries, array &$errors)
    {
        global $wpdb;

        $queries = array_values($queries);
        $result = 0;
        foreach ($queries as $index => $query) {
            $next_query = $queries[$index + 1] ?? '';
            if (
                preg_match('/^DROP TABLE IF EXISTS (`(?:``|[^`])+`)$/D', $query, $drop)
                && preg_match('/^RENAME TABLE `((?:``|[^`])+)` TO (`(?:``|[^`])+`)$/D', $next_query, $rename)
                && $drop[1] === $rename[2]
            ) {
                $staging_table = str_replace('``', '`', $rename[1]);
                $staging_exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($staging_table)));
                if ($staging_exists === null) {
                    $errors[] = sprintf(__('Cannot replace database table %1$s because staging table %2$s is missing. Check whether an earlier attempt already completed the rename.', 'wpsynchro'), $drop[1], $staging_table);
                    return false;
                }
            }

            $result = $wpdb->query($query);
            if ($result === false) {
                if ($wpdb->last_error !== '') {
                    $errors[] = $wpdb->last_error;
                    $wpdb->last_error = '';
                }
                return false;
            }
        }

        return $result;
    }

    /**
     * Parse the server version reported by SELECT VERSION().
     *
     * @return array{engine: string, version: string}|null
     */
    public static function parseServerVersion(?string $server_version): ?array
    {
        $server_version = trim($server_version ?? '');
        $is_mariadb = stripos($server_version, 'mariadb') !== false;
        if ($is_mariadb && strpos($server_version, '5.5.5-') === 0) {
            $server_version = substr($server_version, strlen('5.5.5-'));
        }

        if (!preg_match('/^(\d+\.\d+(?:\.\d+)?)(?=$|[-+~\s])/', $server_version, $matches)) {
            return null;
        }

        return [
            'engine' => $is_mariadb ? 'MariaDB' : 'MySQL',
            'version' => $matches[1],
        ];
    }

    /**
     * Known collation fallbacks, in the order they must be applied.
     */
    public static function getCollationFallbacks(?string $server_version): array
    {
        $database = self::parseServerVersion($server_version);
        $version = $database['version'] ?? null;
        $minimum_version = ($database['engine'] ?? null) === 'MariaDB' ? '11.4.5' : '8';
        $fallbacks = [];

        if ($version === null || version_compare($version, $minimum_version, '<')) {
            $fallbacks['utf8mb4_0900_ai_ci'] = 'utf8mb4_unicode_520_ci';
        }

        // Keep these ranges for callers that supply a version without a vendor suffix.
        if ($version === null) {
            return $fallbacks;
        }
        $mysql_55 = version_compare($version, '5.5', '>=') && version_compare($version, '5.6', '<');
        $mariadb_101 = version_compare($version, '10.1', '>=') && version_compare($version, '10.2', '<');
        if ($database['engine'] === 'MySQL') {
            // Older MySQL versions name the three-byte UTF-8 collations utf8_*.
            $supports_uca520 = version_compare($version, '5.6', '>=');
            $fallbacks['utf8mb3_uca1400_ai_ci'] = $supports_uca520 ? 'utf8_unicode_520_ci' : 'utf8_unicode_ci';
            $fallbacks['utf8mb4_uca1400_ai_ci'] = $supports_uca520 ? 'utf8mb4_unicode_520_ci' : 'utf8mb4_unicode_ci';
        }
        if ($mysql_55 || $mariadb_101) {
            $fallbacks['utf8mb4_unicode_520_ci'] = 'utf8mb4_unicode_ci';
        }

        return $fallbacks;
    }

    public static function adaptCollation(string $collation, array $fallbacks): string
    {
        $normalized = strtolower($collation);
        $adapted = $normalized;
        foreach ($fallbacks as $from => $to) {
            if ($adapted === $from) {
                $adapted = $to;
            }
        }
        return $adapted === $normalized ? $collation : $adapted;
    }

    public function databaseContainsTablesWithDifferentPrefix(): bool
    {
        global $wpdb;
        $current_prefix = $wpdb->prefix;

        $tablelist = $wpdb->get_results("SHOW TABLES");

        $contains_different_prefix = false;
        foreach ($tablelist as $table) {
            $table_name = array_values((array)$table)[0];
            if (substr($table_name, 0, strlen($current_prefix)) != $current_prefix) {
                $contains_different_prefix = true;
            }
        }
        return $contains_different_prefix;
    }


    /**
     *  Handle table prefix name changes, if needed
     */
    public static function handleTablePrefixChange($table_name, $source_prefix, $target_prefix)
    {

        // Check if we need to change prefixes
        if ($source_prefix != $target_prefix) {
            if (substr($table_name, 0, strlen($source_prefix)) == $source_prefix) {
                $table_name = substr($table_name, strlen($source_prefix));
                $table_name = $target_prefix . $table_name;
            }
        }
        return $table_name;
    }

    /**
     *  Check if specific table is being moved, by search for table name ends with X
     */
    public static function isTableBeingTransferred($tablelist, $table_prefix, $table_ends_with)
    {
        foreach ($tablelist as $table) {
            $tablename_with_prefix = str_replace($table_prefix, "", $table->name);
            if ($tablename_with_prefix === $table_ends_with) {
                return true;
            }
        }
        return false;
    }

    /**
     *  Get last db query error
     */
    public function getLastDBQueryErrors()
    {
        global $wpdb;
        $log_errors = [];
        $user_errors = [];

        // Check what error we have
        $base_error = sprintf(
            __('Migration aborted, due to a SQL query failing. See WP Synchro log (found in menu "Logs") for specific information about the query that failed. The specific error from database server was: "%s".', 'wpsynchro'),
            $wpdb->last_error
        );
        if (strpos($wpdb->last_error, 'Specified key was too long') !== false) {
            // Too long key
            $user_errors[] = $base_error . " " . __('That means that the key was longer than supported on the target database. The table need to be fixed or excluded from migration. See documentation for further help.', 'wpsynchro');
        } elseif (strpos($wpdb->last_error, 'Unknown collation') !== false) {
            // Not supported collation/charset
            $user_errors[] = $base_error . " " . __('That means that the charset/collation used is not supported by the target database engine. The table charset/collations needs to be changed into a supported charset/collation for the target database or excluded from migration. See documentation for further help.', 'wpsynchro');
        } elseif (strpos($wpdb->last_query, 'CREATE VIEW') === 0) {
            // Could not create view. Typically, because the required other tables are not there
            $user_errors[] = $base_error . " " . __('The error was caused by trying to create a view in the database. The error is normally thrown from the database server, when the view references tables that do not exist on the target database, so make sure they are there.', 'wpsynchro');
        } else {
            // General error message
            $user_errors[] = $base_error . " " . __('If you need help, contact WP Synchro support.', 'wpsynchro');
        }

        // Logging for log files
        $log_errors[] = "SQL query failed execution: " . $wpdb->last_query;
        $log_errors[] = "WPDB last error: " . $wpdb->last_error;

        return [
            'log_errors' => $log_errors,
            'user_errors' => $user_errors,
        ];
    }

    /**
     *  Find an index that can be used to page through a table, based on the output of SHOW KEYS and SHOW FULL COLUMNS
     *  The primary key is preferred, else the first unique index where all columns are not null
     *  Returns null if the table has no usable index
     */
    public static function findCursorKey(array $keys, array $columns)
    {
        $column_info = [];
        foreach ($columns as $column) {
            // Invisible columns are not returned by SELECT *, so we can not read the value from them
            if (stripos($column->Extra, 'INVISIBLE') !== false) {
                continue;
            }

            // Only types where the value can be compared exactly, in the same way the index is ordered
            $type = strtolower(preg_split('/[\s(]+/', $column->Type)[0]);
            if (in_array($type, ['tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint', 'decimal', 'year'])) {
                $cursor_type = 'number';
            } elseif (in_array($type, ['char', 'varchar', 'date', 'datetime', 'time', 'uuid', 'inet4', 'inet6'])) {
                $cursor_type = 'string';
            } elseif (in_array($type, ['binary', 'varbinary'])) {
                $cursor_type = 'binary';
            } else {
                continue;
            }

            $column_info[$column->Field] = [
                'name' => $column->Field,
                'type' => $cursor_type,
                'collation' => (string) $column->Collation,
            ];
        }

        $indexes = [];
        foreach ($keys as $key) {
            if ($key->Non_unique == 0) {
                $indexes[$key->Key_name][$key->Seq_in_index] = $key;
            }
        }
        if (isset($indexes['PRIMARY'])) {
            $indexes = ['PRIMARY' => $indexes['PRIMARY']] + $indexes;
        }

        foreach ($indexes as $name => $parts) {
            ksort($parts);
            $cursor_columns = [];
            foreach ($parts as $part) {
                if (
                    !isset($column_info[$part->Column_name])
                    || $part->Null === 'YES'
                    || $part->Sub_part !== null
                    || $part->Index_type !== 'BTREE'
                    || ($part->Visible ?? 'YES') === 'NO'
                    || ($part->Ignored ?? 'NO') === 'YES'
                ) {
                    continue 2;
                }
                $cursor_columns[] = $column_info[$part->Column_name];
            }
            return (object) ['name' => (string) $name, 'columns' => $cursor_columns];
        }

        return null;
    }

    /**
     *  Get warning text for tables without a usable key, or null if all tables have one
     */
    public static function getUnstablePagingWarning($tables)
    {
        $table_names = [];
        foreach ($tables as $table) {
            if (empty($table->cursor_columns) && !$table->is_view && $table->rows > 0) {
                $table_names[] = $table->name;
            }
        }

        if (count($table_names) == 0) {
            return null;
        }

        // translators: %s is replaced with a list of database table names
        return sprintf(__('These database tables have no usable primary or unique key, so rows can be missed or copied twice if their data changes while being transferred: %s', 'wpsynchro'), implode(', ', $table_names));
    }

    /**
     *  Get data from local DB, continuing after the cursor (or the number of completed rows, if table has no usable key) with a max response size
     */
    public function getDataFromDB($table, $column_names, $cursor_key_name, $cursor_columns, $cursor, $completed_rows, $max_response_size, $default_rows_per_request, $time_limit_in_seconds, bool $select_only_named_columns = false)
    {
        global $wpdb;
        $data = [];
        $has_more_rows_in_table = true;
        $errors = [];
        $current_response_size = 0;
        $is_using_cursor = !empty($cursor_columns);
        $completed_rows = intval($completed_rows);
        $start_time = microtime(true);
        $projection = $select_only_named_columns ? implode(', ', array_map([$this, 'quoteIdentifier'], $column_names)) : '*';
        $select = "SELECT $projection FROM " . $this->quoteIdentifier($table);

        while ($current_response_size < $max_response_size) {
            $rows_to_fetch = intval($default_rows_per_request);

            if ($is_using_cursor) {
                // FORCE INDEX, as MySQL 8 can pick a full scan + filesort on large tables with big text columns, which takes far too long
                $sql_stmt = $select . " FORCE INDEX (" . $this->quoteIdentifier($cursor_key_name) . ")";
                if (!empty($cursor)) {
                    $condition = $this->getCursorCondition($cursor_columns, $cursor);
                    if ($condition === null) {
                        $errors[] = sprintf(__('Invalid position in database table: %s', 'wpsynchro'), $table);
                        break;
                    }
                    $sql_stmt .= " WHERE " . $condition;
                }
                $order_by = [];
                foreach ($cursor_columns as $column) {
                    $order_by[] = $this->quoteIdentifier($column['name']) . " ASC";
                }
                $sql_stmt .= " ORDER BY " . implode(', ', $order_by) . " LIMIT $rows_to_fetch";
            } else {
                $sql_stmt = $select . " LIMIT $completed_rows, $rows_to_fetch";
            }

            $sql_result = $wpdb->get_results($sql_stmt);

            if (!empty($wpdb->last_error)) {
                $errors[] = $wpdb->last_error;
                $wpdb->last_error = '';
            }
            // Drop wpdb's own copy of the result set, as flush() also resets last_error, it must be after the error check
            $wpdb->flush();

            if (empty($sql_result)) {
                $has_more_rows_in_table = false;
                break;
            }

            foreach ($sql_result as $data_row) {
                // Estimate row size in PHP
                $row_size = 0;
                foreach ($column_names as $col) {
                    if (isset($data_row->$col) && $data_row->$col !== null) {
                        $row_size += strlen((string)$data_row->$col);
                    }
                }

                // Always include the first row, even if it exceeds the max_response_size
                if (empty($data)) {
                    $current_response_size += $row_size;
                    if ($is_using_cursor) {
                        $cursor = $this->getCursorFromRow($cursor_columns, $data_row);
                    } else {
                        $completed_rows += 1;
                    }
                    $data[] = $data_row;
                    continue;
                }

                // For subsequent rows, check if adding would exceed the max_response_size
                if ($current_response_size + $row_size > $max_response_size) {
                    $has_more_rows_in_table = true;
                    break 2; // Stop fetching more rows
                }

                $current_response_size += $row_size;

                if ($is_using_cursor) {
                    $cursor = $this->getCursorFromRow($cursor_columns, $data_row);
                } else {
                    $completed_rows += 1;
                }

                $data[] = $data_row;
            }

            // Check time limit
            if ((microtime(true) - $start_time) > $time_limit_in_seconds) {
                break;
            }

            // If less than requested rows returned, no more data
            if (count($sql_result) < $rows_to_fetch) {
                $has_more_rows_in_table = false;
                break;
            }
        }

        return (object) [
            'data' => $data,
            'has_more_rows_in_table' => $has_more_rows_in_table,
            'cursor' => $cursor,
            'errors' => $errors
        ];
    }

    public function quoteIdentifier($name)
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    /**
     *  Cursor values are base64 encoded, as they can contain binary data and are saved as part of the job
     */
    public function getCursorFromRow($cursor_columns, $row)
    {
        $cursor = [];
        foreach ($cursor_columns as $column) {
            $cursor[] = base64_encode((string) $row->{$column['name']});
        }
        return $cursor;
    }

    /**
     *  Condition for all rows after the cursor, such as: (a > 1) OR (a = 1 AND b > 2)
     *  Written out instead of (a, b) > (1, 2), as the database does not use the index well for that
     */
    public function getCursorCondition($cursor_columns, $cursor, bool $exact = false)
    {
        $alternatives = [];
        $equals = [];
        foreach ($cursor_columns as $index => $column) {
            if (!isset($cursor[$index])) {
                return null;
            }
            $value = base64_decode($cursor[$index]);

            if ($column['type'] == 'number') {
                // Not quoted, as large numbers compared with strings lose precision
                if (!preg_match('/^-?\d+(\.\d+)?$/D', $value)) {
                    return null;
                }
                $literal = $value;
            } else {
                $literal = "X'" . bin2hex($value) . "'";
                if ($column['type'] == 'string') {
                    global $wpdb;
                    $literal = '_' . ($wpdb->charset ?: 'utf8mb4') . ' ' . $literal;
                    // Compare using the collation of the column, so it matches the sort order
                    $collation = preg_replace('/\W/', '', $column['collation']);
                    if ($collation !== '') {
                        $literal = 'CONVERT(' . $literal . ' USING ' . explode('_', $collation)[0] . ') COLLATE ' . $collation;
                    }
                }
            }

            $name = $this->quoteIdentifier($column['name']);
            $alternatives[] = '(' . implode(' AND ', array_merge($equals, ["$name > $literal"])) . ')';
            $equals[] = "$name = $literal";
        }
        return $exact ? implode(' AND ', $equals) : implode(' OR ', $alternatives);
    }
}
