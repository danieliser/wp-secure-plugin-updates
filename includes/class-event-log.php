<?php
/**
 * Small capped event log for update gate decisions.
 *
 * @package WSPU
 */

declare(strict_types=1);

namespace WSPU;

if (! defined('ABSPATH')) {
	exit;
}

final class Event_Log {
	private const OPTION = 'wspu_event_log';
	private const MAX_ITEMS = 30;

	/**
	 * Store a short event.
	 *
	 * @param string $level   Event level.
	 * @param string $message Human-readable message.
	 * @param array  $context Extra context.
	 */
	public static function add(string $level, string $message, array $context = array()): void {
		$events = self::all();
		array_unshift(
			$events,
			array(
				'time'    => current_time('mysql'),
				'level'   => sanitize_key($level),
				'message' => sanitize_text_field($message),
				'context' => array_map('sanitize_text_field', array_filter(array_map('strval', $context))),
			)
		);

		update_option(self::OPTION, array_slice($events, 0, self::MAX_ITEMS), false);
	}

	/**
	 * Get events.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function all(): array {
		$events = get_option(self::OPTION, array());

		return is_array($events) ? $events : array();
	}

	/**
	 * Clear all events.
	 */
	public static function clear(): void {
		delete_option(self::OPTION);
	}
}
