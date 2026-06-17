<?php
/**
 * Admin settings screen.
 *
 * @package WSPU
 */

declare(strict_types=1);

namespace WSPU;

if (! defined('ABSPATH')) {
	exit;
}

final class Settings {
	public const OPTION = 'wspu_settings';
	public const PAGE_SLUG = 'wspu-secure-updates-lab';

	/**
	 * Install default settings.
	 */
	public static function activate(): void {
		if (false === get_option(self::OPTION, false)) {
			add_option(self::OPTION, self::defaults(), '', false);
		}
	}

	/**
	 * Register hooks.
	 */
	public function hooks(): void {
		add_action('admin_init', array($this, 'register'));
		add_action('admin_menu', array($this, 'menu'));
	}

	/**
	 * Default option values.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults(): array {
		return array(
			'enabled'               => 1,
			'defer_days'            => 3,
			'unknown_age_blocks'    => 0,
			'manifest_url'          => '',
			'hash_enabled'          => 0,
			'signature_enabled'     => 0,
			'integrity_fail_closed' => 0,
		);
	}

	/**
	 * Admin URL for the lab page.
	 */
	public static function page_url(string $anchor = ''): string {
		$url = self_admin_url('tools.php?page=' . self::PAGE_SLUG);

		if ('' !== $anchor) {
			$url .= '#' . sanitize_key($anchor);
		}

		return $url;
	}

	/**
	 * Get all settings.
	 *
	 * @return array<string,mixed>
	 */
	public function all(): array {
		$raw = get_option(self::OPTION, array());

		return array_merge(self::defaults(), is_array($raw) ? $raw : array());
	}

	/**
	 * Get a boolean setting.
	 */
	public function bool(string $key): bool {
		$settings = $this->all();

		return ! empty($settings[$key]);
	}

	/**
	 * Get an integer setting.
	 */
	public function int(string $key): int {
		$settings = $this->all();

		return isset($settings[$key]) ? max(0, absint($settings[$key])) : 0;
	}

	/**
	 * Get a string setting.
	 */
	public function string(string $key): string {
		$settings = $this->all();

		return isset($settings[$key]) ? trim((string) $settings[$key]) : '';
	}

