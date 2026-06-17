<?php
/**
 * Update policy hooks.
 *
 * @package WSPU
 */

declare(strict_types=1);

namespace WSPU;

use WP_Error;

if (! defined('ABSPATH')) {
	exit;
}

final class Update_Gatekeeper {
	private Settings $settings;
	private Version_Approval $approval;
	private Signature_Verifier $verifier;
	private bool $denial_occurred = false;
	/** @var array<string,bool> */
	private array $registered_update_message_hooks = array();

	public function __construct(Settings $settings, Version_Approval $approval, Signature_Verifier $verifier) {
		$this->settings   = $settings;
		$this->approval   = $approval;
		$this->verifier   = $verifier;
	}

	/**
	 * Register update hooks.
	 */
	public function hooks(): void {
		add_filter('auto_update_plugin', array($this, 'filter_auto_update'), 20, 2);
		add_filter('upgrader_pre_download', array($this, 'pre_download'), 20, 4);
		add_action('admin_init', array($this, 'register_update_message_hooks'));
		add_filter('gettext', array($this, 'plugin_update_row_gettext'), 10, 3);
		add_filter('plugin_auto_update_setting_html', array($this, 'auto_update_setting_html'), 10, 3);
		add_filter('update_plugin_complete_actions', array($this, 'update_complete_actions'));
		add_filter('update_bulk_plugins_complete_actions', array($this, 'update_complete_actions'));
	}

	/**
	 * Defer plugin auto-updates based on release age.
	 *
	 * @param bool|null $update Whether WordPress would auto-update.
	 * @param object    $item   Update API item.
	 * @return bool|null
	 */
	public function filter_auto_update($update, $item) {
		if (! $this->settings->bool('enabled') || ! $update || ! is_object($item)) {
			return $update;
		}

		$slug    = $this->slug_from_item($item);
		$version = isset($item->new_version) ? (string) $item->new_version : '';

		if ('' === $slug || '' === $version) {
			return $update;
		}

		$approval = $this->approval->approve(
			$slug,
			$version,
			array(
				'operation'   => 'auto_update',
				'item'        => $item,
				'plugin_file' => ! empty($item->plugin) ? (string) $item->plugin : '',
			)
		);
		if (is_wp_error($approval)) {
			Event_Log::add('blocked', 'Auto-update blocked by version approval provider error.', array('slug' => $slug, 'version' => $version, 'error' => $approval->get_error_message()));
			return false;
		}

		if (empty($approval['approved'])) {
			Event_Log::add('blocked', 'Auto-update blocked by version approval provider.', $this->decision_context($slug, $version, $approval));
			return false;
		}

		return $update;
	}

	/**
	 * Run advisory and integrity checks before unzip.
	 *
	 * @param false|WP_Error|string $reply      Pre-download result.
	 * @param string                $package    Package URL.
	 * @param object                $upgrader   Upgrader instance.
	 * @param array<string,mixed>   $hook_extra Upgrader context.
	 * @return false|WP_Error|string
	 */
	public function pre_download($reply, $package, $upgrader, $hook_extra) {
		if (false !== $reply || ! $this->settings->bool('enabled') || ! is_string($package)) {
			return $reply;
		}

		$context = $this->package_context($package, is_array($hook_extra) ? $hook_extra : array());
		if (empty($context['slug']) || empty($context['version'])) {
			return $reply;
		}

		$slug    = $context['slug'];
		$version = $context['version'];

		$approval = $this->approval->approve(
			$slug,
			$version,
			array(
				'operation'  => 'package_install',
				'package'    => $package,
				'hook_extra' => $hook_extra,
				'item'       => $context['item'],
				'plugin_file' => $context['plugin_file'],
			)
		);

		if (is_wp_error($approval)) {
			$this->denial_occurred = true;
			Event_Log::add('blocked', 'Version approval provider failed closed.', array('slug' => $slug, 'version' => $version, 'error' => $approval->get_error_message()));
			return $approval;
		}

		if (empty($approval['approved'])) {
			$this->denial_occurred = true;
			Event_Log::add('blocked', 'Version approval provider blocked package installation.', $this->decision_context($slug, $version, $approval));
			return new WP_Error('wspu_version_not_approved', esc_html((string) ($approval['message'] ?? __('This plugin version was not approved for installation.', 'wp-secure-plugin-updates'))));
		}

		Event_Log::add('info', 'Version approval providers allowed package installation.', array('slug' => $slug, 'version' => $version));

		if (! $this->verifier->enabled()) {
			return $reply;
		}

		if (! function_exists('download_url')) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$download = download_url($package, 300);
		if (is_wp_error($download)) {
			Event_Log::add('blocked', 'Package download failed before integrity verification.', array('slug' => $slug, 'version' => $version, 'error' => $download->get_error_message()));
			return $download;
		}

		$verified = $this->verifier->verify_package((string) $download, $slug, $version);
		if (is_wp_error($verified)) {
			$this->denial_occurred = true;
			@unlink((string) $download);
			Event_Log::add('blocked', 'Package integrity verification blocked installation.', array('slug' => $slug, 'version' => $version, 'error' => $verified->get_error_message()));
			return $verified;
		}

		Event_Log::add('info', 'Package integrity verification allowed installation.', compact('slug', 'version'));

		return (string) $download;
	}

