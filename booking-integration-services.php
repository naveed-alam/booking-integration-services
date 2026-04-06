<?php
/**
* Plugin Name: Integration Services
* Plugin URI: #
* Description: Generate meeting links.
* Version: 1.0.0
* Author: Naveed
* Author URI: #
* Developer: Naveed
* Developer URI: #
* Text Domain: integration-services
* Domain Path: /languages
* Requires at least: 5.0
* Tested up to: 6.3
* License: GNU General Public License v3.0
* License URI: http://www.gnu.org/licenses/gpl-3.0.html
*/

defined( 'ABSPATH' ) || exit;


add_action('template_redirect', 'be_oauth_google');
function be_oauth_google() {
	
	if ( isset( $_GET['code'] ) ) {
		$client_id     = 'id';
		$client_secret = 'secret';
		$redirect_uri  = 'https://demo.wpmajesty.com';
		$code  = sanitize_text_field($_GET['code']);
		$state = json_decode(base64_decode(strtr($_GET['state'], '-_', '+/')), true);
		$site_url = $state['site_url'] ?? '';
		$user_id = $state['user_id'] ?? '';
		// Exchange code for tokens
		$response = wp_remote_post('https://oauth2.googleapis.com/token', [
			'body' => [
				'code'          => $code,
				'client_id'     => $client_id,
				'client_secret' => $client_secret,
				'redirect_uri'  => $redirect_uri,
				'grant_type'    => 'authorization_code'
			],
		]);
		if (is_wp_error($response)) {
			wp_die('Error getting Google tokens');
		}
		$body = json_decode(wp_remote_retrieve_body($response), true);
		if (empty($body['refresh_token'])) {
			wp_die('Refresh token not received');
		}
		
		$user = wp_remote_get('https://www.googleapis.com/oauth2/v3/userinfo', [
			'headers' => ['Authorization' => 'Bearer ' . $body['access_token']]
		]);
		$user_data = json_decode(wp_remote_retrieve_body($user), true);
		if (!empty($body['refresh_token'])) {
			save_google_token($site_url, $user_id, $body['refresh_token'], $body['access_token'], date('Y-m-d H:i:s', time() + $body['expires_in']));
		}
		// Send user back to their site with refresh token
		$redirect_back = add_query_arg([
			'page'          => 'be-booking-calender',
			'tab'           => 'integrations',
			'connected' => true,
			'email'     => $user_data['email']
// 			'refresh_token' => $body['refresh_token'],
// 			'access_token'  => $body['access_token']
		], $site_url . '/wp-admin/admin.php');
		wp_redirect($redirect_back);
		exit();
	}
}

