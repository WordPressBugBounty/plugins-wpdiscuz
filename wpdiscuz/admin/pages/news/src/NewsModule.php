<?php

namespace gVectors\News;

use gVectors\News\Services\ApiService;
use gVectors\News\Services\ConsentService;
use gVectors\News\Services\CronService;
use gVectors\News\Services\EmailService;
use gVectors\News\Services\NoticesService;
use gVectors\News\Services\PrefsService;

// Exit if accessed directly
if( ! defined( 'ABSPATH' ) ) exit;

/**
 * gVectors News Module — entry point.
 *
 * Reusable library shared by gVectors plugins (wpForo, wpDiscuz, ...):
 *  - fetches global news from the gVectors proxy server (daily cron)
 *  - renders dismissible admin notices for news items
 *  - sends the news digest email and the license reminder emails
 *  - the news part (notices, digest, recommendations) is gated behind an explicit
 *    admin opt-in: no news request before consent (WordPress.org Guideline 7)
 *  - the license reminders are about licenses activated on the site, so they need
 *    no opt-in: a site that holds an addon license asks the store about them once
 *    a day (see ApiService::is_allowed()); a site without one sends nothing
 *
 * The proxy is the single source of truth: news content, at-risk license
 * selection, phase math and email bodies are all computed server-side.
 * This module is a thin renderer/sender.
 */
class NewsModule {

    /**
     * Shared service core — created ONCE by whichever gVectors plugin loads
     * first. All hooks (cron, admin notices, AJAX, emails) live here, so no
     * matter how many gVectors plugins instantiate the module, everything
     * runs exactly once.
     */
    private static $core = null;

    /**
     * Registered plugin contexts: slug → Config.
     * Each additional plugin only contributes its own settings menu item and
     * its own license storage to the shared versions map.
     */
    private static $contexts = [];

    /**
     * Fired by a host plugin from its own uninstall routine, before it removes its own options:
     * do_action( 'gvectors_host_uninstall', $core_slug ). The license module listens to the same hook.
     */
    const HOST_UNINSTALL_HOOK = 'gvectors_host_uninstall';

    public function __construct( Config $config ) {
        $slug = $config->get_core_plugin_slug();
        if( isset( self::$contexts[ $slug ] ) ) return; // same plugin twice — no-op
        self::$contexts[ $slug ] = $config;

        if( self::$core === null ) {
            // Translations for the shared 'gvectors' textdomain (also used by the
            // license module) — loaded once, from the first module copy that runs.
            add_action( 'init', [ __CLASS__, 'load_textdomain' ] );

            // First gVectors plugin in: build the shared service tree.
            $prefs      = new PrefsService( $config );
            $api        = new ApiService( $config, $prefs );
            $consent    = new ConsentService( $config );
            $email      = new EmailService( $config, $prefs );
            $cron       = new CronService( $config, $api, $email );
            $notices    = new NoticesService( $config, $consent, $cron, $prefs );
            $admin_page = new AdminPage( $config, $consent, $prefs );

            // Purchase confirmation: license module fires this after the dashboard
            // polling activates purchased license(s) — email the keys to the BUYER
            // (4th arg; the polling may run in another admin's session).
            add_action( 'gvectors_transaction_licenses_activated', [ $email, 'handle_purchase_activated' ], 10, 4 );

            // Abandoned checkout recovery: license module confirms via the proxy
            // that a checkout is still unpaid at a phase — email the purchaser.
            add_action( 'gvectors_abandoned_checkout_email', [ $email, 'handle_abandoned_checkout' ], 10, 4 );

            // Blocked updates: license module's update check found new versions of licensed
            // addons that this site can't install (file modifications blocked) — tell the admins.
            add_action( 'gvectors_blocked_updates', [ $email, 'handle_blocked_updates' ], 10, 1 );

            // A host plugin is being uninstalled: it fires this hook with its slug and the module
            // removes its own data, so the host doesn't have to know what the module stored.
            add_action( self::HOST_UNINSTALL_HOOK, [ __CLASS__, 'on_host_uninstall' ], 10, 1 );

            self::$core = [
                'config'     => $config,
                'api'        => $api,
                'consent'    => $consent,
                'prefs'      => $prefs,
                'email'      => $email,
                'cron'       => $cron,
                'notices'    => $notices,
                'admin_page' => $admin_page,
            ];
        } else {
            // Another gVectors plugin already initialized the module — only add
            // this plugin's settings menu item; state, cron and notices are shared.
            self::$core['admin_page']->add_context( $config );
        }
    }

    /**
     * Get a shared service instance ('config' returns the given plugin's own context).
     * e.g. NewsModule::get( 'wpforo', 'cron' )
     */
    public static function get( string $slug, string $service = 'config' ) {
        if( ! isset( self::$contexts[ $slug ] ) ) return null;
        if( $service === 'config' ) return self::$contexts[ $slug ];

        return self::$core[ $service ] ?? null;
    }

    /**
     * All registered plugin contexts (slug → Config).
     * @return Config[]
     */
    public static function get_contexts(): array {
        return self::$contexts;
    }

