<?php
/**
 * @package Debi_Payment_For_WooCommerce
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace DebiPro\Payment;

use Debi\Resource\Payment;

/**
 * Local mirror of this site's Debi payments (charges), one row per payment, so
 * questions like "which installments are overdue and since when" or "which charges
 * have no order" are a SQL query instead of a Debi API round-trip per payment.
 *
 * A per-site table (on `$wpdb->prefix`), like the subscriptions mirror. Rows linked
 * to the order they were projected onto carry its `order_id`; a charge with no order
 * to attribute it to (no product metadata, not from a store checkout) is still kept,
 * with `order_id = 0`. Written by the webhook, the reconcile,
 * `wp debipro sync-payments` (orders) and `wp debipro sync-mirror payments` (the
 * whole account).
 *
 * The order's projection meta (`_debipro_amount_paid`, …) stays the summary that
 * list screens read; this table is the per-payment detail behind it. Debi remains
 * the source of truth: rows are overwritten from Debi on every sync.
 *
 * `created_at` / `updated_at` are this mirror's own row timestamps (last local
 * sync); Debi's are kept separately as `debi_created_at` / `debi_updated_at`.
 */
final class PaymentsTable {

	/** Bump when the schema changes so {@see maybe_install()} re-runs dbDelta. */
	public const DB_VERSION = '2';

	private const VERSION_OPTION = 'debipro_payments_db_version';
	private const TABLE          = 'debipro_payments';

	/**
	 * Identity columns: once learned, an empty value (0 / '') never overwrites them, so
	 * an account-wide sync that does not know the order cannot unlink a projected charge.
	 */
	private const STICKY_COLUMNS = array( 'order_id', 'product_id', 'link_id', 'customer_id' );

	/** Columns refreshed from Debi on every sync (everything but the key and row timestamps). */
	private const SYNCED_COLUMNS = array(
		'order_id',
		'product_id',
		'link_id',
		'customer_id',
		'customer_name',
		'customer_email',
		'subscription_id',
		'subscription_payment_number',
		'amount',
		'amount_refunded',
		'currency',
		'status',
		'description',
		'charge_date',
		'effective_charged_date',
		'estimated_accreditation_date',
		'livemode',
		'debi_created_at',
		'debi_updated_at',
	);

	/**
	 * Fully-qualified table name on the current site's prefix.
	 */
	public static function table_name(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * Create/upgrade the table when the stored schema version is behind. Cheap to
	 * call on every load (one option read); only runs dbDelta on a version bump.
	 */
	public static function maybe_install(): void {
		if ( get_option( self::VERSION_OPTION ) === self::DB_VERSION ) {
			return;
		}
		self::install();
		update_option( self::VERSION_OPTION, self::DB_VERSION, false );
	}

	public static function install(): void {
		global $wpdb;

		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		$table   = self::table_name();
		$charset = $wpdb->get_charset_collate();

		// dbDelta is whitespace-sensitive: two spaces after PRIMARY KEY, KEY defs
		// on their own lines. $table / $charset are server-controlled, not input.
		$sql = "CREATE TABLE {$table} (
  payment_id varchar(64) NOT NULL,
  order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  product_id bigint(20) unsigned NOT NULL DEFAULT 0,
  link_id varchar(64) NOT NULL DEFAULT '',
  customer_id varchar(64) NOT NULL DEFAULT '',
  customer_name varchar(190) NOT NULL DEFAULT '',
  customer_email varchar(190) NOT NULL DEFAULT '',
  subscription_id varchar(64) NOT NULL DEFAULT '',
  subscription_payment_number int DEFAULT NULL,
  amount decimal(12,2) NOT NULL DEFAULT 0,
  amount_refunded decimal(12,2) NOT NULL DEFAULT 0,
  currency varchar(8) NOT NULL DEFAULT '',
  status varchar(32) NOT NULL DEFAULT '',
  description varchar(255) NOT NULL DEFAULT '',
  charge_date date DEFAULT NULL,
  effective_charged_date date DEFAULT NULL,
  estimated_accreditation_date date DEFAULT NULL,
  livemode tinyint(1) NOT NULL DEFAULT 0,
  debi_created_at datetime DEFAULT NULL,
  debi_updated_at datetime DEFAULT NULL,
  created_at datetime NULL DEFAULT NULL,
  updated_at datetime NULL DEFAULT NULL,
  PRIMARY KEY  (payment_id),
  KEY order_id (order_id),
  KEY product_id (product_id),
  KEY link_id (link_id),
  KEY subscription_id (subscription_id),
  KEY status_charge_date (status,charge_date)
) {$charset};";

		dbDelta( $sql );
	}