function save_google_token($site_url, $user_id, $refresh_token, $access_token = null, $expiry = null) {
    global $wpdb;
    $table = $wpdb->prefix . 'google_tokens';
    $wpdb->replace(
        $table,
        array(
            'site_url'            => $site_url,
            'user_id'             => $user_id,
            'refresh_token'       => $refresh_token,
            'access_token'        => $access_token,
            'access_token_expiry' => $expiry
        ),
        array(
            '%s', '%d', '%s', '%s', '%s'
        )
    );
}
function get_google_token($site_url, $user_id) {
    global $wpdb;
    $table = $wpdb->prefix . 'google_tokens';
    $token = $wpdb->get_row(
        $wpdb->prepare(
            "SELECT * FROM $table WHERE site_url = %s AND user_id = %d",
            $site_url,
            $user_id
        ),
        ARRAY_A
    );
    return $token ?: false;
}
function delete_google_token($site_url, $user_id) {
    global $wpdb;

    return $wpdb->delete(
        "{$wpdb->prefix}google_tokens",
        array(
            'site_url' => $site_url,
            'user_id'  => $user_id,
        ),
        array(
            '%s',
            '%d',
        )
    );
}
function create_google_meeting($site_url, $user_id, $data) {
    $token = get_google_token($site_url, $user_id);
    if (!$token) return false;
    // Refresh access token if expired
    if (!$token['access_token'] || strtotime($token['access_token_expiry']) < time()) {
		$client_id     = 'id';
		$client_secret = 'secret';
        $response      = wp_remote_post('https://oauth2.googleapis.com/token', array(
            'body' => array(
                'client_id' => $client_id,
                'client_secret' => $client_secret,
                'refresh_token' => $token['refresh_token'],
                'grant_type' => 'refresh_token'
            )
        ));
        $body                         = json_decode(wp_remote_retrieve_body($response), true);
        $token['access_token']        = $body['access_token'];
        $token['access_token_expiry'] = date('Y-m-d H:i:s', time() + $body['expires_in']);
        // Update DB
        save_google_token($site_url, $user_id, $token['refresh_token'], $token['access_token'], $token['access_token_expiry']);
    }
    $start = $data['date'] . ' ' . $data['from'];
    $end   = $data['date'] . ' ' . $data['to'];
    $event = array(
        'summary' => $data['summary'],
        'start'   => array( 'dateTime' => date('c', strtotime($start)), 'timeZone' => $data['timezone'] ),
        'end'     => array( 'dateTime' => date('c', strtotime($end)), 'timeZone' => $data['timezone'] ),
        'conferenceData' => array(
            'createRequest' => array('requestId' => uniqid(), 'conferenceSolutionKey' => array('type' => 'hangoutsMeet'))
        )
    );
    $response = wp_remote_post(
        'https://www.googleapis.com/calendar/v3/calendars/primary/events?conferenceDataVersion=1',
        array(
            'headers' => array(
                'Authorization' => 'Bearer ' . $token['access_token'],
                'Content-Type'  => 'application/json'
            ),
            'body' => wp_json_encode($event)
        )
    );
    $data = json_decode(wp_remote_retrieve_body($response), true);
    return $data['hangoutLink'] ?? false;
}
add_action('rest_api_init', function () {
// 	register_rest_route('google-oauth/v1', '/connect-google', array(
//         'methods'  => 'POST',
//         'callback' => 'be_connect_google',
//         'permission_callback' => '__return_true',
//         'args' => array(
//             'code' => array('required' => true, 'type' => 'string')
//         ),
//     ));
	register_rest_route('google-oauth/v1', '/disconnect-google', array(
        'methods'  => 'POST',
        'callback' => 'be_disconnect_google',
        'permission_callback' => '__return_true',
        'args' => array(
            'site_url' => array('required' => true, 'type' => 'string'),
            'user_id'  => array('required' => true, 'type' => 'integer')
        ),
    ));
    register_rest_route('google-oauth/v1', '/create-meeting', array(
        'methods'  => 'POST',
        'callback' => 'server_google_create_meeting',
        'permission_callback' => '__return_true',
        'args' => array(
            'site_url' => array('required' => true, 'type' => 'string'),
            'user_id'  => array('required' => true, 'type' => 'integer'),
            'summary'  => array('required' => true, 'type' => 'string'),
            'date'     => array('required' => true, 'type' => 'string'),
            'from'     => array('required' => true, 'type' => 'string'),
            'to'       => array('required' => true, 'type' => 'string'),
            'timezone' => array('required' => true, 'type' => 'string'),
        ),
    ));
});
// function be_connect_google( $request ) {
// 	$code = $request['code'];
// }
function be_disconnect_google( $request ) {
	$site_url = $request['site_url'];
    $user_id  = $request['user_id'];
	delete_google_token( $site_url, $user_id );
}
function server_google_create_meeting($request) {
    $site_url = $request['site_url'];
    $user_id  = $request['user_id'];
    $data = array(
        'summary'  => $request['summary'],
        'date'     => $request['date'],
        'from'     => $request['from'],
        'to'       => $request['to'],
        'timezone' => $request['timezone'],
    );
    $link = create_google_meeting($site_url, $user_id, $data);
    if (!$link) {
        return new WP_Error('meeting_failed', 'Could not create Google Meet', array('status' => 500));
    }
    return array('hangoutLink' => $link);
}