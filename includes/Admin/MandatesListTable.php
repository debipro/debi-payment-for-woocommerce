<?php
/**
 * @package Debi_Payment_For_WooCommerce
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace DebiPro\Admin;

use DebiPro\Mandate\MandatesTable;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Read-only admin list of the current store's Debi mandates mirror.
 *
 * Reads the per-site {@see MandatesTable} directly; it never calls Debi.
 */
final class MandatesListTable extends \WP_List_Table {

	private const PER_PAGE = 20;

	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'debipro_mandate',
				'plural'   => 'debipro_mandates',
				'ajax'     => false,
			)
		);
	}

	/**
	 * The full column set. Static so {@see MandatesPage} can register it for the
	 * Screen Options column toggles without constructing the table.
	 *
	 * @return array<string,string>
	 */
	public static function columns(): array {
		return array(
			'mandate_id'      => _x( 'Mandate', 'mandates column', 'debi-payment-for-woocommerce' ),
			'order'           => __( 'Order', 'debi-payment-for-woocommerce' ),
			'customer'        => __( 'Customer', 'debi-payment-for-woocommerce' ),
			'product'         => __( 'Product', 'debi-payment-for-woocommerce' ),
			'status'          => __( 'Status', 'debi-payment-for-woocommerce' ),
			'card'            => __( 'Card', 'debi-payment-for-woocommerce' ),
			'debi_created_at' => __( 'Debi created', 'debi-payment-for-woocommerce' ),
			'link_id'         => __( 'Link', 'debi-payment-for-woocommerce' ),
			'livemode'        => __( 'Mode', 'debi-payment-for-woocommerce' ),
			'debi_updated_at' => __( 'Debi updated', 'debi-payment-for-woocommerce' ),
			'created_at'      => __( 'Mirrored', 'debi-payment-for-woocommerce' ),
			'updated_at'      => __( 'Synced', 'debi-payment-for-woocommerce' ),
		);
	}

	/**
	 * Columns hidden by default; the admin can reveal any of them from Screen Options.
	 *
	 * @return array<int,string>
	 */
	public static function default_hidden(): array {
		return array( 'link_id', 'livemode', 'debi_updated_at', 'created_at', 'updated_at' );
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
			'order'           => array( 'order_id', false ),
			'product'         => array( 'product_id', false ),
			'status'          => array( 'status', false ),
			'livemode'        => array( 'livemode', false ),
			'debi_created_at' => array( 'debi_created_at', true ),
			'debi_updated_at' => array( 'debi_updated_at', false ),
			'created_at'      => array( 'created_at', false ),
			'updated_at'      => array( 'updated_at', false ),
		);
	}

	/**
	 * Filter links above the table: all, without order, then one per status.
	 *
	 * @return array<string,string>
	 */
	protected function get_views(): array {
		$counts        = MandatesTable::status_counts();
		$current       = $this->current_status();
		$without_order = $this->without_order();
		$base          = menu_page_url( MandatesPage::SLUG, false );

		$views                  = array();
		$views['all']           = sprintf(
			'<a href="%s"%s>%s <span class="count">(%d)</span></a>',
			esc_url( $base ),
			'' === $current && ! $without_order ? ' class="current"' : '',
			esc_html_x( 'All', 'mandates filter', 'debi-payment-for-woocommerce' ),
			(int) array_sum( $counts )
		);
		$views['without_order'] = sprintf(
			'<a href="%s"%s>%s <span class="count">(%d)</span></a>',
			esc_url( add_query_arg( 'without_order', '1', $base ) ),
			$without_order ? ' class="current"' : '',
			esc_html__( 'Without order', 'debi-payment-for-woocommerce' ),
			MandatesTable::count_rows( '', '', true )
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
		esc_html_e( 'No Debi mandates on this store yet.', 'debi-payment-for-woocommerce' );
	}

	public function prepare_items(): void {
		$hidden = function_exists( 'get_hidden_columns' ) && $this->screen
			? get_hidden_columns( $this->screen )
			: array();

		$this->_column_headers = array(
			$this->get_columns(),
			$hidden,
			$this->get_sortable_columns(),
			'mandate_id',
		);

		$status        = $this->current_status();
		$search        = $this->current_search();
		$without_order = $this->without_order();
		$per_page      = self::PER_PAGE;
		$offset        = ( $this->get_pagenum() - 1 ) * $per_page;

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only list; GET sort/filter needs no nonce.
		$orderby = isset( $_REQUEST['orderby'] ) ? sanitize_key( (string) wp_unslash( $_REQUEST['orderby'] ) ) : 'debi_created_at';
		$order   = ( isset( $_REQUEST['order'] ) && 'asc' === strtolower( (string) wp_unslash( $_REQUEST['order'] ) ) ) ? 'ASC' : 'DESC';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$this->items = MandatesTable::paged_rows( $per_page, $offset, $status, $search, $orderby, $order, $without_order );

		$total = MandatesTable::count_rows( $status, $search, $without_order );
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( $total / $per_page ),
			)
		);
	}

	/**
	 * Primary column: the Debi mandate id.
	 *
	 * @param array<string,mixed> $item
	 */
	public function column_mandate_id( array $item ): string {
		return '<code>' . esc_html( (string) ( $item['mandate_id'] ?? '' ) ) . '</code>';
	}

	/**
	 * The $0 adhesion order, linked to its edit screen.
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
		return '<a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( (string) $order_id ) . '</a>';
	}

	/**
	 * @param array<string,mixed> $item
	 */
	public function column_customer( array $item ): string {
		return PaymentsListTable::customer_cell( $item );
	}

	/**
	 * The product the mandate's metadata attributes it to.
	 *
	 * @param array<string,mixed> $item
	 */
	public function column_product( array $item ): string {
		$product_id = (int) ( $item['product_id'] ?? 0 );
		if ( $product_id <= 0 ) {
			return '&mdash;';
		}
		$title = get_the_title( $product_id );
		$label = '' !== $title ? $title : '#' . $product_id;
		$url   = get_edit_post_link( $product_id );
		return $url ? '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>' : esc_html( $label );
	}

	/**
	 * @param array<string,mixed> $item
	 */
	public function column_status( array $item ): string {
		$status = (string) ( $item['status'] ?? '' );
		if ( '' === $status ) {
			return '&mdash;';
		}
		$label = esc_html( self::status_label( $status ) );
		return 'revoked' === $status ? '<strong style="color:#b32d2e">' . $label . '</strong>' : $label;
	}

	/**
	 * Card network and last four digits, or the payment method type for non-cards.
	 *
	 * @param array<string,mixed> $item
	 */
	public function column_card( array $item ): string {
		$brand = (string) ( $item['card_brand'] ?? '' );
		$last4 = (string) ( $item['card_last4'] ?? '' );
		if ( '' === $brand && '' === $last4 ) {
			$type = (string) ( $item['payment_method_type'] ?? '' );
			return '' !== $type ? esc_html( strtoupper( $type ) ) : '&mdash;';
		}
		return esc_html( trim( ucfirst( $brand ) . ( '' !== $last4 ? ' ···· ' . $last4 : '' ) ) );
	}

	/**
	 * @param array<string,mixed> $item
	 */
	public function column_link_id( array $item ): string {
		$id = (string) ( $item['link_id'] ?? '' );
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

	/** Translated label for a Debi mandate status; unknown values are humanized (`foo_bar` → "Foo bar"). */
	private static function status_label( string $status ): string {
		$labels = array(
			'active'  => _x( 'Active', 'mandate status', 'debi-payment-for-woocommerce' ),
			'revoked' => _x( 'Revoked', 'mandate status', 'debi-payment-for-woocommerce' ),
		);
		return $labels[ $status ] ?? ucfirst( str_replace( '_', ' ', $status ) );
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