	/**
	 * Insert or refresh one payment row.
	 *
	 * A single `INSERT … ON DUPLICATE KEY UPDATE`, so two concurrent webhook
	 * deliveries for the same payment cannot race into a duplicate-key failure.
	 * `created_at` is only set on insert; {@see STICKY_COLUMNS} keep their stored
	 * value when the incoming one is empty.
	 *
	 * @param array<string, mixed> $row      Typically {@see row_from_resource()} output.
	 * @param int                  $order_id WooCommerce order the payment was projected onto, 0 when none.
	 */
	public static function upsert( array $row, int $order_id = 0 ): void {
		global $wpdb;

		$id = (string) ( $row['payment_id'] ?? '' );
		if ( '' === $id ) {
			return;
		}

		$row['order_id'] = max( 0, $order_id );
		$now             = gmdate( 'Y-m-d H:i:s' );

		$columns      = array( 'payment_id' );
		$placeholders = array( '%s' );
		$values       = array( $id );
		foreach ( self::SYNCED_COLUMNS as $col ) {
			$value = self::normalize_column( $col, $row[ $col ] ?? null );
			if ( null === $value ) {
				$columns[]      = $col;
				$placeholders[] = 'NULL';
				continue;
			}
			$columns[]      = $col;
			$placeholders[] = self::placeholder( $col );
			$values[]       = $value;
		}
		$columns[]      = 'created_at';
		$placeholders[] = '%s';
		$values[]       = $now;
		$columns[]      = 'updated_at';
		$placeholders[] = '%s';
		$values[]       = $now;

		$updates = array();
		foreach ( array_merge( self::SYNCED_COLUMNS, array( 'updated_at' ) ) as $col ) {
			if ( in_array( $col, self::STICKY_COLUMNS, true ) ) {
				$empty     = '%d' === self::placeholder( $col ) ? '0' : "''";
				$updates[] = "{$col} = IF(VALUES({$col}) = {$empty}, {$col}, VALUES({$col}))";
				continue;
			}
			$updates[] = "{$col} = VALUES({$col})";
		}

		$table = self::table_name();
		$sql   = sprintf(
			'INSERT INTO %s (%s) VALUES (%s) ON DUPLICATE KEY UPDATE %s',
			$table,
			implode( ', ', $columns ),
			implode( ', ', $placeholders ),
			implode( ', ', $updates )
		);

		$wpdb->query( $wpdb->prepare( $sql, $values ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- $sql is built from fixed identifiers with %s/%d/%f placeholders.
	}

	/**
	 * Build a row from a Debi payment resource.
	 *
	 * Dates Debi sends as calendar days (`charge_date`, …) are stored as-is: they are
	 * already the merchant's local day, and converting them to UTC would shift them.
	 *
	 * @return array<string, mixed>
	 */
	public static function row_from_resource( Payment $payment ): array {
		$number   = $payment->subscription_payment_number ?? null;
		$customer = $payment->customer ?? null;

		return array(
			'payment_id'                   => isset( $payment->id ) ? (string) $payment->id : '',
			'product_id'                   => self::metadata_int( $payment->metadata ?? null, 'product_id' ),
			'link_id'                      => isset( $payment->link_id ) && is_string( $payment->link_id ) ? $payment->link_id : '',
			'customer_id'                  => self::prop( $customer, 'id' ),
			'customer_name'                => self::prop( $customer, 'name' ),
			'customer_email'               => self::prop( $customer, 'email' ),
			'subscription_id'              => isset( $payment->subscription ) && is_string( $payment->subscription ) ? $payment->subscription : '',
			'subscription_payment_number'  => is_numeric( $number ) ? (int) $number : null,
			'amount'                       => isset( $payment->amount ) ? (float) $payment->amount : 0.0,
			'amount_refunded'              => isset( $payment->amount_refunded ) ? (float) $payment->amount_refunded : 0.0,
			'currency'                     => isset( $payment->currency ) ? (string) $payment->currency : '',
			'status'                       => isset( $payment->status ) ? (string) $payment->status : '',
			'description'                  => isset( $payment->description ) ? (string) $payment->description : '',
			'charge_date'                  => self::to_date( $payment->charge_date ?? null ),
			'effective_charged_date'       => self::to_date( $payment->effective_charged_date ?? null ),
			'estimated_accreditation_date' => self::to_date( $payment->estimated_accreditation_date ?? null ),
			'livemode'                     => ! empty( $payment->livemode ) ? 1 : 0,
			'debi_created_at'              => self::to_mysql_dt( $payment->created_at ?? null ),
			'debi_updated_at'              => self::to_mysql_dt( $payment->updated_at ?? null ),
		);
	}

	/**
	 * The order a payment is already linked to in the mirror, 0 when none (or no row).
	 */
	public static function order_id_for( string $payment_id ): int {
		global $wpdb;
		$table = self::table_name();

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT order_id FROM {$table} WHERE payment_id = %s", $payment_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/**
	 * Number of mirror rows on the current site, optionally filtered.
	 *
	 * @param string $status        Exact status filter, or '' for all.
	 * @param string $search        Payment id, subscription id or order id, or '' for none.
	 * @param bool   $without_order Only payments not linked to any order.
	 */
	public static function count_rows( string $status = '', string $search = '', bool $without_order = false ): int {
		global $wpdb;
		$table = self::table_name();

		list( $where, $params ) = self::where( $status, $search, $without_order );
		if ( array() === $params ) {
			return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}{$where}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where holds only fixed conditions.
		}

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT COUNT(*) FROM {$table}{$where}", $params ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $where holds only fixed conditions with placeholders.
		);
	}

	/**
	 * A page of mirror rows on the current site for the admin list screen.
	 *
	 * `$orderby` is whitelisted and `$order` normalized, so the (necessarily
	 * interpolated) ORDER BY clause can never carry caller input. Ties break on
	 * `payment_id` so paging is stable.
	 *
	 * @param int    $per_page Rows per page (1..200).
	 * @param int    $offset   Zero-based row offset.
	 * @param string $status   Exact status filter, or '' for all.
	 * @param string $search   Payment id, subscription id or order id, or '' for none.
	 * @param string $orderby  A whitelisted column (see $allowed); defaults to charge_date.
	 * @param string $order    ASC|DESC.
	 * @param bool   $without_order Only payments not linked to any order.
	 * @return array<int,array<string,mixed>>
	 */
	public static function paged_rows(
		int $per_page = 20,
		int $offset = 0,
		string $status = '',
		string $search = '',
		string $orderby = 'charge_date',
		string $order = 'DESC',
		bool $without_order = false
	): array {
		global $wpdb;
		$table    = self::table_name();
		$per_page = min( 200, max( 1, $per_page ) );
		$offset   = max( 0, $offset );

		$allowed = array(
			'charge_date',
			'effective_charged_date',
			'estimated_accreditation_date',
			'amount',
			'status',
			'order_id',
			'subscription_payment_number',
			'livemode',
			'debi_created_at',
			'debi_updated_at',
			'created_at',
			'updated_at',
		);
		if ( ! in_array( $orderby, $allowed, true ) ) {
			$orderby = 'charge_date';
		}
		$order = ( 'ASC' === strtoupper( $order ) ) ? 'ASC' : 'DESC';

		list( $where, $params ) = self::where( $status, $search, $without_order );
		$params[]               = $per_page;
		$params[]               = $offset;

		$sql = "SELECT * FROM {$table}{$where} ORDER BY {$orderby} {$order}, payment_id {$order} LIMIT %d OFFSET %d";

		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- identifiers are whitelisted; values are placeholders.

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Row count per status on the current site, for the list screen's filter links.
	 *
	 * @return array<string,int>
	 */
	public static function status_counts(): array {
		global $wpdb;
		$table = self::table_name();

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"SELECT status, COUNT(*) AS c FROM {$table} GROUP BY status", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		$out = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $r ) {
				$out[ (string) ( $r['status'] ?? '' ) ] = (int) ( $r['c'] ?? 0 );
			}
		}

		return $out;
	}