	/**
	 * Register the option.
	 */
	public function register(): void {
		register_setting(
			'wspu_settings',
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array($this, 'sanitize'),
				'default'           => self::defaults(),
			)
		);
	}

	/**
	 * Sanitize options.
	 *
	 * @param mixed $input Raw option value.
	 * @return array<string,mixed>
	 */
	public function sanitize($input): array {
		$input    = is_array($input) ? $input : array();
		$defaults = self::defaults();

		return array(
			'enabled'               => empty($input['enabled']) ? 0 : 1,
			'defer_days'            => min(90, max(0, absint($input['defer_days'] ?? $defaults['defer_days']))),
			'unknown_age_blocks'    => empty($input['unknown_age_blocks']) ? 0 : 1,
			'manifest_url'          => esc_url_raw((string) ($input['manifest_url'] ?? '')),
			'hash_enabled'          => empty($input['hash_enabled']) ? 0 : 1,
			'signature_enabled'     => empty($input['signature_enabled']) ? 0 : 1,
			'integrity_fail_closed' => empty($input['integrity_fail_closed']) ? 0 : 1,
		);
	}

	/**
	 * Add admin menu.
	 */
	public function menu(): void {
		add_management_page(
			__('Secure Updates Lab', 'wp-secure-plugin-updates'),
			__('Secure Updates Lab', 'wp-secure-plugin-updates'),
			'manage_options',
			self::PAGE_SLUG,
			array($this, 'render')
		);
	}

	/**
	 * Render the settings page.
	 */
	public function render(): void {
		if (! current_user_can('manage_options')) {
			return;
		}

		if (isset($_POST['wspu_clear_log']) && check_admin_referer('wspu_clear_log')) {
			Event_Log::clear();
			echo '<div class="notice notice-success"><p>' . esc_html__('Event log cleared.', 'wp-secure-plugin-updates') . '</p></div>';
		}

		$settings = $this->all();
		$events   = Event_Log::all();
		?>
		<div class="wrap">
			<h1><?php esc_html_e('Secure Plugin Updates Lab', 'wp-secure-plugin-updates'); ?></h1>
			<form id="wspu-settings" method="post" action="options.php">
				<?php settings_fields('wspu_settings'); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e('Update gate', 'wp-secure-plugin-updates'); ?></th>
						<td>
							<label>
								<input type="checkbox" name="<?php echo esc_attr(self::OPTION); ?>[enabled]" value="1" <?php checked($settings['enabled']); ?>>
								<?php esc_html_e('Enable secure update gate experiments', 'wp-secure-plugin-updates'); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="wspu-defer-days"><?php esc_html_e('Auto-update defer window', 'wp-secure-plugin-updates'); ?></label></th>
						<td>
							<input id="wspu-defer-days" type="number" min="0" max="90" name="<?php echo esc_attr(self::OPTION); ?>[defer_days]" value="<?php echo esc_attr((string) $settings['defer_days']); ?>">
							<p class="description"><?php esc_html_e('Automatic plugin updates are blocked until the target version appears at least this many days old.', 'wp-secure-plugin-updates'); ?></p>
							<label>
								<input type="checkbox" name="<?php echo esc_attr(self::OPTION); ?>[unknown_age_blocks]" value="1" <?php checked($settings['unknown_age_blocks']); ?>>
								<?php esc_html_e('Block auto-updates when version age cannot be determined', 'wp-secure-plugin-updates'); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e('Hash and author signature gate', 'wp-secure-plugin-updates'); ?></th>
						<td>
							<p>
								<label for="wspu-manifest-url"><?php esc_html_e('Integrity manifest URL', 'wp-secure-plugin-updates'); ?></label><br>
								<input id="wspu-manifest-url" class="regular-text code" type="url" name="<?php echo esc_attr(self::OPTION); ?>[manifest_url]" value="<?php echo esc_attr($settings['manifest_url']); ?>">
							</p>
							<label>
								<input type="checkbox" name="<?php echo esc_attr(self::OPTION); ?>[hash_enabled]" value="1" <?php checked($settings['hash_enabled']); ?>>
								<?php esc_html_e('Verify package SHA-256 before unzip', 'wp-secure-plugin-updates'); ?>
							</label><br>
							<label>
								<input type="checkbox" name="<?php echo esc_attr(self::OPTION); ?>[signature_enabled]" value="1" <?php checked($settings['signature_enabled']); ?>>
								<?php esc_html_e('Verify author Ed25519 signature before unzip', 'wp-secure-plugin-updates'); ?>
							</label><br>
							<label>
								<input type="checkbox" name="<?php echo esc_attr(self::OPTION); ?>[integrity_fail_closed]" value="1" <?php checked($settings['integrity_fail_closed']); ?>>
								<?php esc_html_e('Fail closed when manifest data is missing', 'wp-secure-plugin-updates'); ?>
							</label>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>

			<hr>
			<h2 id="wspu-decision-log"><?php esc_html_e('Recent gate decisions', 'wp-secure-plugin-updates'); ?></h2>
			<?php if (empty($events)) : ?>
				<p><?php esc_html_e('No decisions logged yet.', 'wp-secure-plugin-updates'); ?></p>
			<?php else : ?>
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e('Time', 'wp-secure-plugin-updates'); ?></th>
							<th><?php esc_html_e('Level', 'wp-secure-plugin-updates'); ?></th>
							<th><?php esc_html_e('Message', 'wp-secure-plugin-updates'); ?></th>
							<th><?php esc_html_e('Context', 'wp-secure-plugin-updates'); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ($events as $event) : ?>
							<tr>
								<td><?php echo esc_html((string) ($event['time'] ?? '')); ?></td>
								<td><?php echo esc_html((string) ($event['level'] ?? '')); ?></td>
								<td><?php echo esc_html((string) ($event['message'] ?? '')); ?></td>
								<td><code><?php echo esc_html(wp_json_encode($event['context'] ?? array())); ?></code></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
			<form method="post">
				<?php wp_nonce_field('wspu_clear_log'); ?>
				<?php submit_button(__('Clear log', 'wp-secure-plugin-updates'), 'secondary', 'wspu_clear_log', false); ?>
			</form>
		</div>
		<?php
	}
}
