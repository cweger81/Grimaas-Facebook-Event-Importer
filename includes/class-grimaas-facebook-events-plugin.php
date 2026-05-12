<?php

if (! defined('ABSPATH')) {
	exit;
}

final class Grimaas_Facebook_Events_Plugin {
	private const OPTION_KEY = 'grimaas_facebook_events_settings';
	private const STATUS_OPTION_KEY = 'grimaas_facebook_events_status';
	private const DEBUG_OPTION_KEY = 'grimaas_facebook_events_debug';
	private const TRANSIENT_KEY = 'grimaas_facebook_events_cache_v4';
	private const SHORTCODE = 'grimaas_facebook_events';
	private const CRON_HOOK = 'grimaas_facebook_events_refresh';
	private const CRON_SCHEDULE = 'grimaas_facebook_events_interval';
	private const OAUTH_STATE_TRANSIENT = 'grimaas_facebook_events_oauth_state';
	private const OAUTH_PAGES_TRANSIENT = 'grimaas_facebook_events_oauth_pages';

	private static ?Grimaas_Facebook_Events_Plugin $instance = null;

	public static function bootstrap(): void {
		if (null === self::$instance) {
			self::$instance = new self();
		}
	}

	public static function activate(): void {
		$plugin = self::instance();
		$plugin->ensure_cron_schedule();
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook(self::CRON_HOOK);
	}

