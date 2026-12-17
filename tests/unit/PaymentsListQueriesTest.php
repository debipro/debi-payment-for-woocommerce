<?php
/**
 * Unit tests for the admin list-screen query helpers on the payments mirror.
 *
 * @package Debi_Payment_For_WooCommerce
 */

declare( strict_types=1 );

namespace Tucuota\DebiPaymentForWooCommerce\Tests\Unit;

use DebiPro\Payment\PaymentsTable;
use PHPUnit\Framework\TestCase;

/**
 * @covers \DebiPro\Payment\PaymentsTable
 */
final class PaymentsListQueriesTest extends TestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	public function test_count_rows_without_filters_has_no_where(): void {
		$wpdb            = $this->fake_wpdb( array( 'var' => 7 ) );
		$GLOBALS['wpdb'] = $wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test double.

		$this->assertSame( 7, PaymentsTable::count_rows() );
		$this->assertCount( 0, $wpdb->prepared, 'An unfiltered count must not go through prepare().' );
		$this->assertStringNotContainsString( 'WHERE', $wpdb->last_var_query );
	}

	public function test_count_rows_with_status_and_text_search_binds_both(): void {
		$wpdb            = $this->fake_wpdb( array( 'var' => 2 ) );
		$GLOBALS['wpdb'] = $wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test double.

		PaymentsTable::count_rows( 'rejected', ' SB123 ' );

		$query = $wpdb->prepared[0]['query'];
		$this->assertStringContainsString( 'status = %s AND (payment_id = %s OR subscription_id = %s)', $query );
		$this->assertStringNotContainsString( 'order_id', $query, 'A non-numeric search cannot be an order id.' );
		$this->assertSame( array( 'rejected', 'SB123', 'SB123' ), $wpdb->prepared[0]['args'] );
	}

	public function test_numeric_search_also_matches_the_order_id(): void {
		$wpdb            = $this->fake_wpdb( array( 'rows' => array() ) );
		$GLOBALS['wpdb'] = $wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test double.

		PaymentsTable::paged_rows( 20, 0, '', '5396' );

		$this->assertStringContainsString( 'OR order_id = %d', $wpdb->prepared[0]['query'] );
		$this->assertSame( array( '5396', '5396', 5396, 20, 0 ), $wpdb->prepared[0]['args'] );
	}

	public function test_paged_rows_sorts_by_due_date_with_a_stable_tie_break(): void {
		$wpdb            = $this->fake_wpdb( array( 'rows' => array( array( 'payment_id' => 'PY1' ) ) ) );
		$GLOBALS['wpdb'] = $wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test double.

		$rows = PaymentsTable::paged_rows();

		$this->assertSame( 'PY1', $rows[0]['payment_id'] );
		$this->assertStringContainsString( 'ORDER BY charge_date DESC, payment_id DESC LIMIT %d OFFSET %d', $wpdb->prepared[0]['query'] );
		$this->assertSame( array( 20, 0 ), $wpdb->prepared[0]['args'] );
	}

	public function test_paged_rows_whitelists_orderby_and_clamps_paging(): void {
		$wpdb            = $this->fake_wpdb( array( 'rows' => array() ) );
		$GLOBALS['wpdb'] = $wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test double.

		PaymentsTable::paged_rows( 10000, -5, '', '', 'amount; DROP TABLE x', 'asc' );

		$query = $wpdb->prepared[0]['query'];
		$this->assertStringContainsString( 'ORDER BY charge_date ASC', $query );
		$this->assertStringNotContainsString( 'DROP TABLE', $query );
		$this->assertSame( array( 200, 0 ), $wpdb->prepared[0]['args'] );
	}

	public function test_status_counts_maps_rows(): void {
		$wpdb            = $this->fake_wpdb(
			array(
				'rows' => array(
					array(
						'status' => 'approved',
						'c'      => '40',
					),
					array(
						'status' => 'rejected',
						'c'      => '3',
					),
				),
			)
		);
		$GLOBALS['wpdb'] = $wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test double.

		$this->assertSame(
			array(
				'approved' => 40,
				'rejected' => 3,
			),
			PaymentsTable::status_counts()
		);
	}

	private function fake_wpdb( array $results = array() ): object {
		return new class( $results ) {
			public string $prefix = 'wp_';
			/** @var array<int,array{query:string,args:array<int,mixed>}> */
			public array $prepared        = array();
			public string $last_var_query = '';
			/** @var array<string,mixed> */
			private array $results;

			/**
			 * @param array<string,mixed> $results
			 */
			public function __construct( array $results ) {
				$this->results = $results;
			}

			/**
			 * @param mixed ...$args
			 * @return string
			 */
			public function prepare( string $query, ...$args ): string {
				if ( 1 === count( $args ) && is_array( $args[0] ) ) {
					$args = $args[0];
				}
				$this->prepared[] = array(
					'query' => $query,
					'args'  => array_values( $args ),
				);
				return $query;
			}

			/**
			 * @param string $query
			 * @return mixed
			 */
			public function get_var( $query ) {
				$this->last_var_query = (string) $query;
				return $this->results['var'] ?? 0;
			}

			/**
			 * @param string $query
			 * @param mixed  $output
			 * @return array<int,array<string,mixed>>
			 */
			public function get_results( $query, $output = null ) {
				return $this->results['rows'] ?? array();
			}
		};
	}
}
