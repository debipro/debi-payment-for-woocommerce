<?php
/**
 * @package Debi_Payment_For_WooCommerce
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace DebiPro\Mandate;

use Debi\Resource\Mandate;
use DebiPro\Payment\PaymentsTable;

/**
 * Local mirror of this site's Debi mandates (adhesions: a customer's authorization to
 * debit a payment method), one row per mandate, so "which adhesions have no order" or
 * "which came from this link" is a SQL query instead of walking the Debi account.
 *
 * A per-site table (on `$wpdb->prefix`), like the payments and subscriptions mirrors.
 * Every mandate the site sees is kept, whether or not it produced a $0 adhesion order
 * (`order_id = 0` when it did not). Written by the `mandate.*` webhooks and by
 * `wp debipro sync-mirror mandates`. Debi remains the source of truth.
 */
final class MandatesTable {

	/** Bump when the schema changes so {@see maybe_install()} re-runs dbDelta. */
	public const DB_VERSION = '1';

	private const VERSION_OPTION = 'debipro_mandates_db_version';
	private const TABLE          = 'debipro_mandates';

	/** Identity columns: once learned, an empty value (0 / '') never overwrites them. */
	private const STICKY_COLUMNS = array( 'order_id', 'product_id', 'link_id', 'customer_id' );

	/** Columns written on every sync (everything but the key and row timestamps). */
	private const SYNCED_COLUMNS = array(
		'order_id',
		'product_id',
		'link_id',
		'customer_id',
		'customer_name',
		'customer_email',
		'status',
		'payment_method_type',
		'card_brand',
		'card_last4',
		'livemode',
		'debi_created_at',
		'debi_updated_at',
	);

