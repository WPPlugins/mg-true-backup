<?php
/**
 * Base class for OAuth 2 cloud destinations (Google Drive, Dropbox, OneDrive).
 *
 * The site owner registers their own app with the provider ("bring your own app") and
 * pastes the client ID and secret; we then run the standard authorization-code flow and
 * keep the refresh token. Tokens live in the `asb_oauth` option, separate from the
 * settings, so saving the Storage form never wipes them and settings exports never
 * include them.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Streams multi-GB backup archives in chunks (seek, append, partial reads); WP_Filesystem has no streaming API.

abstract class ASBS_Storage_OAuth extends ASBS_Storage {

	const OPTION = 'asbs_oauth';

	abstract protected function auth_endpoint();

	abstract protected function token_endpoint();

	abstract protected function scopes();

	/** Provider-specific query parameters for the authorization URL. */
	protected function auth_params() {
		return array();
	}

	/** Provider-specific parameters for every token request. */
	protected function token_params() {
		return array();
	}

	/** Display name of the connected account (e.g. an email address). */
	abstract protected function fetch_account();

	/** Developer console where the user creates the app. */
	abstract public function console_url();

	/** Short setup instructions shown on the Storage tab. */
	abstract public function setup_steps();

	public function fields() {
		return array(
			'client_id'     => array( __( 'Client ID / App key', 'mg-true-backup' ), 'text', '', true ),
			'client_secret' => array( __( 'Client secret / App secret', 'mg-true-backup' ), 'password', '', true ),
			'folder'        => array( __( 'Folder', 'mg-true-backup' ), 'text', 'WordPress Backups', false ),
		);
	}

	public function is_oauth() {
		return true;
	}

	protected function folder() {
		$folder = trim( (string) $this->get_config( 'folder' ), '/' );
		return '' === $folder ? 'WordPress Backups' : $folder;
	}

	/* ---------- Token storage ---------- */

	public function tokens() {
		$all = get_option( self::OPTION, array() );
		return is_array( $all ) && isset( $all[ $this->id() ] ) ? (array) $all[ $this->id() ] : array();
	}

	protected function save_tokens( array $changes ) {
		$all = get_option( self::OPTION, array() );
		$all = is_array( $all ) ? $all : array();

		$all[ $this->id() ] = array_merge( isset( $all[ $this->id() ] ) ? (array) $all[ $this->id() ] : array(), $changes );
		update_option( self::OPTION, $all, false );
	}

	public function disconnect() {
		$all = get_option( self::OPTION, array() );
		if ( is_array( $all ) ) {
			unset( $all[ $this->id() ] );
			update_option( self::OPTION, $all, false );
		}
	}

	public function is_connected() {
		return ! empty( $this->tokens()['refresh_token'] );
	}

	public function account() {
		$t = $this->tokens();
		return isset( $t['account'] ) ? $t['account'] : '';
	}

	public function is_configured() {
		return parent::is_configured() && $this->is_connected();
	}

	/* ---------- Authorization flow ---------- */

	/**
	 * Callback address to register with the provider. A REST route is used because some
	 * providers (Microsoft) reject redirect URIs that contain a query string.
	 */
	public static function redirect_uri() {
		return rest_url( 'asbs/v1/oauth' );
	}

	/**
	 * Signed, expiring state value: protects the callback against forged requests.
	 */
	public static function make_state( $storage_id ) {
		$payload = rtrim( strtr( base64_encode( wp_json_encode( array( 's' => $storage_id, 'u' => get_current_user_id(), 'e' => time() + 30 * MINUTE_IN_SECONDS ) ) ), '+/', '-_' ), '=' );
		return $payload . '.' . hash_hmac( 'sha256', $payload, wp_salt( 'auth' ) );
	}

	/**
	 * @return array|false Decoded state ( s => storage id, u => user id ) or false.
	 */
	public static function verify_state( $state ) {
		$parts = explode( '.', (string) $state );
		if ( 2 !== count( $parts ) || ! hash_equals( hash_hmac( 'sha256', $parts[0], wp_salt( 'auth' ) ), $parts[1] ) ) {
			return false;
		}
		$data = json_decode( base64_decode( strtr( $parts[0], '-_', '+/' ) ), true );
		if ( ! is_array( $data ) || empty( $data['e'] ) || $data['e'] < time() ) {
			return false;
		}
		return $data;
	}

	public function authorize_url() {
		$params = array_merge(
			array(
				'client_id'     => $this->get_config( 'client_id' ),
				'redirect_uri'  => self::redirect_uri(),
				'response_type' => 'code',
				'state'         => self::make_state( $this->id() ),
			),
			$this->scopes() ? array( 'scope' => $this->scopes() ) : array(),
			$this->auth_params()
		);
		return $this->auth_endpoint() . '?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
	}

	protected function token_request( array $params ) {
		$response = self::http(
			$this->token_endpoint(),
			array(
				'method'  => 'POST',
				'headers' => array( 'Content-Type' => 'application/x-www-form-urlencoded' ),
				'body'    => array_merge(
					array(
						'client_id'     => $this->get_config( 'client_id' ),
						'client_secret' => $this->get_config( 'client_secret' ),
					),
					$this->token_params(),
					$params
				),
			)
		);
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) || empty( $data['access_token'] ) ) {
			$error = is_array( $data ) ? ( isset( $data['error_description'] ) ? $data['error_description'] : ( isset( $data['error'] ) ? ( is_string( $data['error'] ) ? $data['error'] : wp_json_encode( $data['error'] ) ) : '' ) ) : '';
			throw new Exception( esc_html( sprintf( /* translators: 1: Value shown to the user (name, URL, size, date or message), 2: Value shown to the user (name, URL, size, date or message). */ __( '%1$s sign-in failed: %2$s', 'mg-true-backup' ), $this->label(), $error ? $error : 'HTTP ' . wp_remote_retrieve_response_code( $response ) ) ) );
		}
		$tokens = array(
			'access_token' => $data['access_token'],
			'expires'      => time() + ( isset( $data['expires_in'] ) ? (int) $data['expires_in'] : 3600 ),
		);
		if ( ! empty( $data['refresh_token'] ) ) {
			$tokens['refresh_token'] = $data['refresh_token'];
		}
		$this->save_tokens( $tokens );
		return $data;
	}

	/**
	 * Finish the authorization: swap the one-time code for tokens and remember the account.
	 */
	public function exchange_code( $code ) {
		$this->token_request( array( 'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::redirect_uri() ) );
		if ( ! $this->is_connected() ) {
			throw new Exception( esc_html( sprintf( /* translators: %s: Value shown to the user (name, URL, size, date or message). */ __( '%s did not return a refresh token. Remove the app\'s access in your account settings and connect again.', 'mg-true-backup' ), $this->label() ) ) );
		}
		try {
			$this->save_tokens( array( 'account' => $this->fetch_account(), 'connected' => time() ) );
		} catch ( Exception $e ) {
			$this->save_tokens( array( 'account' => '', 'connected' => time() ) );
		}
	}

	protected function access_token( $force_refresh = false ) {
		$t = $this->tokens();
		if ( ! $force_refresh && ! empty( $t['access_token'] ) && ! empty( $t['expires'] ) && $t['expires'] > time() + 60 ) {
			return $t['access_token'];
		}
		if ( empty( $t['refresh_token'] ) ) {
			throw new Exception( esc_html( sprintf( /* translators: %s: Value shown to the user (name, URL, size, date or message). */ __( '%s is not connected. Open the Storage tab and click Connect.', 'mg-true-backup' ), $this->label() ) ) );
		}
		$data = $this->token_request( array( 'grant_type' => 'refresh_token', 'refresh_token' => $t['refresh_token'] ) );
		return $data['access_token'];
	}

	/**
	 * Authorized API call. Arrays in 'json' are sent as JSON. Retries once with a fresh
	 * token on 401. Returns [ code, body, response, decoded json ].
	 *
	 * @param array $args { headers, body, json, auth (bool, default true), ok (extra accepted codes) }
	 */
	protected function api( $method, $url, array $args = array() ) {
		$args = array_merge( array( 'headers' => array(), 'body' => null, 'auth' => true, 'ok' => array() ), $args );
		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			$headers = $args['headers'];
			if ( $args['auth'] ) {
				$headers['Authorization'] = 'Bearer ' . $this->access_token( $attempt > 0 );
			}
			$body = $args['body'];
			if ( array_key_exists( 'json', $args ) ) {
				$headers['Content-Type'] = 'application/json';
				$body                    = null === $args['json'] ? 'null' : wp_json_encode( $args['json'] );
			}
			$request = array( 'method' => $method, 'headers' => $headers, 'redirection' => 0 );
			if ( null !== $body ) {
				$request['body'] = $body;
			}
			$response = self::http( $url, $request );
			$code     = (int) wp_remote_retrieve_response_code( $response );
			if ( 401 === $code && $args['auth'] && 0 === $attempt ) {
				continue;
			}
			$raw  = wp_remote_retrieve_body( $response );
			$json = json_decode( $raw, true );
			if ( $code >= 400 && ! in_array( $code, (array) $args['ok'], true ) ) {
				throw new Exception( esc_html( sprintf( '%s error %d: %s', $this->label(), $code, $this->error_message( $json, $raw ) ) ) );
			}
			return array( $code, $raw, $response, $json );
		}
		throw new Exception( esc_html( sprintf( /* translators: %s: Value shown to the user (name, URL, size, date or message). */ __( '%s rejected the sign-in. Please connect again on the Storage tab.', 'mg-true-backup' ), $this->label() ) ) );
	}

	protected function error_message( $json, $raw ) {
		if ( is_array( $json ) ) {
			foreach ( array( 'error_summary', 'error_description', 'message' ) as $key ) {
				if ( ! empty( $json[ $key ] ) && is_string( $json[ $key ] ) ) {
					return $json[ $key ];
				}
			}
			if ( isset( $json['error']['message'] ) ) {
				return $json['error']['message'];
			}
		}
		return substr( wp_strip_all_tags( (string) $raw ), 0, 200 );
	}

	/* ---------- Callback route ---------- */

	public static function register_routes() {
		register_rest_route(
			'asbs/v1',
			'/oauth',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'handle_callback' ),
				'permission_callback' => '__return_true', // Authenticated by the signed state.
			)
		);
	}

	public static function handle_callback( WP_REST_Request $request ) {
		$back  = admin_url( 'admin.php?page=asbs&tab=storage' );
		$state = self::verify_state( $request->get_param( 'state' ) );
		$error = '';
		if ( ! $state ) {
			$error = __( 'The sign-in link expired or was not valid. Please try Connect again.', 'mg-true-backup' );
		} elseif ( ! user_can( (int) $state['u'], 'manage_options' ) ) {
			$error = __( 'Only administrators can connect storage.', 'mg-true-backup' );
		} elseif ( $request->get_param( 'error' ) ) {
			$error = sanitize_text_field( $request->get_param( 'error_description' ) ? $request->get_param( 'error_description' ) : $request->get_param( 'error' ) );
		} else {
			$storage = ASBS_Storage::get( $state['s'] );
			if ( ! $storage instanceof self ) {
				$error = __( 'Unknown storage.', 'mg-true-backup' );
			} else {
				try {
					$storage->exchange_code( (string) $request->get_param( 'code' ) );
					wp_safe_redirect( add_query_arg( 'connected', $storage->id(), $back ) );
					exit;
				} catch ( Exception $e ) {
					$error = ASBS_Helpers::error_text( $e );
				}
			}
		}
		wp_safe_redirect( add_query_arg( 'oauth_error', rawurlencode( $error ), $back ) );
		exit;
	}

	/* ---------- Shared chunk helpers ---------- */

	protected static function read_chunk( $local, $offset, $length ) {
		$fh = fopen( $local, 'rb' );
		fseek( $fh, (int) $offset );
		$data = fread( $fh, (int) $length );
		fclose( $fh );
		return (string) $data;
	}
}
