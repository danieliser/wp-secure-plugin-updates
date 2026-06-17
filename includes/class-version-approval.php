<?php
/**
 * Version approval provider pipeline.
 *
 * @package WSPU
 */

declare(strict_types=1);

namespace WSPU;

use WP_Error;

if (! defined('ABSPATH')) {
	exit;
}

final class Version_Approval {
	private Settings $settings;
	private Version_First_Seen $first_seen;

	public function __construct(Settings $settings, Version_First_Seen $first_seen) {
		$this->settings   = $settings;
		$this->first_seen = $first_seen;
	}

	/**
	 * Ask registered providers whether a plugin version may be installed.
	 *
	 * Providers may be callables or objects with a check_plugin_version method.
	 * Each provider returns:
	 * - approved: bool
	 * - provider: string
	 * - reason/message: optional strings
	 *
	 * @param array<string,mixed> $context Update or install context.
	 * @return array<string,mixed>|WP_Error
	 */
	public function approve(string $slug, string $version, array $context = array()) {
		$providers = $this->providers();
		$decisions = array();

		foreach ($providers as $provider) {
			$decision = $this->call_provider($provider, $slug, $version, $context);

			if (is_wp_error($decision)) {
				return $decision;
			}

			if (! is_array($decision)) {
				continue;
			}

			$decision = array_merge(
				array(
					'approved' => true,
					'provider' => $this->provider_name($provider),
					'reason'   => 'approved',
				),
				$decision
			);

			$decisions[] = $decision;

			if (empty($decision['approved'])) {
				return array(
					'approved'  => false,
					'provider'  => sanitize_key((string) $decision['provider']),
					'reason'    => sanitize_text_field((string) $decision['reason']),
					'message'   => sanitize_text_field((string) ($decision['message'] ?? 'Version approval provider blocked this package.')),
					'details'   => $this->decision_details($decision),
					'decisions' => $decisions,
				);
			}
		}

		return array(
			'approved'  => true,
			'provider'  => 'all',
			'reason'    => 'approved',
			'message'   => __('All version approval providers allowed this package.', 'wp-secure-plugin-updates'),
			'decisions' => $decisions,
		);
	}

	/**
	 * Registered approval providers.
	 *
	 * @return array<int,mixed>
	 */
	private function providers(): array {
		$providers = array(
			array($this, 'release_age_provider'),
		);

		/**
		 * Filter version approval providers.
		 *
		 * Provider callbacks receive ($slug, $version, $context) and return an
		 * array with approved/provider/reason/message keys or WP_Error.
		 *
		 * @param array<int,mixed> $providers Providers.
		 * @param Settings         $settings  Lab settings.
		 */
		$providers = apply_filters('wspu_version_approval_providers', $providers, $this->settings);

		return is_array($providers) ? $providers : array();
	}

	/**
	 * Built-in provider that blocks versions inside the defer window.
	 *
	 * @param array<string,mixed> $context Update or install context.
	 * @return array<string,mixed>
	 */
	public function release_age_provider(string $slug, string $version, array $context = array()): array {
		$defer_days = $this->settings->int('defer_days');
		if (0 === $defer_days) {
			return array(
				'approved' => true,
				'provider' => 'release_age',
				'reason'   => 'disabled',
			);
		}

		$release     = $this->release_metadata($slug, $version, $context);
		$released_at = (int) $release['timestamp'];

		if (! $released_at) {
			return array(
				'approved'              => ! $this->settings->bool('unknown_age_blocks'),
				'provider'              => 'release_age',
				'reason'                => 'unknown_age',
				'message'               => __('Release age could not be determined.', 'wp-secure-plugin-updates'),
				'detected_version_date' => __('Unknown', 'wp-secure-plugin-updates'),
				'date_detection_method' => $release['method'],
				'date_detection_status' => 'unavailable',
				'defer_window_days'     => $defer_days,
			);
		}

		$age_days = (int) floor((time() - $released_at) / DAY_IN_SECONDS);
		if ($age_days < $defer_days) {
			return array(
				'approved'              => false,
				'provider'              => 'release_age',
				'reason'                => 'inside_defer_window',
				'message'               => __('Target version is too new for the configured defer window.', 'wp-secure-plugin-updates'),
				'detected_version_date' => $release['date'],
				'date_detection_method' => $release['method'],
				'version_age_days'      => $age_days,
				'defer_window_days'     => $defer_days,
				'eligible_on_date'      => wp_date('Y-m-d H:i:s T', $released_at + ($defer_days * DAY_IN_SECONDS)),
			);
		}

		return array(
			'approved'              => true,
			'provider'              => 'release_age',
			'reason'                => 'old_enough',
			'detected_version_date' => $release['date'],
			'date_detection_method' => $release['method'],
			'version_age_days'      => $age_days,
			'defer_window_days'     => $defer_days,
			'eligible_on_date'      => wp_date('Y-m-d H:i:s T', $released_at + ($defer_days * DAY_IN_SECONDS)),
		);
	}

