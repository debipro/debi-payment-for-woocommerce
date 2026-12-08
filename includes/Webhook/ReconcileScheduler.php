<?php
/**
 * @package Debi_Payment_For_WooCommerce
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace DebiPro\Webhook;

/**
 * Daily automatic reconcile: the scheduled form of `wp debipro reconcile-orders`.
 *
 * Webhooks drive the projection, and a delivery that fails transiently is redelivered
 * by Debi; this catches what still slips through (an endpoint down longer than Debi's
 * retries, an event the endpoint was not yet subscribed to). Once a day it queues one
 * Action Scheduler action per open Debi-linked order, so a store with hundreds of
 * installment plans spreads the Debi calls over the queue runner instead of doing them
 * in one request. Each action re-projects that order (meta, status rules, payments
 * mirror, `debipro_payment_projected`), exactly like the CLI.
 *
 * Per site: Action Scheduler is per-site on multisite, and each site has its own key.
 * No-op when Action Scheduler (bundled with WooCommerce) is unavailable.
 */
final class ReconcileScheduler {

	public const DAILY_HOOK = 'debipro_reconcile_open_orders';
	public const ORDER_HOOK = 'debipro_reconcile_order';
	public const GROUP      = 'debipro';

	public static function init(): void {
		add_action( self::DAILY_HOOK, array( __CLASS__, 'enqueue_open_orders' ) );
		add_action( self::ORDER_HOOK, array( __CLASS__, 'reconcile_order' ) );
		add_action( 'action_scheduler_init', array( __CLASS__, 'ensure_scheduled' ) );
	}

	/**
	 * Register the daily action once per site. Cheap when it already exists.
	 */
	public static function ensure_scheduled(): void {
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}
		if ( as_has_scheduled_action( self::DAILY_HOOK, array(), self::GROUP ) ) {
			return;
		}
		as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::DAILY_HOOK, array(), self::GROUP );
	}

	/**
	 * Queue one reconcile action per open Debi-linked order.
	 *
	 * @return int Actions queued.
	 */
	public static function enqueue_open_orders(): int {
		return self::enqueue( OrderLocator::find_open_debipro_order_ids() );
	}

	/**
	 * Queue one reconcile action per order, skipping orders that already have one
	 * pending (a previous run the queue has not drained yet).
	 *
	 * @param list<int> $order_ids
	 * @return int Actions queued.
	 */
	public static function enqueue( array $order_ids ): int {
		if ( ! function_exists( 'as_enqueue_async_action' ) || ! function_exists( 'as_has_scheduled_action' ) ) {
			return 0;
		}

		$queued = 0;
		foreach ( $order_ids as $order_id ) {
			$args = array( $order_id );
			if ( as_has_scheduled_action( self::ORDER_HOOK, $args, self::GROUP ) ) {
				continue;
			}
			as_enqueue_async_action( self::ORDER_HOOK, $args, self::GROUP );
			++$queued;
		}
		return $queued;
	}

	/**
	 * Re-project one order from live Debi data.
	 *
	 * @param int|string $order_id
	 */
	public static function reconcile_order( $order_id ): void {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $order_id ) : null;
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		OrderSync::reproject_order( $order );
	}

	/**
	 * Drop the daily action (plugin deactivation). Queued per-order actions are left to
	 * finish or fail on their own.
	 */
	public static function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::DAILY_HOOK, array(), self::GROUP );
		}
	}
}
