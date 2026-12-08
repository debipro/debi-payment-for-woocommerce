<?php
/**
 * @package Debi_Payment_For_WooCommerce
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace DebiPro\Cli;

use DebiPro\Webhook\OrderLocator;
use DebiPro\Webhook\OrderSync;

/**
 * WP-CLI: wp debipro sync-payments
 *
 * Fills the local per-site payments mirror ({prefix}debipro_payments) from live Debi
 * data for every Debi-linked order, in any status. Use it once after upgrading (orders
 * projected before the mirror existed have no rows) and as a safety net when payment
 * webhooks were missed.
 *
 * Writes only the mirror table: no projection meta, no order status change, no order
 * notes and no `debipro_payment_projected` action, so integrations reacting to money
 * movement are not re-triggered. Idempotent: rows are upserted by payment id.
 *
 * Operates on the current site (pass `--url=<site>` to target another site in a
 * multisite network; each site has its own Debi key).
 */
final class SyncPaymentsCommand {

	/**
	 * Register the command when WP-CLI is present.
	 */
	public static function register(): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( '\WP_CLI' ) ) {
			return;
		}

		\WP_CLI::add_command(
			'debipro sync-payments',
			array( __CLASS__, 'run' ),
			array(
				'shortdesc' => 'Fill the local Debi payments mirror from live Debi data.',
			)
		);
	}

	/**
	 * ## OPTIONS
	 *
	 * [--limit=<n>]
	 * : Max orders to sync (oldest first). Default: all.
	 *
	 * [--dry-run]
	 * : List matching orders without calling Debi.
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc
	 */
	public static function run( array $args, array $assoc ): void {
		$limit   = isset( $assoc['limit'] ) ? max( 1, (int) $assoc['limit'] ) : 0;
		$dry_run = isset( $assoc['dry-run'] );

		$ids = OrderLocator::find_debipro_order_ids();
		if ( $limit > 0 ) {
			$ids = array_slice( $ids, 0, $limit );
		}
		\WP_CLI::log( sprintf( 'Found %d Debi-linked order(s).', count( $ids ) ) );

		$payments = 0;
		$failed   = 0;

		foreach ( $ids as $id ) {
			if ( $dry_run ) {
				\WP_CLI::log( sprintf( 'Would sync payments of order #%d', $id ) );
				continue;
			}

			$order = wc_get_order( $id );
			if ( ! $order instanceof \WC_Order ) {
				continue;
			}
			try {
				$count     = OrderSync::mirror_order_payments( $order );
				$payments += $count;
				\WP_CLI::log( sprintf( 'Order #%d → %d payment(s)', $id, $count ) );
			} catch ( \Throwable $e ) {
				++$failed;
				\WP_CLI::warning( sprintf( 'Failed order #%d: %s', $id, $e->getMessage() ) );
			}
		}

		if ( $dry_run ) {
			\WP_CLI::success( 'Dry run complete.' );
			return;
		}

		\WP_CLI::success( sprintf( 'Sync complete. %d order(s), %d payment(s) mirrored, %d failed.', count( $ids ), $payments, $failed ) );
	}
}
