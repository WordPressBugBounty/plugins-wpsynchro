<?php

namespace WPSynchro\Pages;

use RuntimeException;
use WPSynchro\API\LocalSearchReplaceAPI;
use WPSynchro\Database\LocalSearchReplace;

class AdminSearchReplace
{
    public static function render(): void
    {
        global $wpdb;
        if (!LocalSearchReplaceAPI::canUse()) {
            wp_die(esc_html__('You do not have permission to use Search/Replace.', 'wpsynchro'));
        }

        $tables = [];
        $error = '';
        $previous_errors = $wpdb->suppress_errors(true);
        try {
            $tables = (new LocalSearchReplace())->getTables();
        } catch (RuntimeException $exception) {
            $error = $exception->getMessage();
        } finally {
            $wpdb->suppress_errors($previous_errors);
        }

        $home_url = home_url('/');
        wp_localize_script('wpsynchro_admin_js', 'wpsynchro_search_replace_data', [
            'startUrl' => add_query_arg('action', 'wpsynchro_search_replace_start', $home_url),
            'statusUrl' => add_query_arg('action', 'wpsynchro_search_replace_status', $home_url),
            'nonce' => wp_create_nonce(LocalSearchReplaceAPI::NONCE_ACTION),
            'tables' => $tables,
            'error' => $error,
        ]);
        echo '<div id="wpsynchro-search-replace" class="wpsynchro"></div>';
    }
}
