<?php
/**
 * Public engagement tracking route.
 *
 * Registers POST action-center/v1/track, the one place visitors' actions are
 * counted. Events (see CTA_Engagement for storage and limits):
 *
 * - done:  the "I Did It" button.
 * - share: a share or copied link from the Share button.
 * - visit: an arrival through a shared link (?via=share).
 * - build: a click through to a Guided action's submission form (since 1.3.0).
 *
 * Every event adds one to a daily total. Nothing about the visitor is stored; a
 * salted hash of IP address plus browser lives briefly in a transient to limit
 * repeat presses and then expires.
 *
 * @package Action_Center
 */

defined( 'ABSPATH' ) || exit;

class CTA_Track {

	public function __construct() {
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
	}

	public function register_routes() {
		register_rest_route(
			'action-center/v1',
			'/track',
			[
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => [ $this, 'handle_track' ],
				'args'                => [
					'id'    => [
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					],
					'event' => [
						'required'          => false,
						'type'              => 'string',
						'enum'              => CTA_Engagement::EVENTS,
						'default'           => 'build',
						'sanitize_callback' => 'sanitize_key',
					],
				],
			]
		);
	}

	public function handle_track( WP_REST_Request $request ) {
		$id    = (int) $request->get_param( 'id' );
		$event = (string) $request->get_param( 'event' );

		$post = get_post( $id );
		if ( ! $post || 'cta' !== $post->post_type || 'publish' !== $post->post_status ) {
			return new WP_Error( 'cta_not_found', 'Action not found.', [ 'status' => 404 ] );
		}
		if ( 'build' === $event && 'guided' !== get_post_meta( $id, '_cta_format', true ) ) {
			return new WP_Error( 'cta_not_guided', 'This action does not accept tracking.', [ 'status' => 400 ] );
		}
		if ( in_array( $event, [ 'done', 'share' ], true ) && ! CTA_Engagement::shows_on( $id ) ) {
			return new WP_Error( 'cta_not_open', 'This action is not accepting responses.', [ 'status' => 400 ] );
		}

		$counted = false;
		if ( CTA_Engagement::allow( $id, $event ) ) {
			$counted = CTA_Engagement::record( $id, $event );
		}

		$response = rest_ensure_response(
			// Form opens are an admin number as of 1.6.0, so only the public
			// completion count and goal come back here.
			array_merge( [ 'counted' => $counted ], CTA_Engagement::public_counts( $id ) )
		);
		$response->header( 'Cache-Control', 'no-store, max-age=0' );
		return $response;
	}
}
