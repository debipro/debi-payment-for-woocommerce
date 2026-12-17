<?php
/**
 * @package Debi_Payment_For_WooCommerce
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace DebiPro\Cli;

use Debi\DebiClient;
use Debi\Resource\Mandate;
use Debi\Resource\Payment;
use DebiPro\Infrastructure\DebiClientFactory;
use DebiPro\Mandate\MandatesTable;
use DebiPro\Payment\PaymentsTable;
use DebiPro\Webhook\BlogOwnership;
use DebiPro\Webhook\OrderLocator;

/**
 * WP-CLI: wp debipro sync-mirror <payments|mandates>
 *
 * Fills the local payments or mandates mirror from every resource in the site's Debi
 * account, including the ones no order was ever created for. Run it once per site
 * after upgrading; from then on the webhooks keep both mirrors current, so the
 * account is never walked on a page load.
 *
 * Walks Debi's list newest first, 100 per page, and prints the cursor after each
 * page: pass it back as `--starting-after` to resume an interrupted run. Rows are
 * linked to the order they already belong to (looked up only when the mirror does
 * not know it yet). Resources stamped for another site of a shared Debi account are
 * skipped. Charges of a subscription take the site from the subscription (fetched
 * once per subscription), like the webhook does.
 *
 * Writes only the mirror table: no orders, no order notes, no projection. Idempotent.
 * Operates on the current site (pass `--url=<site>` to target another site).
 */
final class SyncMirrorCommand {

	private const PAGE_SIZE = 100;

	/** @var array<string,int> Stamped blog id per subscription id, fetched once each. */
	private static array $subscription_blogs = array();