    /** License rows that are only a record (same list as the license module's LicenseService::UNUSABLE_STATUSES). */
    private const UNUSABLE_LICENSE_STATUSES = [ 'refunded', 'invalid' ];

    /**
     * Names of the options that hold addon licenses on this site, one per host plugin.
     *
     * The license module keeps them per host ("{slug}_gvectors_licenses"). Hosts are the plugins
     * registered with this module, plus every host registered with the license module: a host
     * plugin that carries the license module but not (yet) this one still has licenses the store
     * answers for.
     *
     * @return string[]
     */
    public static function get_license_options(): array {
        $options = [];
        foreach( self::$contexts as $config ) {
            $options[] = $config->get_licenses_option();
        }
        if( is_callable( [ '\gVectors\License\LicenseModule', 'get_host_slugs' ] ) ) {
            foreach( (array) \gVectors\License\LicenseModule::get_host_slugs() as $slug ) {
                if( is_string( $slug ) && $slug !== '' ) $options[] = $slug . '_gvectors_licenses';
            }
        }

        return array_values( array_unique( $options ) );
    }

    /**
     * Does this site hold an addon license it can rely on? The rule of the license module's
     * `AddonsService::holds_licenses()`: a saved license key whose row is not just a record of a
     * refunded or unknown license. An expired or cancelled license counts: that is what the
     * reminders are about.
     *
     * Reads options only (no plugin scan, no request), so it is cheap enough for every `init`.
     * Not cached: a license can be saved or removed while the request runs.
     */
    public static function holds_licenses(): bool {
        foreach( self::get_license_options() as $option ) {
            $licenses = get_option( $option, [] );
            if( ! is_array( $licenses ) ) continue;
            foreach( $licenses as $license ) {
                if( ! is_array( $license ) || empty( $license['license_key'] ) ) continue;
                if( ! in_array( $license['status'] ?? '', self::UNUSABLE_LICENSE_STATUSES, true ) ) return true;
            }
        }

        return false;
    }

    /**
     * Did this site ever get an addon from the store? A license row that counts for
     * holds_licenses() (expired and cancelled ones too), or an old-store license the license
     * module confirmed ("{slug}_gvectors_legacy_addon_licenses", rows with `has_license`): the
     * rule of its `AddonsService::holds_licenses()`.
     *
     * Decides only how soon the menu dot comes back after "Remind me later"
     * (Config::get_badge_snooze_days()). No request depends on it: use holds_licenses() for those.
     *
     * Reads options only, like holds_licenses().
     */
    public static function has_purchases(): bool {
        if( self::holds_licenses() ) return true;

        $suffix = '_gvectors_licenses';
        foreach( self::get_license_options() as $option ) {
            if( substr( $option, -strlen( $suffix ) ) !== $suffix ) continue;
            // "{slug}_gvectors_licenses" → "{slug}_gvectors_legacy_addon_licenses"
            $legacy = get_option( substr( $option, 0, -strlen( $suffix ) ) . '_gvectors_legacy_addon_licenses', [] );
            if( ! is_array( $legacy ) ) continue;
            foreach( $legacy as $row ) {
                if( is_array( $row ) && ! empty( $row['has_license'] ) ) return true;
            }
        }

        return false;
    }

    /**
     * Unschedule this module's cron for a plugin — call from the host plugin's
     * deactivation hook: NewsModule::clear_scheduled_events( new MyNewsConfig( ... ) ).
     */
    public static function clear_scheduled_events( Config $config ): void {
        wp_clear_scheduled_hook( $config->get_cron_hook() );
    }

    /**
     * Load the shared 'gvectors' textdomain from this module's languages/ dir.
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
     * Listener of HOST_UNINSTALL_HOOK. A host that doesn't carry this module (no context under
     * its slug) has nothing here to remove.
     *
     * @param mixed $core_slug Slug of the host plugin being uninstalled (wpforo, wpdiscuz, ...)
     */
    public static function on_host_uninstall( $core_slug ): void {
        if( ! is_string( $core_slug ) || ! isset( self::$contexts[ $core_slug ] ) ) return;
        self::uninstall( self::$contexts[ $core_slug ] );
    }

    /**
     * Full data cleanup. Runs when the host plugin fires HOST_UNINSTALL_HOOK in its uninstall
     * routine (see on_host_uninstall()); a host may also call it directly.
     *
     * Shared data (options, news transient, per-admin user meta, cron) is
     * removed ONLY when no OTHER gVectors plugin carrying this module remains
     * installed: news preferences and reminder state are gVectors-wide, so the
     * last product out turns off the lights.
     */
    public static function uninstall( Config $config ): void {
        if( self::another_gvectors_plugin_installed( $config->get_core_plugin_slug() ) ) {
            return; // another gVectors product still owns the shared data
        }

        wp_clear_scheduled_hook( $config->get_cron_hook() );

        delete_option( $config->get_service_enabled_option() );
        delete_option( $config->get_site_prefs_option() );
        delete_option( $config->get_optin_notice_dismissed_option() );
        delete_option( $config->get_emailed_transactions_option() );
        delete_option( $config->get_abandoned_emailed_option() );
        delete_transient( $config->get_news_transient() );

        // Per-admin meta — remove for ALL users
        delete_metadata( 'user', 0, $config->get_dismissed_news_meta(), '', true );
        delete_metadata( 'user', 0, $config->get_emailed_news_meta(), '', true );
        delete_metadata( 'user', 0, $config->get_emailed_phases_meta(), '', true );
        delete_metadata( 'user', 0, $config->get_user_prefs_meta(), '', true );
        delete_metadata( 'user', 0, $config->get_emailed_recs_meta(), '', true );
        delete_metadata( 'user', 0, $config->get_emailed_blocked_updates_meta(), '', true );
        delete_metadata( 'user', 0, $config->get_badge_snoozed_meta(), '', true );
    }

