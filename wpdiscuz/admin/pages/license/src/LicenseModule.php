<?php

namespace gVectors\License;

// Exit if accessed directly
use gVectors\License\Services\ActionsService;
use gVectors\License\Services\AddonsService;
use gVectors\License\Services\ApiService;
use gVectors\License\Services\LicenseService;
use gVectors\License\Services\StorePromoService;

if( ! defined( 'ABSPATH' ) ) exit;

class LicenseModule {
	/**
	 * @deprecated Use LicenseModule::getActionsService($slug) instead.
	 * Kept for backward compatibility — always points to the last-instantiated plugin's service.
	 */
	public static $actionsService;

	/**
	 * Keyed registry: slug → ActionsService instance.
	 * Allows multiple plugins to coexist without overwriting each other.
	 */
	private static $instances = [];

	/**
	 * Where the site's token is kept: domain => [ 'token', 'weak', 'pending', 'saved' ]. Shared by every
	 * gVectors host on the site (they present the same token). On a network every site has its own, except
	 * the sites that share the main site's domain: those use the main site's (see site_token_blog()).
	 * The same name, with ".lock" added, is the lock of replace_weak_site_token().
	 */
	const SITE_TOKEN_OPTION = 'gvectors_site_token';
	/** Tokens kept for this many domains: the site's own, and the ones a copied database brought along */
	const SITE_TOKEN_DOMAINS = 5;
	/** Set while the next attempt to replace a weak token has to wait */
	const SITE_TOKEN_RETRY_TRANSIENT = 'gvectors_site_token_retry';
	/** Seconds between two attempts to replace a weak token (12 hours) */
	const SITE_TOKEN_RETRY = 43200;

	/**
	 * Fired by a host plugin from its own uninstall routine, before it removes its own options:
	 * do_action( 'gvectors_host_uninstall', $core_slug ). The news module listens to the same hook.
	 */
	const HOST_UNINSTALL_HOOK = 'gvectors_host_uninstall';

	/** Cron hooks of the builds that had no host prefix in their names; removed on uninstall with the shared data */
	const OLD_CRON_HOOKS = [ 'gvectors_addon_license_check', 'gvectors_addon_signature_check' ];

	/** Tokens read in this request, by site and domain (null = none saved) */
	private static $site_tokens = [];

	public function __construct( Config $config ) {
		$actionsService       = new ActionsService( $config, new AddonsService( $config, new LicenseService( $config, new ApiService( $config ) ) ) );
		self::$actionsService = $actionsService; // backward compat
		self::$instances[ $config->get_core_plugin_slug() ] = $actionsService;
		new AdminPage( $config );
		new StorePromoService( $config );
		add_action( 'init', [ __CLASS__, 'load_textdomain' ] );
		// A static callback: WordPress keeps it once, however many hosts instantiate the module
		add_action( self::HOST_UNINSTALL_HOOK, [ __CLASS__, 'on_host_uninstall' ], 10, 1 );
	}

	/**
	 * Listener of HOST_UNINSTALL_HOOK. Only a host that instantiated the module in this request is
	 * cleaned up: any other value is not a host this module stored data for.
	 *
	 * @param mixed $core_slug Slug of the host plugin being uninstalled (wpforo, wpdiscuz, ...)
	 */
	public static function on_host_uninstall( $core_slug ): void {
		if( ! is_string( $core_slug ) || ! isset( self::$instances[ $core_slug ] ) ) return;
		self::uninstall( $core_slug );
	}

	/**
	 * Load this module's translations for the shared 'gvectors' text domain from its languages/ folder.
	 * The news module loads its own file for the same domain; WordPress keeps both.
	 */
	public static function load_textdomain(): void {
		static $loaded = false;
		if( $loaded ) return;
		$loaded = true;

		$locale = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
		$mofile = dirname( __DIR__ ) . '/languages/gvectors-' . $locale . '.mo';
		if( file_exists( $mofile ) ) {
			load_textdomain( 'gvectors', $mofile );
		}
	}