	/**
	 * Resolve package slug and version from updater context.
	 *
	 * @param array<string,mixed> $hook_extra Upgrader context.
	 * @return array{slug:string,version:string,item:?object,plugin_file:string}
	 */
	private function package_context(string $package, array $hook_extra): array {
		$plugin_file = isset($hook_extra['plugin']) ? (string) $hook_extra['plugin'] : '';
		$slug        = $plugin_file ? $this->slug_from_plugin_file($plugin_file) : '';
		$version     = '';
		$update      = null;

		if ($plugin_file) {
			$update = $this->update_item_for_plugin($plugin_file);
			if ($update) {
				$slug    = $this->slug_from_item($update) ?: $slug;
				$version = isset($update->new_version) ? (string) $update->new_version : '';
			}
		}

		if ('' === $slug || '' === $version) {
			$parsed = $this->parse_wordpress_org_package($package);
			$slug   = $slug ?: $parsed['slug'];
			$version = $version ?: $parsed['version'];
		}

		return array(
			'slug'    => sanitize_key($slug),
			'version' => sanitize_text_field($version),
			'item'    => $update,
			'plugin_file' => $plugin_file,
		);
	}

	/**
	 * Get update item for a plugin file.
	 */
	private function update_item_for_plugin(string $plugin_file): ?object {
		$updates = get_site_transient('update_plugins');
		if (! is_object($updates) || empty($updates->response[$plugin_file]) || ! is_object($updates->response[$plugin_file])) {
			return null;
		}

		return $updates->response[$plugin_file];
	}

	/**
	 * Parse downloads.wordpress.org plugin package URLs.
	 *
	 * @return array{slug:string,version:string}
	 */
	private function parse_wordpress_org_package(string $package): array {
		$path = (string) wp_parse_url($package, PHP_URL_PATH);
		if (! preg_match('#/plugin/([^/]+)\.zip$#', $path, $match)) {
			return array('slug' => '', 'version' => '');
		}

		$file = $match[1];
		if (preg_match('/^(.+?)\.([0-9][A-Za-z0-9._-]*)$/', $file, $parts)) {
			return array(
				'slug'    => $parts[1],
				'version' => $parts[2],
			);
		}

		return array(
			'slug'    => $file,
			'version' => '',
		);
	}

