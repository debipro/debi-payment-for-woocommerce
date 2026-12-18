<?php
/**
 * @package Debi_Payment_For_WooCommerce
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace DebiPro\Webhook;

use DEBIPRO_Keys;
use DEBIPRO_Payment_Gateway;

/**
 * Keeps each site's Debi webhook endpoint pointed at the site's current URL.
 *
 * The endpoint URL embeds the site's domain and path, so moving a multisite site
 * (changing its path or domain in Network Admin → Sites) silently strands the old
 * endpoint: Debi keeps delivering to a URL that now 404s, and nothing on the store
 * notices. Two safeguards:
 *
 *  - On `wp_update_site` with a new domain or path, an async action in that site
 *    registers the endpoint at the new URL and deletes the one at the old URL. It runs
 *    in a later request, once the site's own URL options reflect the move.
 *  - Once a day per site, the endpoint for the current URL is ensured (created, or its
 *    events re-synced). This also repairs moves that bypassed the hook, and endpoints
 *    deleted on the Debi side.
 *
 * Both skip local sites and sites without a valid secret key, and only log; they never
 * block a request.
 */
final class WebhookGuard {

	public const DAILY_HOOK = 'debipro_verify_webhook';
	public const MOVED_HOOK = 'debipro_webhook_site_moved';

	private const GATEWAY_OPTION = 'woocommerce_debipro_settings';

	public static function init(): void {
		add_action( 'wp_update_site', array( __CLASS__, 'on_site_updated' ), 10, 2 );
		add_action( self::MOVED_HOOK, array( __CLASS__, 'on_site_moved' ) );
		add_action( self::DAILY_HOOK, array( __CLASS__, 'verify' ) );
		add_action( 'action_scheduler_init', array( __CLASS__, 'ensure_scheduled' ) );
	}

	/**
	 * Register the daily check once per site. Cheap when it already exists.
	 */
	public static function ensure_scheduled(): void {
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}
		if ( as_has_scheduled_action( self::DAILY_HOOK, array(), ReconcileScheduler::GROUP ) ) {
			return;
		}
		as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::DAILY_HOOK, array(), ReconcileScheduler::GROUP );
	}

	/**
	 * Queue the endpoint move when a site's domain or path changed.
	 *
	 * @param \WP_Site $new_site Site after the update.
	 * @param \WP_Site $old_site Site before the update.
	 */
	public static function on_site_updated( $new_site, $old_site ): void {
		if ( ! $new_site instanceof \WP_Site || ! $old_site instanceof \WP_Site ) {
			return;
		}
		if ( $new_site->domain === $old_site->domain && $new_site->path === $old_site->path ) {
			return;
		}

		switch_to_blog( (int) $new_site->blog_id );
		try {
			$scheme  = (string) wp_parse_url( home_url(), PHP_URL_SCHEME );
			$old_url = self::webhook_url_for( '' !== $scheme ? $scheme : 'https', $old_site->domain, $old_site->path, rest_get_url_prefix() );
			if ( function_exists( 'as_enqueue_async_action' ) ) {
				as_enqueue_async_action( self::MOVED_HOOK, array( $old_url ), ReconcileScheduler::GROUP );
			} else {
				self::on_site_moved( $old_url );
			}
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Point the current site's endpoint at its current URL and drop the one at its old URL.
	 *
	 * @param string $old_url The site's webhook URL before the move.
	 */
	public static function on_site_moved( $old_url ): void {
		$state = self::verify();
		if ( 'skipped' === $state || 'failed' === $state ) {
			return;
		}

		$old_url = (string) $old_url;
		if ( '' === $old_url || DEBIPRO_Payment_Gateway::webhook_url() === $old_url ) {
			return;
		}
		try {
			if ( WebhookInstaller::delete_by_url( self::secret_key(), $old_url ) ) {
				self::log( 'info', sprintf( 'Deleted the Debi webhook endpoint at the old URL %s.', $old_url ) );
			}
		} catch ( \Throwable $e ) {
			self::log( 'warning', sprintf( 'Could not delete the Debi webhook endpoint at the old URL %s: %s', $old_url, $e->getMessage() ) );
		}
	}

	/**
	 * Ensure the endpoint for the current site's URL exists and is subscribed to the
	 * events this plugin handles.
	 *
	 * @return string `skipped`, `failed`, `created`, `updated` or `unchanged`.
	 */
	public static function verify(): string {
		$secret = self::secret_key();
		if ( DEBIPRO_Payment_Gateway::is_local_site() || 'secret' !== DEBIPRO_Keys::kind( $secret ) ) {
			return 'skipped';
		}

		$url = DEBIPRO_Payment_Gateway::webhook_url();
		try {
			$result = WebhookInstaller::ensure( $secret, $url );
		} catch ( \Throwable $e ) {
			self::log( 'warning', sprintf( 'Debi webhook check failed for %s: %s', $url, $e->getMessage() ) );
			return 'failed';
		}

		if ( '' !== (string) $result['secret'] ) {
			self::save_webhook_secret( (string) $result['secret'] );
		}

		if ( ! empty( $result['created'] ) ) {
			self::log( 'warning', sprintf( 'No Debi webhook endpoint pointed at %s; created one.', $url ) );
			return 'created';
		}
		if ( ! empty( $result['updated'] ) ) {
			self::log( 'info', sprintf( 'Re-synced the events of the Debi webhook endpoint at %s.', $url ) );
			return 'updated';
		}
		return 'unchanged';
	}

	/**
	 * The webhook URL a site at `$domain` + `$path` exposes (same shape as rest_url()).
	 */
	public static function webhook_url_for( string $scheme, string $domain, string $path, string $rest_prefix ): string {
		$base = rtrim( $scheme . '://' . $domain . '/' . trim( $path, '/' ), '/' );
		return $base . '/' . trim( $rest_prefix, '/' ) . '/debipro/v1/webhook';
	}

	/**
	 * Drop the daily check (plugin deactivation).
	 */
	public static function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::DAILY_HOOK, array(), ReconcileScheduler::GROUP );
		}
	}

	private static function secret_key(): string {
		$settings = get_option( self::GATEWAY_OPTION, array() );
		return is_array( $settings ) ? trim( (string) ( $settings['secret_key'] ?? '' ) ) : '';
	}

	private static function save_webhook_secret( string $secret ): void {
		$settings = get_option( self::GATEWAY_OPTION, array() );
		$settings = is_array( $settings ) ? $settings : array();
		if ( ( $settings['webhook_secret'] ?? '' ) === $secret ) {
			return;
		}
		$settings['webhook_secret'] = $secret;
		update_option( self::GATEWAY_OPTION, $settings );
	}

	private static function log( string $level, string $message ): void {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $level, $message, array( 'source' => 'debipro' ) );
		}
	}
}
