<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\Utils;

use Automattic\WooCommerce\Blocks\Utils\BlocksSharedState;

/**
 * Tests for the BlocksSharedState class.
 */
class BlocksSharedStateTest extends \WC_Unit_Test_Case {

	/**
	 * The consent statement required by the private API.
	 *
	 * @var string
	 */
	private string $consent = 'I acknowledge that using private APIs means my theme or plugin will inevitably break in the next version of WooCommerce';

	/**
	 * Set up each test.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->reset_shared_state();
	}

	/**
	 * Tear down each test.
	 */
	public function tearDown(): void {
		$this->reset_shared_state();
		parent::tearDown();
	}

	/**
	 * Reset the static flags and interactivity config so load_store_config()
	 * and load_cart_state() can run again with a clean slate.
	 */
	private function reset_shared_state(): void {
		$reflection = new \ReflectionClass( BlocksSharedState::class );

		$prop = $reflection->getProperty( 'core_config_registered' );
		$prop->setAccessible( true );
		$prop->setValue( null, false );

		$cart_state = $reflection->getProperty( 'blocks_shared_cart_state' );
		$cart_state->setAccessible( true );
		$cart_state->setValue( null, null );

		$interactivity     = wp_interactivity();
		$interactivity_ref = new \ReflectionClass( $interactivity );
		$config_data       = $interactivity_ref->getProperty( 'config_data' );

		$config_data->setAccessible( true );
		$data = $config_data->getValue( $interactivity );
		unset( $data['woocommerce'] );
		$config_data->setValue( $interactivity, $data );
	}

	/**
	 * @testdox Currency data decodes HTML entities in the price separators.
	 */
	public function test_currency_data_decodes_separator_entities(): void {
		update_option( 'woocommerce_price_thousand_sep', '&nbsp;' );
		update_option( 'woocommerce_price_decimal_sep', '&#44;' );

		$method = new \ReflectionMethod( BlocksSharedState::class, 'get_currency_data' );
		$method->setAccessible( true );
		$currency_data = $method->invoke( null );

		$this->assertSame( "\u{00A0}", $currency_data['currency']['thousandSeparator'] );
		$this->assertSame( ',', $currency_data['currency']['decimalSeparator'] );
	}

	/**
	 * @testdox Currency symbol position follows the filtered price format.
	 */
	public function test_currency_data_symbol_position_uses_filtered_price_format(): void {
		update_option( 'woocommerce_currency_pos', 'left' );
		add_filter(
			'woocommerce_price_format',
			function () {
				return '%2$s&nbsp;%1$s';
			}
		);

		$method = new \ReflectionMethod( BlocksSharedState::class, 'get_currency_data' );
		$method->setAccessible( true );
		$currency_data = $method->invoke( null );

		$this->assertSame( 'right_space', $currency_data['currency']['symbolPosition'] );
	}

	/**
	 * @testdox nonOptimisticProperties is empty when no filter is registered.
	 */
	public function test_no_filter_returns_empty_non_optimistic_properties(): void {
		BlocksSharedState::load_cart_state( $this->consent );

		$config = wp_interactivity_config( 'woocommerce' );

		$this->assertArrayHasKey( 'nonOptimisticProperties', $config );
		$this->assertSame( array(), $config['nonOptimisticProperties'] );
	}

	/**
	 * @testdox nonOptimisticProperties contains items_count when a third-party filter is registered.
	 */
	public function test_third_party_filter_detected(): void {
		add_filter( 'woocommerce_cart_contents_count', fn( $count ) => $count + 1 );

		BlocksSharedState::load_cart_state( $this->consent );

		$config = wp_interactivity_config( 'woocommerce' );

		$this->assertArrayHasKey( 'nonOptimisticProperties', $config );
		$this->assertContains( 'cart.items_count', $config['nonOptimisticProperties'] );
	}

	/**
	 * @testdox Empty cart state for guests is cached and reused on the second call.
	 */
	public function test_empty_cart_state_is_cached_for_guests(): void {
		$object_cache_status = wp_using_ext_object_cache( true );
		$hydration_count     = 0;
		$callback            = function ( $response ) use ( &$hydration_count ) {
			$response->set_data( array_merge( $response->get_data(), array( '_probe' => ++$hydration_count ) ) );
			return $response;
		};

		add_filter( 'woocommerce_hydration_request_after_callbacks', $callback );
		try {
			BlocksSharedState::load_cart_state( $this->consent );

			$cache_key = sprintf( 'woocommerce_shared_cart_empty_state_%s_%s', WC_VERSION, get_woocommerce_currency() );
			$cached    = wp_cache_get( $cache_key, 'woocommerce' );
			$this->assertSame( 1, $cached['_probe'] ?? null, 'Cache should contain the hydrated response.' );
			$this->assertSame( 1, $hydration_count, 'Hydration should run once on the first call.' );

			$this->reset_shared_state();

			BlocksSharedState::load_cart_state( $this->consent );
			$this->assertSame( 1, $cached['_probe'] ?? null, 'Cache should contain the hydrated response.' );
			$this->assertSame( 1, $hydration_count, 'Hydration should not run on the second call.' );
		} finally {
			remove_filter( 'woocommerce_hydration_request_after_callbacks', $callback );
			wp_using_ext_object_cache( $object_cache_status );
		}
	}

	/**
	 * @testdox nonOptimisticProperties is empty when a filter is added and then removed.
	 */
	public function test_filter_added_then_removed_returns_empty(): void {
		$callback = fn( $count ) => $count + 1;

		add_filter( 'woocommerce_cart_contents_count', $callback );
		remove_filter( 'woocommerce_cart_contents_count', $callback );

		BlocksSharedState::load_cart_state( $this->consent );

		$config = wp_interactivity_config( 'woocommerce' );

		$this->assertArrayHasKey( 'nonOptimisticProperties', $config );
		$this->assertSame( array(), $config['nonOptimisticProperties'] );
	}
}
