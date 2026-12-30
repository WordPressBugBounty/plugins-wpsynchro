<?php

namespace WPSynchro\Transport;

use WPSynchro\Migration\Job;
use WPSynchro\Migration\MigrationController;
use WPSynchro\Utilities\Configuration\PluginConfiguration;
use WPSynchro\Utilities\SyncTimerList;

/**
 * Class for handling transport of data between sites in WP Synchro
 */
class RemoteTransport implements RemoteConnection
{
    public $url;
    public $args;
    public $job;
    public $destination;
    public $timer;
    public $transfer = null;
    public $send_data_as_json = false;
    public $max_requestsize = 0;
    public $blocking_request = true;
    private $best_effort = false;
    // Specific token and encryption to use (for cases when we dont want to auto-get it from sync controller, like health check)
    public $token = null;
    public $encryption_key = null;
    // Configuration
    public $max_retries = 5;
    public $max_redirection = 2;
    public $seconds_sleep_between_retries = 1;
    // Dependencies
    private $logger;

    /**
     *  Constructor
     */
    public function __construct()
    {
        $this->logger = MigrationController::getInstance()->getLogger();
    }

    /**
     *  Set request destination
     */
    public function setDestination(?Destination $destination = null)
    {
        if (is_object($destination)) {
            $this->destination = $destination;
        }
    }

    /**
     *  Set Job
     */
    public function setJob(?Job $job = null)
    {
        if (is_object($job)) {
            $this->job = $job;
        }
    }

    /**
     *  Set no retries
     */
    public function setNoRetries()
    {
        $this->max_retries = 0;
    }

    /**
     * Run optional housekeeping without blocking on or changing migration errors.
     */
    public function setBestEffort()
    {
        $this->best_effort = true;
        $this->setNoRetries();
    }

    /**
     *  Set no redirection
     */
    public function setNoRedirection()
    {
        $this->max_redirection = 0;
    }

    /**
     *  Initialize request object
     */
    public function init()
    {
        // Get needed objects
        $sync_controller = MigrationController::getInstance();
        if (is_null($this->job)) {
            $this->job = $sync_controller->job;
        }
        if (is_null($this->destination)) {
            $this->destination = new Destination(Destination::OTHER);
        }

        // Get timer
        $this->timer = SyncTimerList::getInstance();

        // Get transfer object and setup it up
        $this->transfer = new Transfer();
        $this->transfer->setShouldEncrypt(true);
        $this->transfer->setShouldDeflate(true);

        // Setup WP remote post args
        $this->args = [
            'method' => 'POST',
            'redirection' => $this->max_redirection,
            'httpversion' => '1.0',
            'sslverify' => $this->destination->shouldVerifySSL(),
            'headers' => [
                'Content-Type' => $this->transfer->getContentType(),
            ],
        ];

        // Check for basic auth
        $basic_auth = $this->destination->getBasicAuthentication();
        if ($basic_auth !== false) {
            $this->setBasicAuthentication($basic_auth[0], $basic_auth[1]);
        }
    }

    /**
     *  Set URL on request
     */
    public function setUrl($url)
    {
        $this->url = $url;
    }

    /**
     *  Set max size on request
     */
    public function setMaxRequestSize($maxsize)
    {
        $this->max_requestsize = (int) $maxsize;
    }

    /**
     *  Add data to request
     */
    public function setDataObject($object)
    {
        return $this->transfer->setDataObject($object);
    }

    /**
     *  Set token on request
     */
    public function setToken($token)
    {
        $this->token = $token;
    }

    /**
     *  Set encryption key on request
     */
    public function setEncryptionKey($key)
    {
        $this->encryption_key = $key;
    }

    /**
     *  Send data as JSON
     */
    public function setSendDataAsJSON()
    {
        $this->send_data_as_json = true;
        $this->args["headers"]["Content-Type"] = "application/json; charset=utf-8";
    }

    /**
     *  Set basic authentication on request
     */
    public function setBasicAuthentication($username, $password)
    {
        $this->args["headers"]["Authorization"] = "Basic " . base64_encode($username . ":" . $password);
    }

