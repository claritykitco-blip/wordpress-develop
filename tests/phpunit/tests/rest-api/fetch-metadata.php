<?php
/**
 * @group restapi
 */
class Tests_REST_API_Fetch_Metadata extends WP_UnitTestCase {

	/**
	 * Tests the additional policy using actual WordPress request objects.
	 */
	public function test_cookie_policy_modes_and_scope() {
		global $wp_rest_auth_cookie, $wp_rest_application_password_status;

		$old_cookie = $wp_rest_auth_cookie;
		$old_app    = $wp_rest_application_password_status;
		$old_user   = get_current_user_id();
		$mode       = 'off';
		$filter     = static function () use ( &$mode ) {
			return $mode;
		};

		add_filter( 'rest_fetch_metadata_mode', $filter );
		try {
			wp_set_current_user( self::factory()->user->create() );
			$wp_rest_auth_cookie                 = true;
			$wp_rest_application_password_status = null;

			$request = new WP_REST_Request( 'POST', '/candidate/v1/test' );
			$request->set_header( 'Sec-Fetch-Site', 'cross-site' );

			$this->assertNull( rest_check_fetch_metadata( $request ) );

			$mode = 'report';
			$this->assertNull( rest_check_fetch_metadata( $request ) );

			$mode  = 'enforce';
			$error = rest_check_fetch_metadata( $request );
			$this->assertWPError( $error );
			$this->assertSame( 'rest_fetch_metadata_rejected', $error->get_error_code() );
			$this->assertSame( 403, $error->get_error_data()['status'] );

			$request->set_header( 'Sec-Fetch-Site', 'same-origin' );
			$this->assertNull( rest_check_fetch_metadata( $request ) );

			$request->set_header( 'Sec-Fetch-Site', 'cross-site' );
			$request->set_method( 'GET' );
			$this->assertNull( rest_check_fetch_metadata( $request ) );

			$request->set_method( 'POST' );
			$wp_rest_auth_cookie = false;
			$this->assertNull( rest_check_fetch_metadata( $request ) );

			$wp_rest_auth_cookie                 = true;
			$wp_rest_application_password_status = wp_get_current_user();
			$this->assertNull( rest_check_fetch_metadata( $request ) );

			$wp_rest_application_password_status = null;
			wp_set_current_user( 0 );
			$this->assertNull( rest_check_fetch_metadata( $request ) );
		} finally {
			remove_filter( 'rest_fetch_metadata_mode', $filter );
			remove_filter( 'rest_send_nocache_headers', '__return_true', 20 );
			$wp_rest_auth_cookie                 = $old_cookie;
			$wp_rest_application_password_status = $old_app;
			wp_set_current_user( $old_user );
		}
	}

