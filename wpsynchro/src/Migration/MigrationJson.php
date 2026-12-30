<?php

namespace WPSynchro\Migration;

use InvalidArgumentException;
use WPSynchro\Files\Location;
use WPSynchro\Utilities\CommonFunctions;

class MigrationJson
{
    /**
     * Read portable settings into a new migration without saving or contacting the remote site.
     */
    public static function decode(string $json): Migration
    {
        $settings = json_decode($json);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new InvalidArgumentException(__("Invalid JSON. Check the syntax and try again.", "wpsynchro"));
        }
        if (!is_object($settings)) {
            throw new InvalidArgumentException(__("Paste a single migration JSON object.", "wpsynchro"));
        }

        $migration = new Migration();
        if (!CommonFunctions::isPremiumVersion()) {
            $migration->sync_preset = 'db_all';
        }
        $defaults = get_object_vars($migration);
        unset($defaults['id'], $defaults['description'], $defaults['can_run'], $defaults['validate_errors'], $defaults['schedule_interval']);

        foreach (array_intersect_key(get_object_vars($settings), $defaults) as $field => $value) {
            if (gettype($value) !== gettype($defaults[$field])) {
                throw self::invalidField($field);
            }
            $migration->$field = $value;
        }

        foreach (['only_include_database_table_names', 'db_preserve_options_table_keys'] as $field) {
            foreach ($migration->$field as $index => $value) {
                if (!is_string($value) || trim($value) === '') {
                    throw self::invalidField($field . '[' . $index . ']');
                }
            }
        }
        foreach ($migration->searchreplaces as $index => $rule) {
            $field = 'searchreplaces[' . $index . ']';
            if (!is_object($rule) || !is_string($rule->from ?? null) || !is_string($rule->to ?? null)) {
                throw self::invalidField($field . '.from/to');
            }
            $clean_rule = (object) ['from' => $rule->from, 'to' => $rule->to];
            if (property_exists($rule, 'case_sensitive')) {
                if (!is_bool($rule->case_sensitive)) {
                    throw self::invalidField($field . '.case_sensitive');
                }
                $clean_rule->case_sensitive = $rule->case_sensitive;
            }
            $migration->searchreplaces[$index] = $clean_rule;
        }
        foreach ($migration->file_locations as $index => $location) {
            $migration->file_locations[$index] = self::decodeLocation($location, 'file_locations[' . $index . ']');
        }

        $migration->sanitize();
        if ($migration->name === '') {
            throw self::invalidField('name');
        }
        $scheme = strtolower((string) wp_parse_url($migration->site_url, PHP_URL_SCHEME));
        if (!filter_var($migration->site_url, FILTER_VALIDATE_URL) || !in_array($scheme, ['http', 'https'], true)) {
            throw self::invalidField('site_url');
        }
        if (strlen($migration->access_key) < 10) {
            throw self::invalidField('access_key');
        }
        foreach (['type' => Migration::SYNC_TYPES, 'connection_type' => Migration::CONNECTION_TYPES, 'sync_preset' => Migration::SYNC_PRESETS] as $field => $choices) {
            if (!in_array($migration->$field, $choices, true)) {
                throw self::invalidField($field);
            }
        }
        foreach (['success_notification_email_list', 'error_notification_email_list'] as $field) {
            foreach (explode(';', $migration->$field) as $email) {
                $email = trim($email);
                if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw self::invalidField($field);
                }
            }
        }

        return $migration;
    }

    private static function decodeLocation($value, string $field): Location
    {
        if (!is_object($value) || !isset($value->base, $value->path)) {
            throw self::invalidField($field . '.base/path');
        }
        $location = new Location();
        foreach (array_intersect_key(get_object_vars($value), get_object_vars($location)) as $key => $setting) {
            if (gettype($setting) !== gettype($location->$key)) {
                throw self::invalidField($field . '.' . $key);
            }
            $location->$key = $setting;
        }
        if (!in_array($location->base, ['webroot', 'outsidewebroot', 'wpcontent'], true)) {
            throw self::invalidField($field . '.base');
        }
        if (!in_array($location->strategy, ['clean', 'keep'], true)) {
            throw self::invalidField($field . '.strategy');
        }
        if (strpos($location->path, "\0") !== false || in_array('..', explode('/', str_replace('\\', '/', $location->path)), true)) {
            throw self::invalidField($field . '.path');
        }

        return $location;
    }

    private static function invalidField(string $field): InvalidArgumentException
    {
        // translators: %s is a JSON field name.
        return new InvalidArgumentException(sprintf(__("Missing or invalid migration setting: %s.", "wpsynchro"), $field));
    }
}
