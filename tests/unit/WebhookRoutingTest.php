<?php
/**
 * Unit tests for how verified webhook events are routed and acknowledged.
 *
 * @package Debi_Payment_For_WooCommerce
 */

declare( strict_types=1 );

namespace Tucuota\DebiPaymentForWooCommerce\Tests\Unit;

use Debi\Webhook;
use DebiPro\Webhook\OrderSync;
use DebiPro\Webhook\WebhookController;
use PHPUnit\Framework\TestCase;

/**
 * @covers \DebiPro\Webhook\WebhookController
 * @covers \DebiPro\Webhook\OrderSync
 */
final class WebhookRoutingTest extends TestCase {

	private const SECRET = 'whsec_test_secret';

	public function test_refund_event_routes_to_the_refunded_payment(): void {
		$ids = WebhookController::ids_from(
			$this->event(
				array(
					'id'          => 'EV1',
					'type'        => 'refund.approved',
					'resource'    => 'refund',
					'resource_id' => 'RF1',
					'data'        => array(
						'object' => array(
							'id'         => 'RF1',
							'object'     => 'refund',
							'payment_id' => 'PY1',
							'status'     => 'approved',
						),
					),
				)
			)
		);

		$this->assertSame( 'PY1', $ids['payment_id'] );
		$this->assertSame( '', $ids['subscription_id'] );
	}

	public function test_refund_events_refresh_the_payment(): void {
		foreach ( array( 'refund.created', 'refund.approved', 'refund.failed' ) as $type ) {
			$this->assertContains( $type, OrderSync::PAYMENT_EVENTS );
		}
	}

	public function test_transient_failures_are_retried_and_settled_results_are_not(): void {
		foreach ( array( 'busy', 'client_error', 'fetch_failed', 'inbound_create_failed', 'mandate_order_failed' ) as $result ) {
			$this->assertContains( $result, OrderSync::RETRYABLE_RESULTS, "{$result} must be redelivered." );
		}
		// Retrying these would only repeat the same outcome.
		foreach ( array( 'ignored', 'duplicate', 'other_blog', 'orphan_ignored', 'payment_not_found', 'missing_payment_id' ) as $result ) {
			$this->assertNotContains( $result, OrderSync::RETRYABLE_RESULTS, "{$result} must be acknowledged." );
		}
	}

	/**
	 * @param array<string, mixed> $body
	 */
	private function event( array $body ): \Debi\Resource\Event {
		$payload   = (string) json_encode( $body );
		$timestamp = time();
		$header    = 't=' . $timestamp . ',v1=' . hash_hmac( 'sha256', $timestamp . '.' . $payload, self::SECRET );
		return Webhook::constructEvent( $payload, $header, self::SECRET );
	}
}