	public static function register(): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( '\WP_CLI' ) ) {
			return;
		}

		\WP_CLI::add_command(
			'debipro sync-mirror',
			array( __CLASS__, 'run' ),
			array(
				'shortdesc' => 'Fill the local payments or mandates mirror from the whole Debi account.',
			)
		);
	}

	/**
	 * ## OPTIONS
	 *
	 * <resource>
	 * : What to mirror.
	 * ---
	 * options:
	 *   - payments
	 *   - mandates
	 * ---
	 *
	 * [--starting-after=<id>]
	 * : Resume after this resource id (the cursor printed by a previous run).
	 *
	 * [--limit=<n>]
	 * : Stop after this many resources. Default: all.
	 *
	 * [--dry-run]
	 * : Walk Debi and count, without writing the mirror.
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc
	 */
	public static function run( array $args, array $assoc ): void {
		$resource = (string) ( $args[0] ?? '' );
		if ( ! in_array( $resource, array( 'payments', 'mandates' ), true ) ) {
			\WP_CLI::error( 'Resource must be "payments" or "mandates".' );
		}

		$cursor  = isset( $assoc['starting-after'] ) ? (string) $assoc['starting-after'] : '';
		$limit   = isset( $assoc['limit'] ) ? max( 1, (int) $assoc['limit'] ) : 0;
		$dry_run = isset( $assoc['dry-run'] );

		try {
			$client = DebiClientFactory::create();
		} catch ( \Throwable $e ) {
			\WP_CLI::error( 'Debi is not configured on this site: ' . $e->getMessage() );
		}

		if ( 'payments' === $resource ) {
			PaymentsTable::maybe_install();
		} else {
			MandatesTable::maybe_install();
		}

		$seen    = 0;
		$written = 0;
		$foreign = 0;
		$page    = 0;

		do {
			$params = array( 'limit' => self::PAGE_SIZE );
			if ( '' !== $cursor ) {
				$params['starting_after'] = $cursor;
			}

			try {
				$list = 'payments' === $resource ? $client->payments->all( $params ) : $client->mandates->all( $params );
			} catch ( \Throwable $e ) {
				\WP_CLI::error( sprintf( 'Debi list failed after cursor "%s": %s', $cursor, $e->getMessage() ) );
			}

			++$page;
			foreach ( $list->data() as $item ) {
				if ( $limit > 0 && $seen >= $limit ) {
					break 2;
				}
				++$seen;
				$cursor = isset( $item->id ) ? (string) $item->id : $cursor;

				$outcome = $item instanceof Payment
					? self::mirror_payment( $client, $item, $dry_run )
					: ( $item instanceof Mandate ? self::mirror_mandate( $item, $dry_run ) : 'skipped' );
				if ( 'written' === $outcome ) {
					++$written;
				} elseif ( 'foreign' === $outcome ) {
					++$foreign;
				}
			}

			\WP_CLI::log( sprintf( 'Page %d: %d seen so far. Resume with --starting-after=%s', $page, $seen, $cursor ) );
		} while ( null !== $list->nextCursor() );

		\WP_CLI::success(
			sprintf(
				'%s%d %s seen, %d mirrored, %d skipped (another site).',
				$dry_run ? 'Dry run: ' : '',
				$seen,
				$resource,
				$dry_run ? 0 : $written,
				$foreign
			)
		);
	}

	private static function mirror_payment( DebiClient $client, Payment $payment, bool $dry_run ): string {
		$subscription_id = isset( $payment->subscription ) && is_string( $payment->subscription ) ? $payment->subscription : '';
		$stamped         = BlogOwnership::stamped_blog_id( null, $payment->metadata ?? null );
		if ( '' !== $subscription_id ) {
			$from_subscription = self::subscription_blog_id( $client, $subscription_id );
			$stamped           = $from_subscription > 0 ? $from_subscription : $stamped;
		}
		if ( BlogOwnership::is_foreign( $stamped, BlogOwnership::current_blog_id() ) ) {
			return 'foreign';
		}
		if ( $dry_run ) {
			return 'written';
		}

		$payment_id = (string) ( $payment->id ?? '' );
		$order_id   = PaymentsTable::order_id_for( $payment_id );
		if ( 0 === $order_id ) {
			$order = OrderLocator::find_by_payment_id( $payment_id );
			if ( ! $order && '' !== $subscription_id ) {
				$order = OrderLocator::find_checkout_by_subscription( $subscription_id );
			}
			$order_id = $order ? (int) $order->get_id() : 0;
		}

		PaymentsTable::upsert( PaymentsTable::row_from_resource( $payment ), $order_id );
		return 'written';
	}

	private static function mirror_mandate( Mandate $mandate, bool $dry_run ): string {
		$mandate_id = (string) ( $mandate->id ?? '' );
		if ( BlogOwnership::is_foreign( BlogOwnership::stamped_blog_id( $mandate->metadata ?? null ), BlogOwnership::current_blog_id() ) ) {
			if ( ! $dry_run ) {
				MandatesTable::delete( $mandate_id );
			}
			return 'foreign';
		}
		if ( $dry_run ) {
			return 'written';
		}

		$order_id = MandatesTable::order_id_for( $mandate_id );
		if ( 0 === $order_id ) {
			$order    = OrderLocator::find_by_mandate_id( $mandate_id );
			$order_id = $order ? (int) $order->get_id() : 0;
		}

		MandatesTable::upsert( MandatesTable::row_from_resource( $mandate ), $order_id );
		return 'written';
	}

	/**
	 * The site a subscription is stamped for, 0 when none or when Debi cannot return it.
	 */
	private static function subscription_blog_id( DebiClient $client, string $subscription_id ): int {
		if ( ! array_key_exists( $subscription_id, self::$subscription_blogs ) ) {
			try {
				$subscription = $client->subscriptions->retrieve( $subscription_id );
				$blog_id      = BlogOwnership::stamped_blog_id( $subscription->metadata ?? null );
			} catch ( \Throwable $e ) {
				$blog_id = 0;
			}
			self::$subscription_blogs[ $subscription_id ] = $blog_id;
		}
		return self::$subscription_blogs[ $subscription_id ];
	}
}
