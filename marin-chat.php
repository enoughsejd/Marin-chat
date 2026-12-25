<?php
/**
 * Plugin Name: Marin Chat
 * Description: Privat WordPress-chatt med klientbaserad E2EE, enhetsregister och krypterade bilagor. Lägg [marin_chat] på en sida.
 * Version: 0.10.0
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/lib/vendor/autoload.php';
if ( ! class_exists( 'PremiumPFChat\\Crypto\\KeyDirectory' ) ) { require_once __DIR__ . '/inc/class-key-directory.php'; }
$mc_keys = new PremiumPFChat\Crypto\KeyDirectory();
$mc_keys->boot();

// Nycklar och meddelanden kräver en accepterad kontakt.
add_filter( 'ppf_e2ee_can_access_peer_keys', function ( $ok, $a, $b ) { return mc_accepted( $a, $b ); }, 10, 3 );
function mc_contacts() { global $wpdb; return $wpdb->prefix . 'mc_contacts'; }
function mc_link( $a, $b ) {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . mc_contacts() . ' WHERE low=%d AND high=%d', min( $a, $b ), max( $a, $b ) ) );
}
function mc_accepted( $a, $b ) { $l = mc_link( $a, $b ); return $l && 'ok' === $l->status; }
function mc_table() { global $wpdb; return $wpdb->prefix . 'mc_messages'; }

add_action( 'init', function () {
	if ( '4' === get_option( 'mc_db' ) ) { return; }
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	dbDelta( 'CREATE TABLE ' . mc_table() . " (
		id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
		sender BIGINT UNSIGNED NOT NULL,
		recipient BIGINT UNSIGNED NOT NULL,
		body TEXT NOT NULL,
		created DATETIME NOT NULL,
		PRIMARY KEY  (id),
		KEY pair (sender, recipient, id)
	) " . $wpdb->get_charset_collate() . ';' );
	dbDelta( 'CREATE TABLE ' . mc_contacts() . " (
		low BIGINT UNSIGNED NOT NULL,
		high BIGINT UNSIGNED NOT NULL,
		status VARCHAR(10) NOT NULL,
		actor BIGINT UNSIGNED NOT NULL,
		PRIMARY KEY  (low,high)
	) " . $wpdb->get_charset_collate() . ';' );
	update_option( 'mc_db', '4' );
} );

add_action( 'rest_api_init', function () use ( $mc_keys ) {
	$auth = array( $mc_keys, 'authenticate' );
	$route = function ( $path, $method, $cb ) use ( $auth ) {
		register_rest_route( 'marin-chat/v1', $path, array( 'methods' => $method, 'permission_callback' => $auth, 'callback' => $cb ) );
	};
	$route( '/users', 'GET', function ( $r ) {
		$q = sanitize_text_field( (string) $r['q'] ); $me = (int) $r['_ppf_uid'];
		if ( mb_strlen( $q ) < 3 ) { return array(); }
		$out = array();
		foreach ( get_users( array( 'search' => '*' . $q . '*', 'search_columns' => array( 'display_name' ), 'exclude' => array( $me ), 'number' => 10 ) ) as $u ) {
			if ( ! mc_link( $me, $u->ID ) ) { $out[] = array( 'id' => $u->ID, 'name' => $u->display_name ); }
		}
		return $out;
	} );
	$route( '/lounge', 'GET', function ( $r ) {
		global $wpdb;
		$me = (int) $r['_ppf_uid'];
		$hide = (bool) get_user_meta( $me, 'mc_hide', true );
		update_user_meta( $me, 'mc_seen', $hide ? 0 : time() );
		$out = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . mc_contacts() . ' WHERE low=%d OR high=%d', $me, $me ) ) as $l ) {
			$p = (int) ( (int) $l->low === $me ? $l->high : $l->low );
			$u = get_user_by( 'id', $p );
			$mine = (int) $l->actor === $me;
			if ( ! $u || ( 'blocked' === $l->status && ! $mine ) ) { continue; }
			$c = array( 'id' => $p, 'name' => $u->display_name, 'status' => $l->status, 'mine' => $mine, 'online' => false, 'unread' => 0, 'last' => null );
			if ( 'ok' === $l->status ) {
				$c['online'] = time() - (int) get_user_meta( $p, 'mc_seen', true ) < 30;
				$c['unread'] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . mc_table() . ' WHERE sender=%d AND recipient=%d AND id>%d', $p, $me, (int) get_user_meta( $me, 'mc_read_' . $p, true ) ) );
				$m = $wpdb->get_row( $wpdb->prepare( 'SELECT id, sender, body FROM ' . mc_table() . ' WHERE (sender=%d AND recipient=%d) OR (sender=%d AND recipient=%d) ORDER BY id DESC LIMIT 1', $me, $p, $p, $me ) );
				if ( $m ) { $c['last'] = array( 'id' => (int) $m->id, 'body' => $m->body, 'mine' => (int) $m->sender === $me ); }
			}
			$out[] = $c;
		}
		usort( $out, function ( $a, $b ) { return ( $b['last']['id'] ?? 0 ) - ( $a['last']['id'] ?? 0 ); } );
		return array( 'contacts' => $out, 'hidden' => $hide );
	} );
	$route( '/settings', 'POST', function ( $r ) {
		update_user_meta( (int) $r['_ppf_uid'], 'mc_hide', $r['hidden'] ? 1 : 0 );
		update_user_meta( (int) $r['_ppf_uid'], 'mc_seen', 0 );
		return array( 'ok' => true );
	} );
	$route( '/contacts/(?P<peer>\d+)', 'POST', function ( $r ) {
		global $wpdb;
		$me = (int) $r['_ppf_uid']; $p = (int) $r['peer']; $do = (string) $r['action'];
		if ( $me === $p || ! get_user_by( 'id', $p ) ) { return new WP_Error( 'mc_bad', 'Fel användare', array( 'status' => 400 ) ); }
		$l = mc_link( $me, $p ); $key = array( 'low' => min( $me, $p ), 'high' => max( $me, $p ) );
		$mine = $l && (int) $l->actor === $me;
		if ( 'request' === $do && ! $l ) { $wpdb->insert( mc_contacts(), $key + array( 'status' => 'pending', 'actor' => $me ) ); }
		elseif ( 'accept' === $do && $l && 'pending' === $l->status && ! $mine ) { $wpdb->update( mc_contacts(), array( 'status' => 'ok' ), $key ); }
		elseif ( 'decline' === $do && $l && 'pending' === $l->status ) { $wpdb->delete( mc_contacts(), $key ); }
		elseif ( 'block' === $do && ( ! $l || 'blocked' !== $l->status ) ) { $wpdb->replace( mc_contacts(), $key + array( 'status' => 'blocked', 'actor' => $me ) ); }
		elseif ( 'unblock' === $do && $l && 'blocked' === $l->status && $mine ) { $wpdb->delete( mc_contacts(), $key ); }
		else { return new WP_Error( 'mc_state', 'Inte tillåtet', array( 'status' => 409 ) ); }
		return array( 'ok' => true );
	} );
	register_rest_route( 'marin-chat/v1', '/messages/(?P<peer>\d+)', array(
		array( 'methods' => 'GET', 'permission_callback' => $auth, 'callback' => function ( $r ) {
			global $wpdb;
			$me = (int) $r['_ppf_uid']; $p = (int) $r['peer'];
			if ( ! mc_accepted( $me, $p ) ) { return new WP_Error( 'mc_no', 'Inte kontakt', array( 'status' => 403 ) ); }
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, sender, body, created FROM ' . mc_table() . ' WHERE ((sender=%d AND recipient=%d) OR (sender=%d AND recipient=%d)) AND id>%d ORDER BY id LIMIT 200', $me, $p, $p, $me, (int) $r['after'] ) );
			foreach ( $rows as $m ) { $m->mine = (int) $m->sender === $me; }
			if ( $rows ) { update_user_meta( $me, 'mc_read_' . $p, max( (int) get_user_meta( $me, 'mc_read_' . $p, true ), (int) end( $rows )->id ) ); }
			return $rows;
		} ),
		array( 'methods' => 'POST', 'permission_callback' => $auth, 'callback' => function ( $r ) {
			global $wpdb;
			$me = (int) $r['_ppf_uid']; $p = (int) $r['peer']; $body = (string) $r['body'];
			$rate_key = 'mc_send_' . $me;
			$sent = (int) get_transient( $rate_key );
			if ( $sent >= 120 ) { return new WP_Error( 'mc_rate_limited', 'För många meddelanden. Försök igen senare.', array( 'status' => 429 ) ); }
			$valid_v1 = (bool) preg_match( '/^pfe2ee1:[01]\.[A-Za-z0-9+\/=]+\.[A-Za-z0-9+\/=]{16}\.[A-Za-z0-9+\/=]+$/D', $body );
			$valid_v2 = (bool) preg_match( '/^pfe2ee2:[A-Za-z0-9_-]{8,64}:[A-Za-z0-9+\/=]{16}:[A-Za-z0-9+\/=]+(:[A-Za-z0-9_-]{8,64}\.[012]\.[A-Za-z0-9+\/=]+)+$/D', $body );
			if ( ! mc_accepted( $me, $p ) || strlen( $body ) > 20000 || ( ! $valid_v1 && ! $valid_v2 ) ) {
				return new WP_Error( 'mc_bad', 'Ogiltigt meddelande', array( 'status' => 400 ) );
			}
			$inserted = $wpdb->insert( mc_table(), array( 'sender' => $me, 'recipient' => $p, 'body' => $body, 'created' => current_time( 'mysql', true ) ), array( '%d', '%d', '%s', '%s' ) );
			if ( false === $inserted ) { return new WP_Error( 'mc_store_failed', 'Meddelandet kunde inte sparas.', array( 'status' => 500 ) ); }
			set_transient( $rate_key, $sent + 1, MINUTE_IN_SECONDS );
			return array( 'id' => $wpdb->insert_id );
		} ),
	) );
} );


function mc_app() {
	if ( ! is_user_logged_in() ) { return '<p><a href="' . esc_url( wp_login_url( get_permalink() ) ) . '">Logga in för att chatta</a></p>'; }
	if ( ! defined( 'DONOTCACHEPAGE' ) ) { define( 'DONOTCACHEPAGE', true ); }
	$uid = get_current_user_id();
	$cfg = array(
		'userId' => $uid,
		'authToken' => Firebase\JWT\JWT::encode( array( 'iss' => get_bloginfo( 'url' ), 'exp' => time() + 900, 'aud' => 'marin-chat', 'jti' => wp_generate_password( 24, false, false ), 'data' => array( 'user' => array( 'id' => $uid ) ) ), AUTH_KEY, 'HS256' ),
		'restBase' => rest_url( 'premium-pf-chat/v1' ),
		'api' => rest_url( 'marin-chat/v1' ),
		'wasmBase' => plugins_url( 'assets/e2ee', __FILE__ ),
	);
	return '<link rel="stylesheet" href="' . esc_url( plugins_url( 'assets/chat.css', __FILE__ ) ) . '?v=10">'
		. '<div id="mc" data-cfg="' . esc_attr( wp_json_encode( $cfg ) ) . '" data-home="' . esc_url( home_url( '/' ) ) . '" data-name="' . esc_attr( wp_get_current_user()->display_name ) . '">
		<section id="lounge"><div class="top"><div class="row"><button id="nav-back" aria-label="Tillbaka">‹</button><h1>Marin Chat</h1><button id="find" aria-label="Sök eller lägg till">+</button></div><div id="enc">Startar kryptering…</div><div id="online"></div></div>
		<div class="scroll"><p id="note">Startar…</p><input id="q" placeholder="Sök namn (minst 3 tecken)" hidden><div id="items"></div></div>
		<nav><button data-tab="chats">Chattar</button><button data-tab="req">Förfrågningar</button><button data-tab="me">Inställningar</button></nav></section>
		<section id="chat" hidden><header><button id="back" aria-label="Tillbaka">‹</button><div><b id="who"></b><small id="st"></small></div><button id="ver">🔒 Verifiera</button><button id="block">Blockera</button></header><div id="secure">🔒 Meddelanden krypteras på din enhet</div><main id="log"></main>
		<form id="f"><button type="button" id="attach" aria-label="Bifoga krypterad fil">+</button><input type="file" id="file" hidden><input id="txt" placeholder="Meddelande" autocomplete="off" maxlength="2000"><button aria-label="Skicka">➤</button></form></section></div>'
		. '<script type="module" src="' . esc_url( plugins_url( 'assets/chat.js', __FILE__ ) ) . '?v=10"></script>';
}

// Sidor med shortcoden länkar till en fristående chattsida utan tema- och pluginskript.
add_shortcode( 'marin_chat', function () {
	return '<p><a href="' . esc_url( home_url( '/?marin_chat=1' ) ) . '">Öppna chatten</a></p>';
} );
add_action( 'template_redirect', function () {
	if ( ! isset( $_GET['marin_chat'] ) ) { return; }
	if ( 'manifest' === $_GET['marin_chat'] ) {
		header( 'Content-Type: application/manifest+json' );
		echo wp_json_encode( array( 'name' => 'Marin Chat', 'short_name' => 'Marin', 'start_url' => home_url( '/?marin_chat=1' ), 'display' => 'standalone', 'background_color' => '#000000', 'theme_color' => '#0a1a38',
			'icons' => array( array( 'src' => plugins_url( 'assets/icon.svg', __FILE__ ), 'sizes' => 'any', 'type' => 'image/svg+xml' ) ) ) );
		exit;
	}
	if ( ! is_user_logged_in() ) { auth_redirect(); }
	nocache_headers();
	header( "Content-Security-Policy: default-src 'none'; script-src 'self' 'wasm-unsafe-eval'; style-src 'self'; connect-src 'self'; img-src 'self' blob:; font-src 'self'; manifest-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'; object-src 'none'" );
	header( 'X-Content-Type-Options: nosniff' );
	header( 'X-Frame-Options: DENY' );
	header( 'Permissions-Policy: camera=(), microphone=(), geolocation=()' );
	if ( is_ssl() ) { header( 'Strict-Transport-Security: max-age=31536000; includeSubDomains' ); }
	header( 'Referrer-Policy: no-referrer' );
	echo '<!doctype html><html lang="sv"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><meta name="theme-color" content="#0a1a38"><title>Marin Chat</title><link rel="manifest" href="' . esc_url( home_url( '/?marin_chat=manifest' ) ) . '"></head><body>' . mc_app() . '</body></html>';
	exit;
} );
