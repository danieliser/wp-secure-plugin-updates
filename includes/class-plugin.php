<?php
/**
 * Main plugin coordinator.
 *
 * @package WSPU
 */

declare(strict_types=1);

namespace WSPU;

if (! defined('ABSPATH')) {
	exit;
}

final class Plugin {
	/**
	 * Bootstrap the lab.
	 */
	public static function init(): void {
		$settings = new Settings();
		$settings->hooks();

		$first_seen = new Version_First_Seen($settings);
		$first_seen->hooks();

		$approval = new Version_Approval(
			$settings,
			$first_seen
		);

		$gatekeeper = new Update_Gatekeeper(
			$settings,
			$approval,
			new Signature_Verifier($settings)
		);
		$gatekeeper->hooks();
	}
}
