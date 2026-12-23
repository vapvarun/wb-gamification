<?php
/**
 * Send names, titles and notes as they were typed.
 *
 * @package WB_Gamification
 * @since   1.7.3
 */

namespace WBGam\API;

defined( 'ABSPATH' ) || exit;

/**
 * Gives plain text back as typed. sanitize_text_field() stores a "<" as "&lt;", so a challenge named "5 < 6" reached apps, toasts and
 * email subjects as "5 &lt; 6". HTML output is unaffected: esc_html() does not encode twice.
 */
final class PlainText {

	/** Fields that hold plain text, never HTML. */
	private const FIELDS = array( 'title', 'name', 'label', 'label_singular', 'description', 'message', 'detail', 'reason', 'note', 'notes', 'evidence', 'level' );

	/**
	 * Hook it.
	 */
	public static function init(): void {
		add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'filter_response' ), 10, 3 );
	}

	/**
	 * Decode the text fields of our own REST answers.
	 *
	 * @param mixed            $response Answer of the route.
	 * @param array            $handler  Route handler.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public static function filter_response( $response, $handler, $request ) {
		if ( ! str_starts_with( $request->get_route(), '/wb-gamification/v1/' ) ) {
			return $response;
		}
		if ( $response instanceof \WP_REST_Response ) {
			$response->set_data( self::decode( $response->get_data() ) );
			return $response;
		}
		return self::decode( $response );
	}

	/**
	 * Decode the text fields in a value, at any depth.
	 *
	 * @param mixed $data Rows, one row, or anything else, which stays as it is.
	 * @return mixed
	 */
	public static function decode( $data ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}
		foreach ( $data as $key => $value ) {
			if ( is_array( $value ) ) {
				$data[ $key ] = self::decode( $value );
			} elseif ( is_string( $value ) && in_array( $key, self::FIELDS, true ) ) {
				$data[ $key ] = self::text( $value );
			}
		}
		return $data;
	}

	/**
	 * One text. Only sanitize_text_field()'s own encoding is undone, and it always leaves a "&lt;".
	 *
	 * @param string $text Stored text.
	 * @return string
	 */
	public static function text( string $text ): string {
		return str_contains( $text, '&lt;' ) ? wp_specialchars_decode( $text, ENT_QUOTES ) : $text; // decode-ok: goes out as JSON or a mail subject, never as HTML.
	}
}