	/**
	 * WHERE clause (with leading space, or '') and its bound values for the list filters.
	 * A numeric search also matches the order id.
	 *
	 * @return array{0:string, 1:array<int,mixed>}
	 */
	private static function where( string $status, string $search, bool $without_order = false ): array {
		$conditions = array();
		$params     = array();

		if ( $without_order ) {
			$conditions[] = 'order_id = 0';
		}

		if ( '' !== $status ) {
			$conditions[] = 'status = %s';
			$params[]     = $status;
		}

		$search = trim( $search );
		if ( '' !== $search ) {
			if ( ctype_digit( $search ) ) {
				$conditions[] = '(payment_id = %s OR subscription_id = %s OR order_id = %d)';
				array_push( $params, $search, $search, (int) $search );
			} else {
				$conditions[] = '(payment_id = %s OR subscription_id = %s)';
				array_push( $params, $search, $search );
			}
		}

		return array(
			array() === $conditions ? '' : ' WHERE ' . implode( ' AND ', $conditions ),
			$params,
		);
	}

	/**
	 * Coerce a value to the shape its column expects; NULL for an absent nullable column.
	 *
	 * @param mixed $value
	 * @return mixed
	 */
	private static function normalize_column( string $col, $value ) {
		switch ( $col ) {
			case 'subscription_payment_number':
				return is_numeric( $value ) ? (int) $value : null;
			case 'charge_date':
			case 'effective_charged_date':
			case 'estimated_accreditation_date':
			case 'debi_created_at':
			case 'debi_updated_at':
				return ( null === $value || '' === $value ) ? null : (string) $value;
			case 'amount':
			case 'amount_refunded':
				return round( (float) $value, 2 );
			case 'order_id':
			case 'product_id':
			case 'livemode':
				return (int) $value;
			default:
				return (string) $value;
		}
	}

