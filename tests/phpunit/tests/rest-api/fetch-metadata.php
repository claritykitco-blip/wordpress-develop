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
			$wp_rest_auth_cookie = true;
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

			$wp_rest_auth_cookie = true;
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
}