    /**
     *  Set request as non-blocking
     */
    public function setNonBlocking($timeout = 0)
    {
        $this->args["blocking"] = false;
        $this->args["timeout"] = $timeout;
        $this->blocking_request = false;
    }

    /**
     *  Add file to request
     */
    public function addFiledata(\WPSynchro\Transport\TransferFile $file)
    {
        $overhead_per_file = $this->transfer->getFileOverhead();
        $available_bytes = $this->max_requestsize - $this->transfer->getRequestSize() - $overhead_per_file;
        if ($available_bytes < $overhead_per_file) {
            return false;
        }

        clearstatcache(true, $file->filename);
        if (!is_readable($file->filename) || ($file->is_dir ? !is_dir($file->filename) : !is_file($file->filename))) {
            $file->is_error = true;
            return true;
        }

        $file->data = '';
        if (!$file->is_dir) {
            $size = @filesize($file->filename);
            $offset = $file->is_partial ? (int) $file->partial_start : 0;
            if ($size === false || $size !== (int) $file->size || $offset < 0 || ($file->is_partial && $offset >= $size)) {
                $file->is_error = true;
                $file->error_msg = sprintf(__('Source file %s changed after it was indexed. Start a new migration to rebuild the file list.', 'wpsynchro'), $file->filename);
                return true;
            }

            $is_partial = $file->is_partial || $size > $available_bytes;
            if ($is_partial && strpos($file->filename, 'mu-plugins') !== false) {
                $file->error_msg = "One of the mu-plugin files could not be contained in one request, so we have skipped it. A partial mu-plugin file would take down the site. You need to copy it manually or increase 'post_max_size' in PHP settings. The file is: " . $file->filename;
                $file->is_error = true;
                return true;
            }

            $length = min($available_bytes, $size - $offset);
            $data = $length > 0 ? @file_get_contents($file->filename, false, null, $offset, $length) : '';
            if ($data === false || strlen($data) !== $length) {
                $file->is_error = true;
                return true;
            }

            $file->data = $data;
            if ($is_partial) {
                $file->is_partial = true;
                $file->partial_start = $offset;
            }
        }

        // Add file to transfer object
        $this->transfer->addFiledata($file);

        // Remove data again, as it is copied in transfer object and we dont want to send it in json also
        $file->data = "";

        return true;
    }

    /**
     *  Handle all POST requests to services
     */
    public function remotePOST()
    {
        $wpremoteresult = new RemoteTransportResult();

        if (!$this->best_effort && !empty($this->job->errors)) {
            return $wpremoteresult;
        }

        // Adjust request
        $this->addTokenToRequest();
        if ($this->blocking_request === true) {
            $this->args["timeout"] = ceil($this->timer->getRemainingSyncTime() + PluginConfiguration::factory()->getRequestTimeoutMargin());
        }

        if ($this->send_data_as_json) {
            $this->args["body"] = json_encode($this->transfer->getDataObject());
        } else {
            $this->args["body"] = $this->transfer->getDataString();
        }

        // Handle expect header, which is a weird performance upgrade
        $this->args["headers"]['Expect'] = '';

        // Do request
        $result = $this->doRequest($wpremoteresult);
        if (!$result) {
            // Retry if there is time for that
            $this->handleRetries("POST", $wpremoteresult);
        }

        // Save errors to job
        if (!$this->best_effort && isset($this->job->errors)) {
            $this->job->errors = array_merge($this->job->errors, $wpremoteresult->getErrors());
        }
        if (!$this->best_effort && isset($this->job->warnings)) {
            $this->job->warnings = array_merge($this->job->warnings, $wpremoteresult->getWarnings());
        }

        return $wpremoteresult;
    }

