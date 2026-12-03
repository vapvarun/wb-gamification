<?php
/**
 * Make every wb-gamification/v1 route enforce the limits its args declare.
 *
 * @package WB_Gamification
 * @since   1.7.1
 */

namespace WBGam\API;

defined( 'ABSPATH' ) || exit;

/**
 * Adds rest_validate_request_arg to route args that declare schema rules.
 *
 * WordPress validates an arg against its schema (minimum, maximum, enum, ...)
 * only when the arg has no sanitize_callback, or when it names
 * rest_validate_request_arg itself. Most args here set a sanitize_callback
 * (absint, sanitize_text_field), so their declared limits were never checked:
 * POST /levels with min_points -5 was saved as 5, min_points 0 made a second
 * starting level nobody could delete, and a conversion rate above the admin's
 * maximum was accepted (Basecamp 10555936545, 10556299646). One filter covers
 * every controller, present and future; an arg with its own validate_callback
 * keeps it.
 */
final class RestArgsEnforcer {

	/** The namespace whose routes are enforced. */
	private const NS = '/wb-gamification/v1/';

	/** Schema keywords whose presence means the arg declares a limit to enforce. */
	private const RULES = array( 'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'enum', 'minLength', 'maxLength', 'pattern', 'format', 'minItems', 'maxItems' );

	/**
	 * Hook it.
	 */
	public static function init(): void {
		add_filter( 'rest_endpoints', array( __CLASS__, 'enforce' ) );
	}

	/**
	 * Add the validator to each of our args that declares a rule and has none.
	 *
	 * @param array $endpoints Route => handlers, from WP_REST_Server::get_routes().
	 * @return array
	 */
	public static function enforce( $endpoints ) {
		if ( ! is_array( $endpoints ) ) {
			return $endpoints;
		}
		foreach ( $endpoints as $route => $handlers ) {
			if ( 0 !== strpos( (string) $route, self::NS ) || ! is_array( $handlers ) ) {
				continue;
			}
			foreach ( $handlers as $i => $handler ) {
				if ( ! is_array( $handler ) || empty( $handler['args'] ) || ! is_array( $handler['args'] ) ) {
					continue;
				}
				foreach ( $handler['args'] as $name => $arg ) {
					if ( is_array( $arg ) && ! isset( $arg['validate_callback'] ) && isset( $arg['type'] ) && array_intersect( self::RULES, array_keys( $arg ) ) ) {
						$endpoints[ $route ][ $i ]['args'][ $name ]['validate_callback'] = array( __CLASS__, 'validate' );
					}
				}
			}
		}
		return $endpoints;
	}

	/**
	 * Check a value against its arg's schema. An empty value (null, as the
	 * admin forms send for a blank number field) is left to the arg's
	 * sanitize_callback as before, so a cleared field keeps its old meaning;
	 * any value given is held to the declared limits.
	 *
	 * @param mixed            $value   Request value.
	 * @param \WP_REST_Request $request Request.
	 * @param string           $param   Arg name.
	 * @return true|\WP_Error
	 */
	public static function validate( $value, $request, $param ) {
		if ( null === $value ) {
			return true;
		}
		return rest_validate_request_arg( $value, $request, $param );
	}
}
