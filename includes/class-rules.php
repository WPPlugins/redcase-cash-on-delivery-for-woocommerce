<?php
/**
 * The cash on delivery rules: one place for the checkout list, the fee and the order placement.
 *
 * @package redcase-cash-on-delivery-for-woocommerce
 */

namespace Redcase\Cod;

defined( 'ABSPATH' ) || exit;

/**
 * Pure rule checks over a settings array and a context array, plus the context of the current cart.
 */
final class Rules {

	/**
	 * Reasons that rule out cash on delivery; empty means allowed.
	 *
	 * @param array $s Settings (see Settings::defaults()).
	 * @param array $c Context: total (float), zone (string|null), country, state, postcode, methods (string[]),
	 *                 pickup_methods (string[], the chosen rates that are local pickup).
	 * @return string[] max_total, zone, location, postcode, method, pickup.
	 */
	public static function reasons( array $s, array $c ): array {
		$reasons = array();
		if ( '' !== (string) $s['max_total'] && self::cents( $c['total'] ) > self::cents( $s['max_total'] ) ) {
			$reasons[] = 'max_total';
		}
		if ( null !== $c['zone'] && in_array( (string) $c['zone'], $s['zones'], true ) ) {
			$reasons[] = 'zone';
		}
		if ( '' !== $c['country'] && ( in_array( $c['country'], $s['locations'], true )
			|| ( '' !== $c['state'] && in_array( $c['country'] . ':' . $c['state'], $s['locations'], true ) ) ) ) {
			$reasons[] = 'location';
		}
		if ( self::postcode_listed( self::parse_postcodes( $s['postcodes'] )['rules'], $c['country'], $c['postcode'] ) ) {
			$reasons[] = 'postcode';
		}
		if ( array_intersect( array_map( array( self::class, 'method_key' ), $c['methods'] ), $s['methods'] ) ) {
			$reasons[] = 'method';
		}
		if ( 'yes' === $s['pickup_disable'] && ! empty( $c['pickup_methods'] ) ) {
			$reasons[] = 'pickup';
		}
		return $reasons;
	}

	/**
	 * The fee for the chosen shipping. Each package's rate gives its own entry's fee, else the
	 * local pickup fee when it is a pickup, else the standard fee; several packages pay the highest.
	 *
	 * @param array $s Settings.
	 * @param array $c Context (methods, pickup_methods).
	 */
	public static function fee( array $s, array $c ): float {
		$fees = array();
		foreach ( $c['methods'] as $rate_id ) {
			$key = self::method_key( $rate_id );
			if ( isset( $s['method_fees'][ $key ] ) ) {
				$fees[] = (float) $s['method_fees'][ $key ];
			} elseif ( '' !== (string) $s['pickup_fee'] && in_array( $rate_id, $c['pickup_methods'] ?? array(), true ) ) {
				$fees[] = (float) $s['pickup_fee'];
			} else {
				$fees[] = (float) $s['fee'];
			}
		}
		return $fees ? max( $fees ) : (float) $s['fee'];
	}

	/**
	 * Amount in whole cents, so 200.00 against 200.01 never depends on float noise.
	 *
	 * @param mixed $amount Amount.
	 */
	public static function cents( $amount ): int {
		return (int) round( (float) $amount * 100 );
	}

	/**
	 * Postcode as compared: no spaces, upper case, leading zeros kept (it stays a string).
	 *
	 * @param string $postcode Postcode.
	 */
	public static function normalize_postcode( string $postcode ): string {
		return strtoupper( (string) preg_replace( '/\s+/u', '', $postcode ) );
	}

