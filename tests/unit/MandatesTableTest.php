<?php
/**
 * Unit tests for the local mandates mirror table.
 *
 * @package Debi_Payment_For_WooCommerce
 */

declare( strict_types=1 );

namespace Tucuota\DebiPaymentForWooCommerce\Tests\Unit;

use Debi\Resource\Customer;
use Debi\Resource\Mandate;
use Debi\Resource\PaymentMethod;
use DebiPro\Mandate\MandatesTable;
use PHPUnit\Framework\TestCase;

/**
 * @covers \DebiPro\Mandate\MandatesTable
 */
final class MandatesTableTest extends TestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	public function test_row_from_resource_maps_customer_card_and_product(): void {
		$customer        = new Customer();
		$customer->id    = 'CS1';
		$customer->name  = 'Customer One';
		$customer->email = 'customer@example.com';

		$pm       = new PaymentMethod();
		$pm->type = 'card';
		$pm->card = (object) array(
			'network'          => 'visa',
			'last_four_digits' => '4242',
		);

		$mandate                 = new Mandate();
		$mandate->id             = 'MA1';
		$mandate->status         = 'active';
		$mandate->livemode       = true;
		$mandate->customer       = $customer;
		$mandate->payment_method = $pm;
		$mandate->metadata       = array(
			'blog_id'    => '2',
			'product_id' => '219',
		);
		$mandate->created_at     = '2026-12-11T19:04:47-03:00';

		$row = MandatesTable::row_from_resource( $mandate );

		$this->assertSame( 'MA1', $row['mandate_id'] );
		$this->assertSame( 219, $row['product_id'] );
		$this->assertSame( 'CS1', $row['customer_id'] );
		$this->assertSame( 'Customer One', $row['customer_name'] );
		$this->assertSame( 'customer@example.com', $row['customer_email'] );
		$this->assertSame( 'active', $row['status'] );
		$this->assertSame( 'card', $row['payment_method_type'] );
		$this->assertSame( 'visa', $row['card_brand'] );
		$this->assertSame( '4242', $row['card_last4'] );
		$this->assertSame( 1, $row['livemode'] );
		$this->assertSame( '2026-12-11 22:04:47', $row['debi_created_at'] );
		$this->assertNull( $row['debi_updated_at'] );
	}

	public function test_upsert_keeps_a_mandate_without_order_and_never_unlinks_one(): void {
		$wpdb            = $this->fake_wpdb();
		$GLOBALS['wpdb'] = $wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test double.

		MandatesTable::upsert( array( 'mandate_id' => '' ) );
		$this->assertCount( 0, $wpdb->queries, 'A row without a mandate id is never written.' );

		MandatesTable::upsert( array( 'mandate_id' => 'MA1' ) );

		$this->assertCount( 1, $wpdb->queries );
		[ $sql, $args ] = $wpdb->queries[0];
		$this->assertStringStartsWith( 'INSERT INTO wp_debipro_mandates (mandate_id, order_id,', $sql );
		$this->assertSame( array( 'MA1', 0 ), array_slice( $args, 0, 2 ) );
		$this->assertStringContainsString( 'order_id = IF(VALUES(order_id) = 0, order_id, VALUES(order_id))', $sql );
		$this->assertStringContainsString( 'status = VALUES(status)', $sql );
		$this->assertStringNotContainsString( 'created_at = VALUES(created_at)', $sql );
	}

	public function test_without_order_filter_needs_no_bound_values(): void {
		$wpdb            = $this->fake_wpdb();
		$GLOBALS['wpdb'] = $wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test double.

		MandatesTable::count_rows( '', '', true );

		$this->assertStringContainsString( 'WHERE order_id = 0', $wpdb->last_var_query );
	}

	private function fake_wpdb(): object {
		return new class() {
			public string $prefix = 'wp_';
			/** @var array<int,array{0:string,1:array<int,mixed>}> */
			public array $queries         = array();
			public string $last_var_query = '';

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

			/**
			 * @param string|array{0:string,1:array<int,mixed>} $query
			 */
			public function get_var( $query ): int {
				$this->last_var_query = is_array( $query ) ? $query[0] : $query;
				return 0;
			}
		};
	}
}
