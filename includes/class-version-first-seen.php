<?php
/**
 * Tracks when this site first sees plugin update versions.
 *
 * @package WSPU
 */

declare(strict_types=1);

namespace WSPU;

if (! defined('ABSPATH')) {
	exit;
}

final class Version_First_Seen {
	private const OPTION = 'wspu_version_first_seen';

	private Settings $settings;

	public function __construct(Settings $settings) {
		$this->settings = $settings;
	}

	/**
	 * Register update detection hooks.
	 */
	public function hooks(): void {
		add_action('set_site_transient_update_plugins', array($this, 'record_update_plugins'), 10, 3);
		add_filter('site_transient_update_plugins', array($this, 'filter_update_plugins'));
		add_action('upgrader_process_complete', array($this, 'cleanup_after_upgrade'), 10, 2);
	}

	/**
	 * Record first-seen timestamps when WordPress detects available plugin updates.
	 *
	 * @param mixed  $value     Transient value.
	 * @param int    $expiration Expiration.
	 * @param string $transient Transient name.
	 */
	public function record_update_plugins($value, int $expiration = 0, string $transient = 'update_plugins'): void {
		if (! is_object($value) || empty($value->response) || ! is_array($value->response)) {
			$this->cleanup_installed_versions();
			return;
		}

		$ledger  = $this->ledger();
		$plugins = $this->installed_plugins();
		$changed = false;
		$now     = time();

		foreach ($plugins as $plugin_file => $plugin) {
			if (empty($plugin['Version'])) {
				continue;
			}

			if ($this->cleanup_plugin_versions($ledger, (string) $plugin_file, (string) $plugin['Version'])) {
				$changed = true;
			}
		}

		foreach ($value->response as $plugin_file => $item) {
			if (! is_object($item) || empty($item->new_version)) {
				continue;
			}

			$plugin_file     = (string) $plugin_file;
			$current_version = isset($plugins[$plugin_file]['Version']) ? (string) $plugins[$plugin_file]['Version'] : '';
			$new_version     = (string) $item->new_version;

			if ('' !== $current_version && version_compare($new_version, $current_version, '<=')) {
				continue;
			}

			$slug = $this->slug_from_item($item, $plugin_file);
			if ('' === $slug) {
				continue;
			}

			if (empty($ledger[$plugin_file]) || ! is_array($ledger[$plugin_file])) {
				$ledger[$plugin_file] = array(
					'slug'     => $slug,
					'versions' => array(),
				);
				$changed = true;
			}

			$ledger[$plugin_file]['slug'] = $slug;

			if (empty($ledger[$plugin_file]['versions'][$new_version])) {
				$ledger[$plugin_file]['versions'][$new_version] = array(
					'first_seen' => $now,
					'package'    => isset($item->package) ? esc_url_raw((string) $item->package) : '',
					'source'     => 'set_site_transient_update_plugins',
				);
				$changed = true;
			}
		}

		if ($changed) {
			$this->save_ledger($ledger);
		}
	}

	/**
	 * Offer the newest locally eligible version instead of the newest blocked version.
	 *
	 * @param mixed $transient update_plugins transient value.
	 * @return mixed
	 */
	public function filter_update_plugins($transient) {
		if (! $this->settings->bool('enabled') || 0 === $this->settings->int('defer_days') || ! is_object($transient) || empty($transient->response) || ! is_array($transient->response)) {
			return $transient;
		}

		$this->record_update_plugins($transient);

		$plugins = $this->installed_plugins();

		foreach ($transient->response as $plugin_file => $item) {
			if (! is_object($item) || empty($item->new_version) || empty($plugins[$plugin_file]['Version'])) {
				continue;
			}

			$eligible = $this->eligible_version(
				(string) $plugin_file,
				$this->slug_from_item($item, (string) $plugin_file),
				(string) $plugins[$plugin_file]['Version'],
				(string) $item->new_version,
				$this->settings->int('defer_days')
			);

			if (empty($eligible) || $eligible['version'] === (string) $item->new_version) {
				continue;
			}

			$replacement              = clone $item;
			$replacement->new_version = $eligible['version'];
			if (! empty($eligible['package'])) {
				$replacement->package = $eligible['package'];
			}

			$transient->response[$plugin_file] = $replacement;
		}

		return $transient;
	}

	/**
	 * Get first-seen metadata for a version.
	 *
	 * @return array{timestamp:int,date:string,method:string}|null
	 */
	public function get(string $slug, string $version, string $plugin_file = ''): ?array {
		$ledger = $this->ledger();
		$entry  = null;

		if ('' !== $plugin_file && ! empty($ledger[$plugin_file]['versions'][$version])) {
			$entry = $ledger[$plugin_file]['versions'][$version];
		} else {
			foreach ($ledger as $plugin_entry) {
				if (! is_array($plugin_entry) || ($plugin_entry['slug'] ?? '') !== $slug || empty($plugin_entry['versions'][$version])) {
					continue;
				}

				$entry = $plugin_entry['versions'][$version];
				break;
			}
		}

		if (! is_array($entry) || empty($entry['first_seen'])) {
			return null;
		}

		$timestamp = (int) $entry['first_seen'];

		return array(
			'timestamp' => $timestamp,
			'date'      => wp_date('Y-m-d H:i:s T', $timestamp),
			'method'    => __('Local first-seen update detection ledger', 'wp-secure-plugin-updates'),
		);
	}