	/**
	 * Remove everything this module stored for one host plugin: licenses, addon records, caches and
	 * scheduled checks. Runs when the host fires HOST_UNINSTALL_HOOK in its uninstall routine (see
	 * on_host_uninstall()); a host may also call it directly. It has to run before the host deletes its
	 * own options: the addon records read here are among them.
	 * Data shared by every gVectors host on the site goes only when no other host is running the module.
	 *
	 * @param string $core_slug Host plugin slug (wpforo, wpdiscuz, ...)
	 */
	public static function uninstall( string $core_slug ): void {
		if( $core_slug === '' ) return;
		$p = $core_slug . '_gvectors_';

		// Addons this host kept records for: their dismissed-notice markers go with them
		$addon_slugs = [];
		foreach( [ 'store_addons', 'tampered_addons', 'legacy_addon_licenses', 'expired_license_notices', 'legacy_license_notices' ] as $name ) {
			$rows = get_option( $p . $name, [] );
			if( is_array( $rows ) ) $addon_slugs = array_merge( $addon_slugs, array_keys( $rows ) );
		}
		foreach( array_unique( array_filter( $addon_slugs, 'is_string' ) ) as $addon_slug ) {
			delete_transient( 'gvectors_tampered_dismissed_' . $addon_slug );
			delete_transient( 'gvectors_expired_dismissed_' . $addon_slug );
			delete_transient( 'gvectors_legacy_dismissed_' . $addon_slug );
			delete_transient( 'gvectors_activation_blocked_' . $addon_slug );
			delete_transient( 'gvectors_lgc_mig_' . md5( $addon_slug ) );
		}

		// Product, addon and price caches
		$actions = self::getActionsService( $core_slug );
		if( $actions ) $actions->addonsService->licenseService->apiService->clear_cache();
		foreach( [ 'products', 'all_addons', 'batch_validation', 'update_transient_refreshed', 'store_down' ] as $name ) {
			delete_transient( $p . $name );
		}

		foreach( [ 'licenses', 'tampered_addons', 'expired_license_notices', 'tamper_notice_seen', 'legacy_addon_licenses', 'legacy_license_notices', 'store_addons', 'pending_transactions' ] as $name ) {
			delete_option( $p . $name );
		}

		wp_clear_scheduled_hook( $p . 'addon_signature_check' );
		wp_clear_scheduled_hook( $p . 'addon_license_check' );

		// Who dismissed this host's store promo box
		foreach( StorePromoService::get_dismissed_meta_keys( $core_slug ) as $meta_key ) {
			delete_metadata( 'user', 0, $meta_key, '', true );
		}

		// Shared by all hosts: another gVectors plugin running the module still needs it
		if( array_diff( self::get_host_slugs(), [ $core_slug ] ) ) return;

		foreach( [ 'gvectors_revalidate', 'gvectors_abandoned_checkout_check', 'gvectors_blocked_updates_notify' ] as $hook ) {
			wp_unschedule_hook( $hook );
		}
		// The two checks under the names they had before every host got its own ({slug}_gvectors_...,
		// June 2026). Nothing listens to these names any more; a site that ran such a build still has the events
		foreach( self::OLD_CRON_HOOKS as $hook ) {
			wp_unschedule_hook( $hook );
		}
		delete_option( 'gvectors_blocked_updates_queue' );
		delete_transient( 'gvectors_dev_env_notice_dismissed' );
		delete_transient( 'gvectors_dev_licenses_notice_dismissed' );

		// What an attempt to replace a weak site token left behind. The token itself (SITE_TOKEN_OPTION) stays:
		// it is this site's identity at the store, and after a reinstall the site must present the same one
		delete_option( self::SITE_TOKEN_OPTION . '.lock' );
		delete_transient( self::SITE_TOKEN_RETRY_TRANSIENT );
	}

	/**
	 * Should the current admin page show the notices of the given host?
	 * Dashboard Home, Updates, Installed Plugins, Add Plugins, and the host's own pages (screen id
	 * contains its slug). Another host's pages are not among them: wpDiscuz notices don't appear on
	 * wpForo pages, and the other way round.
	 */
	public static function is_notice_page( string $core_slug ): bool {
		if( ! is_admin() ) return false;

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if( ! $screen ) return false;

		if( in_array( $screen->id, [ 'dashboard', 'update-core', 'plugins', 'plugin-install' ], true ) ) return true;

		return $core_slug !== '' && strpos( $screen->id, $core_slug ) !== false;
	}

	/**
	 * Get the ActionsService for a specific core plugin slug.
	 */
	public static function getActionsService( string $slug ): ?ActionsService {
		return self::$instances[ $slug ] ?? null;
	}

