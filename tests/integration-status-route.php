<?php
/**
 * Integration test: the Media Library status route takes its IDs from a
 * POST body, still answers the GET requests of an older script, and keeps
 * its permission checks on both methods.
 *
 * Needs no provider and touches no bucket.
 *
 * Usage: wp --exec="define( 'OMNIOFFLOADER_DISABLE_ENGINE', true );" eval-file tests/integration-status-route.php
 *
 * @package OmniOffloader
 */

global $omnioffloader_pass, $omnioffloader_fail;
$omnioffloader_pass = 0;
$omnioffloader_fail = 0;

function omnioffloader_route_check( $ok, $label ) {
	global $omnioffloader_pass, $omnioffloader_fail;
	if ( $ok ) {
		echo "  ✓ {$label}\n";
		++$omnioffloader_pass;
	} else {
		echo "  ✗ FAIL: {$label}\n";
		++$omnioffloader_fail;
	}
}

/**
 * Sends a status check the way media-status.js does (POST, form body) or
 * the way its older copies do (GET, query string).
 *
 * @param string $method POST or GET.
 * @param array  $params Request parameters.
 * @return WP_REST_Response
 */
function omnioffloader_route_poll( $method, array $params ) {
	$request = new WP_REST_Request( $method, '/omnioffloader/v1/offload/attachment-status' );
	if ( 'POST' === $method ) {
		$request->set_body_params( $params );
	} else {
		$request->set_query_params( $params );
	}

	return rest_do_request( $request );
}

/**
 * The attachment IDs a response carries.
 *
 * @param WP_REST_Response $response Response.
 * @return int[]
 */
function omnioffloader_route_ids( $response ) {
	$data = $response->get_data();

	return array_map( 'intval', array_keys( (array) ( $data['statuses'] ?? array() ) ) );
}

echo "Testing the Media Library status route\n\n";

$admins = get_users(
	array(
		'role'   => 'administrator',
		'number' => 1,
		'fields' => 'ID',
	)
);
$admin  = (int) ( $admins[0] ?? 0 );

$subscriber = wp_insert_user(
	array(
		'user_login' => 'omnioffloader-status-route-' . wp_generate_password( 6, false ),
		'user_pass'  => wp_generate_password( 24 ),
		'role'       => 'subscriber',
	)
);

$ids = array();
for ( $i = 0; $i < 3; $i++ ) {
	$ids[] = (int) wp_insert_attachment(
		array(
			'post_mime_type' => 'image/jpeg',
			'post_title'     => 'status-route-test',
			'post_status'    => 'inherit',
		)
	);
}
$id_list = implode( ',', $ids );

wp_set_current_user( $admin );

echo "Test 1: POST with the IDs in the body\n";
$response = omnioffloader_route_poll( 'POST', array( 'ids' => $id_list ) );
$data     = $response->get_data();
omnioffloader_route_check( 200 === $response->get_status(), 'POST answers 200' );
omnioffloader_route_check( $ids === omnioffloader_route_ids( $response ), 'every ID from the body has a status' );
omnioffloader_route_check( 'local' === ( $data['statuses']->{$ids[0]}['status'] ?? '' ), 'a local attachment shows Local' );
omnioffloader_route_check( isset( $data['bulk']['active'] ) && false === $data['bulk']['active'], 'the bulk state is included' );

echo "\nTest 2: POST with known statuses\n";
$response = omnioffloader_route_poll(
	'POST',
	array(
		'ids'   => $id_list,
		'known' => $ids[0] . ':local,' . $ids[1] . ':offloaded',
	)
);
omnioffloader_route_check( 200 === $response->get_status(), 'POST with "known" answers 200' );
omnioffloader_route_check( $ids === omnioffloader_route_ids( $response ), 'every ID still has a status' );

echo "\nTest 3: GET with the IDs in the query string (older script)\n";
$response = omnioffloader_route_poll( 'GET', array( 'ids' => $id_list ) );
omnioffloader_route_check( 200 === $response->get_status(), 'GET answers 200' );
omnioffloader_route_check( $ids === omnioffloader_route_ids( $response ), 'every ID from the query string has a status' );

echo "\nTest 4: bad input\n";
$response = omnioffloader_route_poll( 'POST', array() );
omnioffloader_route_check( 200 === $response->get_status() && array() === omnioffloader_route_ids( $response ), 'POST without IDs returns no statuses' );
$response = omnioffloader_route_poll( 'POST', array( 'ids' => 'abc,-5,0,' . $ids[0] . ',' . $ids[0] ) );
omnioffloader_route_check( array( $ids[0] ) === omnioffloader_route_ids( $response ), 'junk and repeated IDs are dropped' );
$response = omnioffloader_route_poll( 'POST', array( 'ids' => $id_list . ',' . implode( ',', range( 900000001, 900000150 ) ) ) );
omnioffloader_route_check( 200 === $response->get_status() && $ids === omnioffloader_route_ids( $response ), 'a list over 100 IDs is accepted, unknown IDs are left out' );

echo "\nTest 5: permissions are the same for both methods\n";
wp_set_current_user( 0 );
omnioffloader_route_check( 401 === omnioffloader_route_poll( 'POST', array( 'ids' => $id_list ) )->get_status(), 'logged out, POST: 401' );
omnioffloader_route_check( 401 === omnioffloader_route_poll( 'GET', array( 'ids' => $id_list ) )->get_status(), 'logged out, GET: 401' );

wp_set_current_user( (int) $subscriber );
omnioffloader_route_check( 403 === omnioffloader_route_poll( 'POST', array( 'ids' => $id_list ) )->get_status(), 'no upload_files, POST: 403' );
omnioffloader_route_check( 403 === omnioffloader_route_poll( 'GET', array( 'ids' => $id_list ) )->get_status(), 'no upload_files, GET: 403' );

echo "\nCleanup…\n";
wp_set_current_user( $admin );
foreach ( $ids as $id ) {
	wp_delete_post( $id, true );
}
require_once ABSPATH . 'wp-admin/includes/user.php';
if ( is_multisite() ) {
	require_once ABSPATH . 'wp-admin/includes/ms.php';
	wpmu_delete_user( (int) $subscriber );
} else {
	wp_delete_user( (int) $subscriber );
}

echo "\nRESULT: {$omnioffloader_pass} passed, {$omnioffloader_fail} failed\n";
exit( $omnioffloader_fail > 0 ? 1 : 0 );
