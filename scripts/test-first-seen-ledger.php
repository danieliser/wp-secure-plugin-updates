<?php
/**
 * Smoke tests for the local first-seen update ledger.
 *
 * Run with:
 * npm run test:first-seen
 *
 * @package WSPU
 */

if (! defined('ABSPATH')) {
	exit;
}

if (! class_exists('\WSPU\Version_First_Seen')) {
	throw new RuntimeException('Secure Plugin Updates Lab is not active.');
}

$original_settings = get_option(\WSPU\Settings::OPTION, \WSPU\Settings::defaults());
$original_ledger   = get_option('wspu_version_first_seen', null);
$had_ledger        = false !== $original_ledger;

/**
 * Assert test condition.
 */
function wspu_smoke_assert(bool $condition, string $message): void {
	if (! $condition) {
		throw new RuntimeException($message);
	}
}

/**
 * Build a fake update_plugins transient with one plugin update.
 */
function wspu_fake_update(string $version, string $plugin_file): object {
	return (object) array(
		'response' => array(
			$plugin_file => (object) array(
				'slug'        => 'hello-dolly',
				'plugin'      => $plugin_file,
				'new_version' => $version,
				'package'     => sprintf('https://downloads.wordpress.org/plugin/hello-dolly.%s.zip', $version),
			),
		),
	);
}

try {
	$settings                = \WSPU\Settings::defaults();
	$settings['defer_days'] = 10;
	update_option(\WSPU\Settings::OPTION, $settings, false);
	delete_option('wspu_version_first_seen');

	if (! function_exists('get_plugins')) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	$plugins = get_plugins();
	$hello_plugin_file = null;
	foreach ($plugins as $plugin_file => $plugin) {
		if (isset($plugin['Name']) && false !== stripos((string) $plugin['Name'], 'Hello Dolly')) {
			$hello_plugin_file = (string) $plugin_file;
			break;
		}
	}

	wspu_smoke_assert(null !== $hello_plugin_file, 'Expected Hello Dolly to be installed in the test environment.');

	$settings_obj = new \WSPU\Settings();
	$tracker      = new \WSPU\Version_First_Seen($settings_obj);

	// First time seeing a version creates the ledger entry.
	$tracker->record_update_plugins(wspu_fake_update('99.0.1', $hello_plugin_file));
	$ledger = get_option('wspu_version_first_seen');
	wspu_smoke_assert(isset($ledger[$hello_plugin_file]['versions']['99.0.1']['first_seen']), 'Expected 99.0.1 first-seen timestamp to be recorded.');

	// Repeated daily checks for the same version do not reset the original timestamp.
	$original_first_seen = (int) $ledger[$hello_plugin_file]['versions']['99.0.1']['first_seen'];
	$ledger[$hello_plugin_file]['versions']['99.0.1']['first_seen'] = $original_first_seen - HOUR_IN_SECONDS;
	update_option('wspu_version_first_seen', $ledger, false);
	$tracker->record_update_plugins(wspu_fake_update('99.0.1', $hello_plugin_file));
	$ledger = get_option('wspu_version_first_seen');
	wspu_smoke_assert((int) $ledger[$hello_plugin_file]['versions']['99.0.1']['first_seen'] === $original_first_seen - HOUR_IN_SECONDS, 'Expected repeated detection to preserve the first-seen timestamp.');

	// Rolling update behavior: newest blocked offer rewrites to newest eligible recorded version.
	$ledger = array(
		$hello_plugin_file => array(
			'slug'     => 'hello-dolly',
			'versions' => array(
				'99.0.1' => array(
					'first_seen' => time() - 11 * DAY_IN_SECONDS,
					'package'    => 'https://downloads.wordpress.org/plugin/hello-dolly.99.0.1.zip',
				),
				'99.0.2' => array(
					'first_seen' => time(),
					'package'    => 'https://downloads.wordpress.org/plugin/hello-dolly.99.0.2.zip',
				),
			),
		),
	);
	update_option('wspu_version_first_seen', $ledger, false);
	$filtered = $tracker->filter_update_plugins(wspu_fake_update('99.0.2', $hello_plugin_file));
	wspu_smoke_assert('99.0.1' === $filtered->response[$hello_plugin_file]->new_version, 'Expected offered 99.0.2 to roll back to eligible 99.0.1.');
	wspu_smoke_assert(str_contains($filtered->response[$hello_plugin_file]->package, '99.0.1.zip'), 'Expected rewritten offer to use the 99.0.1 package URL.');

	// Release-age approval uses local first-seen metadata as its date source.
	$approval = new \WSPU\Version_Approval($settings_obj, $tracker);
	$blocked  = $approval->approve('hello-dolly', '99.0.2', array('plugin_file' => $hello_plugin_file));
	wspu_smoke_assert(empty($blocked['approved']), 'Expected 99.0.2 to be blocked while inside the local first-seen defer window.');
	wspu_smoke_assert('Local first-seen update detection ledger' === ($blocked['details']['date_detection_method'] ?? ''), 'Expected local first-seen ledger to be the date detection method.');

	$ledger[$hello_plugin_file]['versions']['99.0.2']['first_seen'] = time() - 11 * DAY_IN_SECONDS;
	update_option('wspu_version_first_seen', $ledger, false);
	$allowed = $approval->approve('hello-dolly', '99.0.2', array('plugin_file' => $hello_plugin_file));
	wspu_smoke_assert(! empty($allowed['approved']), 'Expected 99.0.2 to be approved after its local first-seen defer window.');

	// Cleanup removes records at or below the installed version and keeps future versions.
	$hello_current_version = isset($plugins[$hello_plugin_file]['Version']) ? (string) $plugins[$hello_plugin_file]['Version'] : '1.7.2';
	$hello_future_version  = $hello_current_version . '.1';
	$ledger = array(
		$hello_plugin_file => array(
			'slug'     => 'hello-dolly',
			'versions' => array(
				'0.0.1'                 => array('first_seen' => time() - 20 * DAY_IN_SECONDS),
				$hello_current_version  => array('first_seen' => time() - 19 * DAY_IN_SECONDS),
				$hello_future_version   => array('first_seen' => time() - 18 * DAY_IN_SECONDS),
			),
		),
	);
	update_option('wspu_version_first_seen', $ledger, false);
	$tracker->record_update_plugins((object) array('response' => array()));
	$ledger = get_option('wspu_version_first_seen');
	wspu_smoke_assert(! isset($ledger[$hello_plugin_file]['versions']['0.0.1']), 'Expected version below installed Hello Dolly to be purged.');
	wspu_smoke_assert(! isset($ledger[$hello_plugin_file]['versions'][$hello_current_version]), 'Expected installed Hello Dolly version to be purged.');
	wspu_smoke_assert(isset($ledger[$hello_plugin_file]['versions'][$hello_future_version]), 'Expected future Hello Dolly version to remain in the ledger.');

	echo "First-seen ledger smoke test passed.\n";
} finally {
	if (false === $original_settings) {
		delete_option(\WSPU\Settings::OPTION);
	} else {
		update_option(\WSPU\Settings::OPTION, $original_settings, false);
	}

	if ($had_ledger) {
		update_option('wspu_version_first_seen', $original_ledger, false);
	} else {
		delete_option('wspu_version_first_seen');
	}
}