	/**
	 * Determine release date metadata from available update sources.
	 *
	 * @param array<string,mixed> $context Update or install context.
	 * @return array{timestamp:int,date:string,method:string}
	 */
	private function release_metadata(string $slug, string $version, array $context): array {
		$context_timestamp = $this->timestamp_from_context($context);
		$plugin_file       = isset($context['plugin_file']) ? (string) $context['plugin_file'] : '';

		if ($context_timestamp) {
			return array(
				'timestamp' => $context_timestamp,
				'date'      => wp_date('Y-m-d H:i:s T', $context_timestamp),
				'method'    => __('WordPress update API item date field', 'wp-secure-plugin-updates'),
			);
		}

		$wporg = $this->wordpress_org_release_metadata($slug, $version);
		if (null !== $wporg) {
			return $wporg;
		}

		$first_seen = $this->first_seen->get($slug, $version, $plugin_file);
		if (null !== $first_seen) {
			return $first_seen;
		}

		return array(
			'timestamp' => 0,
			'date'      => __('Unknown', 'wp-secure-plugin-updates'),
			'method'    => __('No exact upstream date or local first-seen record available', 'wp-secure-plugin-updates'),
		);
	}

	/**
	 * Determine release date metadata from WordPress.org when it matches the exact version.
	 *
	 * @return array{timestamp:int,date:string,method:string}|null
	 */
	private function wordpress_org_release_metadata(string $slug, string $version): ?array {
		$cache_key = 'wspu_release_' . md5($slug . '|' . $version);
		$cached    = get_site_transient($cache_key);

		if (is_array($cached) && isset($cached['timestamp'], $cached['method'])) {
			return array(
				'timestamp' => (int) $cached['timestamp'],
				'date'      => ! empty($cached['date']) ? (string) $cached['date'] : wp_date('Y-m-d H:i:s T', (int) $cached['timestamp']),
				'method'    => (string) $cached['method'],
			);
		}

		if (! function_exists('plugins_api')) {
			require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		}

		$info = plugins_api(
			'plugin_information',
			array(
				'slug'   => $slug,
				'fields' => array(
					'sections'      => false,
					'tags'          => false,
					'compatibility' => false,
					'last_updated'  => true,
				),
			)
		);

		if (is_wp_error($info) || ! is_object($info) || empty($info->last_updated)) {
			return null;
		}

		$wporg_version = isset($info->version) ? (string) $info->version : '';
		if ('' === $wporg_version || ! version_compare($wporg_version, $version, '=')) {
			return null;
		}

		$timestamp = strtotime((string) $info->last_updated);
		if (! $timestamp) {
			return null;
		}

		$release = array(
			'timestamp' => (int) $timestamp,
			'date'      => wp_date('Y-m-d H:i:s T', (int) $timestamp),
			'method'    => __('WordPress.org Plugins API plugin_information.last_updated', 'wp-secure-plugin-updates'),
		);

		set_site_transient($cache_key, $release, 6 * HOUR_IN_SECONDS);

		return $release;
	}

	/**
	 * Call a provider safely.
	 *
	 * @param mixed               $provider Provider callback or object.
	 * @param array<string,mixed> $context  Update or install context.
	 */
	private function call_provider($provider, string $slug, string $version, array $context) {
		if (is_callable($provider)) {
			return call_user_func($provider, $slug, $version, $context);
		}

		if (is_object($provider) && method_exists($provider, 'check_plugin_version')) {
			return $provider->check_plugin_version($slug, $version, $context);
		}

		return new WP_Error('wspu_invalid_provider', __('A version approval provider is not callable.', 'wp-secure-plugin-updates'));
	}

	/**
	 * Extract useful scalar details from a provider decision.
	 *
	 * @param array<string,mixed> $decision Provider decision.
	 * @return array<string,string>
	 */
	private function decision_details(array $decision): array {
		$skip    = array('approved', 'provider', 'reason', 'message', 'vulnerabilities', 'blocking', 'decisions');
		$details = array();

		foreach ($decision as $key => $value) {
			if (in_array($key, $skip, true) || is_array($value) || is_object($value)) {
				continue;
			}

			$details[sanitize_key((string) $key)] = sanitize_text_field((string) $value);
		}

		return $details;
	}

	/**
	 * Best-effort release timestamp from update context before falling back to WordPress.org.
	 *
	 * @param array<string,mixed> $context Update or install context.
	 */
	private function timestamp_from_context(array $context): int {
		$item = $context['item'] ?? null;

		if (! is_object($item)) {
			return 0;
		}

		foreach (array('last_updated', 'lastUpdate', 'released_at', 'release_date') as $field) {
			if (empty($item->{$field})) {
				continue;
			}

			$timestamp = strtotime((string) $item->{$field});
			if ($timestamp) {
				return (int) $timestamp;
			}
		}

		return 0;
	}

	/**
	 * Best-effort provider name.
	 *
	 * @param mixed $provider Provider callback or object.
	 */
	private function provider_name($provider): string {
		if (is_object($provider)) {
			return sanitize_key(get_class($provider));
		}

		if (is_array($provider) && isset($provider[1])) {
			return sanitize_key((string) $provider[1]);
		}

		return 'provider';
	}
}