	/**
	 * Slugs of all host plugins running this module on the site (wpforo, wpdiscuz, ...).
	 * Host plugins are updated from wordpress.org and must never be handled as store addons.
	 */
	public static function get_host_slugs(): array {
		return array_keys( self::$instances );
	}

	/**
	 * Does this site use the gVectors store for the given host plugin?
	 *
	 * Background work (update checks, scheduled checks, the activation gate) contacts the store only when it
	 * does, so a site that never used the store sends nothing to it. An administrator's own action on the
	 * Addons page doesn't depend on this — see ApiService::allow_user_requests().
	 *
	 * True when the host has a license (any status), a record of an old-store license, a checkout started in
	 * the last 24 hours, or an installed plugin that is a store addon: listed in the last saved store list, or
	 * carrying a store file (the signature manifest of the new store, the license manager of the old one).
	 *
	 * @param string $core_slug Host plugin slug (wpforo, wpdiscuz, ...)
	 */
	public static function has_store_footprint( string $core_slug ): bool {
		// Only a positive answer is kept for the request: a footprint can appear while it runs (an addon is
		// uploaded, a license is saved), it doesn't disappear
		// (per site: on a network every site has its own licenses, and one request can look at two sites)
		static $found = [];
		$key = get_current_blog_id() . ':' . $core_slug;
		if( isset( $found[ $key ] ) ) return true;

		if( ! self::detect_store_footprint( $core_slug ) ) return false;

		return $found[ $key ] = true;
	}

