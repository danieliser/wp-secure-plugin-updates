<?php
/**
 * Manifest-backed package hash and author signature verification.
 *
 * @package WSPU
 */

declare(strict_types=1);

namespace WSPU;

use WP_Error;

if (! defined('ABSPATH')) {
	exit;
}

final class Signature_Verifier {
	private Settings $settings;

	public function __construct(Settings $settings) {
		$this->settings = $settings;
	}

	/**
	 * Verify a downloaded package before WordPress unzips it.
	 */
	public function verify_package(string $package_file, string $slug, string $version) {
		$assertion = $this->get_assertion($slug, $version);

		if (is_wp_error($assertion)) {
			return $assertion;
		}

		if (empty($assertion)) {
			if ($this->settings->bool('integrity_fail_closed')) {
				return new WP_Error('wspu_integrity_missing', __('No integrity manifest entry exists for this plugin version.', 'wp-secure-plugin-updates'));
			}

			return true;
		}

		$hash = hash_file('sha256', $package_file);

		if ($this->settings->bool('hash_enabled')) {
			$expected_hash = strtolower((string) ($assertion['sha256'] ?? ''));
			if ('' === $expected_hash) {
				return $this->missing_or_open('wspu_hash_missing', __('Manifest entry does not include a SHA-256 hash.', 'wp-secure-plugin-updates'));
			}

			if (! hash_equals($expected_hash, strtolower((string) $hash))) {
				return new WP_Error('wspu_hash_mismatch', __('Package SHA-256 does not match the integrity manifest.', 'wp-secure-plugin-updates'));
			}
		}

		if ($this->settings->bool('signature_enabled')) {
			$result = $this->verify_signature($assertion, $slug, $version, (string) $hash);
			if (is_wp_error($result)) {
				return $result;
			}
		}

		return true;
	}

	/**
	 * Determine whether any integrity feature needs package interception.
	 */
	public function enabled(): bool {
		return $this->settings->bool('hash_enabled') || $this->settings->bool('signature_enabled');
	}

	/**
	 * Get manifest assertion for a plugin version.
	 *
	 * @return array<string,mixed>|WP_Error|null
	 */
	private function get_assertion(string $slug, string $version) {
		$manifest = $this->manifest();

		if (is_wp_error($manifest)) {
			return $manifest;
		}

		if (! isset($manifest['plugins'][$slug]) || ! is_array($manifest['plugins'][$slug])) {
			return null;
		}

		$plugin = $manifest['plugins'][$slug];
		if (! isset($plugin['versions'][$version]) || ! is_array($plugin['versions'][$version])) {
			return null;
		}

		$assertion = $plugin['versions'][$version];
		if (isset($plugin['publicKeys']) && is_array($plugin['publicKeys'])) {
			$assertion['_publicKeys'] = $plugin['publicKeys'];
		}

		return $assertion;
	}

	/**
	 * Fetch and cache manifest.
	 *
	 * @return array<string,mixed>|WP_Error
	 */
	private function manifest() {
		$url = $this->settings->string('manifest_url');

		if ('' === $url) {
			if ($this->settings->bool('integrity_fail_closed')) {
				return new WP_Error('wspu_manifest_missing', __('Integrity manifest URL is required by fail-closed policy.', 'wp-secure-plugin-updates'));
			}

			return array();
		}

		$cache_key = 'wspu_manifest_' . md5($url);
		$cached    = get_site_transient($cache_key);

		if (is_array($cached)) {
			return $cached;
		}

		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 12,
				'headers' => array(
					'Accept' => 'application/json',
				),
			)
		);

		if (is_wp_error($response)) {
			return $this->manifest_failure($response->get_error_message());
		}

		$status = wp_remote_retrieve_response_code($response);
		$body   = json_decode(wp_remote_retrieve_body($response), true);

		if ($status < 200 || $status >= 300 || ! is_array($body)) {
			return $this->manifest_failure(sprintf('Manifest returned HTTP %d or invalid JSON.', $status));
		}

		set_site_transient($cache_key, $body, 10 * MINUTE_IN_SECONDS);

		return $body;
	}

	/**
	 * Verify an Ed25519 author signature.
	 *
	 * @param array<string,mixed> $assertion Manifest entry.
	 */
	private function verify_signature(array $assertion, string $slug, string $version, string $hash) {
		if (! function_exists('sodium_crypto_sign_verify_detached')) {
			return new WP_Error('wspu_sodium_missing', __('PHP sodium support is required for Ed25519 signature verification.', 'wp-secure-plugin-updates'));
		}

		$key_id     = (string) ($assertion['publicKeyId'] ?? '');
		$signature  = (string) ($assertion['signature'] ?? '');
		$public_key = '';

		if ('' !== $key_id && isset($assertion['_publicKeys'][$key_id])) {
			$public_key = (string) $assertion['_publicKeys'][$key_id];
		}

		if ('' === $signature || '' === $public_key) {
			return $this->missing_or_open('wspu_signature_missing', __('Manifest entry does not include signature material.', 'wp-secure-plugin-updates'));
		}

		$message = $slug . '|' . $version . '|' . strtolower($hash);
		$valid   = sodium_crypto_sign_verify_detached(
			(string) base64_decode($signature, true),
			$message,
			(string) base64_decode($public_key, true)
		);

		if (! $valid) {
			return new WP_Error('wspu_signature_invalid', __('Package author signature is invalid.', 'wp-secure-plugin-updates'));
		}

		return true;
	}

	/**
	 * Convert missing manifest fields into an error or soft pass.
	 */
	private function missing_or_open(string $code, string $message) {
		if ($this->settings->bool('integrity_fail_closed')) {
			return new WP_Error($code, $message);
		}

		return true;
	}

	/**
	 * Handle manifest failure according to policy.
	 */
	private function manifest_failure(string $message) {
		if ($this->settings->bool('integrity_fail_closed')) {
			return new WP_Error('wspu_manifest_unavailable', $message);
		}

		return array();
	}
}
