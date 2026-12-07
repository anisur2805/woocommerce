<?php

declare(strict_types=1);

namespace Automattic\WooCommerce\Blocks\Utils;

use InvalidArgumentException;
use Automattic\WooCommerce\Blocks\Package;
use Automattic\WooCommerce\Blocks\Domain\Services\Hydration;
use Automattic\WooCommerce\Enums\DefaultCustomerAddress;
use Automattic\WooCommerce\Internal\Utilities\CurrencySymbol;
use Automattic\WooCommerce\Internal\Utilities\PriceSeparators;

/**
 * Manages the registration of interactivity config and state that is commonly shared by WooCommerce blocks.
 * Initialization only happens on the first call to load_store_config.
 *
 * This is a private API and may change in future versions.
 */
class BlocksSharedState {

	/**
	 * The consent statement for using private APIs of this class.
	 *
	 * @var string
	 */
	private static string $consent_statement = 'I acknowledge that using private APIs means my theme or plugin will inevitably break in the next version of WooCommerce';

	/**
	 * The namespace for interactivity config and state.
	 *
	 * @var string
	 */
	private static string $settings_namespace = 'woocommerce';

	/**
	 * Whether the core config has been registered.
	 *
	 * @var bool
	 */
	private static bool $core_config_registered = false;

	/**
	 * Cart state.
	 *
	 * @var array|null
	 */
	private static ?array $blocks_shared_cart_state = null;

	/**
	 * Prevent caching on certain pages.
	 *
	 * @return void
	 */
	private static function prevent_cache(): void {
		\WC_Cache_Helper::set_nocache_constants();
		nocache_headers();
	}

	/**
	 * Check that the consent statement was passed.
	 *
	 * @param string $consent_statement The consent statement string.
	 * @return true
	 * @throws InvalidArgumentException If the statement does not match.
	 */
	private static function check_consent( string $consent_statement ): bool {
		if ( $consent_statement !== self::$consent_statement ) {
			throw new InvalidArgumentException( 'This method cannot be called without consenting the API may change.' );
		}

		return true;
	}

