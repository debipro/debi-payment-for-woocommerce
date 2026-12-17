<?php
/**
 * Unit tests for the local payments mirror table.
 *
 * @package Debi_Payment_For_WooCommerce
 */

declare( strict_types=1 );

namespace Tucuota\DebiPaymentForWooCommerce\Tests\Unit;

use Debi\Resource\Customer;
use Debi\Resource\Payment;
use DebiPro\Payment\PaymentsTable;
use DebiPro\Webhook\DebiSnapshotFetcher;
use PHPUnit\Framework\TestCase;

/**
 * @covers \DebiPro\Payment\PaymentsTable
 */
final class PaymentsTableTest extends TestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	public function test_row_from_resource_maps_installment_and_dates(): void {
		$payment                               = new Payment();
		$payment->id                           = 'PY1';
		$payment->subscription                 = 'SUB1';
		$payment->subscription_payment_number  = '10';
		$payment->amount                       = 70000;
		$payment->amount_refunded              = 0;
		$payment->currency                     = 'ARS';
		$payment->status                       = 'approved';
		$payment->description                  = 'Order 1 - Product 2';
		$payment->charge_date                  = '2026-11-21';
		$payment->effective_charged_date       = '2026-11-25';
		$payment->estimated_accreditation_date = '2026-12-13';
		$payment->livemode                     = true;
		$payment->created_at                   = '2026-11-18T00:01:03-03:00';
		$payment->updated_at                   = '2026-11-25T10:00:14-03:00';

		$row = PaymentsTable::row_from_resource( $payment );

		$this->assertSame( 'PY1', $row['payment_id'] );
		$this->assertSame( 'SUB1', $row['subscription_id'] );
		$this->assertSame( 10, $row['subscription_payment_number'] );
		$this->assertSame( 70000.0, $row['amount'] );
		$this->assertSame( 'approved', $row['status'] );
		// Calendar days are kept as Debi's local day, never shifted to UTC.
		$this->assertSame( '2026-11-21', $row['charge_date'] );
		$this->assertSame( '2026-11-25', $row['effective_charged_date'] );
		$this->assertSame( '2026-12-13', $row['estimated_accreditation_date'] );
		$this->assertSame( 1, $row['livemode'] );
		$this->assertSame( '2026-11-18 03:01:03', $row['debi_created_at'] );
	}

	public function test_row_from_resource_leaves_absent_fields_null(): void {
		$payment         = new Payment();
		$payment->id     = 'PY2';
		$payment->status = 'pending_submission';

		$row = PaymentsTable::row_from_resource( $payment );

		$this->assertSame( '', $row['subscription_id'] );
		$this->assertNull( $row['subscription_payment_number'] );
		$this->assertNull( $row['charge_date'] );
		$this->assertNull( $row['effective_charged_date'] );
		$this->assertNull( $row['estimated_accreditation_date'] );
	}

	public function test_payment_row_feeds_both_projection_and_mirror(): void {
		$payment                              = new Payment();
		$payment->id                          = 'PY3';
		$payment->amount                      = 100;
		$payment->status                      = 'rejected';
		$payment->charge_date                 = '2026-10-21';
		$payment->subscription_payment_number = '2';

		$row = DebiSnapshotFetcher::payment_row( $payment );

		$this->assertSame( 'PY3', $row['id'] );
		$this->assertSame( 100.0, $row['amount'] );
		$this->assertSame( 'rejected', $row['status'] );
		$this->assertSame( 'PY3', $row['payment_id'] );
		$this->assertSame( '2026-10-21', $row['charge_date'] );
		$this->assertSame( 2, $row['subscription_payment_number'] );
	}

	public function test_upsert_writes_one_atomic_statement_linked_to_the_order(): void {
		$wpdb            = $this->fake_wpdb();
		$GLOBALS['wpdb'] = $wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test double.

		$payment         = new Payment();
		$payment->id     = 'PY1';
		$payment->amount = 70000;
		$payment->status = 'approved';

		PaymentsTable::upsert( PaymentsTable::row_from_resource( $payment ), 5883 );

		$this->assertCount( 1, $wpdb->queries );
		[ $sql, $args ] = $wpdb->queries[0];
		$this->assertStringStartsWith( 'INSERT INTO wp_debipro_payments (payment_id, order_id,', $sql );
		$this->assertStringContainsString( 'ON DUPLICATE KEY UPDATE', $sql );
		$this->assertSame( 'PY1', $args[0] );
		$this->assertSame( 5883, $args[1] );
		// Absent calendar days are written as NULL, not as an empty / zero date.
		$this->assertStringContainsString( 'NULL', $sql );
		// The first-seen timestamp survives later refreshes.
		$this->assertStringNotContainsString( 'created_at = VALUES(created_at)', $sql );
		$this->assertStringContainsString( 'updated_at = VALUES(updated_at)', $sql );
	}

	public function test_row_from_resource_maps_customer_and_product_metadata(): void {
		$customer        = new Customer();
		$customer->id    = 'CS1';
		$customer->name  = 'Customer One';
		$customer->email = 'customer@example.com';

		$payment           = new Payment();
		$payment->id       = 'PY4';
		$payment->customer = $customer;
		$payment->metadata = array( 'product_id' => '229' );

		$row = PaymentsTable::row_from_resource( $payment );

		$this->assertSame( 'CS1', $row['customer_id'] );
		$this->assertSame( 'Customer One', $row['customer_name'] );
		$this->assertSame( 'customer@example.com', $row['customer_email'] );
		$this->assertSame( 229, $row['product_id'] );
		$this->assertSame( '', $row['link_id'] );
	}

	public function test_upsert_keeps_a_payment_without_order(): void {
		$wpdb            = $this->fake_wpdb();
		$GLOBALS['wpdb'] = $wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test double.

		PaymentsTable::upsert( array( 'payment_id' => '' ) );
		$this->assertCount( 0, $wpdb->queries, 'A row without a payment id is never written.' );

		PaymentsTable::upsert( array( 'payment_id' => 'PY1' ) );
		$this->assertCount( 1, $wpdb->queries );
		$this->assertSame( 0, $wpdb->queries[0][1][1], 'A charge with no order is stored with order_id 0.' );
	}

	public function test_upsert_never_unlinks_a_known_order_or_product(): void {
		$wpdb            = $this->fake_wpdb();
		$GLOBALS['wpdb'] = $wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test double.

		PaymentsTable::upsert( array( 'payment_id' => 'PY1' ) );

		$sql = $wpdb->queries[0][0];
		$this->assertStringContainsString( 'order_id = IF(VALUES(order_id) = 0, order_id, VALUES(order_id))', $sql );
		$this->assertStringContainsString( 'product_id = IF(VALUES(product_id) = 0, product_id, VALUES(product_id))', $sql );
		$this->assertStringContainsString( "customer_id = IF(VALUES(customer_id) = '', customer_id, VALUES(customer_id))", $sql );
		$this->assertStringContainsString( 'status = VALUES(status)', $sql );
	}

	private function fake_wpdb(): object {
		return new class() {
			public string $prefix = 'wp_';
			/** @var array<int,array{0:string,1:array<int,mixed>}> */
			public array $queries = array();

			/**
			 * @param array<int,mixed> $args
			 * @return array{0:string,1:array<int,mixed>}
			 */
			public function prepare( string $query, array $args ): array {
				return array( $query, $args );
			}

			/**
			 * @param array{0:string,1:array<int,mixed>} $prepared
			 */
			public function query( $prepared ): void {
				$this->queries[] = $prepared;
			}
		};
	}
}