	private static function instance(): self {
		if (null === self::$instance) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {
		register_activation_hook(GRIMAAS_FACEBOOK_EVENTS_FILE, array(__CLASS__, 'activate'));
		register_deactivation_hook(GRIMAAS_FACEBOOK_EVENTS_FILE, array(__CLASS__, 'deactivate'));

		add_action('init', array($this, 'register_shortcode'));
		add_action('wp_enqueue_scripts', array($this, 'register_assets'));
		add_action('admin_menu', array($this, 'register_admin_menu'));
		add_action('admin_init', array($this, 'register_settings'));
		add_action('admin_notices', array($this, 'render_admin_notices'));
		add_action('update_option_' . self::OPTION_KEY, array($this, 'handle_settings_updated'), 10, 2);
		add_filter('cron_schedules', array($this, 'register_cron_schedule'));
		add_action(self::CRON_HOOK, array($this, 'refresh_events_via_cron'));

		add_action('admin_post_grimaas_facebook_events_start_oauth', array($this, 'handle_start_oauth'));
		add_action('admin_post_grimaas_facebook_events_oauth_callback', array($this, 'handle_oauth_callback'));
		add_action('admin_post_nopriv_grimaas_facebook_events_oauth_callback', array($this, 'handle_oauth_callback'));
		add_action('admin_post_grimaas_facebook_events_select_page', array($this, 'handle_select_page'));
		add_action('admin_post_grimaas_facebook_events_disconnect', array($this, 'handle_disconnect'));
		add_action('admin_post_grimaas_facebook_events_sync_now', array($this, 'handle_sync_now'));
		add_action('admin_post_grimaas_facebook_events_flush_cache', array($this, 'handle_flush_cache'));
	}

	public function register_assets(): void {
		wp_register_style(
			'grimaas-facebook-events',
			GRIMAAS_FACEBOOK_EVENTS_URL . 'assets/css/frontend.css',
			array(),
			GRIMAAS_FACEBOOK_EVENTS_VERSION
		);
	}

	public function register_shortcode(): void {
		add_shortcode(self::SHORTCODE, array($this, 'render_shortcode'));
	}

	public function register_admin_menu(): void {
		add_menu_page(
			__('Grimaas Facebook Events', 'grimaas-facebook-events'),
			__('Facebook Events', 'grimaas-facebook-events'),
			'manage_options',
			'grimaas-facebook-events',
			array($this, 'render_settings_page'),
			'dashicons-calendar-alt',
			58
		);

		add_options_page(
			__('Grimaas Facebook Events', 'grimaas-facebook-events'),
			__('Facebook Events', 'grimaas-facebook-events'),
			'manage_options',
			'grimaas-facebook-events',
			array($this, 'render_settings_page')
		);
	}

	public function register_settings(): void {
		register_setting(
			'grimaas_facebook_events_group',
			self::OPTION_KEY,
			array($this, 'sanitize_settings')
		);

		add_settings_section(
			'grimaas_facebook_events_main',
			__('Meta-app og visning', 'grimaas-facebook-events'),
			function (): void {
				echo '<p>' . esc_html__('Legg inn Meta App ID og App Secret. Autorisering, sidevalg og Page Access Token håndteres deretter av pluginen.', 'grimaas-facebook-events') . '</p>';
			},
			'grimaas-facebook-events'
		);

		$fields = array(
			'app_id' => __('Meta App ID', 'grimaas-facebook-events'),
			'app_secret' => __('Meta App Secret', 'grimaas-facebook-events'),
			'manual_page_id' => __('Manual Facebook Page ID', 'grimaas-facebook-events'),
			'graph_version' => __('Graph API-versjon', 'grimaas-facebook-events'),
			'limit' => __('Antall events', 'grimaas-facebook-events'),
			'cache_ttl' => __('Oppfriskning/cache i sekunder', 'grimaas-facebook-events'),
			'date_format' => __('Datoformat', 'grimaas-facebook-events'),
			'empty_message' => __('Tom-melding', 'grimaas-facebook-events'),
		);

		foreach ($fields as $key => $label) {
			add_settings_field(
				$key,
				$label,
				array($this, 'render_settings_field'),
				'grimaas-facebook-events',
				'grimaas_facebook_events_main',
				array('key' => $key)
			);
		}
	}

	public function sanitize_settings(array $input): array {
		$existing = $this->get_settings();
		$app_id = isset($input['app_id']) ? sanitize_text_field((string) $input['app_id']) : '';
		$app_secret = isset($input['app_secret']) ? sanitize_text_field((string) $input['app_secret']) : '';
		$app_credentials_changed = $app_id !== $existing['app_id'] || $app_secret !== $existing['app_secret'];

		$settings = array(
			'app_id' => $app_id,
			'app_secret' => $app_secret,
			'graph_version' => isset($input['graph_version']) ? $this->sanitize_graph_version((string) $input['graph_version']) : 'v24.0',
			'manual_page_id' => isset($input['manual_page_id']) ? preg_replace('/\D/', '', (string) $input['manual_page_id']) : '',
			'limit' => isset($input['limit']) ? max(1, min(24, absint($input['limit']))) : 6,
			'cache_ttl' => isset($input['cache_ttl']) ? max(300, absint($input['cache_ttl'])) : HOUR_IN_SECONDS,
			'date_format' => isset($input['date_format']) ? sanitize_text_field((string) $input['date_format']) : 'd.m.Y H:i',
			'empty_message' => isset($input['empty_message']) ? sanitize_text_field((string) $input['empty_message']) : __('Ingen kommende events akkurat nå.', 'grimaas-facebook-events'),
			'selected_page_id' => $app_credentials_changed ? '' : (isset($input['selected_page_id']) ? sanitize_text_field((string) $input['selected_page_id']) : $existing['selected_page_id']),
			'selected_page_name' => $app_credentials_changed ? '' : (isset($input['selected_page_name']) ? sanitize_text_field((string) $input['selected_page_name']) : $existing['selected_page_name']),
			'page_access_token' => $app_credentials_changed ? '' : (isset($input['page_access_token']) ? sanitize_textarea_field((string) $input['page_access_token']) : $existing['page_access_token']),
			'long_lived_user_token' => $app_credentials_changed ? '' : (isset($input['long_lived_user_token']) ? sanitize_textarea_field((string) $input['long_lived_user_token']) : $existing['long_lived_user_token']),
			'user_token_expires_at' => $app_credentials_changed ? 0 : (isset($input['user_token_expires_at']) ? absint($input['user_token_expires_at']) : $existing['user_token_expires_at']),
		);

		delete_transient(self::TRANSIENT_KEY);
		if ($app_credentials_changed) {
			delete_transient(self::OAUTH_PAGES_TRANSIENT);
		}

		return $settings;
	}

	public function render_settings_field(array $args): void {
		$key = (string) $args['key'];
		$settings = $this->get_settings();
		$value = $settings[$key] ?? '';
		$name = self::OPTION_KEY . '[' . $key . ']';

		switch ($key) {
			case 'app_secret':
				printf(
					'<input name="%1$s" type="password" value="%2$s" class="regular-text" autocomplete="new-password" /><p class="description">%3$s</p>',
					esc_attr($name),
					esc_attr($value),
					esc_html__('Brukes på serveren for OAuth token exchange og appsecret_proof.', 'grimaas-facebook-events')
				);
				break;
			case 'app_id':
				printf(
					'<input name="%1$s" type="text" value="%2$s" class="regular-text" /><p class="description">%3$s</p>',
					esc_attr($name),
					esc_attr($value),
					esc_html__('Må være App ID fra samme Meta-app som har Facebook Login konfigurert.', 'grimaas-facebook-events')
				);
				break;
			case 'graph_version':
				printf('<input name="%1$s" type="text" value="%2$s" class="regular-text" placeholder="v24.0" />', esc_attr($name), esc_attr($value));
				break;
			case 'manual_page_id':
				printf(
					'<input name="%1$s" type="text" value="%2$s" class="regular-text" placeholder="416038625433057" /><p class="description">%3$s</p>',
					esc_attr($name),
					esc_attr($value),
					esc_html__('Valgfri fallback hvis Meta ikke returnerer siden via /me/accounts. Token hentes fortsatt via Facebook Login.', 'grimaas-facebook-events')
				);
				break;
			case 'limit':
				printf('<input name="%1$s" type="number" value="%2$s" class="small-text" min="1" max="24" />', esc_attr($name), esc_attr((string) $value));
				break;
			case 'cache_ttl':
				printf('<input name="%1$s" type="number" value="%2$s" class="small-text" min="300" step="60" />', esc_attr($name), esc_attr((string) $value));
				break;
			case 'date_format':
				printf(
					'<input name="%1$s" type="text" value="%2$s" class="regular-text" /><p class="description">%3$s</p>',
					esc_attr($name),
					esc_attr($value),
					esc_html__('WordPress/PHP-format, for eksempel d.m.Y H:i', 'grimaas-facebook-events')
				);
				break;
			case 'empty_message':
				printf('<input name="%1$s" type="text" value="%2$s" class="regular-text" />', esc_attr($name), esc_attr($value));
				break;
		}
	}

	public function render_settings_page(): void {
		if (! current_user_can('manage_options')) {
			return;
		}

		$status = $this->get_status();
		$settings = $this->get_settings();
		$debug = $this->get_debug_data();
		$managed_pages = get_transient(self::OAUTH_PAGES_TRANSIENT);
		$managed_pages = is_array($managed_pages) ? $managed_pages : array();
		$cron_next = wp_next_scheduled(self::CRON_HOOK);
		$user_token_expires = ! empty($settings['user_token_expires_at']) ? wp_date('d.m.Y H:i', (int) $settings['user_token_expires_at']) : __('Ikke lagret', 'grimaas-facebook-events');
		?>
		<div class="wrap">
			<h1><?php echo esc_html__('Grimaas Facebook Events', 'grimaas-facebook-events'); ?></h1>

			<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:16px;margin:20px 0 24px;">
				<?php $this->render_status_card(__('Tilkobling', 'grimaas-facebook-events'), $this->is_connected() ? __('Tilkoblet', 'grimaas-facebook-events') : __('Ikke tilkoblet', 'grimaas-facebook-events')); ?>
				<?php $this->render_status_card(__('Aktiv Facebook-side', 'grimaas-facebook-events'), $settings['selected_page_name'] ? $settings['selected_page_name'] : __('Ingen valgt', 'grimaas-facebook-events')); ?>
				<?php $this->render_status_card(__('Siste sync', 'grimaas-facebook-events'), $status['last_success_human']); ?>
				<?php $this->render_status_card(__('Neste cron-kjøring', 'grimaas-facebook-events'), $cron_next ? wp_date('d.m.Y H:i', (int) $cron_next) : __('Ikke planlagt', 'grimaas-facebook-events')); ?>
				<?php $this->render_status_card(__('Long-lived user token', 'grimaas-facebook-events'), $settings['long_lived_user_token'] ? $user_token_expires : __('Ikke lagret', 'grimaas-facebook-events')); ?>
			</div>

			<?php if (! empty($status['last_error'])) : ?>
				<div class="notice notice-warning inline">
					<p><strong><?php echo esc_html__('Siste feil:', 'grimaas-facebook-events'); ?></strong> <?php echo esc_html($status['last_error']); ?></p>
				</div>
			<?php endif; ?>

			<div style="background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:16px;margin:18px 0 24px;">
				<h2 style="margin-top:0;"><?php echo esc_html__('Facebook Login', 'grimaas-facebook-events'); ?></h2>
				<p><?php echo esc_html__('Legg denne redirect-URI-en inn i Meta-appen under Facebook Login -> Valid OAuth Redirect URIs:', 'grimaas-facebook-events'); ?></p>
				<p><code><?php echo esc_html($this->get_oauth_redirect_uri()); ?></code></p>
				<p><?php echo esc_html__('Når du autoriserer, lagrer pluginen en long-lived user token og henter en Page Access Token for valgt side via /me/accounts.', 'grimaas-facebook-events'); ?></p>

				<div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:14px;">
					<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
						<?php wp_nonce_field('grimaas_facebook_events_start_oauth'); ?>
						<input type="hidden" name="action" value="grimaas_facebook_events_start_oauth" />
						<?php submit_button(__('Authorize with Facebook', 'grimaas-facebook-events'), 'primary', 'submit', false); ?>
					</form>

					<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
						<?php wp_nonce_field('grimaas_facebook_events_disconnect'); ?>
						<input type="hidden" name="action" value="grimaas_facebook_events_disconnect" />
						<?php submit_button(__('Koble fra', 'grimaas-facebook-events'), 'secondary', 'submit', false); ?>
					</form>
				</div>
			</div>

			<?php if (! empty($managed_pages)) : ?>
				<div style="background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:16px;margin:18px 0 24px;">
					<h2 style="margin-top:0;"><?php echo esc_html__('Velg Facebook-side', 'grimaas-facebook-events'); ?></h2>
					<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
						<?php wp_nonce_field('grimaas_facebook_events_select_page'); ?>
						<input type="hidden" name="action" value="grimaas_facebook_events_select_page" />
						<select name="selected_page_id" style="min-width:320px;">
							<?php foreach ($managed_pages as $managed_page) : ?>
								<option value="<?php echo esc_attr($managed_page['id']); ?>" <?php selected($settings['selected_page_id'], $managed_page['id']); ?>>
									<?php echo esc_html($managed_page['name'] . ' (' . $managed_page['id'] . ')'); ?>
								</option>
							<?php endforeach; ?>
						</select>
						<?php submit_button(__('Bruk denne siden', 'grimaas-facebook-events'), 'secondary', 'submit', false, array('style' => 'margin-left:10px;')); ?>
					</form>
				</div>
			<?php endif; ?>

			<form method="post" action="options.php">
				<?php
				settings_fields('grimaas_facebook_events_group');
				do_settings_sections('grimaas-facebook-events');
				submit_button(__('Lagre innstillinger', 'grimaas-facebook-events'));
				?>
			</form>

			<div style="margin-top:20px;display:flex;gap:10px;flex-wrap:wrap;">
				<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
					<?php wp_nonce_field('grimaas_facebook_events_sync_now'); ?>
					<input type="hidden" name="action" value="grimaas_facebook_events_sync_now" />
					<?php submit_button(__('Kjør sync nå', 'grimaas-facebook-events'), 'secondary', 'submit', false); ?>
				</form>

				<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
					<?php wp_nonce_field('grimaas_facebook_events_flush_cache'); ?>
					<input type="hidden" name="action" value="grimaas_facebook_events_flush_cache" />
					<?php submit_button(__('Tøm cache', 'grimaas-facebook-events'), 'secondary', 'submit', false); ?>
				</form>
			</div>

			<hr />
			<h2><?php echo esc_html__('Shortcode', 'grimaas-facebook-events'); ?></h2>
			<p><code>[grimaas_facebook_events]</code></p>
			<p><code>[grimaas_facebook_events limit="3" layout="list" show_description="no"]</code></p>

			<?php if (! empty($debug['last_request_url']) || ! empty($debug['last_error']) || ! empty($debug['last_response']) || ! empty($debug['oauth_callback']) || ! empty($debug['oauth_callback_error']) || ! empty($debug['oauth_pages_raw_count'])) : ?>
				<hr />
				<h2><?php echo esc_html__('Debug', 'grimaas-facebook-events'); ?></h2>
				<?php if (! empty($debug['last_error'])) : ?>
					<p><strong><?php echo esc_html__('Siste API-feil:', 'grimaas-facebook-events'); ?></strong> <?php echo esc_html($debug['last_error']); ?></p>
				<?php endif; ?>
				<?php if (! empty($debug['last_request_url'])) : ?>
					<p><strong><?php echo esc_html__('Siste request URL:', 'grimaas-facebook-events'); ?></strong><br /><code style="word-break:break-all;"><?php echo esc_html($debug['last_request_url']); ?></code></p>
				<?php endif; ?>
				<?php if (! empty($debug['last_response'])) : ?>
					<p><strong><?php echo esc_html__('Siste rå API-svar:', 'grimaas-facebook-events'); ?></strong></p>
					<pre style="max-width:1080px;overflow:auto;background:#fff;border:1px solid #dcdcde;padding:12px;"><?php echo esc_html($debug['last_response']); ?></pre>
				<?php endif; ?>
				<?php if (! empty($debug['oauth_callback'])) : ?>
					<p><strong><?php echo esc_html__('OAuth callback-status:', 'grimaas-facebook-events'); ?></strong> <?php echo esc_html($debug['oauth_callback']); ?></p>
				<?php endif; ?>
				<?php if (! empty($debug['oauth_callback_error'])) : ?>
					<p><strong><?php echo esc_html__('OAuth callback-feil:', 'grimaas-facebook-events'); ?></strong> <?php echo esc_html($debug['oauth_callback_error']); ?></p>
				<?php endif; ?>
				<?php if (! empty($debug['oauth_pages_found'])) : ?>
					<p><strong><?php echo esc_html__('OAuth sider funnet:', 'grimaas-facebook-events'); ?></strong> <?php echo esc_html($debug['oauth_pages_found']); ?></p>
				<?php endif; ?>
				<?php if (! empty($debug['oauth_pages_raw_count'])) : ?>
					<p><strong><?php echo esc_html__('OAuth rå sider fra Meta:', 'grimaas-facebook-events'); ?></strong> <?php echo esc_html($debug['oauth_pages_raw_count']); ?></p>
				<?php endif; ?>
				<?php if (! empty($debug['oauth_pages_with_token'])) : ?>
					<p><strong><?php echo esc_html__('OAuth sider med Page Access Token:', 'grimaas-facebook-events'); ?></strong> <?php echo esc_html($debug['oauth_pages_with_token']); ?></p>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	private function render_status_card(string $label, string $value): void {
		printf(
			'<div style="background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:16px;"><p style="margin:0 0 6px;font-size:12px;color:#646970;text-transform:uppercase;">%1$s</p><p style="margin:0;font-size:18px;font-weight:600;">%2$s</p></div>',
			esc_html($label),
			esc_html($value)
		);
	}

	public function render_admin_notices(): void {
		if (! current_user_can('manage_options')) {
			return;
		}

		if (! isset($_GET['page']) || 'grimaas-facebook-events' !== wp_unslash($_GET['page']) || empty($_GET['grimaas_result'])) {
			return;
		}

		$result = sanitize_key(wp_unslash($_GET['grimaas_result']));
		$map = array(
			'cache_flushed' => array('success', __('Cache ble tømt.', 'grimaas-facebook-events')),
			'sync_ok' => array('success', __('Sync ble fullført.', 'grimaas-facebook-events')),
			'sync_failed' => array('error', __('Sync feilet. Se siste feil under.', 'grimaas-facebook-events')),
			'oauth_missing_app' => array('error', __('App ID og App Secret må fylles inn først.', 'grimaas-facebook-events')),
			'oauth_error' => array('error', __('Facebook-autoriseringen feilet eller ble avbrutt.', 'grimaas-facebook-events')),
			'oauth_connected' => array('success', __('Facebook-autorisering fullført. Velg side under hvis den ikke ble valgt automatisk.', 'grimaas-facebook-events')),
			'oauth_pages_missing' => array('error', __('Ingen administrerte Facebook-sider ble funnet for denne innloggingen.', 'grimaas-facebook-events')),
			'page_selected' => array('success', __('Facebook-siden ble lagret.', 'grimaas-facebook-events')),
			'page_select_failed' => array('error', __('Kunne ikke lagre valgt Facebook-side.', 'grimaas-facebook-events')),
			'disconnected' => array('success', __('Tilkoblingen ble fjernet.', 'grimaas-facebook-events')),
		);

		if (! isset($map[$result])) {
			return;
		}

		list($type, $message) = $map[$result];
		printf('<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr($type), esc_html($message));
	}

	public function register_cron_schedule(array $schedules): array {
		$settings = $this->get_settings();
		$interval = max(300, (int) $settings['cache_ttl']);

		$schedules[self::CRON_SCHEDULE] = array(
			'interval' => $interval,
			'display' => sprintf(__('Hver %d sekund', 'grimaas-facebook-events'), $interval),
		);

		return $schedules;
	}

	public function handle_settings_updated($old_value, $value): void {
		delete_transient(self::TRANSIENT_KEY);
		$this->ensure_cron_schedule();
	}

	public function handle_start_oauth(): void {
		$this->assert_admin_access('grimaas_facebook_events_start_oauth');
		$this->update_debug_data(
			array(
				'oauth_callback' => 'started',
				'oauth_callback_error' => '',
				'oauth_pages_found' => '',
			)
		);

		$authorize_url = $this->get_authorize_url();
		if (is_wp_error($authorize_url)) {
			$this->redirect_to_settings('oauth_missing_app');
		}

		wp_redirect($authorize_url);
		exit;
	}

	public function handle_oauth_callback(): void {
		$this->update_debug_data(array('oauth_callback' => 'received'));
		$expected_state = get_transient(self::OAUTH_STATE_TRANSIENT);
		$received_state = isset($_GET['state']) ? sanitize_text_field(wp_unslash($_GET['state'])) : '';

		if (empty($expected_state) || empty($received_state) || ! hash_equals((string) $expected_state, $received_state)) {
			$this->fail_oauth_callback('oauth_error', __('Facebook-callback feilet state-sjekken. Prøv å autorisere på nytt.', 'grimaas-facebook-events'));
		}
		delete_transient(self::OAUTH_STATE_TRANSIENT);

		if (! empty($_GET['error']) || ! empty($_GET['error_description'])) {
			$message = ! empty($_GET['error_description']) ? sanitize_text_field(wp_unslash($_GET['error_description'])) : __('Facebook-autoriseringen ble avbrutt eller feilet.', 'grimaas-facebook-events');
			$this->fail_oauth_callback('oauth_error', $message);
		}

		$code = isset($_GET['code']) ? sanitize_text_field(wp_unslash($_GET['code'])) : '';
		if ('' === $code) {
			$this->fail_oauth_callback('oauth_error', __('Facebook returnerte ikke en autoriseringskode.', 'grimaas-facebook-events'));
		}

		$this->update_debug_data(array('oauth_callback' => 'code_received'));
		$user_token_response = $this->exchange_code_for_user_token($code);
		if (is_wp_error($user_token_response)) {
			$this->fail_oauth_callback('oauth_error', $user_token_response->get_error_message());
		}

		$this->update_debug_data(array('oauth_callback' => 'short_lived_token_received'));
		$long_lived_response = $this->exchange_for_long_lived_user_token((string) $user_token_response['access_token']);
		if (is_wp_error($long_lived_response)) {
			$this->fail_oauth_callback('oauth_error', $long_lived_response->get_error_message());
		}

		$this->store_long_lived_user_token(
			(string) $long_lived_response['access_token'],
			isset($long_lived_response['expires_in']) ? (int) $long_lived_response['expires_in'] : 60 * DAY_IN_SECONDS
		);

		$this->update_debug_data(array('oauth_callback' => 'long_lived_token_stored'));
		$pages = $this->fetch_managed_pages((string) $long_lived_response['access_token']);
		if (is_wp_error($pages) || empty($pages)) {
			$manual_page = $this->get_manual_page_from_settings();
			if (null !== $manual_page) {
				$manual_page['access_token'] = (string) $long_lived_response['access_token'];
				set_transient(self::OAUTH_PAGES_TRANSIENT, array($manual_page), HOUR_IN_SECONDS);
				$this->persist_selected_page($manual_page);
				$this->update_debug_data(
					array(
						'oauth_callback' => 'manual_page_stored',
						'oauth_pages_found' => '0',
					)
				);
				$this->redirect_to_settings('oauth_connected');
			}

			$message = is_wp_error($pages) ? $pages->get_error_message() : __('Ingen Facebook-sider ble funnet.', 'grimaas-facebook-events');
			$this->fail_oauth_callback('oauth_pages_missing', $message);
		}

		set_transient(self::OAUTH_PAGES_TRANSIENT, $pages, HOUR_IN_SECONDS);
		if (1 === count($pages)) {
			$this->persist_selected_page($pages[0]);
		} else {
			$manual_page = $this->get_manual_page_from_settings();
			if (null !== $manual_page) {
				$manual_page['access_token'] = (string) $long_lived_response['access_token'];
				$this->persist_selected_page($manual_page);
			}
		}

		$this->update_debug_data(
			array(
				'oauth_callback' => 'pages_stored',
				'oauth_pages_found' => (string) count($pages),
			)
		);
		$this->redirect_to_settings('oauth_connected');
	}

	public function handle_select_page(): void {
		$this->assert_admin_access('grimaas_facebook_events_select_page');

		$selected_page_id = isset($_POST['selected_page_id']) ? sanitize_text_field(wp_unslash($_POST['selected_page_id'])) : '';
		$pages = get_transient(self::OAUTH_PAGES_TRANSIENT);
		$pages = is_array($pages) ? $pages : array();
		$matched_page = $this->find_matching_page($pages, $selected_page_id);

		if (null === $matched_page) {
			$this->redirect_to_settings('page_select_failed');
		}

		$this->persist_selected_page($matched_page);
		$this->redirect_to_settings('page_selected');
	}

	public function handle_disconnect(): void {
		$this->assert_admin_access('grimaas_facebook_events_disconnect');

		$settings = $this->get_settings();
		$settings['selected_page_id'] = '';
		$settings['selected_page_name'] = '';
		$settings['page_access_token'] = '';
		$settings['long_lived_user_token'] = '';
		$settings['user_token_expires_at'] = 0;
		update_option(self::OPTION_KEY, $settings, false);

		delete_transient(self::TRANSIENT_KEY);
		delete_transient(self::OAUTH_PAGES_TRANSIENT);
		$this->redirect_to_settings('disconnected');
	}

	public function handle_sync_now(): void {
		$this->assert_admin_access('grimaas_facebook_events_sync_now');

		$result = $this->get_events(true, true);
		$this->redirect_to_settings(is_wp_error($result) ? 'sync_failed' : 'sync_ok');
	}

	public function handle_flush_cache(): void {
		$this->assert_admin_access('grimaas_facebook_events_flush_cache');

		delete_transient(self::TRANSIENT_KEY);
		$this->redirect_to_settings('cache_flushed');
	}

	public function refresh_events_via_cron(): void {
		$this->get_events(true, true);
	}

	public function render_shortcode(array $atts = array()): string {
		$settings = $this->get_settings();
		$atts = shortcode_atts(
			array(
				'limit' => $settings['limit'],
				'class' => '',
				'layout' => 'grid',
				'show_description' => 'yes',
				'show_image' => 'yes',
				'button_text' => __('Se event', 'grimaas-facebook-events'),
			),
			$atts,
			self::SHORTCODE
		);

		$events = $this->get_events(false, true);
		if (is_wp_error($events)) {
			return current_user_can('manage_options')
				? '<p>' . esc_html($events->get_error_message()) . '</p>'
				: '<p class="grimaas-facebook-events-empty">' . esc_html($settings['empty_message']) . '</p>';
		}

		$events = array_slice($events, 0, max(1, absint($atts['limit'])));
		if (empty($events)) {
			return '<p class="grimaas-facebook-events-empty">' . esc_html($settings['empty_message']) . '</p>';
		}

		wp_enqueue_style('grimaas-facebook-events');

		$wrapper_classes = array('grimaas-facebook-events', 'is-layout-' . sanitize_html_class((string) $atts['layout']));
		if (! empty($atts['class'])) {
			$custom_classes = preg_split('/\s+/', (string) $atts['class']);
			if (is_array($custom_classes)) {
				foreach ($custom_classes as $custom_class) {
					$custom_class = sanitize_html_class($custom_class);
					if ('' !== $custom_class) {
						$wrapper_classes[] = $custom_class;
					}
				}
			}
		}

		$context = array(
			'events' => $events,
			'wrapper_class' => implode(' ', array_unique($wrapper_classes)),
			'show_description' => strtolower((string) $atts['show_description']) !== 'no',
			'show_image' => strtolower((string) $atts['show_image']) !== 'no',
			'button_text' => (string) $atts['button_text'],
		);

		ob_start();
		$template_path = GRIMAAS_FACEBOOK_EVENTS_DIR . 'templates/events-list.php';
		if (file_exists($template_path)) {
			include $template_path;
		}

		return (string) ob_get_clean();
	}

	private function get_events(bool $force_refresh = false, bool $track_status = true) {
		if (! $force_refresh) {
			$cached = get_transient(self::TRANSIENT_KEY);
			if (false !== $cached) {
				return $cached;
			}
		}

		$settings = $this->get_settings();
		if ('' === $settings['selected_page_id']) {
			$manual_page = $this->get_manual_page_from_settings();
			if (null !== $manual_page) {
				$this->persist_selected_page($manual_page);
				$settings = $this->get_settings();
			}
		}

		$page_id = $this->get_events_page_id($settings);
		$access_token = $this->get_events_access_token($settings);
		if ('' === $page_id) {
			$error = new WP_Error('missing_page_id', __('Legg inn Manual Facebook Page ID eller velg en Facebook-side først.', 'grimaas-facebook-events'));
			if ($track_status) {
				$this->update_status('error', $error->get_error_message());
			}
			return $error;
		}

		if ('' === $access_token) {
			$error = new WP_Error('missing_access_token', __('Facebook-autorisering mangler long-lived user token. Autoriser med Facebook på nytt.', 'grimaas-facebook-events'));
			if ($track_status) {
				$this->update_status('error', $error->get_error_message());
			}
			return $error;
		}

		$response = $this->request_events($settings);
		if (is_wp_error($response) && $this->is_expired_access_token_error($response)) {
			$refreshed = $this->refresh_page_access_token($settings);
			if (! is_wp_error($refreshed)) {
				$settings = $refreshed;
				$response = $this->request_events($settings);
			}
		}

		if (is_wp_error($response)) {
			if ($track_status) {
				$this->update_status('error', $response->get_error_message());
			}
			return $response;
		}

		$events = $this->normalize_events($response, $settings);
		set_transient(self::TRANSIENT_KEY, $events, (int) $settings['cache_ttl']);

		if ($track_status) {
			$this->update_status('ok');
		}

		return $events;
	}

	private function request_events(array $settings) {
		$page_id = $this->get_events_page_id($settings);
		$access_token = $this->get_events_access_token($settings);
		$query = array(
			'fields' => 'id,name,description,start_time,end_time,place,cover{source}',
			'limit' => (int) $settings['limit'],
			'time_filter' => 'upcoming',
			'access_token' => $access_token,
		);

		if ('' !== $settings['app_secret']) {
			$query['appsecret_proof'] = hash_hmac('sha256', $access_token, (string) $settings['app_secret']);
		}

		$url = sprintf(
			'https://graph.facebook.com/%1$s/%2$s/events?%3$s',
			rawurlencode($settings['graph_version']),
			rawurlencode($page_id),
			http_build_query($query, '', '&', PHP_QUERY_RFC3986)
		);

		$response = $this->perform_graph_get_request($url);
		if (is_wp_error($response)) {
			$this->update_debug_data(array('last_error' => $response->get_error_message()));
			return $response;
		}

		$this->update_debug_data(
			array(
				'last_error' => '',
				'last_response' => wp_json_encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
			)
		);

		if (! isset($response['data']) || ! is_array($response['data'])) {
			return new WP_Error('invalid_events_response', __('Meta Graph API returnerte ingen gyldig event-liste.', 'grimaas-facebook-events'));
		}

		return $response['data'];
	}

	private function normalize_events(array $raw_events, array $settings): array {
		$events = array_map(
			function (array $event) use ($settings): array {
				return $this->normalize_single_event($event, $settings);
			},
			$raw_events
		);

		$events = array_filter(
			$events,
			static function (array $event): bool {
				return ! empty($event['id']) && ! empty($event['start_time']);
			}
		);

		usort(
			$events,
			static function (array $a, array $b): int {
				return ($a['start_time'] ?? 0) <=> ($b['start_time'] ?? 0);
			}
		);

		return array_values($events);
	}

	private function normalize_single_event(array $event, array $settings): array {
		$start_timestamp = ! empty($event['start_time']) ? strtotime((string) $event['start_time']) : 0;
		$end_timestamp = ! empty($event['end_time']) ? strtotime((string) $event['end_time']) : 0;
		$place_name = ! empty($event['place']['name']) ? (string) $event['place']['name'] : '';

		return array(
			'id' => isset($event['id']) ? (string) $event['id'] : '',
			'name' => isset($event['name']) ? (string) $event['name'] : '',
			'description' => isset($event['description']) ? wp_trim_words(wp_strip_all_tags((string) $event['description']), 40) : '',
			'description_full' => isset($event['description']) ? (string) $event['description'] : '',
			'start_time' => $start_timestamp,
			'end_time' => $end_timestamp,
			'formatted_start' => $start_timestamp ? wp_date($settings['date_format'], $start_timestamp) : '',
			'formatted_end' => $end_timestamp ? wp_date($settings['date_format'], $end_timestamp) : '',
			'place' => $place_name,
			'cover_url' => ! empty($event['cover']['source']) ? (string) $event['cover']['source'] : '',
			'event_url' => ! empty($event['id']) ? 'https://www.facebook.com/events/' . rawurlencode((string) $event['id']) . '/' : '',
		);
	}

	private function get_authorize_url() {
		$settings = $this->get_settings();
		if ('' === $settings['app_id'] || '' === $settings['app_secret']) {
			return new WP_Error('missing_app', __('App ID og App Secret må fylles inn først.', 'grimaas-facebook-events'));
		}

		$state = wp_generate_password(32, false, false);
		set_transient(self::OAUTH_STATE_TRANSIENT, $state, 10 * MINUTE_IN_SECONDS);

		$query = array(
			'client_id' => $settings['app_id'],
			'redirect_uri' => $this->get_oauth_redirect_uri(),
			'state' => $state,
			'scope' => 'pages_show_list,pages_read_engagement,pages_manage_metadata',
			'response_type' => 'code',
		);

		return sprintf(
			'https://www.facebook.com/%1$s/dialog/oauth?%2$s',
			rawurlencode($settings['graph_version']),
			http_build_query($query, '', '&', PHP_QUERY_RFC3986)
		);
	}

	private function get_oauth_redirect_uri(): string {
		return admin_url('admin-post.php?action=grimaas_facebook_events_oauth_callback');
	}

	private function exchange_code_for_user_token(string $code) {
		$settings = $this->get_settings();
		$query = array(
			'client_id' => $settings['app_id'],
			'redirect_uri' => $this->get_oauth_redirect_uri(),
			'client_secret' => $settings['app_secret'],
			'code' => $code,
		);

		$url = sprintf(
			'https://graph.facebook.com/%1$s/oauth/access_token?%2$s',
			rawurlencode($settings['graph_version']),
			http_build_query($query, '', '&', PHP_QUERY_RFC3986)
		);

		$response = $this->perform_graph_get_request($url);
		if (is_wp_error($response)) {
			return $response;
		}

		if (empty($response['access_token'])) {
			return new WP_Error('token_missing', __('Meta returnerte ikke et user access token.', 'grimaas-facebook-events'));
		}

		return $response;
	}

	private function exchange_for_long_lived_user_token(string $user_token) {
		$settings = $this->get_settings();
		$query = array(
			'grant_type' => 'fb_exchange_token',
			'client_id' => $settings['app_id'],
			'client_secret' => $settings['app_secret'],
			'fb_exchange_token' => $user_token,
		);

		$url = sprintf(
			'https://graph.facebook.com/%1$s/oauth/access_token?%2$s',
			rawurlencode($settings['graph_version']),
			http_build_query($query, '', '&', PHP_QUERY_RFC3986)
		);

		$response = $this->perform_graph_get_request($url);
		if (is_wp_error($response)) {
			return $response;
		}

		if (empty($response['access_token'])) {
			return new WP_Error('long_lived_token_missing', __('Meta returnerte ikke et long-lived user access token.', 'grimaas-facebook-events'));
		}

		return $response;
	}

	private function fetch_managed_pages(string $user_token) {
		$settings = $this->get_settings();
		$query = array(
			'fields' => 'id,name,access_token,tasks',
			'limit' => 100,
			'access_token' => $user_token,
		);

		if ('' !== $settings['app_secret']) {
			$query['appsecret_proof'] = hash_hmac('sha256', $user_token, (string) $settings['app_secret']);
		}

		$url = sprintf(
			'https://graph.facebook.com/%1$s/me/accounts?%2$s',
			rawurlencode($settings['graph_version']),
			http_build_query($query, '', '&', PHP_QUERY_RFC3986)
		);

		$response = $this->perform_graph_get_request($url);
		if (is_wp_error($response)) {
			return $response;
		}

		if (! isset($response['data']) || ! is_array($response['data'])) {
			return new WP_Error('pages_missing', __('Meta returnerte ingen sider for denne brukeren.', 'grimaas-facebook-events'));
		}

		$pages = array();
		foreach ($response['data'] as $page) {
			if (empty($page['id']) || empty($page['name'])) {
				continue;
			}

			$pages[] = array(
				'id' => (string) $page['id'],
				'name' => (string) $page['name'],
				'access_token' => ! empty($page['access_token']) ? (string) $page['access_token'] : '',
			);
		}

		$this->update_debug_data(
			array(
				'oauth_pages_raw_count' => (string) count($response['data']),
				'oauth_pages_found' => (string) count($pages),
				'oauth_pages_with_token' => (string) count(
					array_filter(
						$pages,
						static function (array $page): bool {
							return ! empty($page['access_token']);
						}
					)
				),
			)
		);

		return $pages;
	}

	private function refresh_page_access_token(array $settings) {
		if (empty($settings['long_lived_user_token'])) {
			return new WP_Error('missing_long_lived_user_token', __('Facebook-tokenet er utløpt. Autoriser med Facebook på nytt.', 'grimaas-facebook-events'));
		}

		if (! empty($settings['user_token_expires_at']) && (int) $settings['user_token_expires_at'] <= time()) {
			return new WP_Error('long_lived_user_token_expired', __('Facebook-tokenet er utløpt. Autoriser med Facebook på nytt.', 'grimaas-facebook-events'));
		}

		$pages = $this->fetch_managed_pages((string) $settings['long_lived_user_token']);
		if (is_wp_error($pages) || empty($pages)) {
			return is_wp_error($pages) ? $pages : new WP_Error('oauth_pages_missing', __('Ingen Facebook-sider ble funnet for lagret Facebook-token.', 'grimaas-facebook-events'));
		}

		$matched_page = $this->find_matching_page($pages, (string) $settings['selected_page_id']);
		if (null === $matched_page) {
			return new WP_Error('page_refresh_failed', __('Kunne ikke fornye Page Access Token for valgt Facebook-side.', 'grimaas-facebook-events'));
		}

		$this->persist_selected_page($matched_page);

		return $this->get_settings();
	}

	private function perform_graph_get_request(string $url) {
		$this->update_debug_data(array('last_request_url' => $this->redact_url_secrets($url)));

		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 20,
				'headers' => array(
					'Accept' => 'application/json',
				),
			)
		);

		if (is_wp_error($response)) {
			return $response;
		}

		$status_code = wp_remote_retrieve_response_code($response);
		$body = wp_remote_retrieve_body($response);
		$data = json_decode($body, true);

		if ($status_code >= 400) {
			$message = __('Ukjent feil fra Meta Graph API.', 'grimaas-facebook-events');
			if (is_array($data) && isset($data['error']['message'])) {
				$message = (string) $data['error']['message'];
			}

			return new WP_Error('meta_api_error', $message);
		}

		if (! is_array($data)) {
			return new WP_Error('invalid_response', __('Meta Graph API returnerte et ugyldig svar.', 'grimaas-facebook-events'));
		}

		return $data;
	}

	private function get_settings(): array {
		$defaults = array(
			'app_id' => '',
			'app_secret' => '',
			'manual_page_id' => '',
			'graph_version' => 'v24.0',
			'limit' => 6,
			'cache_ttl' => HOUR_IN_SECONDS,
			'date_format' => 'd.m.Y H:i',
			'empty_message' => __('Ingen kommende events akkurat nå.', 'grimaas-facebook-events'),
			'selected_page_id' => '',
			'selected_page_name' => '',
			'page_access_token' => '',
			'long_lived_user_token' => '',
			'user_token_expires_at' => 0,
		);

		$settings = get_option(self::OPTION_KEY, array());

		return wp_parse_args(is_array($settings) ? $settings : array(), $defaults);
	}

	private function get_status(): array {
		$status = get_option(self::STATUS_OPTION_KEY, array());
		$status = is_array($status) ? $status : array();
		$last_success = isset($status['last_success']) ? (int) $status['last_success'] : 0;
		$state = isset($status['state']) ? (string) $status['state'] : 'idle';

		return array(
			'last_success' => $last_success,
			'last_success_human' => $last_success > 0 ? wp_date('d.m.Y H:i', $last_success) : __('Ingen vellykket sync ennå', 'grimaas-facebook-events'),
			'last_error' => isset($status['last_error']) ? (string) $status['last_error'] : '',
			'state' => $state,
			'state_label' => 'ok' === $state ? __('OK', 'grimaas-facebook-events') : ('error' === $state ? __('Feil', 'grimaas-facebook-events') : __('Krever sjekk', 'grimaas-facebook-events')),
		);
	}

	private function update_status(string $state, string $message = ''): void {
		$existing_status = get_option(self::STATUS_OPTION_KEY, array());
		$existing_status = is_array($existing_status) ? $existing_status : array();
		$last_success = isset($existing_status['last_success']) ? (int) $existing_status['last_success'] : 0;

		update_option(
			self::STATUS_OPTION_KEY,
			array(
				'state' => $state,
				'last_success' => 'ok' === $state ? time() : $last_success,
				'last_error' => 'error' === $state ? $message : '',
			),
			false
		);
	}

	private function fail_oauth_callback(string $result, string $message): void {
		$this->update_status('error', $message);
		$this->update_debug_data(
			array(
				'oauth_callback' => 'failed',
				'oauth_callback_error' => $message,
			)
		);
		$this->redirect_to_settings($result);
	}

	private function get_debug_data(): array {
		$debug = get_option(self::DEBUG_OPTION_KEY, array());

		return is_array($debug) ? $debug : array();
	}

	private function update_debug_data(array $new_values): void {
		foreach ($new_values as $key => $value) {
			if (is_string($value)) {
				$new_values[$key] = $this->redact_secret_text($value);
			}
		}

		$debug = array_merge($this->get_debug_data(), $new_values);
		update_option(self::DEBUG_OPTION_KEY, $debug, false);
	}

	private function redact_url_secrets(string $url): string {
		return $this->redact_secret_text($url);
	}

	private function redact_secret_text(string $text): string {
		$text = preg_replace('/(access_token|appsecret_proof|client_secret|fb_exchange_token)=([^&\s]+)/', '$1=***', $text) ?: $text;

		return preg_replace('/("(?:access_token|appsecret_proof|client_secret|fb_exchange_token)"\s*:\s*")[^"]+(")/', '$1***$2', $text) ?: $text;
	}

	private function sanitize_graph_version(string $version): string {
		$version = preg_replace('/[^0-9v.]/', '', $version);

		return $version ?: 'v24.0';
	}

	private function find_matching_page(array $pages, string $page_id): ?array {
		foreach ($pages as $page) {
			if (isset($page['id']) && (string) $page['id'] === $page_id) {
				return $page;
			}
		}

		return null;
	}

	private function get_manual_page_from_settings(): ?array {
		$settings = $this->get_settings();
		if (empty($settings['manual_page_id'])) {
			return null;
		}

		return array(
			'id' => (string) $settings['manual_page_id'],
			'name' => __('Manuell Facebook-side', 'grimaas-facebook-events'),
			'access_token' => ! empty($settings['long_lived_user_token']) ? (string) $settings['long_lived_user_token'] : '',
		);
	}

	private function persist_selected_page(array $page): void {
		$settings = $this->get_settings();
		$settings['selected_page_id'] = (string) $page['id'];
		$settings['selected_page_name'] = (string) $page['name'];
		$settings['page_access_token'] = ! empty($page['access_token']) ? (string) $page['access_token'] : '';

		update_option(self::OPTION_KEY, $settings, false);
		delete_transient(self::TRANSIENT_KEY);
	}

	private function store_long_lived_user_token(string $token, int $expires_in): void {
		$settings = $this->get_settings();
		$settings['long_lived_user_token'] = $token;
		$settings['user_token_expires_at'] = time() + max(DAY_IN_SECONDS, $expires_in);

		update_option(self::OPTION_KEY, $settings, false);
	}

	private function is_connected(): bool {
		$settings = $this->get_settings();

		return '' !== $this->get_events_page_id($settings) && '' !== $this->get_events_access_token($settings);
	}

	private function get_events_page_id(array $settings): string {
		if (! empty($settings['selected_page_id'])) {
			return (string) $settings['selected_page_id'];
		}

		return ! empty($settings['manual_page_id']) ? (string) $settings['manual_page_id'] : '';
	}

	private function get_events_access_token(array $settings): string {
		if (! empty($settings['page_access_token'])) {
			return (string) $settings['page_access_token'];
		}

		return ! empty($settings['long_lived_user_token']) ? (string) $settings['long_lived_user_token'] : '';
	}

	private function is_expired_access_token_error(WP_Error $error): bool {
		$message = strtolower($error->get_error_message());

		return false !== strpos($message, 'session has expired')
			|| false !== strpos($message, 'access token has expired')
			|| false !== strpos($message, 'error validating access token');
	}

	private function ensure_cron_schedule(): void {
		wp_clear_scheduled_hook(self::CRON_HOOK);
		wp_schedule_event(time() + 60, self::CRON_SCHEDULE, self::CRON_HOOK);
	}

	private function assert_admin_access(string $nonce_action): void {
		if (! current_user_can('manage_options')) {
			wp_die(esc_html__('Ikke tilgang.', 'grimaas-facebook-events'));
		}

		check_admin_referer($nonce_action);
	}

	private function redirect_to_settings(string $result): void {
		wp_safe_redirect(
			add_query_arg(
				array(
					'page' => 'grimaas-facebook-events',
					'grimaas_result' => $result,
				),
				admin_url('options-general.php')
			)
		);
		exit;
	}
}
