<?php
/**
 * Unit tests for the daily automatic reconcile.
 *
 * @package Debi_Payment_For_WooCommerce
 */

declare( strict_types=1 );

namespace Tucuota\DebiPaymentForWooCommerce\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use DebiPro\Webhook\ReconcileScheduler;
use PHPUnit\Framework\TestCase;

/**
 * @covers \DebiPro\Webhook\ReconcileScheduler
 */
final class ReconcileSchedulerTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
			define( 'HOUR_IN_SECONDS', 3600 );
		}
		if ( ! defined( 'DAY_IN_SECONDS' ) ) {
			define( 'DAY_IN_SECONDS', 86400 );
		}
	}

	protected function tearDown(): void {
		$this->addToAssertionCount( \Mockery::getContainer()->mockery_getExpectationCount() );
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_daily_action_is_registered_once(): void {
		Functions\when( 'as_has_scheduled_action' )->justReturn( false );
		Functions\expect( 'as_schedule_recurring_action' )
			->once()
			->with( \Mockery::type( 'int' ), DAY_IN_SECONDS, ReconcileScheduler::DAILY_HOOK, array(), ReconcileScheduler::GROUP );

		ReconcileScheduler::ensure_scheduled();
	}

	public function test_daily_action_is_not_duplicated(): void {
		Functions\when( 'as_has_scheduled_action' )->justReturn( true );
		Functions\expect( 'as_schedule_recurring_action' )->never();

		ReconcileScheduler::ensure_scheduled();
	}

	public function test_queues_one_action_per_order_skipping_those_already_queued(): void {
		Functions\when( 'as_has_scheduled_action' )->alias(
			static fn( string $hook, array $args ): bool => array( 11 ) === $args
		);
		$queued = array();
		Functions\when( 'as_enqueue_async_action' )->alias(
			static function ( string $hook, array $args, string $group ) use ( &$queued ): int {
				$queued[] = array( $hook, $args, $group );
				return 1;
			}
		);

		$count = ReconcileScheduler::enqueue( array( 10, 11, 12 ) );

		$this->assertSame( 2, $count );
		$this->assertSame(
			array(
				array( ReconcileScheduler::ORDER_HOOK, array( 10 ), ReconcileScheduler::GROUP ),
				array( ReconcileScheduler::ORDER_HOOK, array( 12 ), ReconcileScheduler::GROUP ),
			),
			$queued
		);
	}
}
