<?php

namespace WPSynchro\API;

use WPSynchro\Files\FileFinalizePaths;
use WPSynchro\Files\FileHelperFunctions;
use WPSynchro\Transport\ReturnResult;
use WPSynchro\Transport\Transfer;
use WPSynchro\Transport\TransferAccessKey;
use WPSynchro\Utilities\CommonFunctions;
use WPSynchro\Utilities\SyncTimerList;

/**
 * Class for handling service "FileFinalize"
 * Call should already be verified by permissions callback
 *
 */
class FileFinalize extends WPSynchroService
{
    public function service()
    {
        $this->requireTransferDirection('push');
        if (!CommonFunctions::isPremiumVersion()) {
            return $this->finalizeError(403, __('File migration is available in WP Synchro Pro.', 'wpsynchro'));
        }

        // Init timer
        $timer = SyncTimerList::getInstance();
        $timer->init();
        // Transfer object
        $transfer = new Transfer();
        $transfer->setEncryptionKey(TransferAccessKey::getAccessKey());
        if ($transfer->populateFromString($this->getRequestBody()) !== true) {
            return $this->finalizeError(400, __('Invalid file cleanup request.', 'wpsynchro'));
        }
        $body = $transfer->getDataObject();
        if (
            !($body instanceof \stdClass)
            || !is_array($body->delete ?? null)
            || !is_numeric($body->allotted_time ?? null)
            || !is_finite((float) $body->allotted_time)
        ) {
            return $this->finalizeError(400, __('Invalid file cleanup request.', 'wpsynchro'));
        }
        $timer->addOtherSyncTimeLimit((float) $body->allotted_time);

        $external_paths = apply_filters('wpsynchro_file_finalize_external_paths', []);
        $paths = new FileFinalizePaths(
            [MasterData::getFileMigrationHomeDirectory(), WP_CONTENT_DIR],
            is_array($external_paths) ? $external_paths : []
        );
        $delete = [];
        foreach ($body->delete as $key => $entry) {
            $path = $entry instanceof \stdClass ? ($entry->target_file ?? null) : null;
            if ($paths->resolve($path) === false) {
                return $this->finalizeError(400, __('File cleanup path is not allowed on the destination.', 'wpsynchro'));
            }
            $delete[$key] = (object) ['target_file' => $path];
        }

        $result = new \stdClass();
        $result->success = false;
        $result->errors = [];
        $result->warnings = [];
        $result->debugs = [];
        $result->debugs[] = "Finalize service: Start finalize with max time: " . $timer->getRemainingSyncTime();
        // Check the path again immediately before removing it, in case the filesystem has changed.
        foreach ($delete as $deletepath) {
            $filepath = $paths->resolve($deletepath->target_file);
            if ($filepath === false) {
                $result->errors[] = __('File cleanup path is not allowed on the destination.', 'wpsynchro');
                break;
            }
            $removed = $filepath === null ? true : FileHelperFunctions::removeListedPath($filepath);
            if ($removed === false) {
                $result->errors[] = sprintf(__('Could not delete %s on the target. Check filesystem permissions before resuming the migration.', 'wpsynchro'), $filepath);
                break;
            }
            if ($removed === null) {
                $result->debugs[] = "Finalize service: Kept directory containing files not scheduled for deletion: " . $filepath;
            } else {
                $result->debugs[] = "Finalize service: Deleted or already absent: " . $deletepath->target_file;
            }
            // Both a successful deletion and an intentional skip finish this entry.
            $deletepath->deleted = true;

            if (!$timer->shouldContinueWithLastrunTime(3)) {
                $result->debugs[] = "Finalize service: File/dir needs to abort due to max execution time";
                break;
            }
        }

        // When all is deleted, we have completed
        $result->debugs[] = "Finalize service: File/dir deleted completed";
        $result->delete = $delete;
        $returnresult = new ReturnResult();
        $returnresult->init();
        $returnresult->setDataObject($result);
        return $returnresult->echoDataFromServiceAndExit();
    }

    private function finalizeError(int $status, string $message)
    {
        $result = new ReturnResult();
        $result->init();
        $result->setHTTPStatus($status);
        $result->setDataObject((object) ['errors' => [$message]]);
        return $result->echoDataFromServiceAndExit();
    }
}
