<?php

namespace WPSynchro\API;

use RuntimeException;
use WPSynchro\Database\LocalSearchReplace;
use WP_Error;

class LocalSearchReplaceAPI extends WPSynchroService
{
    public const NONCE_ACTION = 'wpsynchro_search_replace';
    private const MAX_IDLE_SECONDS = 1800;
    private const MAX_RULES = 50;
    private const MAX_RULE_BYTES = 8192;
    private const MAX_BATCHES_PER_POLL = 8;
    private const POLL_BUDGET_SECONDS = 0.3;

    private string $operation;

    public function __construct(string $operation)
    {
        $this->operation = $operation;
    }

    public static function canUse(): bool
    {
        return current_user_can('manage_options') && (!is_multisite() || (is_main_site() && is_super_admin()));
    }

    public static function canAccessRequest(): bool
    {
        return self::canUse() && wp_verify_nonce($_SERVER['HTTP_X_WPSYNCHRO_NONCE'] ?? '', self::NONCE_ACTION);
    }

    public function service(): void
    {
        nocache_headers();
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            header('Allow: POST');
            wp_send_json(['message' => __('Search/Replace requires a POST request.', 'wpsynchro')], 405);
        }

        $data = json_decode($this->getRequestBody(), true);
        if (!is_array($data) || !is_bool($data['stop'] ?? false)) {
            wp_send_json(['message' => __('Invalid Search/Replace request.', 'wpsynchro')], 400);
        }