	/**
	 * Parses the postcode rules: one line per country, «GR: 10000...19999, 84001».
	 *
	 * @param string $text Rules text.
	 * @return array{rules: array<string, array>, invalid: string[]} Rules per country (a string or a [from, to] pair) and the lines that could not be read.
	 */
	public static function parse_postcodes( string $text ): array {
		$rules   = array();
		$invalid = array();
		foreach ( preg_split( '/\R/u', $text ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			if ( ! preg_match( '/^([A-Za-z]{2})\s*:\s*(.+)$/u', $line, $m ) ) {
				$invalid[] = $line;
				continue;
			}
			$country = strtoupper( $m[1] );
			foreach ( explode( ',', $m[2] ) as $item ) {
				$item = self::normalize_postcode( $item );
				if ( '' === $item ) {
					continue;
				}
				if ( ! str_contains( $item, '...' ) ) {
					$rules[ $country ][] = $item;
					continue;
				}
				list( $from, $to ) = explode( '...', $item, 2 );
				// A range is digits of one length, so a string compare is a numeric compare with leading zeros kept.
				if ( ctype_digit( $from ) && ctype_digit( $to ) && strlen( $from ) === strlen( $to ) && strcmp( $from, $to ) <= 0 ) {
					$rules[ $country ][] = array( $from, $to );
				} else {
					$invalid[] = $line;
				}
			}
		}
		return array(
			'rules'   => $rules,
			'invalid' => array_values( array_unique( $invalid ) ),
		);
	}

	/**
	 * Whether a postcode is listed for its country.
	 *
	 * @param array  $rules    Parsed rules per country.
	 * @param string $country  Country code.
	 * @param string $postcode Postcode as entered.
	 */
	public static function postcode_listed( array $rules, string $country, string $postcode ): bool {
		$postcode = self::normalize_postcode( $postcode );
		if ( '' === $postcode || empty( $rules[ $country ] ) ) {
			return false;
		}
		foreach ( $rules[ $country ] as $rule ) {
			if ( is_string( $rule ) ? $rule === $postcode
				: ( ctype_digit( $postcode ) && strlen( $postcode ) === strlen( $rule[0] )
					&& strcmp( $postcode, $rule[0] ) >= 0 && strcmp( $postcode, $rule[1] ) <= 0 ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Shipping rate ID to its zone entry, «flat_rate:12:extra» to «flat_rate:12».
	 *
	 * @param string $rate_id Rate ID.
	 */
	public static function method_key( $rate_id ): string {
		return implode( ':', array_slice( explode( ':', (string) $rate_id ), 0, 2 ) );
	}

	/**
	 * Context of the current cart and customer (shipping address, chosen rates).
	 */
	public static function cart_context(): array {
		$cart     = WC()->cart;
		$customer = WC()->customer;
		$country  = $customer ? (string) $customer->get_shipping_country() : '';
		$state    = $customer ? (string) $customer->get_shipping_state() : '';
		$postcode = $customer ? (string) $customer->get_shipping_postcode() : '';
		$zone     = null;
		if ( '' !== $country ) {
			$zone = (string) \WC_Shipping_Zones::get_zone_matching_package(
				array(
					'destination' => array(
						'country'  => $country,
						'state'    => $state,
						'postcode' => $postcode,
					),
				)
			)->get_id();
		}
		$methods = ( $cart && $cart->needs_shipping() && WC()->session ) ? (array) WC()->session->get( 'chosen_shipping_methods', array() ) : array();
		$methods = array_values( array_filter( array_map( 'strval', $methods ) ) );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter (the Checkout block adds pickup_location to it).
		$pickup = (array) apply_filters( 'woocommerce_local_pickup_methods', array( 'legacy_local_pickup', 'local_pickup' ) );
		return array(
			'total'          => $cart ? (float) $cart->get_cart_contents_total() + (float) $cart->get_cart_contents_tax() : 0.0,
			'zone'           => $zone,
			'country'        => $country,
			'state'          => $state,
			'postcode'       => $postcode,
			'methods'        => $methods,
			'pickup_methods' => array_values( array_filter( $methods, static fn( $rate_id ) => in_array( explode( ':', $rate_id )[0], $pickup, true ) ) ),
		);
	}
}
