<?php
/**
 * @package Debi_Payment_For_WooCommerce
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace DebiPro\Admin;

use DebiPro\Payment\PaymentsTable;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Read-only admin list of the current store's Debi payments mirror.
 *
 * Reads the per-site {@see PaymentsTable} directly; it never calls Debi.
 */
final class PaymentsListTable extends \WP_List_Table {

	private const PER_PAGE = 20;

	/** Statuses where the charge did not collect: Debi gave up on it, or it is being retried. */
	private const PROBLEM_STATUSES = array( 'rejected', 'cancelled', 'failed', 'will_retry' );

	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'debipro_payment',
				'plural'   => 'debipro_payments',
				'ajax'     => false,
			)
		);
	}

	/**
	 * The full column set. Static so {@see PaymentsPage} can register it for the
	 * Screen Options column toggles without constructing the table.
	 *
	 * @return array<string,string>
	 */
	public static function columns(): array {
		return array(
			'payment_id'                   => __( 'Payment', 'debi-payment-for-woocommerce' ),
			'order'                        => __( 'Order', 'debi-payment-for-woocommerce' ),
			'customer'                     => __( 'Customer', 'debi-payment-for-woocommerce' ),
			'subscription_payment_number'  => _x( 'Installment', 'payment column', 'debi-payment-for-woocommerce' ),
			'amount'                       => __( 'Amount', 'debi-payment-for-woocommerce' ),
			'status'                       => __( 'Status', 'debi-payment-for-woocommerce' ),
			'charge_date'                  => __( 'Due', 'debi-payment-for-woocommerce' ),
			'effective_charged_date'       => __( 'Charged', 'debi-payment-for-woocommerce' ),
			'estimated_accreditation_date' => __( 'Accreditation', 'debi-payment-for-woocommerce' ),
			'subscription_id'              => __( 'Subscription', 'debi-payment-for-woocommerce' ),
			'description'                  => __( 'Description', 'debi-payment-for-woocommerce' ),
			'livemode'                     => __( 'Mode', 'debi-payment-for-woocommerce' ),
			'debi_created_at'              => __( 'Debi created', 'debi-payment-for-woocommerce' ),
			'debi_updated_at'              => __( 'Debi updated', 'debi-payment-for-woocommerce' ),
			'created_at'                   => __( 'Mirrored', 'debi-payment-for-woocommerce' ),
			'updated_at'                   => __( 'Synced', 'debi-payment-for-woocommerce' ),
		);
	}

	/**
	 * Columns hidden by default; the admin can reveal any of them from Screen Options.
	 *
	 * @return array<int,string>
	 */
	public static function default_hidden(): array {
		return array( 'description', 'livemode', 'debi_created_at', 'debi_updated_at', 'created_at', 'updated_at' );
	}

	/**
	 * @return array<string,string>
	 */
	public function get_columns(): array {
		return self::columns();
	}

	/**
	 * @return array<string,array{0:string,1:bool}>
	 */
	protected function get_sortable_columns(): array {
		return array(
			'order'                        => array( 'order_id', false ),
			'subscription_payment_number'  => array( 'subscription_payment_number', false ),
			'amount'                       => array( 'amount', false ),
			'status'                       => array( 'status', false ),
			'charge_date'                  => array( 'charge_date', true ),
			'effective_charged_date'       => array( 'effective_charged_date', false ),
			'estimated_accreditation_date' => array( 'estimated_accreditation_date', false ),
			'livemode'                     => array( 'livemode', false ),
			'debi_created_at'              => array( 'debi_created_at', false ),
			'debi_updated_at'              => array( 'debi_updated_at', false ),
			'created_at'                   => array( 'created_at', false ),
			'updated_at'                   => array( 'updated_at', false ),
		);
	}

	/**
	 * Status filter links above the table.
	 *
	 * @return array<string,string>
	 */
	protected function get_views(): array {
		$counts        = PaymentsTable::status_counts();
		$current       = $this->current_status();
		$without_order = $this->without_order();
		$base          = menu_page_url( PaymentsPage::SLUG, false );

		$views                  = array();
		$views['all']           = sprintf(
			'<a href="%s"%s>%s <span class="count">(%d)</span></a>',
			esc_url( $base ),
			'' === $current && ! $without_order ? ' class="current"' : '',
			esc_html_x( 'All', 'payments filter', 'debi-payment-for-woocommerce' ),
			(int) array_sum( $counts )
		);
		$views['without_order'] = sprintf(
			'<a href="%s"%s>%s <span class="count">(%d)</span></a>',
			esc_url( add_query_arg( 'without_order', '1', $base ) ),
			$without_order ? ' class="current"' : '',
			esc_html__( 'Without order', 'debi-payment-for-woocommerce' ),
			PaymentsTable::count_rows( '', '', true )
		);

		foreach ( $counts as $status => $count ) {
			if ( '' === $status ) {
				continue;
			}
			$views[ $status ] = sprintf(
				'<a href="%s"%s>%s <span class="count">(%d)</span></a>',
				esc_url( add_query_arg( 'status', rawurlencode( $status ), $base ) ),
				$current === $status && ! $without_order ? ' class="current"' : '',
				esc_html( self::status_label( $status ) ),
				(int) $count
			);
		}

		return $views;
	}

	public function no_items(): void {
		esc_html_e( 'No Debi payments on this store yet.', 'debi-payment-for-woocommerce' );
	}

	public function prepare_items(): void {
		$hidden = function_exists( 'get_hidden_columns' ) && $this->screen
			? get_hidden_columns( $this->screen )
			: array();

		$this->_column_headers = array(
			$this->get_columns(),
			$hidden,
			$this->get_sortable_columns(),
			'payment_id',
		);

		$status   = $this->current_status();
		$search   = $this->current_search();
		$per_page = self::PER_PAGE;
		$offset   = ( $this->get_pagenum() - 1 ) * $per_page;

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only list; GET sort/filter needs no nonce.
		$orderby = isset( $_REQUEST['orderby'] ) ? sanitize_key( (string) wp_unslash( $_REQUEST['orderby'] ) ) : 'charge_date';
		$order   = ( isset( $_REQUEST['order'] ) && 'asc' === strtolower( (string) wp_unslash( $_REQUEST['order'] ) ) ) ? 'ASC' : 'DESC';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$without_order = $this->without_order();
		$this->items   = PaymentsTable::paged_rows( $per_page, $offset, $status, $search, $orderby, $order, $without_order );

		$total = PaymentsTable::count_rows( $status, $search, $without_order );
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( $total / $per_page ),
			)
		);
	}

	/**
	 * Primary column: the Debi payment id.
	 *
	 * @param array<string,mixed> $item
	 */
	public function column_payment_id( array $item ): string {
		$id = (string) ( $item['payment_id'] ?? '' );
		return '<code>' . esc_html( $id ) . '</code>';
	}

	/**
	 * The order the payment settles, linked to its edit screen, with the billing name.
	 *
	 * @param array<string,mixed> $item
	 */
	public function column_order( array $item ): string {
		$order_id = (int) ( $item['order_id'] ?? 0 );
		if ( $order_id <= 0 ) {
			return '&mdash;';
		}

		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof \WC_Order ) {
			/* translators: %d: order id. */
			return esc_html( sprintf( __( '#%d (deleted)', 'debi-payment-for-woocommerce' ), $order_id ) );
		}

		$label = '<a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( (string) $order_id ) . '</a>';
		$name  = trim( $order->get_formatted_billing_full_name() );
		if ( '' !== $name ) {
			$label .= '<br><span class="description">' . esc_html( $name ) . '</span>';
		}
		return $label;
	}

	/**
	 * The Debi customer: name over email.
	 *
	 * @param array<string,mixed> $item
	 */
	public function column_customer( array $item ): string {
		return self::customer_cell( $item );
	}

	/**
	 * Customer name over email, or the Debi customer id when neither is known.
	 *
	 * @param array<string,mixed> $item
	 */
	public static function customer_cell( array $item ): string {
		$name  = (string) ( $item['customer_name'] ?? '' );
		$email = (string) ( $item['customer_email'] ?? '' );
		if ( '' === $name && '' === $email ) {
			$id = (string) ( $item['customer_id'] ?? '' );
			return '' !== $id ? '<code>' . esc_html( $id ) . '</code>' : '&mdash;';
		}
		$out = esc_html( '' !== $name ? $name : $email );
		if ( '' !== $name && '' !== $email ) {
			$out .= '<br><span class="description">' . esc_html( $email ) . '</span>';
		}
		return $out;
	}

	/**
	 * Debi's position of this payment within its subscription.
	 *
	 * @param array<string,mixed> $item
	 */
	public function column_subscription_payment_number( array $item ): string {
		$number = $item['subscription_payment_number'] ?? null;
		return ( null === $number || '' === $number ) ? '&mdash;' : esc_html( '#' . (int) $number );
	}

	/**
	 * Charged amount, with the refunded part when there is one.
	 *
	 * @param array<string,mixed> $item
	 */
	public function column_amount( array $item ): string {
		$currency = strtoupper( (string) ( $item['currency'] ?? '' ) );
		$out      = self::money( (float) ( $item['amount'] ?? 0 ) );
		if ( '' !== $currency ) {
			$out .= ' <span class="description">' . esc_html( $currency ) . '</span>';
		}

		$refunded = (float) ( $item['amount_refunded'] ?? 0 );
		if ( $refunded > 0 ) {
			$out .= '<br><span class="description">' . sprintf(
				/* translators: %s: refunded amount. */
				esc_html__( '%s refunded', 'debi-payment-for-woocommerce' ),
				self::money( $refunded )
			) . '</span>';
		}
		return $out;
	}

	/**
	 * Status, emphasized when the charge did not collect.
	 *
	 * @param array<string,mixed> $item
	 */
	public function column_status( array $item ): string {
		$status = (string) ( $item['status'] ?? '' );
		if ( '' === $status ) {
			return '&mdash;';
		}
		$label = esc_html( self::status_label( $status ) );
		return in_array( $status, self::PROBLEM_STATUSES, true )
			? '<strong style="color:#b32d2e">' . $label . '</strong>'
			: $label;
	}

	/**
	 * @param array<string,mixed> $item
	 */
	public function column_charge_date( array $item ): string {
		return self::format_day( $item['charge_date'] ?? null );
	}

	/**
	 * @param array<string,mixed> $item
	 */
	public function column_effective_charged_date( array $item ): string {
		return self::format_day( $item['effective_charged_date'] ?? null );
	}

	/**
	 * @param array<string,mixed> $item
	 */
	public function column_estimated_accreditation_date( array $item ): string {
		return self::format_day( $item['estimated_accreditation_date'] ?? null );
	}

	/**
	 * @param array<string,mixed> $item
	 */
	public function column_subscription_id( array $item ): string {
		$id = (string) ( $item['subscription_id'] ?? '' );
		return '' !== $id ? '<code>' . esc_html( $id ) . '</code>' : '&mdash;';
	}

	/**
	 * @param array<string,mixed> $item
	 */
	public function column_livemode( array $item ): string {
		return ! empty( $item['livemode'] )
			? esc_html__( 'Live', 'debi-payment-for-woocommerce' )
			: '<span class="description">' . esc_html_x( 'Test', 'payment mode', 'debi-payment-for-woocommerce' ) . '</span>';
	}

	/**
	 * @param array<string,mixed> $item
	 */
	public function column_debi_created_at( array $item ): string {
		return self::format_gmt( $item['debi_created_at'] ?? null );
	}

	/**
	 * @param array<string,mixed> $item
	 */
	public function column_debi_updated_at( array $item ): string {
		return self::format_gmt( $item['debi_updated_at'] ?? null );
	}

	/**
	 * @param array<string,mixed> $item
	 */
	public function column_created_at( array $item ): string {
		return self::format_gmt( $item['created_at'] ?? null );
	}

	/**
	 * @param array<string,mixed> $item
	 */
	public function column_updated_at( array $item ): string {
		return self::format_gmt( $item['updated_at'] ?? null );
	}

	/**
	 * Fallback renderer for any column without a dedicated method.
	 *
	 * @param array<string,mixed> $item
	 * @param string              $column_name
	 * @return string
	 */
	public function column_default( $item, $column_name ): string {
		$value = $item[ $column_name ] ?? '';
		$value = is_scalar( $value ) ? (string) $value : '';
		return '' !== $value ? esc_html( $value ) : '&mdash;';
	}

	private function current_status(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only GET filter.
		return isset( $_REQUEST['status'] ) ? sanitize_text_field( (string) wp_unslash( $_REQUEST['status'] ) ) : '';
	}

	private function without_order(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only GET filter.
		return ! empty( $_REQUEST['without_order'] );
	}

	private function current_search(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only GET search.
		return isset( $_REQUEST['s'] ) ? sanitize_text_field( (string) wp_unslash( $_REQUEST['s'] ) ) : '';
	}

	/** Translated label for a Debi payment status; unknown values are humanized (`foo_bar` → "Foo bar"). */
	private static function status_label( string $status ): string {
		$labels = array(
			'pending'            => _x( 'Pending', 'payment status', 'debi-payment-for-woocommerce' ),
			'submitted'          => _x( 'Submitted', 'payment status', 'debi-payment-for-woocommerce' ),
			'approved'           => _x( 'Approved', 'payment status', 'debi-payment-for-woocommerce' ),
			'rejected'           => _x( 'Rejected', 'payment status', 'debi-payment-for-woocommerce' ),
			'will_retry'         => _x( 'Will retry', 'payment status', 'debi-payment-for-woocommerce' ),
			'failed'             => _x( 'Failed', 'payment status', 'debi-payment-for-woocommerce' ),
			'cancelled'          => _x( 'Cancelled', 'payment status', 'debi-payment-for-woocommerce' ),
			'refunded'           => _x( 'Refunded', 'payment status', 'debi-payment-for-woocommerce' ),
			'partially_refunded' => _x( 'Partially refunded', 'payment status', 'debi-payment-for-woocommerce' ),
		);
		return $labels[ $status ] ?? ucfirst( str_replace( '_', ' ', $status ) );
	}

	private static function money( float $amount ): string {
		return function_exists( 'wc_price' )
			? wp_kses_post( wc_price( $amount ) )
			: esc_html( number_format_i18n( $amount, 2 ) );
	}

	/**
	 * A stored calendar day (`Y-m-d`, already the merchant's local day) in the site's
	 * date format, without any timezone conversion.
	 *
	 * @param mixed $value
	 */
	private static function format_day( $value ): string {
		$value = (string) $value;
		if ( '' === $value || '0000-00-00' === $value ) {
			return '&mdash;';
		}
		return esc_html( mysql2date( get_option( 'date_format' ), $value . ' 00:00:00' ) );
	}

	/**
	 * A stored GMT datetime in the site's timezone.
	 *
	 * @param mixed $value
	 */
	private static function format_gmt( $value ): string {
		$value = (string) $value;
		if ( '' === $value || '0000-00-00 00:00:00' === $value ) {
			return '&mdash;';
		}
		$ts = strtotime( $value . ' UTC' );
		if ( ! $ts ) {
			return '&mdash;';
		}
		return esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts ) );
	}
}
