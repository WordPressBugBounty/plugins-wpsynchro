<?php

namespace WPSynchro\API;

use WPSynchro\Database\DatabaseHelperFunctions;
use WPSynchro\Database\DatabaseSync;
use WPSynchro\Database\Table;
use WPSynchro\Migration\Job;
use WPSynchro\Transport\ReturnResult;
use WPSynchro\Transport\Transfer;
use WPSynchro\Transport\TransferAccessKey;
use WPSynchro\Utilities\PluginDirs;

/**
 * Class for handling service to backup database
 * Call should already be verified by permissions callback
 *
 */
class DatabaseBackup extends WPSynchroService
{
    private const BACKUP_FILENAME_PATTERN = '/\Adatabase_backup_[a-z0-9_-]+\.sql\z/';

    public function service()
    {
        $this->requireTransferDirection('push');

        $transfer = new Transfer();
        $transfer->setEncryptionKey(TransferAccessKey::getAccessKey());
        $transfer->populateFromString($this->getRequestBody());
        $body = $transfer->getDataObject();

        $table = $body->table ?? null;
        $filename = $body->filename ?? null;
        if (
            !($table instanceof Table)
            || !is_string($table->name)
            || $table->name === ''
            || !is_string($filename)
            || !preg_match(self::BACKUP_FILENAME_PATTERN, $filename)
            || !isset($body->memory_limit, $body->time_limit)
        ) {
            return $this->backupError(400, __('Invalid database backup request.', 'wpsynchro'));
        }
        $memory_limit = $body->memory_limit;
        $time_limit = $body->time_limit;

        $backup_dir = realpath((new PluginDirs())->getUploadsFilePath());
        if ($backup_dir === false || !is_dir($backup_dir)) {
            return $this->backupError(500, __('The database backup directory is not available.', 'wpsynchro'));
        }
        $filepath = trailingslashit($backup_dir) . $filename;
        $file = @lstat($filepath);
        if ($file !== false && (is_link($filepath) || !is_file($filepath) || $file['nlink'] > 1)) {
            return $this->backupError(400, __('Invalid database backup destination.', 'wpsynchro'));
        }

        // Use the target site's schema, not DDL or an INSERT destination supplied by the caller.
        (new MasterData())->loadTableDefinition($table);
        if ($table->create_table === '') {
            // translators: %s is the database table name.
            return $this->backupError(400, sprintf(__('Could not read the definition of table %s for the database backup.', 'wpsynchro'), $table->name));
        }
        $table->temp_name = str_replace('`', '``', $table->name);

        $result = new \stdClass();
        $result->errors = [];
        $result->warnings = [];
        $result->debugs = [];
        $result->infos = [];

        // Add location to log file
        $result->infos[] = "Database backup is written to " . $filepath . " on site " . get_home_url();

        /**
         *  Get started with the export
         */
        // Calculate rows to go for
        if ($table->row_avg_bytes > 0) {
            $rows_per_run = ceil((1024 * 1024) / $table->row_avg_bytes);
        } else {
            $rows_per_run = 9900;
        }

        // The average row size is a table-wide statistic, so rows can be much larger than it suggests.
        // Keep each query small, so the memory used by a single fetch is bounded - the fetch loop collects more until the response size is reached
        $has_large_columns = false;
        foreach (['text', 'mediumtext', 'longtext', 'blob', 'mediumblob', 'longblob', 'json'] as $large_type) {
            if ($table->column_types->isColumnTypeUsed($large_type)) {
                $has_large_columns = true;
                break;
            }
        }
        $rows_per_run = min($rows_per_run, $has_large_columns ? 200 : 2000);
        $rows_per_run = max($rows_per_run, 1);

        $database_helper_functions = new DatabaseHelperFunctions();
        $one_mb = 1024 * 1024;

        $data_result_from_db = $database_helper_functions->getDataFromDB(
            $table->name,
            $table->getColumnNames(),
            $table->cursor_key_name,
            $table->cursor_columns,
            $table->cursor,
            $table->completed_rows,
            $one_mb,
            $rows_per_run,
            $time_limit
        );

        $data = $data_result_from_db->data;
        $table->cursor = $data_result_from_db->cursor;
        $result->has_more_rows_in_table = $data_result_from_db->has_more_rows_in_table;
        $result->errors = array_merge($result->errors, $data_result_from_db->errors);

        // Get databasesync object
        $databasesync = new DatabaseSync();
        $databasesync->job = new Job();
        $databasesync->job->warnings = &$result->warnings;
        $databasesync->job->masterdata_max_memory_limit_bytes = $memory_limit;

        // Check if there is more than X backups and delete the oldest, this needs to be done before the first data is written to file - should only run once
        if ($file === false) {
            $this->deleteOldBackups($backup_dir);
        }

        // Add create table to sql file
        if ($table->completed_rows == 0) {
            $file_append_create_table = file_put_contents($filepath, PHP_EOL . $table->create_table . ";" . PHP_EOL, FILE_APPEND);
            if ($file_append_create_table === false) {
                // translators: %s is replaced with file path to database backup
                $result->errors[] = sprintf(__("Appending create table for database backup to %s failed.", "wpsynchro"), $filepath);
            } else {
                $result->debugs[] = "Wrote create table data for table " . $table->name;
            }
        }

        // If rows fetched less than max rows, than mark table as completed
        if (!$result->has_more_rows_in_table) {
            $table->completed_rows = $table->rows;
        }

        // If any rows, get the insert sql version and insert into file
        $rows_fetched = count($data);
        if ($rows_fetched > 0) {
            // Bound the insert size by the memory available, as a single large value is copied several times while building the insert
            $available_memory = $memory_limit - memory_get_usage();
            $max_packet_bytes = (int) max(1024 * 1024, min(200 * 1024 * 1024, $available_memory / 6));
            $databasesync->job->masterdata_max_memory_limit_bytes = max(1024 * 1024, $available_memory);

            $sql_inserts = ["SET FOREIGN_KEY_CHECKS=0"];
            $sql_inserts = array_merge($sql_inserts, $databasesync->generateSQLInserts($table, $data, $max_packet_bytes));
            unset($data, $data_result_from_db);

            foreach ($sql_inserts as &$sqlinsert) {
                $sqlinsert .= ";" . PHP_EOL;
            }

            // Write to sql file
            $file_append_result = file_put_contents($filepath, $sql_inserts, FILE_APPEND);
            if ($file_append_result === false) {
                // translators: %s is replaced with file path to database backup
                $result->errors[] = sprintf(__("Appending databasebackup to %s failed.", "wpsynchro"), $filepath);
            } else {
                $result->debugs[] = "Wrote data for table " . $table->name;
            }

            // Is used as offset for tables without a usable key, so must also advance if the table has grown
            if ($result->has_more_rows_in_table) {
                $table->completed_rows += $rows_fetched;
            }
        }

        $result->table = $table;

        $returnresult = new ReturnResult();
        $returnresult->init();
        $returnresult->setDataObject($result);
        return $returnresult->echoDataFromServiceAndExit();
    }