	/**
	 * Tests fallback to the configured origin.
	 */
	public function test_origin_fallback() {
		$target = 'https://example.test/wp-json/';

		$this->assertSame( 'same_origin', rest_fetch_metadata_decision( 'POST', null, 'https://example.test:443', $target ) );
		$this->assertSame( 'origin_mismatch', rest_fetch_metadata_decision( 'POST', null, 'https://other.invalid', $target ) );
		$this->assertSame( 'origin_invalid', rest_fetch_metadata_decision( 'POST', null, 'null', $target ) );
		$this->assertSame( 'no_signal', rest_fetch_metadata_decision( 'POST', null, null, $target ) );
		$this->assertSame( 'cross_site', rest_fetch_metadata_decision( 'POST', 'same-site', null, $target ) );
	}
	/**
	 * Verifies the additional policy in the real HTTP dispatch path.
	 *
	 * @ticket 64481
	 *
	 * @dataProvider data_serve_request_policy
	 *
	 * @param string      $policy           Fetch Metadata mode.
	 * @param string      $site             Fetch Metadata site classification.
	 * @param bool        $valid_nonce      Whether the nonce is valid.
	 * @param bool        $allow_permission Whether the route allows the request.
	 * @param string|null $expected_error   Expected error code, or null for success.
	 */
	public function test_serve_request_policy( $policy, $site, $valid_nonce, $allow_permission, $expected_error ) {
		global $wp_rest_server, $wp_rest_auth_cookie, $wp_rest_application_password_status;

		$old_server  = $wp_rest_server;
		$old_cookie  = $wp_rest_auth_cookie;
		$old_app     = $wp_rest_application_password_status;
		$old_user    = get_current_user_id();
		$old_request = $_REQUEST;
		$old_headers = $_SERVER;
		$route       = '/candidate/v1/test';
		$calls       = 0;
		$filter      = static function ( $mode, $request ) use ( $policy, $route ) {
			return $route === $request->get_route() ? $policy : $mode;
		};

		$server_class = static function () {
			return 'Spy_REST_Server';
		};

		add_filter( 'rest_fetch_metadata_mode', $filter, 10, 2 );
		add_filter( 'wp_rest_server_class', $server_class );
		try {
			$wp_rest_server = null;
			$server         = rest_get_server();
			remove_filter( 'wp_rest_server_class', $server_class );

			register_rest_route(
				'candidate/v1',
				'/test',
				array(
					'methods'             => 'POST',
					'callback'            => static function () use ( &$calls ) {
						++$calls;
						return array( 'ok' => true );
					},
					'permission_callback' => static function () use ( $allow_permission ) {
						if ( ! $allow_permission || ! is_user_logged_in() ) {
							return new WP_Error( 'candidate_permission_denied', 'Permission denied.', array( 'status' => 403 ) );
						}
						return true;
					},
				)
			);

			wp_set_current_user( self::factory()->user->create() );
			$wp_rest_auth_cookie                 = true;
			$wp_rest_application_password_status = null;

			$_SERVER['REQUEST_METHOD']      = 'POST';
			$_SERVER['HTTP_SEC_FETCH_SITE'] = $site;
			unset( $_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] );
			$_REQUEST['_wpnonce'] = $valid_nonce ? wp_create_nonce( 'wp_rest' ) : 'invalid-test-nonce';

			$server->serve_request( $route );
			$body = json_decode( $server->sent_body, true );

			if ( null === $expected_error ) {
				$this->assertSame( 200, $server->status );
				$this->assertSame( array( 'ok' => true ), $body );
				$this->assertSame( 1, $calls );
			} else {
				$this->assertSame( 403, $server->status );
				$this->assertSame( $expected_error, $body['code'] );
				$this->assertSame( 0, $calls );
			}
		} finally {
			remove_filter( 'wp_rest_server_class', $server_class );
			remove_filter( 'rest_fetch_metadata_mode', $filter, 10 );
			remove_filter( 'rest_send_nocache_headers', '__return_true', 20 );
			$wp_rest_server                      = $old_server;
			$wp_rest_auth_cookie                 = $old_cookie;
			$wp_rest_application_password_status = $old_app;
			$_REQUEST                            = $old_request;
			$_SERVER                             = $old_headers;
			wp_set_current_user( $old_user );
		}
	}

	/**
	 * Supplies request scenarios without using external endpoints.
	 *
	 * @return array[]
	 */
	public static function data_serve_request_policy() {
		return array(
			'off mode'          => array( 'off', 'cross-site', true, true, null ),
			'report mode'       => array( 'report', 'cross-site', true, true, null ),
			'same origin'       => array( 'enforce', 'same-origin', true, true, null ),
			'policy denial'     => array( 'enforce', 'cross-site', true, true, 'rest_fetch_metadata_rejected' ),
			'nonce denial'      => array( 'enforce', 'same-origin', false, true, 'rest_cookie_invalid_nonce' ),
			'permission denial' => array( 'enforce', 'same-origin', true, false, 'candidate_permission_denied' ),
		);
	}
}