        $result = $this->operation === 'start' ? $this->start($data) : $this->status($data['id'] ?? null, $data['stop'] ?? false);
        if (is_wp_error($result)) {
            wp_send_json([
                'code' => $result->get_error_code(),
                'message' => $result->get_error_message(),
            ], $result->get_error_data()['status']);
        }
        wp_send_json($result);
    }

    private function start(array $data)
    {
        return $this->withLock(function () use ($data) {
            $existing = self::activeRun();
            if ($existing && $existing['owner'] !== get_current_user_id()) {
                return new WP_Error(
                    'search_replace_active',
                    __('Another administrator has a Search/Replace run in progress.', 'wpsynchro'),
                    ['status' => 409]
                );
            }

            $rules = $data['rules'] ?? null;
            $all_tables = $data['all_tables'] ?? null;
            $dry_run = $data['dry_run'] ?? null;
            if (!is_bool($all_tables) || !is_bool($dry_run) || !is_array($rules) || !$rules || count($rules) > self::MAX_RULES) {
                return $this->invalidConfiguration();
            }
            foreach ($rules as $rule) {
                if (
                    !is_string($rule['from'] ?? null) || $rule['from'] === '' || strlen($rule['from']) > self::MAX_RULE_BYTES
                    || !is_string($rule['to'] ?? null) || strlen($rule['to']) > self::MAX_RULE_BYTES
                    || !is_bool($rule['case_sensitive'] ?? null)
                ) {
                    return $this->invalidConfiguration();
                }
            }
            $rules = array_map(static function (array $rule) {
                return array_intersect_key($rule, ['from' => true, 'to' => true, 'case_sensitive' => true]);
            }, $rules);

            $available = (new LocalSearchReplace())->getTables();
            $tables = $all_tables ? $available : ($data['tables'] ?? []);
            if (!is_array($tables) || !$tables) {
                return $this->invalidConfiguration();
            }
            foreach ($tables as $table) {
                if (!is_string($table) || !in_array($table, $available, true)) {
                    return $this->invalidConfiguration();
                }
            }

            $run = [
                'id' => wp_generate_uuid4(),
                'owner' => get_current_user_id(),
                'state' => 'running',
                'processing' => false,
                'dry_run' => $dry_run,
                'tables' => array_values(array_unique($tables)),
                'rules' => array_values($rules),
                'table_index' => 0,
                'schema' => null,
                'offset' => 0,
                'cursor' => [],
                'rows_scanned' => 0,
                'changed_values' => 0,
                'skipped_values' => 0,
                'conflicts' => 0,
                'skipped_tables' => [],
                'previews' => [],
                'error' => '',
            ];
            $this->save($run);
            return $this->response($run);
        });
    }

    /**
     * Polling advances work, so this endpoint intentionally requires POST.
     */
    private function status($id, bool $stop)
    {
        return $this->withLock(function () use ($id, $stop) {
            $run = get_option(LocalSearchReplace::STATE_OPTION, []);
            if (
                !$run || $run['owner'] !== get_current_user_id() || $run['id'] !== $id
                || $run['updated'] < time() - self::MAX_IDLE_SECONDS
            ) {
                return new WP_Error('search_replace_not_found', __('This Search/Replace run is no longer available.', 'wpsynchro'), ['status' => 404]);
            }
            if ($run['state'] !== 'running') {
                return $this->response($run);
            }

            if ($stop) {
                if ($run['processing'] && !$run['dry_run']) {
                    wp_cache_flush();
                }
                $run['state'] = 'stopped';
            } elseif ($run['processing']) {
                // A previous request died after acquiring the lock. Never apply the same rules twice.
                $run['state'] = 'failed';
                $run['error'] = __('The previous batch was interrupted. In live mode, some values may already have changed.', 'wpsynchro');
            } else {
                $run['processing'] = true;
                $this->save($run);
                $changed_before = $run['changed_values'];
                try {
                    $worker = new LocalSearchReplace();
                    $deadline = microtime(true) + self::POLL_BUDGET_SECONDS;
                    // Reuse the WordPress bootstrap for several quick batches without holding the request open for long.
                    for ($batch = 0; $batch < self::MAX_BATCHES_PER_POLL && $run['state'] === 'running' && microtime(true) < $deadline; $batch++) {
                        $worker->advance($run);
                    }
                } catch (RuntimeException $exception) {
                    $run['state'] = 'failed';
                    $run['error'] = $exception->getMessage();
                }
                if (!$run['dry_run'] && ($run['changed_values'] !== $changed_before || $run['state'] === 'failed')) {
                    wp_cache_flush();
                }
            }

            $run['processing'] = false;
            if ($run['state'] !== 'running') {
                $run['rules'] = [];
            }
            $this->save($run);
            return $this->response($run);
        });
    }

    private static function activeRun(): array
    {
        $run = get_option(LocalSearchReplace::STATE_OPTION, []);
        if ($run && $run['state'] === 'running' && $run['updated'] >= time() - self::MAX_IDLE_SECONDS) {
            return $run;
        }
        return [];
    }

    private function save(array $run): void
    {
        $run['updated'] = time();
        if (!update_option(LocalSearchReplace::STATE_OPTION, $run, false)) {
            throw new RuntimeException(__('Could not save Search/Replace progress.', 'wpsynchro'));
        }
    }

    private function response(array $run): array
    {
        return [
            'id' => $run['id'],
            'state' => $run['state'],
            'dry_run' => $run['dry_run'],
            'table_index' => $run['table_index'],
            'total_tables' => count($run['tables']),
            'current_table' => $run['tables'][$run['table_index']] ?? null,
            'rows_scanned' => $run['rows_scanned'],
            'changed_values' => $run['changed_values'],
            'skipped_values' => $run['skipped_values'],
            'conflicts' => $run['conflicts'],
            'skipped_tables' => $run['skipped_tables'],
            'previews' => $run['previews'],
            'error' => $run['error'],
        ];
    }

    private function invalidConfiguration(): WP_Error
    {
        return new WP_Error(
            'search_replace_configuration',
            __('Select at least one table and enter 1–50 valid search rules. Each search and replacement is limited to 8,192 bytes.', 'wpsynchro'),
            ['status' => 400]
        );
    }

    private function withLock(callable $callback)
    {
        global $wpdb;
        $lock = 'wpsynchro_sr_' . md5($wpdb->dbname);
        $previous_errors = $wpdb->suppress_errors(true);
        try {
            $acquired = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock));
            if ((int) $acquired !== 1) {
                return new WP_Error('search_replace_busy', __('Search/Replace is busy. Try again shortly.', 'wpsynchro'), ['status' => 409]);
            }
            // A concurrent request may have populated the cache before the lock was acquired.
            wp_cache_delete(LocalSearchReplace::STATE_OPTION, 'options');
            wp_cache_delete('notoptions', 'options');
            try {
                return $callback();
            } catch (RuntimeException $exception) {
                return new WP_Error('search_replace_error', $exception->getMessage(), ['status' => 500]);
            } finally {
                $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            }
        } finally {
            $wpdb->suppress_errors($previous_errors);
        }
    }
}