    /**
     *  Check which token, if any, to add to request
     */
    public function addTokenToRequest()
    {

        // Check if token and encryption was set manually
        if (!is_null($this->token) && !is_null($this->encryption_key)) {
            $this->url = add_query_arg('token', $this->token, $this->url);
            $this->transfer->setEncryptionKey($this->encryption_key);
            return;
        }

        // If to get it from job object, check that data is present
        if (!isset($this->job->from_token) || strlen($this->job->from_token) == 0) {
            return;
        }
        if (!isset($this->job->to_token) || strlen($this->job->to_token) == 0) {
            return;
        }

        // Check if it is local or remote and set appropriate encryptionkey on transfer object
        if ($this->destination->isSource()) {
            $this->token = $this->job->from_token;
            $this->encryption_key = $this->job->from_accesskey;
        } else {
            $this->token = $this->job->to_token;
            $this->encryption_key = $this->job->to_accesskey;
        }
        $this->transfer->setEncryptionKey($this->encryption_key);

        if (strlen($this->token) > 0) {
            // If token is set, add it to url
            $this->url = add_query_arg('token', $this->token, $this->url);
        }
    }

    /**
     *  Handle retries of HTTP requests
     */
    public function handleRetries($type, &$wpremoteresult)
    {
        $min_time_to_retry = 3; // seconds

        $retries = 0;
        $wpremoteresult->debugs[] = sprintf(__("Entering retry with remaining time %f", "wpsynchro"), $this->timer->getRemainingSyncTime());
        // Unexpected response, so retry
        while ($retries < $this->max_retries) {
            // Check if it is possible within timeframe
            if (!$this->timer->shouldContinueWithLastrunTime($min_time_to_retry)) {
                $wpremoteresult->debugs[] = sprintf(__("Aborting retries because we dont have enough time - Tried %d times ", "wpsynchro"), $retries);
                break;
            }
            sleep($this->seconds_sleep_between_retries);

            // Try again
            if ($this->blocking_request === true) {
                $this->args["timeout"] = ceil($this->timer->getRemainingSyncTime());
            }

            // Do request
            $attempt = new RemoteTransportResult();
            $result = $this->doRequest($attempt);
            $attempt->debugs = array_merge($wpremoteresult->debugs, $attempt->debugs);
            $wpremoteresult = $attempt;
            if ($result) {
                return;
            } else {
                $retries++;
                $wpremoteresult->debugs[] = sprintf(__("Got error connecting to service %s - Retry %d of %d ", "wpsynchro"), $this->url, $retries, $this->max_retries);
            }
        }
        $parsed_url = parse_url($this->url);
        $parsed_host = "unknown";
        if (isset($parsed_url["host"])) {
            $parsed_host = $parsed_url["host"];
        }
        $wpremoteresult->errors[] = sprintf(__("Could not connect to %s service (HTTP statuscode: %d)", "wpsynchro"), $parsed_host, $wpremoteresult->statuscode);
    }

    /**
     *  Do actual request and handle error scenarios
     */
    private function doRequest($wpremoteresult)
    {
        $response = wp_remote_post($this->url, $this->args);
        if ($this->blocking_request === false) {
            return true;
        }
        if (is_wp_error($response)) {
            $errormsg = $response->get_error_message();
            $host = wp_parse_url($this->url, PHP_URL_HOST) ?: 'unknown';
            if (strpos($errormsg, "cURL error 60") !== false) {
                $wpremoteresult->errors[] = sprintf(__("SSL certificate is not valid or self-signed on host %s. To allow non-valid SSL certificates when running a migration, make sure it is set to allowed.", "wpsynchro"), $host);
            } else {
                $wpremoteresult->errors[] = sprintf(__("Service error - Can not reach service on host %s. Error message: %s", "wpsynchro"), $host, $errormsg);
            }
            return false;
        } else {
            $statuscode = wp_remote_retrieve_response_code($response);
            $wpremoteresult->parseResponse($response, $this->url, $this->args, $this->encryption_key);

            if ((int) $statuscode === 200) {
                return true;
            } else {
                $wpremoteresult->debugs[] = "Call to service at url " . $this->url . " failed with HTTP error code: " . $statuscode . " - ";
                return false;
            }
        }
    }
}
