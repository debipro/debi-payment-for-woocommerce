<?php
/**
 * Minimal global WP_Site test double for host-based unit tests.
 *
 * @package Debi_Payment_For_WooCommerce
 */

declare( strict_types=1 );

if ( ! class_exists( 'WP_Site' ) ) {
	class WP_Site {
		/** @var string */
		public $blog_id = '0';
		/** @var string */
		public $domain = '';
		/** @var string */
		public $path = '/';

		public function __construct( string $blog_id = '0', string $domain = '', string $path = '/' ) {
			$this->blog_id = $blog_id;
			$this->domain  = $domain;
			$this->path    = $path;
		}
	}
}