	/**
	 * Add Secure Updates footer actions after a denied plugin update.
	 *
	 * @param array<string,string> $actions Existing update actions.
	 * @return array<string,string>
	 */
	public function update_complete_actions(array $actions): array {
		if (! $this->denial_occurred || ! current_user_can('manage_options')) {
			return $actions;
		}

		$actions['wspu_settings'] = sprintf(
			'<a href="%s" target="_parent">%s</a>',
			esc_url(Settings::page_url('wspu-settings')),
			esc_html__('Review Secure Updates settings', 'wp-secure-plugin-updates')
		);

		$actions['wspu_decision_log'] = sprintf(
			'<a href="%s" target="_parent">%s</a>',
			esc_url(Settings::page_url('wspu-decision-log')),
			esc_html__('View Secure Updates decision log', 'wp-secure-plugin-updates')
		);

		return $actions;
	}

	/**
	 * Add Secure Updates delay status to the plugin auto-update column.
	 *
	 * @param string              $html        Existing column HTML.
	 * @param string              $plugin_file Plugin basename.
	 * @param array<string,mixed> $plugin_data Plugin data.
	 */
	public function auto_update_setting_html(string $html, string $plugin_file, array $plugin_data): string {
		if (! $this->settings->bool('enabled')) {
			return $html;
		}

		$updates = get_site_transient('update_plugins');
		if (! is_object($updates) || empty($updates->response[$plugin_file]) || ! is_object($updates->response[$plugin_file])) {
			return $html;
		}

		if (! empty($plugin_data['update']) && is_object($plugin_data['update'])) {
			$item = $plugin_data['update'];
		} elseif (! empty($plugin_data['new_version'])) {
			$item = (object) $plugin_data;
		} else {
			return $html;
		}

		$message = $this->update_status_message($plugin_file, $item, 'auto_update_column');

		if ('' === $message) {
			return $html;
		}

		return $html . sprintf(
			'<div class="auto-update-time wspu-auto-update-delay">%s</div>',
			esc_html($message)
		);
	}

	/**
	 * Register update-row message hooks for plugins with available updates.
	 */
	public function register_update_message_hooks(): void {
		if (! $this->settings->bool('enabled') || 0 === $this->settings->int('defer_days')) {
			return;
		}

		$updates = get_site_transient('update_plugins');
		if (! is_object($updates) || empty($updates->response) || ! is_array($updates->response)) {
			return;
		}

		foreach (array_keys($updates->response) as $plugin_file) {
			$plugin_file = (string) $plugin_file;
			if (isset($this->registered_update_message_hooks[$plugin_file])) {
				continue;
			}

			add_action("in_plugin_update_message-{$plugin_file}", array($this, 'plugin_update_message'), 10, 2);
			$this->registered_update_message_hooks[$plugin_file] = true;
		}
	}

	/**
	 * Make WordPress' package-empty update-row copy less terminal when Secure Updates will add context.
	 *
	 * @param string $translation Translated text.
	 * @param string $text        Original text.
	 * @param string $domain      Text domain.
	 */
	public function plugin_update_row_gettext(string $translation, string $text, string $domain): string {
		if (! is_admin() || 'default' !== $domain || ! $this->settings->bool('enabled') || 0 === $this->settings->int('defer_days')) {
			return $translation;
		}

		$screen = function_exists('get_current_screen') ? get_current_screen() : null;
		if (is_object($screen) && ! in_array($screen->id, array('plugins', 'plugins-network'), true)) {
			return $translation;
		}

		if ('There is a new version of %1$s available. <a href="%2$s" %3$s>View version %4$s details</a>. <em>Automatic update is unavailable for this plugin.</em>' !== $text) {
			return $translation;
		}

		return 'There is a new version of %1$s available. <a href="%2$s" %3$s>View version %4$s details</a>.';
	}

	/**
	 * Add Secure Updates status to plugin update rows.
	 *
	 * @param array<string,mixed> $plugin_data Plugin metadata.
	 * @param object              $response    Update API response item.
	 */
	public function plugin_update_message(array $plugin_data, object $response): void {
		$plugin_file = ! empty($response->plugin) ? (string) $response->plugin : '';

		if ('' === $plugin_file && ! empty($plugin_data['plugin'])) {
			$plugin_file = (string) $plugin_data['plugin'];
		}

		if ('' === $plugin_file) {
			return;
		}

		$message = $this->update_status_message($plugin_file, $response, 'update_row');
		if ('' === $message) {
			return;
		}

		printf(' <span class="wspu-plugin-update-message">%s</span>', esc_html($message));
	}