    private function backupError(int $status, string $message)
    {
        $returnresult = new ReturnResult();
        $returnresult->init();
        $returnresult->setHTTPStatus($status);
        $returnresult->setDataObject((object) ['errors' => [$message]]);
        return $returnresult->echoDataFromServiceAndExit();
    }

    /**
     *  Delete backup files, if needed, based on the configuration
     */
    public function deleteOldBackups($path)
    {
        // Only rotate regular database backups directly inside the configured directory.
        $files = [];
        foreach (new \FilesystemIterator($path, \FilesystemIterator::SKIP_DOTS) as $value) {
            if (!$value->isLink() && $value->isFile() && preg_match(self::BACKUP_FILENAME_PATTERN, $value->getFilename())) {
                $files[] = [$value->getMTime(), $value->getPathname()];
            }
        }

        // If more than 19, aka 20 or above, delete the oldest
        if (count($files) > 19) {
            // Sort by timestamp
            usort($files, function ($a, $b) {
                if ($a[0] == $b[0]) {
                    return 0;
                }
                return $a[0] > $b[0] ? 1 : -1;
            });

            // Remove the last 19 we want to keep
            array_splice($files, count($files) - 19, 19);

            // Delete the other files
            foreach ($files as $file) {
                @unlink($file[1]);
            }
        }
    }
}