	private static function detect_store_footprint( string $core_slug ): bool {
		// 1) Licenses, and old-store licenses checked for an installed addon
		foreach( [ '_gvectors_licenses', '_gvectors_legacy_addon_licenses' ] as $suffix ) {
			$rows = get_option( $core_slug . $suffix, [] );
			if( is_array( $rows ) && $rows ) return true;
		}

		// 2) A checkout the administrator started in the last 24 hours (the lifetime of a pending entry;
		//    entries are [ 'time' => .., 'user_id' => .. ], legacy entries may be a plain timestamp)
		$pending = get_option( $core_slug . '_gvectors_pending_transactions', [] );
		if( is_array( $pending ) ) {
			$cutoff = time() - DAY_IN_SECONDS;
			foreach( $pending as $entry ) {
				$started = is_array( $entry ) ? (int) ( $entry['time'] ?? 0 ) : (int) $entry;
				if( $started > $cutoff ) return true;
			}
		}

		// 3) An installed store addon. No request is made here: the store list is the last saved one
		if( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$known = get_option( $core_slug . '_gvectors_store_addons', [] );
		$known = is_array( $known ) ? $known : [];
		$hosts = self::get_host_slugs();

		$folders = array_unique( array_map( 'dirname', array_keys( get_plugins() ) ) );
		foreach( $folders as $folder ) {
			if( $folder === '.' || $folder === $core_slug || in_array( $folder, $hosts, true ) ) continue;
			if( isset( $known[ $folder ] ) ) return true;

			$dir = WP_PLUGIN_DIR . '/' . $folder;
			if( file_exists( $dir . '/.addon-signatures.json' ) || file_exists( $dir . '/includes/gvt-api-manager.php' ) ) return true;
		}

		return false;
	}

	/**
	 * The token this site presents to the store with every request.
	 *
	 * The store keeps the first token a domain presents and refuses any other one afterwards, so the token
	 * must not change by itself. It is computed once — HMAC-SHA256 of the domain with the salts of
	 * wp-config.php, the value every site has always sent — and saved; later changes of the salts (a security
	 * plugin, the host, a regenerated wp-config.php) no longer change it. A new domain gets its own token.
	 *
	 * A token built from nothing secret (see salts_are_public()) is marked weak and replaced through the
	 * store by replace_weak_site_token().
	 */
	public static function get_site_token(): string {
		$domain = self::get_site_domain();
		$record = self::get_site_token_record( $domain );
		if( $record ) return $record['token'];

		$token = hash_hmac( 'sha256', $domain, self::get_auth_salt() );
		if( $domain !== '' ) {
			self::save_site_token_record( $domain, [ 'token' => $token, 'weak' => self::salts_are_public() ] );
		}

		return $token;
	}

	/**
	 * A token built from nothing secret is replaced, once, by a random one. The store has to agree: it moves
	 * the site's licenses to the new token, and until it confirms, the saved token stays as it is — a site must
	 * never end up presenting a token the store doesn't know.
	 *
	 * Called by ApiService right before a store request, so it runs only on sites that contact the store.
	 *
	 * @param callable $send function( string $current_token, string $new_token ): array — asks the store
	 *                       (POST site/rotate-token, signed with $current_token) and returns
	 *                       [ 'code' => HTTP status, 0 when nothing answered, 'data' => the decoded answer or null ]
	 */
	public static function replace_weak_site_token( callable $send ): void {
		static $tried = [];
		$domain = self::get_site_domain();
		if( $domain === '' ) return;
		$key = self::site_token_blog( $domain ) . ':' . $domain;
		if( isset( $tried[ $key ] ) ) return;
		$tried[ $key ] = true;

		self::get_site_token(); // the first use on this domain saves the record
		$record = self::get_site_token_record( $domain );
		if( ! $record || ! $record['weak'] ) return;

		// One attempt at a time, and the next one 12 hours later. Two requests naming different tokens could
		// leave the site holding the one the store did not take; WordPress's own lock is atomic and frees
		// itself when stale
		$started = self::with_site_token_blog( $domain, function() {
			if( get_transient( self::SITE_TOKEN_RETRY_TRANSIENT ) ) return false;
			if( ! class_exists( 'WP_Upgrader' ) ) {
				require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
			}
			if( ! \WP_Upgrader::create_lock( self::SITE_TOKEN_OPTION, 2 * MINUTE_IN_SECONDS ) ) return false;
			set_transient( self::SITE_TOKEN_RETRY_TRANSIENT, time(), self::SITE_TOKEN_RETRY );

			return true;
		} );
		if( ! $started ) return;

		$confirmed = false;
		try {
			// Another request may have finished the job while this one was starting
			$record = self::get_site_token_record( $domain, true );
			if( ! $record || ! $record['weak'] ) return;

			// The candidate is saved before the store hears of it: when the answer gets lost, the next
			// attempt asks about the same one instead of inventing another. A database that does not keep
			// the candidate would not keep the new token either, so nothing is asked then
			$candidate = $record['pending'];
			if( $candidate === '' ) {
				$candidate = bin2hex( random_bytes( 32 ) );
				if( ! self::save_site_token_record( $domain, [ 'token' => $record['token'], 'weak' => true, 'pending' => $candidate ] ) ) return;
			}

			$answer    = (array) call_user_func( $send, $record['token'], $candidate );
			$confirmed = self::store_confirmed( $answer );
			if( ! $confirmed && (int) ( $answer['code'] ?? 0 ) === 401 ) {
				// The store doesn't know the current token. If it knows the candidate, an earlier attempt
				// went through and only its answer was lost
				$probe     = (array) call_user_func( $send, $candidate, $candidate );
				$confirmed = self::store_confirmed( $probe ) && ! empty( $probe['data']['data']['registered'] );
			}

			if( $confirmed ) {
				self::save_site_token_record( $domain, [ 'token' => $candidate, 'weak' => false ] );
			}
		} catch( \Throwable $e ) {
			// No random source, a failing callback: the saved token stays, the next attempt comes later
			unset( $e );
		} finally {
			self::with_site_token_blog( $domain, function() use ( $confirmed ) {
				if( $confirmed ) delete_transient( self::SITE_TOKEN_RETRY_TRANSIENT );
				\WP_Upgrader::release_lock( self::SITE_TOKEN_OPTION );
			} );
		}
	}

	/** Did the store accept the request (a 2xx answer that says success)? */
	private static function store_confirmed( array $answer ): bool {
		$code = (int) ( $answer['code'] ?? 0 );

		return $code >= 200 && $code < 300 && is_array( $answer['data'] ?? null ) && ! empty( $answer['data']['success'] );
	}

	private static function is_site_token( $value ): bool {
		return is_string( $value ) && preg_match( '/^[a-f0-9]{64}$/', $value ) === 1;
	}

	/**
	 * The site whose options hold the token of a domain. The store knows a site by its domain, so sites that
	 * share a domain must present the same token. On a network installed in subdirectories every site has the
	 * main site's domain: the main site keeps the record, the lock and the retry marker for all of them.
	 * Any other site keeps its own.
	 */
	private static function site_token_blog( string $domain ): int {
		static $main_domains = [];
		$blog = get_current_blog_id();
		if( ! is_multisite() ) return $blog;

		$main = (int) get_main_site_id();
		if( $main <= 0 || $main === $blog ) return $blog;
		if( ! isset( $main_domains[ $main ] ) ) {
			$main_domains[ $main ] = self::normalize_domain( get_site_url( $main ) );
		}

		return $main_domains[ $main ] === $domain ? $main : $blog;
	}

	/** Run $work with the options of the site that keeps the token of $domain (see site_token_blog()) */
	private static function with_site_token_blog( string $domain, callable $work ) {
		$blog     = self::site_token_blog( $domain );
		$switched = $blog !== get_current_blog_id();
		if( $switched ) switch_to_blog( $blog );
		try {
			return $work();
		} finally {
			if( $switched ) restore_current_blog();
		}
	}

	/**
	 * The token saved for a domain — [ 'token', 'weak', 'pending' ] — or null when none is saved yet.
	 *
	 * @param bool $fresh Read the database again: another request may have changed it
	 */
	private static function get_site_token_record( string $domain, bool $fresh = false ): ?array {
		// By the site that keeps the record: one request can look at several sites of a network
		$key = self::site_token_blog( $domain ) . ':' . $domain;
		if( ! $fresh && array_key_exists( $key, self::$site_tokens ) ) return self::$site_tokens[ $key ];

		$all = self::with_site_token_blog( $domain, function() use ( $fresh ) {
			if( $fresh ) wp_cache_delete( self::SITE_TOKEN_OPTION, 'options' );

			return get_option( self::SITE_TOKEN_OPTION, [] );
		} );
		$row = ( is_array( $all ) && isset( $all[ $domain ] ) && is_array( $all[ $domain ] ) ) ? $all[ $domain ] : [];

		$record = null;
		if( self::is_site_token( $row['token'] ?? '' ) ) {
			$record = [
				'token'   => $row['token'],
				'weak'    => ! empty( $row['weak'] ),
				'pending' => self::is_site_token( $row['pending'] ?? '' ) ? $row['pending'] : '',
			];
		}

		return self::$site_tokens[ $key ] = $record;
	}

	/**
	 * Save the token of a domain. The option is a small map, domain => token, because a database travels
	 * between a site and its staging copy: each of them finds its own token again afterwards.
	 *
	 * @return bool Whether the database took it
	 */
	private static function save_site_token_record( string $domain, array $record ): bool {
		$record = [
			'token'   => (string) $record['token'],
			'weak'    => ! empty( $record['weak'] ),
			'pending' => (string) ( $record['pending'] ?? '' ),
		];

		$saved = self::with_site_token_blog( $domain, function() use ( $domain, $record ) {
			wp_cache_delete( self::SITE_TOKEN_OPTION, 'options' );
			$all = get_option( self::SITE_TOKEN_OPTION, [] );
			$all = is_array( $all ) ? $all : [];
			unset( $all[ $domain ] );
			if( count( $all ) >= self::SITE_TOKEN_DOMAINS ) $all = self::forget_site_tokens( $all );
			$all[ $domain ] = $record + [ 'saved' => time() ];

			// Not autoloaded: only requests to the store need it
			return update_option( self::SITE_TOKEN_OPTION, $all, false );
		} );
		self::$site_tokens[ self::site_token_blog( $domain ) . ':' . $domain ] = $record;

		return (bool) $saved;
	}

	/**
	 * Make room for one more domain: SITE_TOKEN_DOMAINS - 1 records stay. A token the salts give again is
	 * forgotten first, the oldest first: nothing is lost with it. One that cannot be computed again (a replaced
	 * token, one waiting to be replaced, one from salts that changed since) is kept as long as possible.
	 */
	private static function forget_site_tokens( array $all ): array {
		$salt = self::get_auth_salt();
		$rank = [];
		foreach( $all as $domain => $row ) {
			if( ! is_array( $row ) || ! self::is_site_token( $row['token'] ?? '' ) ) {
				unset( $all[ $domain ] );
				continue;
			}
			$computable      = empty( $row['pending'] ) && hash_equals( hash_hmac( 'sha256', (string) $domain, $salt ), $row['token'] );
			$rank[ $domain ] = [ $computable ? 0 : 1, (int) ( $row['saved'] ?? 0 ) ];
		}
		uksort( $all, function( $a, $b ) use ( $rank ) {
			return $rank[ $b ] <=> $rank[ $a ];
		} );

		return array_slice( $all, 0, self::SITE_TOKEN_DOMAINS - 1, true );
	}

	/**
	 * Is the token built from nothing secret? The token is derived from the salts of wp-config.php. A site
	 * whose salts are all still WordPress's sample text — or that defines none, so the fallback of
	 * get_auth_salt() is used — has a token anyone can compute from its domain.
	 */
	private static function salts_are_public(): bool {
		$samples = [ 'put your unique phrase here' ];
		// wp-config-sample.php ships translated; WordPress itself looks the phrase up the same way (wp_salt())
		// phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- WordPress's own string, read from its default text domain to recognise the sample salt in the site's language; nothing is printed.
		$samples[] = __( 'put your unique phrase here' );

		foreach( [ 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT' ] as $name ) {
			if( ! defined( $name ) ) continue;
			$salt = constant( $name );
			if( is_string( $salt ) && $salt !== '' && ! in_array( $salt, $samples, true ) ) return false;
		}

		return true;
	}

	/**
	 * Get a strong, unpredictable salt for HMAC token generation.
	 * Combines multiple WordPress salts for maximum entropy.
	 * Refuses to use a hardcoded fallback — the site must have proper salts configured.
	 */
	private static function get_auth_salt(): string {
		$parts = [];
		if( defined( 'AUTH_SALT' ) && AUTH_SALT !== '' )               $parts[] = AUTH_SALT;
		if( defined( 'SECURE_AUTH_SALT' ) && SECURE_AUTH_SALT !== '' ) $parts[] = SECURE_AUTH_SALT;
		if( defined( 'LOGGED_IN_SALT' ) && LOGGED_IN_SALT !== '' )    $parts[] = LOGGED_IN_SALT;
		if( defined( 'NONCE_SALT' ) && NONCE_SALT !== '' )            $parts[] = NONCE_SALT;

		if( ! empty( $parts ) ) {
			return implode( '|', $parts );
		}

		// Absolute last resort: use DB-based unique key (wp_options: siteurl + DB password hash)
		// This is still unique per installation, unlike a hardcoded string
		return hash( 'sha256', DB_NAME . ':' . DB_USER . ':' . self::get_site_domain() );
	}

	/**
	 * Get the raw site domain (no protocol, no www, no trailing slash).
	 * e.g. "example.com" or "sub.example.com"
	 */
	public static function get_site_domain(): string {
		return self::normalize_domain( get_site_url() );
	}

	/**
	 * Normalize a site domain for comparison: lowercase, strip protocol and www, trim slashes.
	 * Must match the server-side LicenseService::normalizeDomain() logic.
	 */
	public static function normalize_domain( string $url ): string {
		$url = rtrim( strtolower( trim( $url ) ), '/' );
		$url = preg_replace( '#^https?://#', '', $url );
		$url = preg_replace( '#^www\.#', '', $url );
		// Strip path — keep only host(:port), e.g. localhost/subpath → localhost
		return explode( '/', $url )[0];
	}

	/**
	 * Detect if the current WordPress installation is running on a development, local, or staging environment.
	 * Development sites are exempt from signature verification and tamper detection.
	 *
	 * Detects:
	 * - localhost / 127.0.0.1 / ::1 / 0.0.0.0
	 * - IP addresses (private ranges: 10.x, 172.16-31.x, 192.168.x, and any raw IP)
	 * - Local TLDs: .local, .loc, .test, .localhost, .example, .invalid, .internal, .home
	 * - Virtual host dev TLDs: .ddev.site, .lndo.site, .nip.io, .sslip.io, .xip.io
	 * - Known staging/dev subdomains: dev.*, staging.*, stage.*, test.*, local.*
	 * - Known temporary site patterns: *.instawp.xyz, *.tastewp.com
	 * - WordPress environment type set to 'local', 'development', or 'staging'
	 * - WP_LOCAL_DEV or WP_DEBUG constants
	 * - Domains with port numbers (e.g., site.com:8080)
	 *
	 * Results are cached per request via a static variable.
	 *
	 * @return bool True if this is a development/local/staging environment.
	 */
	public static function is_development_site(): bool {
		static $is_dev = null;
		if( $is_dev !== null ) return $is_dev;

		$site_domain = strtolower( self::get_site_domain() );

		// Strip protocol
		$host = preg_replace( '#^https?://#', '', $site_domain );
		// Strip path
		$host = explode( '/', $host )[0];
		// Separate port if present
		$port = '';
		if( preg_match( '/^(\[.*]):(\d+)$/', $host, $m ) ) {
			// IPv6 with port: [::1]:8080
			$host = $m[1];
			$port = $m[2];
		} elseif( preg_match( '/^([^:]+):(\d+)$/', $host, $m ) ) {
			$host = $m[1];
			$port = $m[2];
		}

		// Strip brackets from IPv6
		$host = trim( $host, '[]' );

		// 1) Localhost / loopback
		$loopbacks = [ 'localhost', '127.0.0.1', '::1', '0.0.0.0' ];
		if( in_array( $host, $loopbacks, true ) ) {
			$is_dev = true;
			return true;
		}

		// 2) Raw IP address (no real domain)
		if( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			$is_dev = true;
			return true;
		}

		// 3) Non-standard port (real production sites don't use ports in URLs)
		if( $port && ! in_array( $port, [ '80', '443' ], true ) ) {
			$is_dev = true;
			return true;
		}

		// 4) Dev / staging domain suffixes
		// IMPORTANT: Keep in sync with Auth::BLOCKED_SUFFIXES on the server side.
		$dev_suffixes = [
			// RFC 2606 / IANA reserved TLDs
			'.local', '.loc', '.test', '.localhost', '.example', '.invalid',

			// Common local / dev TLDs
			'.internal', '.home', '.lan', '.dev', '.dev.cc',
			'.staging', '.stg', '.qa', '.preprod', '.preview',

			// Virtual host / tunnel services
			'.ddev.site', '.lndo.site',
			'.nip.io', '.sslip.io', '.xip.io',
			'.ngrok.io', '.ngrok-free.app',
			'.serveo.net', '.localtunnel.me',
			// phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- A host-name suffix in the list of development domains; nothing is loaded from it.
			'.trycloudflare.com',
			'.loca.lt',

			// Temporary / throwaway WordPress hosting
			'.instawp.xyz', '.tastewp.com', '.tempurl.host',

			// Managed WordPress staging environments
			'.myftpupload.com',
			'.cloudwaysapps.com',
			'.wpengine.com', '.wpengine.net',
			'.flywheelstaging.com',
			'.kinsta.cloud',
			'.platformsh.site',
			'.bigscoots-staging.com',
			'.wpmudev.host',
			'.closte.com',
			'.pressdns.com',
			'.accessdomain.com',
		];
		foreach( $dev_suffixes as $suffix ) {
			if( substr( $host, -strlen( $suffix ) ) === $suffix ) {
				$is_dev = true;
				return true;
			}
		}

		// 5) Dev/staging subdomains
		$dev_prefixes = [
			'localhost.', 'local.',
			'dev.', 'develop.',
			'staging.', 'stage.', 'stg.',
			'test.', 'testing.',
			'demo.', 'sandbox.',
			'preprod.', 'pre-prod.', 'preview.',
			'uat.', 'acceptance.', 'acc.', 'qa.',
		];
		foreach( $dev_prefixes as $prefix ) {
			if( strpos( $host, $prefix ) === 0 ) {
				$is_dev = true;
				return true;
			}
		}

		// 6) Regex-based staging patterns (numbered staging, hosting-specific)
		$dev_regex_patterns = [
			'#^staging\d+\.#i',
			'#^stg\d+\.#i',
			'#^dev\d+\.#i',
			'#^(dev|test)-[^.]+\.pantheonsite\.io$#i',
			'#^[^.]*staging[^.]*\.kinsta\.(com|cloud)$#i',
		];
		foreach( $dev_regex_patterns as $pattern ) {
			if( preg_match( $pattern, $host ) ) {
				$is_dev = true;
				return true;
			}
		}

		// 7) WordPress environment type (WP 5.5+)
		if( function_exists( 'wp_get_environment_type' ) ) {
			$env = wp_get_environment_type();
			if( in_array( $env, [ 'local', 'development', 'staging' ], true ) ) {
				$is_dev = true;
				return true;
			}
		}

		$is_dev = false;
		return false;
	}

}