    /**
     * Is any OTHER installed plugin shipping this news module?
     * Detected by the module's entry file inside each plugin directory.
     */
    private static function another_gvectors_plugin_installed( string $current_slug ): bool {
        $pattern = trailingslashit( WP_PLUGIN_DIR ) . '*/admin/pages/news/src/NewsModule.php';
        foreach( glob( $pattern ) ?: [] as $file ) {
            // {WP_PLUGIN_DIR}/{plugin}/admin/pages/news/src/NewsModule.php → {plugin}
            $plugin_dir = basename( dirname( $file, 5 ) );
            if( $plugin_dir !== $current_slug ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if the current admin page should display this module's notices.
     * Allowed pages: Dashboard Home, Updates, Installed Plugins, Add Plugins,
     * and the admin pages of ANY registered gVectors plugin (pass a slug to
     * check one specific plugin only).
     *
     * IMPORTANT: keep in sync with LicenseModule::is_notice_page() in the
     * license module — both modules must surface notices on the same pages.
     */
    public static function is_notice_page( ?string $core_plugin_slug = null ): bool {
        if( ! is_admin() ) return false;

        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if( $screen ) {
            // Dashboard Home, Updates, Plugins, Add Plugins
            if( in_array( $screen->id, [ 'dashboard', 'update-core', 'plugins', 'plugin-install' ], true ) ) {
                return true;
            }
            // Any page belonging to a registered gVectors plugin (screen id contains its slug)
            $slugs = $core_plugin_slug !== null ? [ $core_plugin_slug ] : array_keys( self::$contexts );
            foreach( $slugs as $slug ) {
                if( strpos( $screen->id, $slug ) !== false ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Is the current admin screen the News & Emails page of any registered plugin?
     * (Every host has its own menu item; the screen id ends with that item's page slug.)
     */
    public static function is_settings_page(): bool {
        $screen = is_admin() && function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if( ! $screen ) return false;

        foreach( self::$contexts as $config ) {
            $slug = $config->get_settings_page_slug();
            if( substr( $screen->id, -strlen( $slug ) ) === $slug ) return true;
        }

        return false;
    }

    /**
     * Generate the unique site token for authenticating with the proxy server.
     * IMPORTANT: must produce the exact same value as the license module's
     * LicenseModule::get_site_token() — the proxy stores one token per domain
     * (TOFU), so both modules must present the same identity.
     */
    public static function get_site_token(): string {
        if( class_exists( '\gVectors\License\LicenseModule' ) ) {
            return \gVectors\License\LicenseModule::get_site_token();
        }

        return hash_hmac( 'sha256', self::get_site_domain(), self::get_auth_salt() );
    }

    /**
     * Same salt derivation as the license module (kept in sync intentionally).
     */
    private static function get_auth_salt(): string {
        $parts = [];
        if( defined( 'AUTH_SALT' ) && AUTH_SALT !== '' )               $parts[] = AUTH_SALT;
        if( defined( 'SECURE_AUTH_SALT' ) && SECURE_AUTH_SALT !== '' ) $parts[] = SECURE_AUTH_SALT;
        if( defined( 'LOGGED_IN_SALT' ) && LOGGED_IN_SALT !== '' )     $parts[] = LOGGED_IN_SALT;
        if( defined( 'NONCE_SALT' ) && NONCE_SALT !== '' )             $parts[] = NONCE_SALT;

        if( ! empty( $parts ) ) {
            return implode( '|', $parts );
        }

        return hash( 'sha256', DB_NAME . ':' . DB_USER . ':' . self::get_site_domain() );
    }

    /**
     * Raw site domain (no protocol, no www, no trailing slash).
     */
    public static function get_site_domain(): string {
        if( class_exists( '\gVectors\License\LicenseModule' ) ) {
            return \gVectors\License\LicenseModule::get_site_domain();
        }

        return self::normalize_domain( get_site_url() );
    }

    /**
     * Normalize a site domain: lowercase, strip protocol/www/path.
     * Must match the server-side LicenseService::normalizeDomain() logic.
     */
    public static function normalize_domain( string $url ): string {
        $url = rtrim( strtolower( trim( $url ) ), '/' );
        $url = preg_replace( '#^https?://#', '', $url );
        $url = preg_replace( '#^www\.#', '', $url );

        return explode( '/', $url )[0];
    }
}
