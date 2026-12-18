<?php
/**
 * Unit tests for keeping the Debi webhook endpoint on the site's current URL.
 *
 * @package Debi_Payment_For_WooCommerce
 */

declare( strict_types=1 );

namespace Tucuota\DebiPaymentForWooCommerce\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use DebiPro\Webhook\ReconcileScheduler;
use DebiPro\Webhook\WebhookGuard;
use PHPUnit\Framework\TestCase;

/**
 * @covers \DebiPro\Webhook\WebhookGuard
 */
final class WebhookGuardTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		$this->addToAssertionCount( \Mockery::getContainer()->mockery_getExpectationCount() );
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_webhook_url_matches_rest_url_for_subdirectory_and_root_sites(): void {
		$this->assertSame(
			'https://example.com/old-slug/wp-json/debipro/v1/webhook',
			WebhookGuard::webhook_url_for( 'https', 'example.com', '/old-slug/', 'wp-json' )
		);
		$this->assertSame(
			'https://shop.example.com/wp-json/debipro/v1/webhook',
			WebhookGuard::webhook_url_for( 'https', 'shop.example.com', '/', 'wp-json' )
		);
	}

	public function test_site_update_without_a_move_does_nothing(): void {
		Functions\expect( 'switch_to_blog' )->never();
		Functions\expect( 'as_enqueue_async_action' )->never();

		WebhookGuard::on_site_updated(
			new \WP_Site( '3', 'example.com', '/house/' ),
			new \WP_Site( '3', 'example.com', '/house/' )
		);
	}

	public function test_moved_site_queues_the_endpoint_move_with_its_old_url(): void {
		Functions\expect( 'switch_to_blog' )->once()->with( 3 );
		Functions\expect( 'restore_current_blog' )->once();
		Functions\when( 'home_url' )->justReturn( 'https://example.com/new-slug' );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'rest_get_url_prefix' )->justReturn( 'wp-json' );
		Functions\expect( 'as_enqueue_async_action' )
			->once()
			->with(
				WebhookGuard::MOVED_HOOK,
				array( 'https://example.com/old-slug/wp-json/debipro/v1/webhook' ),
				ReconcileScheduler::GROUP
			);

		WebhookGuard::on_site_updated(
			new \WP_Site( '3', 'example.com', '/new-slug/' ),
			new \WP_Site( '3', 'example.com', '/old-slug/' )
		);
	}

	public function test_daily_check_is_registered_once(): void {
		if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
			define( 'HOUR_IN_SECONDS', 3600 );
		}
		if ( ! defined( 'DAY_IN_SECONDS' ) ) {
			define( 'DAY_IN_SECONDS', 86400 );
		}
		Functions\when( 'as_has_scheduled_action' )->justReturn( false );
		Functions\expect( 'as_schedule_recurring_action' )
			->once()
			->with( \Mockery::type( 'int' ), DAY_IN_SECONDS, WebhookGuard::DAILY_HOOK, array(), ReconcileScheduler::GROUP );

		WebhookGuard::ensure_scheduled();
	}
}
