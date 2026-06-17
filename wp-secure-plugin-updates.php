<?php
/**
 * Plugin Name: Secure Plugin Updates Lab
 * Description: Experiments with delayed auto-updates, provider approval checks, and package integrity gates for WordPress plugin updates.
 * Version: 0.1.0
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Author: Secure Plugin Updates Lab
 * Text Domain: wp-secure-plugin-updates
 *
 * @package WSPU
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
	exit;
}

define('WSPU_VERSION', '0.1.0');
define('WSPU_PLUGIN_FILE', __FILE__);
define('WSPU_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('WSPU_PLUGIN_URL', plugin_dir_url(__FILE__));

require_once WSPU_PLUGIN_DIR . 'includes/class-event-log.php';
require_once WSPU_PLUGIN_DIR . 'includes/class-settings.php';
require_once WSPU_PLUGIN_DIR . 'includes/class-signature-verifier.php';
require_once WSPU_PLUGIN_DIR . 'includes/class-version-first-seen.php';
require_once WSPU_PLUGIN_DIR . 'includes/class-version-approval.php';
require_once WSPU_PLUGIN_DIR . 'includes/class-update-gatekeeper.php';
require_once WSPU_PLUGIN_DIR . 'includes/class-plugin.php';

register_activation_hook(
	__FILE__,
	static function (): void {
		\WSPU\Settings::activate();
	}
);

add_action(
	'plugins_loaded',
	static function (): void {
		\WSPU\Plugin::init();
	}
);
