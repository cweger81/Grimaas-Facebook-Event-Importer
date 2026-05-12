<?php
/**
 * Plugin Name: Grimaas Facebook Events
 * Plugin URI: https://grimaasbryggeri.no/
 * Description: Henter Facebook-events via Meta Graph API og viser dem med shortcode.
 * Version: 4.0.0
 * Author: Codex
 * License: GPL-2.0-or-later
 * Text Domain: grimaas-facebook-events
 * Requires PHP: 7.4
 */

if (! defined('ABSPATH')) {
	exit;
}

define('GRIMAAS_FACEBOOK_EVENTS_VERSION', '4.0.0');
define('GRIMAAS_FACEBOOK_EVENTS_FILE', __FILE__);
define('GRIMAAS_FACEBOOK_EVENTS_DIR', plugin_dir_path(__FILE__));
define('GRIMAAS_FACEBOOK_EVENTS_URL', plugin_dir_url(__FILE__));

require_once GRIMAAS_FACEBOOK_EVENTS_DIR . 'includes/class-grimaas-facebook-events-plugin.php';

Grimaas_Facebook_Events_Plugin::bootstrap();