	/**
	 * Check that billing and shipping addresses contain only store-default values (country/state) and empty strings.
	 *
	 * @param array $cart_state Hydrated cart response body.
	 * @return bool True if no personal data is present in addresses.
	 */
	private static function has_no_personal_data( array $cart_state ): bool {
		$default = wc_get_customer_default_location();
		$allowed = array( '', $default['country'], $default['state'] );
		foreach ( array( 'billing_address', 'shipping_address' ) as $key ) {
			if ( ! isset( $cart_state[ $key ] ) ) {
				continue;
			}
			foreach ( (array) $cart_state[ $key ] as $value ) {
				if ( ! in_array( $value, $allowed, true ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * Load store config (currency, locale, core data) into interactivity config.
	 *
	 * @param string $consent_statement The consent statement string.
	 * @return void
	 * @throws InvalidArgumentException If consent statement doesn't match.
	 */
	public static function load_store_config( string $consent_statement ): void {
		self::check_consent( $consent_statement );

		if ( self::$core_config_registered ) {
			return;
		}

		self::$core_config_registered = true;

		wp_interactivity_config( self::$settings_namespace, self::get_currency_data() );
		wp_interactivity_config( self::$settings_namespace, self::get_locale_data() );
	}

	/**
	 * Load cart state into interactivity state.
	 *
	 * @param string $consent_statement The consent statement string.
	 * @return void
	 * @throws InvalidArgumentException If consent statement doesn't match.
	 */
	public static function load_cart_state( string $consent_statement ): void {
		self::check_consent( $consent_statement );

		if ( null === self::$blocks_shared_cart_state ) {
			$cart_exists       = isset( WC()->cart );
			$cart_has_contents = $cart_exists && ! WC()->cart->is_empty();

			if ( $cart_exists ) {
				// Performance note: cache empty cart data for guests (5-minute caching timeframe similar to active user tracking).
				// TBD: woocommerce_update_options_payment_gateways, activated_plugin, deactivated_plugin, upgrader_process_complete actions.
				if ( ! $cart_has_contents && ! is_user_logged_in() ) {
					$geolocation_inactive = in_array( get_option( 'woocommerce_default_customer_address' ), array( DefaultCustomerAddress::NO_DEFAULT, DefaultCustomerAddress::BASE ), true );
					if ( $geolocation_inactive ) {
						$cache_key    = sprintf( 'woocommerce_shared_cart_empty_state_%s_%s', WC_VERSION, get_woocommerce_currency() );
						$cached_state = wp_cache_get( $cache_key, 'woocommerce' );
						if ( false === $cached_state ) {
							$cached_state = Package::container()->get( Hydration::class )->get_rest_api_response_data( '/wc/store/v1/cart' )['body'] ?? array();
							// Cart errors and present extensions data are no cacheable (can carry translatable strings, session-based values and more).
							if ( isset( $cached_state['items'] ) && empty( $cached_state['errors'] ) && empty( array_filter( (array) $cached_state['extensions'] ) ) ) {
								$cacheable      = true;
								$allowed_values = array_values( wc_get_customer_default_location() );
								foreach ( array( 'billing_address', 'shipping_address' ) as $key ) {
									$address_values = array_filter( (array) ( $cached_state[ $key ] ?? array() ), static fn ( $value ) => '' !== $value );
									$cacheable      = $cacheable && ! array_diff( array_values( array_unique( $address_values) ), $allowed_values );
								}
								if ( $cacheable ) {
									wp_cache_set( $cache_key, $cached_state, 'woocommerce', 5 * MINUTE_IN_SECONDS );
								}
							}
						}
					}
				}

				self::$blocks_shared_cart_state = $cached_state ?? Package::container()->get( Hydration::class )->get_rest_api_response_data( '/wc/store/v1/cart' )['body'] ?? array();
			} else {
				self::$blocks_shared_cart_state = array();
			}

			if ( $cart_has_contents ) {
				self::prevent_cache();
			}

			wp_interactivity_config(
				self::$settings_namespace,
				array( 'nonOptimisticProperties' => self::get_non_optimistic_properties() )
			);

			wp_interactivity_state(
				self::$settings_namespace,
				array(
					'cart'     => self::$blocks_shared_cart_state,
					'noticeId' => '',
					'restUrl'  => get_rest_url(),
				)
			);
		}
	}

	/**
	 * Get currency data to include in settings.
	 *
	 * @return array
	 */
	private static function get_currency_data(): array {
		$currency = get_woocommerce_currency();

		return array(
			'currency' => array(
				'code'              => $currency,
				'precision'         => wc_get_price_decimals(),
				'symbol'            => CurrencySymbol::get_symbol(),
				'symbolPosition'    => CurrencySymbol::get_position(),
				'decimalSeparator'  => PriceSeparators::get_decimal(),
				'thousandSeparator' => PriceSeparators::get_thousand(),
				'priceFormat'       => html_entity_decode( get_woocommerce_price_format() ),
			),
		);
	}

	/**
	 * Get locale data to include in settings.
	 *
	 * @return array
	 */
	private static function get_locale_data(): array {
		global $wp_locale;

		return array(
			'locale' => array(
				'siteLocale'    => get_locale(),
				'userLocale'    => get_user_locale(),
				'weekdaysShort' => array_values( $wp_locale->weekday_abbrev ),
			),
		);
	}

	/**
	 * Get cart properties that cannot use optimistic UI on the frontend.
	 *
	 * Detects whether third-party code has registered callbacks on filters that
	 * modify cart property values. When callbacks are present, the corresponding
	 * property must use the server-computed value instead of a client-side
	 * optimistic computation.
	 *
	 * `@return` string[] List of cart property paths (dot-delimited) that cannot be optimistic.
	 *
	 * @return string[] List of cart property paths (dot-delimited) that cannot be optimistic.
	 */
	private static function get_non_optimistic_properties(): array {
		$properties = array();

		if ( has_filter( 'woocommerce_cart_contents_count' ) ) {
			$properties[] = 'cart.items_count';
		}

		return $properties;
	}

	/**
	 * Load placeholder image into interactivity config.
	 *
	 * @param string $consent_statement The consent statement string.
	 * @return void
	 * @throws InvalidArgumentException If consent statement doesn't match.
	 */
	public static function load_placeholder_image( string $consent_statement ): void {
		self::check_consent( $consent_statement );

		wp_interactivity_config(
			self::$settings_namespace,
			array( 'placeholderImgSrc' => wc_placeholder_img_src() )
		);
	}

	/**
	 * Get cart errors formatted as notices for the store-notices interactivity store.
	 *
	 * Returns errors from the hydrated cart state in the format expected by
	 * the store-notices store context.
	 *
	 * @param string $consent_statement The consent statement string.
	 * @return array Array of notices with id, notice, type, and dismissible keys.
	 * @throws InvalidArgumentException If consent statement doesn't match.
	 */
	public static function get_cart_error_notices( string $consent_statement ): array {
		self::check_consent( $consent_statement );

		// Ensure cart state is loaded so this method works independently.
		if ( null === self::$blocks_shared_cart_state ) {
			self::load_cart_state( $consent_statement );
		}

		$errors  = self::$blocks_shared_cart_state['errors'] ?? array();
		$notices = array();

		foreach ( $errors as $error ) {
			$notices[] = array(
				'id'          => wp_unique_id( 'store-notice-' ),
				'notice'      => $error['message'] ?? '',
				'type'        => 'error',
				'dismissible' => true,
			);
		}

		return $notices;
	}
}