	/**
	 * Build a user-facing Secure Updates status for an available plugin update.
	 */
	private function update_status_message(string $plugin_file, object $item, string $surface): string {
		$slug    = $this->slug_from_item($item) ?: $this->slug_from_plugin_file($plugin_file);
		$version = isset($item->new_version) ? (string) $item->new_version : '';

		if ('' === $slug || '' === $version) {
			return '';
		}

		$decision = $this->approval->release_age_provider(
			$slug,
			$version,
			array(
				'operation'   => $surface,
				'item'        => $item,
				'plugin_file' => $plugin_file,
			)
		);

		if ('disabled' === ($decision['reason'] ?? '')) {
			return '';
		}

		if (empty($decision['approved'])) {
			if (! empty($decision['eligible_on_date'])) {
				if ('update_row' === $surface) {
					return sprintf(
						/* translators: 1: Plugin version, 2: Date when delayed installation becomes eligible. */
						__('Secure Updates is delaying installation of version %1$s until %2$s.', 'wp-secure-plugin-updates'),
						$version,
						$this->format_display_date((string) $decision['eligible_on_date'])
					);
				}

				return sprintf(
					/* translators: 1: Plugin version, 2: Date when delayed update becomes eligible. */
					__('Secure Updates will allow version %1$s on %2$s.', 'wp-secure-plugin-updates'),
					$version,
					$this->format_display_date((string) $decision['eligible_on_date'])
				);
			}

			return sprintf(
				/* translators: %s: Plugin version. */
				__('Secure Updates is waiting for a release date before allowing version %s.', 'wp-secure-plugin-updates'),
				$version
			);
		}

		if ('update_row' === $surface) {
			return sprintf(
				/* translators: %s: Plugin version. */
				__('Secure Updates allows installation of version %s now.', 'wp-secure-plugin-updates'),
				$version
			);
		}

		return sprintf(
			/* translators: %s: Plugin version. */
			__('Secure Updates allows version %s now.', 'wp-secure-plugin-updates'),
			$version
		);
	}

	/**
	 * Format a machine date for admin display.
	 */
	private function format_display_date(string $date): string {
		$timestamp = strtotime($date);

		if (! $timestamp) {
			return $date;
		}

		return wp_date(
			sprintf(
				/* translators: 1: Date format, 2: Time format. */
				_x('%1$s \\a\\t %2$s', 'date and time format', 'wp-secure-plugin-updates'),
				get_option('date_format'),
				get_option('time_format')
			),
			$timestamp
		);
	}

	/**
	 * Build event-log context for approval decisions.
	 *
	 * @param array<string,mixed> $approval Provider decision.
	 * @return array<string,string>
	 */
	private function decision_context(string $slug, string $version, array $approval): array {
		$context = array(
			'slug'     => $slug,
			'version'  => $version,
			'provider' => (string) ($approval['provider'] ?? ''),
			'reason'   => (string) ($approval['reason'] ?? ''),
		);

		foreach ((array) ($approval['details'] ?? array()) as $key => $value) {
			if (is_scalar($value)) {
				$context[(string) $key] = (string) $value;
			}
		}

		return $context;
	}

	/**
	 * Slug from update API item.
	 */
	private function slug_from_item(object $item): string {
		if (! empty($item->slug)) {
			return sanitize_key((string) $item->slug);
		}

		if (! empty($item->plugin)) {
			return $this->slug_from_plugin_file((string) $item->plugin);
		}

		return '';
	}

	/**
	 * Slug from plugin basename.
	 */
	private function slug_from_plugin_file(string $plugin_file): string {
		$dir = dirname($plugin_file);

		if ('.' !== $dir && '' !== $dir) {
			return sanitize_key($dir);
		}

		return sanitize_key(basename($plugin_file, '.php'));
	}
}