	/**
	 * Clean old version records after upgrades complete.
	 *
	 * @param object $upgrader   Upgrader instance.
	 * @param array  $hook_extra Upgrader context.
	 */
	public function cleanup_after_upgrade($upgrader, array $hook_extra): void {
		if (($hook_extra['type'] ?? '') !== 'plugin') {
			return;
		}

		$this->cleanup_installed_versions();
	}

	/**
	 * Get the current ledger.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function ledger(): array {
		$ledger = get_option(self::OPTION, array());

		return is_array($ledger) ? $ledger : array();
	}

	/**
	 * Save the ledger.
	 *
	 * @param array<string,array<string,mixed>> $ledger Ledger data.
	 */
	private function save_ledger(array $ledger): void {
		update_option(self::OPTION, $ledger, false);
	}

	/**
	 * Remove stale records for installed plugin versions.
	 */
	private function cleanup_installed_versions(): void {
		$ledger  = $this->ledger();
		$plugins = $this->installed_plugins();
		$changed = false;

		foreach ($ledger as $plugin_file => $entry) {
			if (empty($plugins[$plugin_file]['Version'])) {
				unset($ledger[$plugin_file]);
				$changed = true;
				continue;
			}

			if ($this->cleanup_plugin_versions($ledger, (string) $plugin_file, (string) $plugins[$plugin_file]['Version'])) {
				$changed = true;
			}
		}

		if ($changed) {
			$this->save_ledger($ledger);
		}
	}

	/**
	 * Remove recorded versions below the installed version.
	 *
	 * @param array<string,array<string,mixed>> $ledger Ledger data.
	 */
	private function cleanup_plugin_versions(array &$ledger, string $plugin_file, string $current_version): bool {
		if (empty($ledger[$plugin_file]['versions']) || ! is_array($ledger[$plugin_file]['versions'])) {
			return false;
		}

		$changed = false;
		foreach (array_keys($ledger[$plugin_file]['versions']) as $version) {
			if (version_compare((string) $version, $current_version, '<=')) {
				unset($ledger[$plugin_file]['versions'][$version]);
				$changed = true;
			}
		}

		if (empty($ledger[$plugin_file]['versions'])) {
			unset($ledger[$plugin_file]);
			$changed = true;
		}

		return $changed;
	}

	/**
	 * Get the newest recorded version that has aged past the defer window.
	 *
	 * @return array{version:string,package:string}|null
	 */
	private function eligible_version(string $plugin_file, string $slug, string $current_version, string $offered_version, int $defer_days): ?array {
		$ledger = $this->ledger();
		$entry  = $ledger[$plugin_file] ?? null;

		if (! is_array($entry) && '' !== $slug) {
			foreach ($ledger as $candidate) {
				if (is_array($candidate) && ($candidate['slug'] ?? '') === $slug) {
					$entry = $candidate;
					break;
				}
			}
		}

		if (! is_array($entry) || empty($entry['versions']) || ! is_array($entry['versions'])) {
			return null;
		}

		$cutoff   = time() - ($defer_days * DAY_IN_SECONDS);
		$eligible = null;

		foreach ($entry['versions'] as $version => $meta) {
			if (version_compare((string) $version, $current_version, '<=') || version_compare((string) $version, $offered_version, '>')) {
				continue;
			}

			if (empty($meta['first_seen']) || (int) $meta['first_seen'] > $cutoff) {
				continue;
			}

			if (null === $eligible || version_compare((string) $version, $eligible['version'], '>')) {
				$eligible = array(
					'version' => (string) $version,
					'package' => isset($meta['package']) ? (string) $meta['package'] : '',
				);
			}
		}

		return $eligible;
	}

	/**
	 * Get installed plugin data.
	 *
	 * @return array<string,array<string,string>>
	 */
	private function installed_plugins(): array {
		if (! function_exists('get_plugins')) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		return get_plugins();
	}

	/**
	 * Resolve update item slug.
	 */
	private function slug_from_item(object $item, string $plugin_file): string {
		if (! empty($item->slug)) {
			return sanitize_key((string) $item->slug);
		}

		$dir = dirname($plugin_file);
		if ('.' !== $dir && '' !== $dir) {
			return sanitize_key($dir);
		}

		return sanitize_key(basename($plugin_file, '.php'));
	}
}
