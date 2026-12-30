<?php

/**
 * Save migration
 */

namespace WPSynchro\API;

use WPSynchro\Migration\Migration;
use WPSynchro\Migration\MigrationFactory;
use WPSynchro\Migration\MigrationJson;
use WPSynchro\Schedule\ScheduleFactory;
use WPSynchro\Utilities\CommonFunctions;
use WPSynchro\Files\Location;

class SaveMigration extends WPSynchroService
{
    public function service()
    {
        $nonce = $_GET['nonce'] ?? '';
        if (!wp_verify_nonce($nonce, 'wpsynchro-addedit')) {
            \http_response_code(401);
            return;
        }

        // Extract parameters
        $body = $this->getRequestBody();
        $is_import = ($_GET['import'] ?? '') === 'json';
        if ($is_import) {
            try {
                $migration = MigrationJson::decode($body);
            } catch (\InvalidArgumentException $exception) {
                \http_response_code(400);
                echo wp_json_encode(['error' => $exception->getMessage()]);
                return;
            }
        } else {
            $migration = $this->mapFromRequest($body);
            if ($migration === null) {
                \http_response_code(400);
                return;
            }
            $migration->sanitize();
        }

        if (strlen($migration->id) == 0) {
            $migration->id = uniqid();
        }

        // Save
        $migration_factory = MigrationFactory::getInstance();
        $saved = $migration_factory->addMigration($migration);
        if ($is_import && !$saved) {
            \http_response_code(500);
            echo wp_json_encode(['error' => __("Could not save the imported migration. Try again.", "wpsynchro")]);
            return;
        }


        // Update all the scheduled migrations according to our migrations
        if (CommonFunctions::isPremiumVersion()) {
            $all_migrations = $migration_factory->getAllMigrations();
            $schedule_factory = ScheduleFactory::getInstance();
            $schedule_factory->synchronizeWithMigrations($all_migrations);
        }

        // The editor needs the sanitized settings, but the importer only needs confirmation.
        echo $is_import ? wp_json_encode(['id' => $migration->id]) : json_encode($migration);
    }

    private function mapFromRequest(string $body): ?Migration
    {
        $parameters = json_decode($body);
        if (!is_object($parameters)) {
            return null;
        }
        if (($parameters->type ?? '') === 'simple') {
            return $this->mapFromWizard($parameters);
        }

        return Migration::map($parameters);
    }

    private function mapFromWizard(object $parameters): Migration
    {
        $migration = new Migration();
        $migration->sync_preset = "none";

        $generated_name = __("Migrate from %s", "wpsynchro");
        if ($parameters->migrate_type === "push") {
            $generated_name = __("Migrate to %s", "wpsynchro");
        }
        $generated_name = sprintf($generated_name, $parameters->remote_server_url);

        $migration->name = $generated_name;
        $migration->site_url = $parameters->remote_server_url;
        $migration->access_key = $parameters->remote_server_key;
        $migration->sync_database = $parameters->migrate_db;
        $migration->searchreplaces_regenerate = true;
        $migration->sync_files = $parameters->migrate_files;
        $migration->files_ask_user_for_confirm = true;
        $migration->type = $parameters->migrate_type;
        $migration->db_make_backup = $parameters->backup_db;

        // If migrate files is done, we add the web root as a location
        if ($migration->sync_files) {
            $loc = new Location();
            $loc->base = "webroot";
            $loc->path = "/";
            $migration->file_locations[] = $loc;
        }

        return $migration;
    }
}