	private const INT_COLUMNS = array( 'order_id', 'product_id', 'livemode' );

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
  mandate_id varchar(64) NOT NULL,
  order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  product_id bigint(20) unsigned NOT NULL DEFAULT 0,
  link_id varchar(64) NOT NULL DEFAULT '',
  customer_id varchar(64) NOT NULL DEFAULT '',
  customer_name varchar(190) NOT NULL DEFAULT '',
  customer_email varchar(190) NOT NULL DEFAULT '',
  status varchar(32) NOT NULL DEFAULT '',
  payment_method_type varchar(32) NOT NULL DEFAULT '',
  card_brand varchar(32) NOT NULL DEFAULT '',
  card_last4 varchar(8) NOT NULL DEFAULT '',
  livemode tinyint(1) NOT NULL DEFAULT 0,
  debi_created_at datetime DEFAULT NULL,
  debi_updated_at datetime DEFAULT NULL,
  created_at datetime NULL DEFAULT NULL,
  updated_at datetime NULL DEFAULT NULL,
  PRIMARY KEY  (mandate_id),
  KEY order_id (order_id),
  KEY product_id (product_id),
  KEY link_id (link_id),
  KEY status (status)
) {$charset};";

		dbDelta( $sql );
	}

	/**
	 * Insert or refresh one mandate row in a single `INSERT … ON DUPLICATE KEY UPDATE`.
	 * `created_at` is only set on insert; {@see STICKY_COLUMNS} keep their stored value
	 * when the incoming one is empty.
	 *
	 * @param array<string, mixed> $row      Typically {@see row_from_resource()} output.
	 * @param int                  $order_id The $0 adhesion order for this mandate, 0 when none.
	 */
	public static function upsert( array $row, int $order_id = 0 ): void {
		global $wpdb;

		$id = (string) ( $row['mandate_id'] ?? '' );
		if ( '' === $id ) {
			return;
		}

		$row['order_id'] = max( 0, $order_id );
		$now             = gmdate( 'Y-m-d H:i:s' );

		$columns      = array( 'mandate_id' );
		$placeholders = array( '%s' );
		$values       = array( $id );
		foreach ( self::SYNCED_COLUMNS as $col ) {
			$columns[] = $col;
			$value     = $row[ $col ] ?? null;
			if ( null === $value && in_array( $col, array( 'debi_created_at', 'debi_updated_at' ), true ) ) {
				$placeholders[] = 'NULL';
				continue;
			}
			$is_int         = in_array( $col, self::INT_COLUMNS, true );
			$placeholders[] = $is_int ? '%d' : '%s';
			$values[]       = $is_int ? (int) $value : (string) $value;
		}
		array_push( $columns, 'created_at', 'updated_at' );
		array_push( $placeholders, '%s', '%s' );
		array_push( $values, $now, $now );

		$updates = array();
		foreach ( array_merge( self::SYNCED_COLUMNS, array( 'updated_at' ) ) as $col ) {
			if ( in_array( $col, self::STICKY_COLUMNS, true ) ) {
				$empty     = in_array( $col, self::INT_COLUMNS, true ) ? '0' : "''";
				$updates[] = "{$col} = IF(VALUES({$col}) = {$empty}, {$col}, VALUES({$col}))";
				continue;
			}
			$updates[] = "{$col} = VALUES({$col})";
		}

		$sql = sprintf(
			'INSERT INTO %s (%s) VALUES (%s) ON DUPLICATE KEY UPDATE %s',
			self::table_name(),
			implode( ', ', $columns ),
			implode( ', ', $placeholders ),
			implode( ', ', $updates )
		);

		$wpdb->query( $wpdb->prepare( $sql, $values ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- $sql is built from fixed identifiers with %s/%d placeholders.
	}

	/**
	 * Remove a mandate from this site's mirror (it belongs to another site of a shared
	 * Debi account). No-op when the row does not exist.
	 */
	public static function delete( string $mandate_id ): void {
		global $wpdb;

		if ( '' === $mandate_id ) {
			return;
		}
		$wpdb->delete( self::table_name(), array( 'mandate_id' => $mandate_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * The adhesion order a mandate is already linked to in the mirror, 0 when none.
	 */
	public static function order_id_for( string $mandate_id ): int {
		global $wpdb;
		$table = self::table_name();

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT order_id FROM {$table} WHERE mandate_id = %s", $mandate_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/**
	 * Build a row from a Debi mandate resource.
	 *
	 * @return array<string, mixed>
	 */
	public static function row_from_resource( Mandate $mandate ): array {
		$customer = $mandate->customer ?? null;
		$pm       = $mandate->payment_method ?? null;
		$type     = PaymentsTable::prop( $pm, 'type' );
		$card     = 'card' === $type && is_object( $pm ) ? ( $pm->card ?? null ) : null;

		return array(
			'mandate_id'          => isset( $mandate->id ) ? (string) $mandate->id : '',
			'product_id'          => PaymentsTable::metadata_int( $mandate->metadata ?? null, 'product_id' ),
			'link_id'             => isset( $mandate->link_id ) && is_string( $mandate->link_id ) ? $mandate->link_id : '',
			'customer_id'         => PaymentsTable::prop( $customer, 'id' ),
			'customer_name'       => PaymentsTable::prop( $customer, 'name' ),
			'customer_email'      => PaymentsTable::prop( $customer, 'email' ),
			'status'              => isset( $mandate->status ) ? (string) $mandate->status : '',
			'payment_method_type' => $type,
			'card_brand'          => PaymentsTable::prop( $card, 'network' ),
			'card_last4'          => PaymentsTable::prop( $card, 'last_four_digits' ),
			'livemode'            => ! empty( $mandate->livemode ) ? 1 : 0,
			'debi_created_at'     => self::to_mysql_dt( $mandate->created_at ?? null ),
			'debi_updated_at'     => self::to_mysql_dt( $mandate->updated_at ?? null ),
		);
	}

	/**
	 * Number of mirror rows on the current site, optionally filtered.
	 *
	 * @param string $status        Exact status filter, or '' for all.
	 * @param string $search        Mandate id, customer id, customer email or order id, or '' for none.
	 * @param bool   $without_order Only mandates without an adhesion order.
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
	 * A page of mirror rows for the admin list screen. `$orderby` is whitelisted and
	 * `$order` normalized; ties break on `mandate_id` so paging is stable.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function paged_rows(
		int $per_page = 20,
		int $offset = 0,
		string $status = '',
		string $search = '',
		string $orderby = 'debi_created_at',
		string $order = 'DESC',
		bool $without_order = false
	): array {
		global $wpdb;
		$table    = self::table_name();
		$per_page = min( 200, max( 1, $per_page ) );
		$offset   = max( 0, $offset );

		$allowed = array( 'order_id', 'product_id', 'status', 'livemode', 'debi_created_at', 'debi_updated_at', 'created_at', 'updated_at' );
		if ( ! in_array( $orderby, $allowed, true ) ) {
			$orderby = 'debi_created_at';
		}
		$order = ( 'ASC' === strtoupper( $order ) ) ? 'ASC' : 'DESC';

		list( $where, $params ) = self::where( $status, $search, $without_order );
		$params[]               = $per_page;
		$params[]               = $offset;

		$sql = "SELECT * FROM {$table}{$where} ORDER BY {$orderby} {$order}, mandate_id {$order} LIMIT %d OFFSET %d";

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
	 *
	 * @return array{0:string, 1:array<int,mixed>}
	 */
	private static function where( string $status, string $search, bool $without_order ): array {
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
				$conditions[] = '(mandate_id = %s OR customer_id = %s OR order_id = %d)';
				array_push( $params, $search, $search, (int) $search );
			} else {
				$conditions[] = '(mandate_id = %s OR customer_id = %s OR customer_email = %s)';
				array_push( $params, $search, $search, $search );
			}
		}

		return array(
			array() === $conditions ? '' : ' WHERE ' . implode( ' AND ', $conditions ),
			$params,
		);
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
