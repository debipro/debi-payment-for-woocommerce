<?php
/**
 * @package Debi_Payment_For_WooCommerce
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace DebiPro\Admin;

/**
 * WooCommerce submenu page listing this store's Debi payments (charges).
 *
 * Read-only: it shows the local payments mirror and never calls Debi. Filter by
 * status, search by payment / subscription / order id, sort by any date.
 *
 * Registered on every request (the hooks only fire in wp-admin); the list table
 * class — which pulls in WP_List_Table — is loaded lazily, only when used.
 */
final class PaymentsPage {

	public const SLUG = 'debipro-payments';

	private const CAPABILITY = 'manage_woocommerce';

	/** The admin page hook / screen id, captured at registration. */
	private static string $hook = '';

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ), 20 );
	}

	public static function register_menu(): void {
		$hook = add_submenu_page(
			'woocommerce',
			__( 'Debi Payments', 'debi-payment-for-woocommerce' ),
			__( 'Debi Payments', 'debi-payment-for-woocommerce' ),
			self::CAPABILITY,
			self::SLUG,
			array( __CLASS__, 'render' )
		);

		if ( $hook ) {
			self::$hook = $hook;
			add_action( 'load-' . $hook, array( __CLASS__, 'on_load' ) );
		}
	}

	/**
	 * On page load: register the column set for Screen Options and its
	 * default-hidden subset.
	 */
	public static function on_load(): void {
		add_filter( 'manage_' . self::$hook . '_columns', array( __CLASS__, 'register_screen_columns' ) );
		add_filter( 'default_hidden_columns', array( __CLASS__, 'filter_default_hidden_columns' ), 10, 2 );
	}

	/**
	 * Expose the full column set to WP's Screen Options column toggles.
	 *
	 * @param array<string,string> $columns
	 * @return array<string,string>
	 */
	public static function register_screen_columns( $columns ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- filter signature; the full set is returned regardless of input.
		return PaymentsListTable::columns();
	}

	/**
	 * Default-hide the verbose columns on this screen only.
	 *
	 * @param array<int,string> $hidden
	 * @param \WP_Screen        $screen
	 * @return array<int,string>
	 */
	public static function filter_default_hidden_columns( $hidden, $screen ): array {
		if ( is_object( $screen ) && isset( $screen->id ) && self::$hook === $screen->id ) {
			$hidden = array_merge( (array) $hidden, PaymentsListTable::default_hidden() );
		}
		return (array) $hidden;
	}

	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'debi-payment-for-woocommerce' ) );
		}

		$table = new PaymentsListTable();
		$table->prepare_items();
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Debi Payments', 'debi-payment-for-woocommerce' ); ?></h1>
			<p class="description">
				<?php esc_html_e( 'This store\'s Debi charges, one row per payment, including those without an order. Read-only; kept current by webhooks, the daily reconcile, "wp debipro sync-payments" and "wp debipro sync-mirror payments".', 'debi-payment-for-woocommerce' ); ?>
			</p>
			<?php $table->views(); ?>
			<form method="get">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>" />
				<?php $table->search_box( __( 'Search payments', 'debi-payment-for-woocommerce' ), 'debipro-payments' ); ?>
				<?php $table->display(); ?>
			</form>
		</div>
		<?php
	}
}
