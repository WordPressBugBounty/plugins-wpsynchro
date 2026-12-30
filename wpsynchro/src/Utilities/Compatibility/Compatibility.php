<?php

namespace WPSynchro\Utilities\Compatibility;

/**
 * Class for handling compatibility
 *
 *
 * BEWARE: This is referenced from MU plugin, so handle that if moving it or changing filename etc.
 */
class Compatibility
{
    private $accepted_plugins_list = ["wpsynchro/wpsynchro.php"];

    public function __construct()
    {
        // Checked here, so it also applies to older copies of the MU plugin that have not been updated yet
        if (!self::isWPSynchroRequest()) {
            return;
        }
        define('WPSYNCHRO_MU_COMPATIBILITY_LOADED', true);
        $this->init();
    }

    /**
     *  Check that the current request is one that WP Synchro will handle itself, so it is safe to disable other plugins
     */
    public static function isWPSynchroRequest()
    {
        $request_uri = $_SERVER['REQUEST_URI'] ?? '';

        // Only the site front page, as pages such as wp-login.php must keep all plugins loaded
        // parse_url() can not be used for the path, as it reads "//wp-login.php/" as a host followed by the path "/"
        $home_path = parse_url(home_url('/'), PHP_URL_PATH) ?: '/';
        if (explode('?', $request_uri, 2)[0] !== $home_path) {
            return false;
        }

        // The REST API can also be reached through the front page
        if (isset($_GET['rest_route']) || isset($_POST['rest_route'])) {
            return false;
        }

        // Only actions known by LoadAPI, as it ends the request before WordPress can do anything else with it
        $query = strval(parse_url($request_uri, PHP_URL_QUERY));
        if (strpos($query, 'action=wpsynchro') === false) {
            return false;
        }
        parse_str($query, $query_parsed);
        $action = $query_parsed['action'] ?? null;

        // No autoloader is available when called from the MU plugin
        require_once dirname(__DIR__, 2) . '/API/LoadAPI.php';

        return is_string($action) && array_key_exists($action, (new \WPSynchro\API\LoadAPI())->getEndpoints());
    }

    /**
     *  Hook into WP filters to change plugins and themes
     */
    public function init()
    {
        add_filter('option_active_plugins', [$this, 'handlePlugins']);
        add_filter('site_option_active_sitewide_plugins', [$this, 'handleNetworkPlugins']);
        add_filter('stylesheet_directory', [$this, 'handleTheme']);
        add_filter('template_directory', [$this, 'handleTheme']);
    }

    /**
     *  Make sure only WP Synchro is loaded
     */
    public function handlePlugins($plugins)
    {
        if (!is_array($plugins) || count($plugins) == 0) {
            return $plugins;
        }

        foreach ($plugins as $key => $plugin) {
            if (!in_array($plugin, $this->accepted_plugins_list)) {
                unset($plugins[$key]);
            }
        }
        return $plugins;
    }

    /**
     * Network activation stores plugin paths as keys and timestamps as values.
     */
    public function handleNetworkPlugins($plugins)
    {
        return is_array($plugins) ? array_intersect_key($plugins, array_flip($this->accepted_plugins_list)) : $plugins;
    }

    /**
     *  Make sure a empty theme is loaded
     */
    public function handleTheme()
    {
        $compat_theme_root = trailingslashit(dirname(__FILE__)) . "wpsynchro_compat_theme/";
        return $compat_theme_root;
    }
}