	private static function placeholder( string $col ): string {
		switch ( $col ) {
			case 'amount':
			case 'amount_refunded':
				return '%f';
			case 'order_id':
			case 'product_id':
			case 'livemode':
			case 'subscription_payment_number':
				return '%d';
			default:
				return '%s';
		}
	}

	/**
	 * Integer value of a metadata key (DebiObject or array), 0 when absent.
	 *
	 * @param mixed $metadata
	 */
	public static function metadata_int( $metadata, string $key ): int {
		if ( is_object( $metadata ) && isset( $metadata->$key ) && is_scalar( $metadata->$key ) ) {
			return max( 0, (int) $metadata->$key );
		}
		if ( is_array( $metadata ) && isset( $metadata[ $key ] ) && is_scalar( $metadata[ $key ] ) ) {
			return max( 0, (int) $metadata[ $key ] );
		}
		return 0;
	}

	/**
	 * Scalar property of an expanded Debi sub-object (e.g. the customer), '' when absent.
	 *
	 * @param mixed $obj
	 */
	public static function prop( $obj, string $key ): string {
		return is_object( $obj ) && isset( $obj->$key ) && is_scalar( $obj->$key ) ? (string) $obj->$key : '';
	}

	/**
	 * The calendar day (`Y-m-d`) at the start of a Debi date or datetime string.
	 *
	 * @param mixed $value
	 */
	private static function to_date( $value ): ?string {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}/', $value ) ) {
			return null;
		}
		return substr( $value, 0, 10 );
	}

	/**
	 * Normalize a Debi datetime string (ISO 8601) to MySQL `Y-m-d H:i:s` in UTC,
	 * or null when absent/unparseable.
	 *
	 * @param mixed $value
	 */
	private static function to_mysql_dt( $value ): ?string {
		if ( ! is_string( $value ) || '' === $value ) {
			return null;
		}
		$ts = strtotime( $value );
		return false === $ts ? null : gmdate( 'Y-m-d H:i:s', $ts );
	}
}
