<?php

namespace gVectors\License\Services;

// Exit if accessed directly
use FilesystemIterator;
use gVectors\License\Config;
use gVectors\License\LicenseModule;
use Plugin_Upgrader;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SodiumException;
use stdClass;
use WP_Ajax_Upgrader_Skin;
use WP_Error;

if( ! defined( 'ABSPATH' ) ) exit;

/**
 * Handles addon download, installation, activation, and update checks.
 * Downloads are always through signed URLs from the proxy server.
 */
class AddonsService {
    public  $licenseService;
    private $config;
    /**
     * Check for addon updates via the proxy server.
     * Fetches latest version info directly from the proxy (read from addon file headers on server),
     * only offers updates for licenses that are active/trial AND activated for this domain.
     * Expired licenses are NOT offered updates (addon keeps working but no new versions).
     */
    private $update_check_done = false;
    private $pruned            = false;
    private $all_addons_transient_name;
    private $signature_check_hook;
    private $license_check_hook;
    private $tampered_option;
    private $expired_notice_option;
    private $tamper_dismissed_option;
    private $legacy_licenses_option;
    private $legacy_notice_option;
    /** Last successfully fetched store addon list (slug => parent host slugs) — used while the store server is unreachable */
    private $store_addons_option;
    private $store_addons = null;
    /** Shared transient (not slug-prefixed) so one dismissing covers all plugin instances */
    private static $shared_dev_env_transient      = 'gvectors_dev_env_notice_dismissed';
    private static $shared_dev_licenses_transient = 'gvectors_dev_licenses_notice_dismissed';

    /** Static collectors for cross-instance notice deduplication */
    private static $dev_env_notice_shown    = false;
    private static $dev_licenses_collected  = [];
    private static $dev_licenses_registered = false;
    /** Addons page of the first host that collected licenses for the dev-licenses notice */
    private static $dev_licenses_store_url  = '';
    /** Per-request "already rendered" markers so several host plugins never duplicate addon notices/rows */
    private static $notices_shown = [];
    /** Shared (not slug-prefixed) queue + single-event hook for "updates can't be installed" notices — one email for all hosts */
    private const BLOCKED_UPDATES_OPTION = 'gvectors_blocked_updates_queue';
    private const BLOCKED_UPDATES_HOOK   = 'gvectors_blocked_updates_notify';
    
    public function __construct( Config $config, LicenseService $licenseService ) {
        $this->config                        = $config;
        $this->licenseService                = $licenseService;
        $this->all_addons_transient_name     = $this->config->get_core_plugin_slug() . '_gvectors_all_addons';
        $this->signature_check_hook          = $this->config->get_core_plugin_slug() . '_gvectors_addon_signature_check';
        $this->license_check_hook            = $this->config->get_core_plugin_slug() . '_gvectors_addon_license_check';
        $this->tampered_option               = $this->licenseService->tampered_option;
        $this->expired_notice_option         = $this->licenseService->expired_notice_option;
        $this->tamper_dismissed_option       = $this->config->get_core_plugin_slug() . '_gvectors_tamper_notice_seen';
        $this->legacy_licenses_option        = $this->config->get_core_plugin_slug() . '_gvectors_legacy_addon_licenses';
        $this->legacy_notice_option          = $this->config->get_core_plugin_slug() . '_gvectors_legacy_license_notices';
        $this->store_addons_option           = $this->config->get_core_plugin_slug() . '_gvectors_store_addons';
        $this->init_hooks();
    }
    
    private function init_hooks() {
        add_filter( 'pre_set_site_transient_update_plugins', [ $this, 'check_for_updates' ] );
        add_filter( 'plugins_api', [ $this, 'plugin_info' ], 20, 3 );
        
        // Force-refresh the update transient if unmigrated legacy addons exist
        add_action( 'admin_init', [ $this, 'maybe_refresh_update_transient' ] );
        
        // Show license-required notice on plugin page for addons with updates but no active license
        add_action( 'admin_init', [ $this, 'register_unlicensed_update_row_hooks' ] );
        
        // Signature integrity check cron (twice daily)
        add_action( $this->signature_check_hook, [ $this, 'verify_all_addon_signatures' ] );
        if( ! wp_next_scheduled( $this->signature_check_hook ) ) {
            wp_schedule_event( time(), 'twicedaily', $this->signature_check_hook );
        }
        
        // License validity check cron (daily)
        add_action( $this->license_check_hook, [ $this, 'check_all_license_validity' ] );
        if( ! wp_next_scheduled( $this->license_check_hook ) ) {
            wp_schedule_event( time(), 'daily', $this->license_check_hook );
        }
        
        // Admin notices
        add_action( 'admin_notices', [ $this, 'tampered_addon_notice' ] );
        add_action( 'admin_notices', [ $this, 'expired_license_notice' ] );
        add_action( 'admin_notices', [ $this, 'legacy_license_notice' ] );
        add_action( 'admin_notices', [ $this, 'dev_environment_notice' ] );
        add_action( 'admin_notices', [ $this, 'dev_licenses_notice' ] );
        
        // Handle dismissal of dev environment notices
        add_action( 'admin_init', [ $this, 'handle_dev_notice_dismiss' ] );
        
        // Intercept plugin activation to validate addon before allowing it
        add_action( 'activate_plugin', [ $this, 'validate_on_activation' ] );
        
        // Intercept WordPress updater downloads to block tampered addons with a visible error
        add_filter( 'upgrader_pre_download', [ $this, 'block_tampered_update_download' ], 10, 3 );
        
        // Clear tamper flag when a plugin is deleted
        add_action( 'deleted_plugin', [ $this, 'on_plugin_deleted' ], 10, 2 );

        // Entitled updates the site can't install → email the admins (news module), from cron
        add_action( self::BLOCKED_UPDATES_HOOK, [ self::class, 'notify_blocked_updates' ] );
    }
    
    /**
     * Install and activate an addon in one step.
     * An addon already on disk (installed but inactive, or uploaded manually via FTP) is only activated —
     * re-running the installer would attempt an update, which fails when none is pending or WordPress can't write plugins.
     */
    public function install_and_activate( string $product_id ): array {
        $license     = $this->licenseService->get( $product_id );
        $plugin_slug = self::sanitize_slug( $license['plugin_slug'] ?? '' );
        $plugin_file = ( ! empty( $license['license_key'] ) && LicenseService::is_usable( $license ) ) ? $this->get_installed_plugin_file( $plugin_slug ) : '';
        
        if( $plugin_file ) {
            // Verify here so a bad manual upload gets a clear JSON error instead of the activation gate's wp_die()
            $sig_result = $this->verify_addon_signatures( $plugin_slug );
            if( ! in_array( $sig_result, [ 'valid', 'legacy_valid' ], true ) ) {
                // Sites that can install get a clean copy the normal way; only blocked sites are sent to the ZIP
                if( $this->can_install_addons() ) {
                    return [
                        'success' => false,
                        'error'   => self::signature_failure_reason( $sig_result ) . ' ' . __( 'Click "Reinstall Addon" for this addon here to replace its files with a clean copy.', 'gvectors' ),
                    ];
                }

                return [
                    'success'        => false,
                    'error'          => self::signature_failure_reason( $sig_result ) . ' ' . sprintf(
                        /* translators: %s: addon folder name */
                        __( 'Please install a clean copy with the steps below. When uploading the ZIP in WordPress, choose "Replace current with uploaded"; when using FTP/SFTP, delete the "%s" folder from wp-content/plugins first.', 'gvectors' ),
                        $plugin_slug
                    ),
                    'manual_install' => true,
                ];
            }
            
            return $this->activate( $plugin_file );
        }
        
        $install_result = $this->install( $product_id );
        if( empty( $install_result['success'] ) ) return $install_result;
        
        $plugin_file = $install_result['plugin_file'];
        if( empty( $plugin_file ) ) {
            return [ 'success' => false, 'error' => __( 'Could not determine plugin file after installation', 'gvectors' ) ];
        }
        
        $activate_result = $this->activate( $plugin_file );
        if( empty( $activate_result['success'] ) ) return $activate_result;
        
        // Clear cached plugin list so subsequent get_plugins() calls see the new addon
        wp_cache_delete( 'plugins', 'plugins' );
        
        return [
            'success' => true,
            'message' => __( 'Addon installed and activated successfully', 'gvectors' ),
        ];
    }
    
    /**
     * Whether WordPress can install addons on this site from an AJAX request.
     * False when file modifications are disabled (DISALLOW_FILE_MODS strips install_plugins), or when the
     * plugins folder isn't directly writable and no FTP/SSH credentials are predefined (AJAX can't prompt for them).
     * Such sites get the addon ZIP for a manual upload instead.
     */
    public function can_install_addons(): bool {
        return current_user_can( 'install_plugins' ) && self::site_can_install_plugins();
    }
    
    /**
     * Site-level half of can_install_addons(), without any user context (safe in cron): file
     * modifications allowed (DISALLOW_FILE_MODS / the file_mod_allowed filter) and a filesystem
     * WordPress can write plugins to — direct access for the context the upgrader's fs_connect()
     * uses plus a writable plugins folder, or predefined FTP/SSH credentials. Static per request.
     */
    public static function site_can_install_plugins(): bool {
        static $can_install = null;
        if( $can_install !== null ) return $can_install;
        
        if( ! wp_is_file_mod_allowed( 'gvectors_addon_install' ) ) return $can_install = false;
        
        require_once ABSPATH . 'wp-admin/includes/file.php';
        if( get_filesystem_method( [], WP_CONTENT_DIR ) === 'direct' ) return $can_install = wp_is_writable( WP_PLUGIN_DIR );
        
        return $can_install = defined( 'FTP_HOST' ) && defined( 'FTP_USER' ) && ( defined( 'FTP_PASS' ) || defined( 'FTP_PRIKEY' ) );
    }
    
    /**
     * Whether an upgrader error means WordPress couldn't write the addon (filesystem access / permissions) —
     * the only failures that offer the manual ZIP download. Codes from WP_Upgrader::fs_connect(),
     * install_package(), unzip_file() and copy_dir().
     */
    private static function is_filesystem_error( $error ): bool {
        if( ! is_wp_error( $error ) ) return false;
        foreach( $error->get_error_codes() as $code ) {
            if( preg_match( '/^(fs_|mkdir_failed|copy_failed|files?_not_writable|unable_to_write|remove_old_failed|source_read_failed|new_source_read_failed|dirlist_failed|destination_not_deleted)/', (string) $code ) ) return true;
        }
        
        return false;
    }
    
    /**
     * Signed, one-time addon ZIP URL for the admin's browser — the manual install path (FTP upload)
     * for sites where WordPress can't write plugins. Needs an active license only, not install_plugins,
     * and is allowed for tampered addons too: a clean copy is how those get fixed.
     */
    public function get_download_link( string $product_id ): array {
        if( ! $this->licenseService->is_active( $product_id ) ) {
            return [ 'success' => false, 'error' => __( 'No active license for this product', 'gvectors' ) ];
        }
        
        $download = $this->request_download( $product_id );
        if( empty( $download['success'] ) ) return $download;
        
        $download['file_name'] = ( $download['plugin_slug'] ?: 'addon' ) . '.zip';
        
        return $download;
    }
    
    /**
     * Request a signed, one-time download URL for a licensed addon from the proxy server
     */
    private function request_download( string $product_id ): array {
        $license = $this->licenseService->get( $product_id );
        if( empty( $license ) || empty( $license['license_key'] ) || ! LicenseService::is_usable( $license ) ) {
            return [ 'success' => false, 'error' => __( 'No active license for this product', 'gvectors' ) ];
        }
        
        $response = $this->licenseService->apiService->get_addon_download_url( $product_id, $license['license_key'] );
        self::debug_log( 'download-url response:', $response );
        if( empty( $response['success'] ) || empty( $response['data']['download_url'] ) ) {
            $error = $response['error'] ?? __( 'Failed to get download URL', 'gvectors' );
            if( isset( $response['data']['error'] ) ) $error = $response['data']['error'];
            self::debug_log( 'Failed to get download URL: ' . $error );
            
            return [ 'success' => false, 'error' => $error ];
        }
        
        $download_url = add_query_arg( 'site_domain', rawurlencode( LicenseModule::get_site_domain() ), $response['data']['download_url'] );
        $plugin_slug  = self::sanitize_slug( $response['data']['plugin_slug'] ?? '' );
        self::debug_log( 'download_url: ' . strtok( $download_url, '?' ) . ' | plugin_slug: ' . $plugin_slug );
        
        return [ 'success' => true, 'download_url' => $download_url, 'plugin_slug' => $plugin_slug ];
    }

    /**
     * Install diagnostics for support requests.
     * Written only while WP_DEBUG is on, and never with the signed part of a download link.
     *
     * @param string $message What happened
     * @param mixed  $data    Optional value to append as JSON
     */
    private static function debug_log( string $message, $data = null ): void {
        if( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) return;
        
        if( null !== $data ) {
            if( is_array( $data ) && isset( $data['data']['download_url'] ) ) {
                $data['data']['download_url'] = strtok( (string) $data['data']['download_url'], '?' );
            }
            $message .= ' ' . wp_json_encode( $data );
        }
        
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Install diagnostics for support requests, written only while WP_DEBUG is on.
        error_log( '[gVectors Addon] ' . $message );
    }
    
    /**
     * Download and install an addon from the proxy server
     */
    public function install( string $product_id ): array {
        if( ! $this->can_install_addons() ) {
            return [
                'success'        => false,
                'error'          => __( 'WordPress is not allowed to install plugins on this site (file modifications are disabled or the plugins folder is not writable). Download the addon ZIP and upload it manually.', 'gvectors' ),
                'manual_install' => true,
            ];
        }
        
        $license = $this->licenseService->get( $product_id );
        if( empty( $license ) || empty( $license['license_key'] ) || ! LicenseService::is_usable( $license ) ) {
            return [ 'success' => false, 'error' => __( 'No active license for this product', 'gvectors' ) ];
        }
        
        // Block install/update for tampered/unauthorized addons
        $plugin_slug = $license['plugin_slug'] ?? '';
        if( $plugin_slug && $this->is_addon_tampered( $plugin_slug ) ) {
            return [
                'success' => false,
                'error'   => __(
                    'This addon cannot be updated because its files have been modified or are not original. To resolve this, open the gVectors Addons page and click "Reinstall Addon" for this addon (your license must be active): its files are replaced with a clean copy and everything works normally again.',
                    'gvectors'
                ),
            ];
        }
        
        // Get signed download URL from proxy
        $download = $this->request_download( $product_id );
        if( empty( $download['success'] ) ) return $download;
        
        $download_url = $download['download_url'];
        $plugin_slug  = $download['plugin_slug'];
        
        // Use WordPress built-in plugin installer
        require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
        require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/misc.php';
        
        $skin     = new WP_Ajax_Upgrader_Skin();
        $upgrader = new Plugin_Upgrader( $skin );
        
        // Check if plugin already installed - if so, upgrade
        $installed_plugin = $this->get_installed_plugin_file( $plugin_slug );
        if( $installed_plugin ) {
            $result = $upgrader->upgrade( $installed_plugin, [ 'clear_update_cache' => true ] );
        } else {
            $result = $upgrader->install( $download_url );
        }
        
        // Only filesystem/permission failures offer the manual (ZIP + FTP) install path; others (download, archive...) just report the error
        if( is_wp_error( $result ) ) {
            self::debug_log( 'WP_Error from upgrader: ' . $result->get_error_message() );
            
            return [ 'success' => false, 'error' => $result->get_error_message(), 'manual_install' => self::is_filesystem_error( $result ) ];
        }
        
        if( $result === false ) {
            $errors        = $skin->get_errors();
            $has_errors    = is_wp_error( $errors ) && $errors->has_errors();
            $error         = $has_errors ? $errors->get_error_message() : __( 'Installation failed', 'gvectors' );
            $skin_feedback = method_exists( $skin, 'get_upgrade_messages' ) ? $skin->get_upgrade_messages() : [];
            self::debug_log( 'Install result=false. Error: ' . $error . ' | Feedback:', $skin_feedback );
            
            // false without errors: WP_Upgrader::fs_connect() needed filesystem credentials, which an AJAX request can't ask for
            return [ 'success' => false, 'error' => $error, 'manual_install' => ! $has_errors || self::is_filesystem_error( $errors ) ];
        }
        
        self::debug_log( 'Install result:', $result );
        self::debug_log( 'Skin messages:', $skin->get_upgrade_messages() );
        
        $plugin_file = $installed_plugin ?: $upgrader->plugin_info();
        
        // Fallback: if plugin_info() returned empty, re-scan installed plugins by slug
        if( empty( $plugin_file ) && ! empty( $plugin_slug ) ) {
            // Clear cached plugin list so get_plugins() picks up the newly installed addon
            wp_cache_delete( 'plugins', 'plugins' );
            $plugin_file = $this->get_installed_plugin_file( $plugin_slug );
        }
        
        // Last resort: scan the plugin directory for a file with a Plugin Name header
        if( empty( $plugin_file ) && ! empty( $plugin_slug ) ) {
            $plugin_dir = WP_PLUGIN_DIR . '/' . $plugin_slug;
            if( is_dir( $plugin_dir ) ) {
                foreach( glob( $plugin_dir . '/*.php' ) as $php_file ) {
                    $headers = get_plugin_data( $php_file, false, false );
                    if( ! empty( $headers['Name'] ) ) {
                        $plugin_file = $plugin_slug . '/' . basename( $php_file );
                        break;
                    }
                }
            }
        }
        
        // Verify file signatures after installation — if verification fails, block activation
        if( $plugin_slug ) {
            $sig_result = $this->verify_addon_signatures( $plugin_slug );
            if( ! in_array( $sig_result, [ 'valid', 'legacy_valid' ], true ) ) {
                // Signatures invalid after fresh installation — possible MITM or corrupted download
                if( $plugin_file && is_plugin_active( $plugin_file ) ) {
                    // On this site only, never for a whole network
                    deactivate_plugins( $plugin_file, false, false );
                }
                
                return [
                    'success' => false,
                    'error'   => __( 'Addon installed but signature verification failed. The download may have been corrupted. Please try again.', 'gvectors' ),
                ];
            }
        }
        
        return [
            'success'     => true,
            'plugin_file' => $plugin_file,
            'message'     => __( 'Addon installed successfully', 'gvectors' ),
        ];
    }
    
    /**
     * Is the installed copy unverified for this site — no signature manifest (e.g. installed from the old
     * gVectors store) or flagged by the integrity check? Side-effect free (no verification run, no API call).
     * Always false on development sites, where signatures aren't checked.
     */
    public function needs_verified_copy( string $plugin_slug ): bool {
        $plugin_slug = self::sanitize_slug( $plugin_slug );
        if( $plugin_slug === '' || LicenseModule::is_development_site() || ! $this->is_installed( $plugin_slug ) ) return false;
        
        return ! file_exists( WP_PLUGIN_DIR . '/' . $plugin_slug . '/.addon-signatures.json' ) || $this->is_addon_tampered( $plugin_slug );
    }
    
    /**
     * "Reinstall Addon": replace an installed licensed addon with a fresh copy from the store, signed for this
     * site — WordPress's "Replace current with uploaded". Settings and data (database) are kept; the addon keeps
     * its active state. Allowed for flagged addons too: a clean copy is how those get fixed.
     */
    public function install_verified_copy( string $product_id ): array {
        if( ! $this->licenseService->is_active( $product_id ) ) {
            return [ 'success' => false, 'error' => __( 'Your license isn\'t active. Renew it to reinstall the addon — it keeps working in the meantime.', 'gvectors' ) ];
        }
        
        $license     = $this->licenseService->get( $product_id );
        $plugin_slug = self::sanitize_slug( $license['plugin_slug'] ?? '' );
        if( ! $plugin_slug || ! $this->is_installed( $plugin_slug ) ) {
            return [ 'success' => false, 'error' => __( 'This addon is not installed on this site.', 'gvectors' ) ];
        }
        
        if( ! $this->can_install_addons() ) {
            return [
                'success'        => false,
                'error'          => __( 'WordPress is not allowed to replace plugin files on this site. Download the addon ZIP and upload it manually — when uploading the ZIP in WordPress, choose "Replace current with uploaded".', 'gvectors' ),
                'manual_install' => true,
            ];
        }
        
        $download = $this->request_download( $product_id );
        if( empty( $download['success'] ) ) return $download;
        
        require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
        require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/misc.php';
        
        $skin     = new WP_Ajax_Upgrader_Skin();
        $upgrader = new Plugin_Upgrader( $skin );
        // install() + overwrite, not upgrade(): works without a pending update and replaces the folder in place
        $result = $upgrader->install( $download['download_url'], [ 'overwrite_package' => true ] );
        
        if( is_wp_error( $result ) ) {
            return [ 'success' => false, 'error' => $result->get_error_message(), 'manual_install' => self::is_filesystem_error( $result ) ];
        }
        if( $result === false ) {
            $errors     = $skin->get_errors();
            $has_errors = is_wp_error( $errors ) && $errors->has_errors();
            
            return [
                'success'        => false,
                'error'          => $has_errors ? $errors->get_error_message() : __( 'Installation failed', 'gvectors' ),
                'manual_install' => ! $has_errors || self::is_filesystem_error( $errors ),
            ];
        }
        
        wp_cache_delete( 'plugins', 'plugins' );
        
        // A fresh signed copy must verify — this also clears a tamper flag and re-activates an addon the check had deactivated
        if( $this->verify_addon_signatures( $plugin_slug ) !== 'valid' ) {
            return [
                'success' => false,
                'error'   => __( 'Addon installed but signature verification failed. The download may have been corrupted. Please try again.', 'gvectors' ),
            ];
        }
        $this->clear_legacy_cache( $plugin_slug );
        
        $plugin_file = $this->get_installed_plugin_file( $plugin_slug );
        $plugin_data = $plugin_file ? get_plugin_data( WP_PLUGIN_DIR . '/' . $plugin_file, false, false ) : [];
        
        return [
            'success' => true,
            'message' => sprintf(
                /* translators: %s: addon name */
                __( '%s was reinstalled and is now verified for this site.', 'gvectors' ),
                ! empty( $plugin_data['Name'] ) ? $plugin_data['Name'] : $plugin_slug
            ),
        ];
    }
    
    /**
     * Check if an addon is flagged as tampered/unauthorized
     */
    public function is_addon_tampered( string $plugin_slug ): bool {
        $tampered = get_option( $this->tampered_option, [] );
        
        return isset( $tampered[ $plugin_slug ] );
    }
    
    /**
     * Find the installed plugin file by slug
     */
    private function get_installed_plugin_file( string $plugin_slug ): string {
        if( empty( $plugin_slug ) ) return '';
        
        if( ! function_exists( 'get_plugins' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        
        $all_plugins = get_plugins();
        foreach( $all_plugins as $file => $data ) {
            if( strpos( $file, $plugin_slug . '/' ) === 0 ) {
                return $file;
            }
        }
        
        return '';
    }
    
    /**
     * Provide plugin info for the WordPress updater popup ("View version X details").
     * Uses proxy server data for version/compatibility info (from addon file headers).
     * Does NOT fetch download URL — that is handled by check_for_updates() in the update transient.
     */
    public function plugin_info( $result, $action, $args ) {
        if( $action !== 'plugin_information' ) return $result;

        // No gVectors store product on this site: every details popup belongs to WordPress
        if( ! $this->has_store_footprint() ) return $result;
        
        // Fetch addon metadata from proxy server (cached via transient)
        $proxy_addons = $this->get_proxy_addons_map();
        if( ! isset( $proxy_addons[ $args->slug ] ) ) return $result;
        
        $proxy_info = $proxy_addons[ $args->slug ];
        
        $info                 = new stdClass();
        $info->name           = ! empty( $proxy_info['name'] ) ? $proxy_info['name'] : $args->slug;
        $info->slug           = $args->slug;
        $info->version        = ! empty( $proxy_info['version'] ) ? $proxy_info['version'] : '';
        $info->author         = ! empty( $proxy_info['author'] ) ? $proxy_info['author'] : 'gVectors Team';
        $info->author_profile = ! empty( $proxy_info['author_uri'] ) ? $proxy_info['author_uri'] : 'https://gvectors.com';
        $info->homepage       = ! empty( $proxy_info['plugin_uri'] ) ? $proxy_info['plugin_uri'] : 'https://gvectors.com';
        $info->requires       = ! empty( $proxy_info['requires'] ) ? $proxy_info['requires'] : '5.0';
        $info->tested         = ! empty( $proxy_info['tested'] ) ? $proxy_info['tested'] : get_bloginfo( 'version' );
        $info->requires_php   = ! empty( $proxy_info['requires_php'] ) ? $proxy_info['requires_php'] : '7.4';
        $info->download_link  = ''; // No download URL here — WordPress uses $update->package from the transient
        
        $info->sections = [
            'description' => ! empty( $proxy_info['description'] ) ? $proxy_info['description'] : '',
            'changelog'   => ! empty( $proxy_info['changelog'] ) ? $proxy_info['changelog'] : '',
        ];
        
        // Use the addon's featured image from Paddle as the update popup banner
        if( ! empty( $proxy_info['image_url'] ) ) {
            $info->banners = [
                'high' => $proxy_info['image_url'],
                'low'  => $proxy_info['image_url'],
            ];
        }
        
        // Use the logo as the plugin icon
        if( ! empty( $proxy_info['logo'] ) ) {
            $info->icons = [
                '1x' => $proxy_info['logo'],
                '2x' => $proxy_info['logo'],
            ];
        }
        
        return $info;
    }
    
    /**
     * Fetch all addon info from the proxy server, keyed by slug.
     * Returns associative array: slug => [ name, version, description, author, requires, tested, requires_php, plugin_uri, ... ]
     * Host plugins (wpForo, wpDiscuz, ...) are never part of the map — they update from wordpress.org.
     */
    private function get_proxy_addons_map(): array {
        $response = $this->licenseService->apiService->get_all_addons();
        if( empty( $response['success'] ) || empty( $response['data']['addons'] ) || ! is_array( $response['data']['addons'] ) ) {
            return [];
        }
        $map = [];
        foreach( $response['data']['addons'] as $addon ) {
            if( ! empty( $addon['slug'] ) && is_string( $addon['slug'] ) && ! $this->is_host_plugin( $addon['slug'] ) ) {
                $map[ $addon['slug'] ] = $addon;
            }
        }
        $this->remember_store_addons( $map );

        return $map;
    }

    /**
     * All addons sold in the gVectors store: slug => host plugin slugs the addon belongs to
     * (from the products' Paddle `parent_slug`; [] = belongs to every host, e.g. wpForo AND wpDiscuz).
     * This list is the ONLY way an installed plugin is recognized as one of our addons — plugin/folder
     * names are never used. Falls back to the last successfully fetched list while the store is unreachable.
     *
     * @param bool $allow_remote false = never make an HTTP request (for page-load paths like admin_init)
     */
    private function get_store_addons( bool $allow_remote = true ): array {
        if( $this->store_addons !== null ) return $this->store_addons;

        if( $allow_remote ) {
            $map = $this->get_proxy_addons_map();
            if( ! empty( $map ) ) return $this->store_addons = self::extract_parent_slugs( $map );
        }

        $known = get_option( $this->store_addons_option, [] );
        if( ! is_array( $known ) ) return [];

        $addons = [];
        foreach( $known as $slug => $parents ) {
            if( is_string( $slug ) && $slug !== '' && ! $this->is_host_plugin( $slug ) ) {
                $addons[ $slug ] = is_array( $parents ) ? $parents : [];
            }
        }

        return $addons;
    }

    /**
     * slug => sanitized host plugin slugs from the store's `parent_slugs` ([] or missing = all hosts).
     */
    private static function extract_parent_slugs( array $proxy_addons ): array {
        $addons = [];
        foreach( $proxy_addons as $slug => $addon ) {
            $parents = isset( $addon['parent_slugs'] ) && is_array( $addon['parent_slugs'] ) ? $addon['parent_slugs'] : [];
            $parents = array_values( array_unique( array_filter( $parents, function( $parent ) {
                return is_string( $parent ) && $parent !== '';
            } ) ) );
            sort( $parents );
            $addons[ (string) $slug ] = $parents;
        }
        ksort( $addons );

        return $addons;
    }

    /**
     * Persist the store addon list (not autoloaded) so addon checks keep working during store outages.
     */
    private function remember_store_addons( array $proxy_addons ): void {
        if( empty( $proxy_addons ) ) return;
        $addons = self::extract_parent_slugs( $proxy_addons );
        if( get_option( $this->store_addons_option ) !== $addons ) {
            update_option( $this->store_addons_option, $addons, false );
        }
    }

    /**
     * Does the addon belong to this host plugin? Products with an empty/missing Paddle `parent_slug`
     * belong to every host; otherwise only to the listed host(s).
     */
    private function addon_belongs_to_host( string $plugin_slug, bool $allow_remote = true ): bool {
        $parents = $this->get_store_addons( $allow_remote )[ $plugin_slug ] ?? [];

        return empty( $parents ) || in_array( $this->config->get_core_plugin_slug(), $parents, true );
    }

    /**
     * Should this host instance handle the addon (updates without own license, activation gate,
     * integrity scan, notices)? Yes when this host holds a license for it; otherwise only when no
     * other host holds a license and the addon belongs to this host (or to all hosts).
     */
    private function manages_addon( string $plugin_slug, bool $allow_remote = true ): bool {
        if( $this->addon_has_license( $plugin_slug ) ) return true;
        if( $this->is_licensed_by_other_host( $plugin_slug ) ) return false;

        return $this->addon_belongs_to_host( $plugin_slug, $allow_remote );
    }

    /**
     * Host plugins running this module (wpForo, wpDiscuz, ...) are distributed via wordpress.org.
     * They must never be treated as store addons, so their core updates are never touched.
     */
    private function is_host_plugin( string $plugin_slug ): bool {
        return $plugin_slug === $this->config->get_core_plugin_slug() || in_array( $plugin_slug, LicenseModule::get_host_slugs(), true );
    }

    /**
     * Does another host plugin on this site (e.g. wpDiscuz when this instance is wpForo) hold a license for the addon?
     * That host's instance then owns the addon's updates, activation gate and integrity checks.
     */
    private function is_licensed_by_other_host( string $plugin_slug ): bool {
        foreach( LicenseModule::get_host_slugs() as $host ) {
            if( $host === $this->config->get_core_plugin_slug() ) continue;
            $actions = LicenseModule::getActionsService( $host );
            if( $actions && $actions->addonsService->addon_has_license( $plugin_slug ) ) return true;
        }

        return false;
    }

    /**
     * Does another host plugin on this site hold a license for this store product? Its instance then
     * downloads the product's updates, with its own license key.
     */
    private function product_licensed_by_other_host( string $product_id ): bool {
        if( $product_id === '' ) return false;
        foreach( LicenseModule::get_host_slugs() as $host ) {
            if( $host === $this->config->get_core_plugin_slug() ) continue;
            $actions = LicenseModule::getActionsService( $host );
            if( $actions && ! empty( $actions->addonsService->licenseService->get( $product_id )['license_key'] ) ) return true;
        }

        return false;
    }

    /**
     * Claim the right to render a per-addon notice/row once per request across all host plugin instances.
     */
    private static function claim_notice( string $type, string $plugin_slug ): bool {
        $key = $type . ':' . $plugin_slug;
        if( isset( self::$notices_shown[ $key ] ) ) return false;
        self::$notices_shown[ $key ] = true;

        return true;
    }
    
    /**
     * Verify signatures of a single addon by its slug.
     * Checks: manifest existence, file hashes, domain signature, PHP header signatures.
     * For addons without a manifest, checks legacy license before flagging as tampered.
     * Returns 'valid', 'legacy_valid', 'no_manifest', 'tampered', 'domain_mismatch', 'no_signatures', or 'patched'.
     */
    public function verify_addon_signatures( string $plugin_slug ): string {
        // Development/local/staging environments are always valid
        if( LicenseModule::is_development_site() ) return 'valid';
        
        $plugin_slug   = self::sanitize_slug( $plugin_slug );
        $plugin_dir    = WP_PLUGIN_DIR . '/' . $plugin_slug;
        $manifest_file = $plugin_dir . '/.addon-signatures.json';
        
        // No manifest at all — could be a pirated copy OR a legacy-licensed installation
        // from before the new signature system. Check legacy license before flagging.
        if( ! file_exists( $manifest_file ) ) {
            // Always check for nulled/patched patterns first (catches case 4 regardless)
            $patch_check = $this->detect_nulled_patterns( $plugin_slug );
            if( $patch_check !== 'valid' ) {
                return $patch_check;
            }
            
            // Licensed on this site (a purchase, or an old-store key linked on the Addons page) —
            // a copy installed before the signature system is not piracy
            if( $this->addon_has_license( $plugin_slug ) ) {
                $this->clear_tamper_flag( $plugin_slug, true );
                
                return 'legacy_valid';
            }
            
            // Check if this addon has a legacy license from the old gVectors system
            $legacy = $this->check_legacy_license( $plugin_slug );
            if( ! empty( $legacy['has_license'] ) ) {
                // Legacy licensed addon — clear any previous tamper flags
                $this->clear_tamper_flag( $plugin_slug, true );
                // Track expired legacy licenses for admin notice
                $this->update_legacy_notice( $plugin_slug, $legacy );
                
                return 'legacy_valid';
            }
            
            // Store unreachable and nothing known about this addon yet — never flag on missing data
            if( ! empty( $legacy['unknown'] ) ) return 'legacy_valid';
            
            // No legacy license either — this is an unauthorized copy
            $this->mark_addon_tampered( $plugin_slug, [ 'Missing signature manifest' ], 'no_manifest' );
            
            return 'no_manifest';
        }
        
        $raw_manifest = json_decode( file_get_contents( $manifest_file ), true );
        if( ! is_array( $raw_manifest ) || empty( $raw_manifest ) ) {
            $this->mark_addon_tampered( $plugin_slug, [ 'Empty or corrupted signature manifest' ] );
            
            return 'tampered';
        }
        
        // Support both new format { "files": {...}, "manifest_signature": "..." }
        // and legacy format { "file.php": {...} } for backwards compatibility
        if( isset( $raw_manifest['files'] ) && is_array( $raw_manifest['files'] ) ) {
            $manifest           = $raw_manifest['files'];
            $manifest_signature = $raw_manifest['manifest_signature'] ?? null;
        } else {
            $manifest           = $raw_manifest;
            $manifest_signature = null;
        }
        
        if( empty( $manifest ) ) {
            $this->mark_addon_tampered( $plugin_slug, [ 'Empty signature manifest (no files)' ] );
            
            return 'tampered';
        }
        
        // 0) Verify manifest cryptographic signature (Ed25519)
        // Prevents manifest forgery — attacker cannot modify signed_for/file_hash/signatures
        // without invalidating the signature, and cannot re-sign without the server's private key.
        // A manifest without a signature could be written by anyone to match any files, so by itself it
        // proves nothing: it is accepted only for a copy that has a license (unsigned_manifest_allowed()).
        $has_signature = is_string( $manifest_signature ) && $manifest_signature !== '';
        if( ! $has_signature && ! $this->unsigned_manifest_allowed( $plugin_slug ) ) {
            $this->mark_addon_tampered( $plugin_slug, [ 'Unsigned signature manifest' ] );
            
            return 'tampered';
        }
        if( $has_signature && function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
            try {
                $canonical_json = json_encode( $manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
                $public_key     = sodium_hex2bin( $this->config->get_manifest_public_key() );
                $sig            = sodium_hex2bin( $manifest_signature );
                if( ! sodium_crypto_sign_verify_detached( $sig, $canonical_json, $public_key ) ) {
                    $this->mark_addon_tampered( $plugin_slug, [ 'Manifest cryptographic signature is invalid — possible forgery' ] );
                    
                    return 'tampered';
                }
            } catch ( SodiumException $e ) {
                $this->mark_addon_tampered( $plugin_slug, [ 'Manifest signature corrupted: ' . $e->getMessage() ] );
                
                return 'tampered';
            }
        }
        
        // 1) Verify file hashes
        $tampered_files  = [];
        $real_plugin_dir = realpath( $plugin_dir );
        foreach( $manifest as $relative_path => $info ) {
            // Prevent path traversal via crafted manifest keys
            if( strpos( $relative_path, '..' ) !== false || strpos( $relative_path, '/' ) === 0 ) {
                $this->mark_addon_tampered( $plugin_slug, [ 'Manifest contains invalid path: ' . $relative_path ] );
                
                return 'tampered';
            }
            $file_path = $plugin_dir . '/' . $relative_path;
            if( ! file_exists( $file_path ) ) {
                $tampered_files[] = $relative_path . ' (missing)';
                continue;
            }
            
            // Verify resolved path is within the plugin directory (prevents symlink escapes)
            if( $real_plugin_dir ) {
                $real_file = realpath( $file_path );
                if( $real_file === false || strpos( $real_file, $real_plugin_dir . DIRECTORY_SEPARATOR ) !== 0 ) {
                    $this->mark_addon_tampered( $plugin_slug, [ 'File escapes plugin directory: ' . $relative_path ] );
                    
                    return 'tampered';
                }
            }
            
            $current_hash = hash( 'sha256', file_get_contents( $file_path ) );
            if( isset( $info['file_hash'] ) && $current_hash !== $info['file_hash'] ) {
                $tampered_files[] = $relative_path;
            }
        }
        
        if( ! empty( $tampered_files ) ) {
            $this->mark_addon_tampered( $plugin_slug, $tampered_files );
            
            return 'tampered';
        }
        
        // 2) Verify domain signature matches this site
        $site_domain     = LicenseModule::get_site_domain();
        $site_normalized = LicenseModule::normalize_domain( $site_domain );
        foreach( $manifest as $info ) {
            if( empty( $info['signed_for'] ) ) continue;
            $signed_normalized = LicenseModule::normalize_domain( $info['signed_for'] );
            if( $signed_normalized !== $site_normalized ) {
                $this->mark_addon_tampered( $plugin_slug, [
                    'Domain mismatch: addon signed for ' . $info['signed_for'] . ', running on ' . $site_domain,
                ],                          'domain_mismatch' );
                
                return 'domain_mismatch';
            }
        }
        
        // 3) Detect extra PHP files not listed in the manifest.
        // An attacker could add malicious PHP files that bypass all signature checks
        // if we only iterate over manifest keys. Scan the actual directory instead.
        $all_php_files = $this->get_php_files_recursive( $plugin_dir );
        foreach( $all_php_files as $php_file ) {
            $relative = str_replace( $plugin_dir . '/', '', $php_file );
            // WordPress's PHP translation files (*.l10n.php, written by translation plugins such as Loco
            // Translate into the addon's own folder) are not part of the addon
            if( substr( $relative, -9 ) === '.l10n.php' ) continue;
            if( ! isset( $manifest[ $relative ] ) ) {
                $this->mark_addon_tampered( $plugin_slug, [
                    'Unauthorized PHP file not in manifest: ' . $relative,
                ] );
                
                return 'tampered';
            }
        }
        
        // 4) Verify PHP file headers contain our signature comment
        $header_check = $this->verify_php_header_signatures( $plugin_slug, $manifest );
        if( $header_check !== 'valid' ) {
            return $header_check;
        }
        
        // 5) Check for known nulled/patched patterns in PHP files
        $patch_check = $this->detect_nulled_patterns( $plugin_slug );
        if( $patch_check !== 'valid' ) {
            return $patch_check;
        }
        
        // All checks passed - clear any previous tamper flags
        $this->clear_tamper_flag( $plugin_slug, true );
        
        return 'valid';
    }
    
    /**
     * Sanitize a plugin slug to prevent directory traversal.
     * Only allows alphanumeric characters, hyphens, and underscores.
     */
    public static function sanitize_slug( string $slug ): string {
        return preg_replace( '/[^a-zA-Z0-9_-]/', '', $slug );
    }
    
    /**
     * Detect common nulled/patched plugin patterns:
     * - License check bypasses
     * - Known nulling tool signatures
     * - Suspicious eval/base64 injections
     * - Removed or stubbed license verification functions
     */
    private function detect_nulled_patterns( string $plugin_slug ): string {
        $plugin_slug = self::sanitize_slug( $plugin_slug );
        $plugin_dir  = WP_PLUGIN_DIR . '/' . $plugin_slug;
        if( ! is_dir( $plugin_dir ) ) return 'valid';
        
        $suspicious_patterns = [
            '/eval\s*\(\s*base64_decode\s*\(/i',
            '/eval\s*\(\s*gzinflate\s*\(/i',
            '/eval\s*\(\s*str_rot13\s*\(/i',
            '/\$GLOBALS\s*\[\s*[\'"][a-z0-9_]{30,}[\'"]\s*\]/i',
            '/preg_replace\s*\(\s*[\'"]\/[^\/]*\/e[\'"]/i',
        ];
        
        $flagged_files = [];
        $php_files     = $this->get_php_files_recursive( $plugin_dir );
        
        foreach( $php_files as $file ) {
            $content = file_get_contents( $file );
            if( $content === false ) continue;
            
            foreach( $suspicious_patterns as $pattern ) {
                if( preg_match( $pattern, $content, $matches ) ) {
                    $relative        = str_replace( $plugin_dir . '/', '', $file );
                    $flagged_files[] = $relative . ' (suspicious: ' . trim( $matches[0] ) . ')';
                    break; // One match per file is enough
                }
            }
        }
        
        if( ! empty( $flagged_files ) ) {
            $this->mark_addon_tampered( $plugin_slug, $flagged_files, 'patched' );
            
            return 'patched';
        }
        
        return 'valid';
    }
    
    /**
     * Get all PHP files recursively in a directory
     */
    private function get_php_files_recursive( string $dir, int $max_depth = 10 ): array {
        $files    = [];
        $real_dir = realpath( $dir );
        if( $real_dir === false ) return $files;
        
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS ),
            RecursiveIteratorIterator::SELF_FIRST
        );
        $iterator->setMaxDepth( $max_depth );
        
        foreach( $iterator as $file ) {
            if( ! $file->isFile() || $file->getExtension() !== 'php' ) continue;
            
            // Ensure file is actually within the plugin directory (prevent symlink escapes)
            $real_path = realpath( $file->getPathname() );
            if( $real_path === false || strpos( $real_path, $real_dir ) !== 0 ) continue;
            
            $files[] = $file->getPathname();
        }
        
        return $files;
    }
    
    /**
     * Mark an addon as tampered in the options
     */
    private function mark_addon_tampered( string $plugin_slug, array $files, string $reason = 'tampered' ): void {
        $tampered = get_option( $this->tampered_option, [] );
        // Don't overwrite detected_at if already flagged (preserve grace period start)
        if( isset( $tampered[ $plugin_slug ] ) ) {
            $tampered[ $plugin_slug ]['files']  = $files;
            $tampered[ $plugin_slug ]['reason'] = $reason;
        } else {
            $tampered[ $plugin_slug ] = [
                'files'       => $files,
                'reason'      => $reason,
                'detected_at' => current_time( 'mysql' ),
            ];
        }
        update_option( $this->tampered_option, $tampered );
    }
    
    /**
     * Check if an addon has a legacy license from the old gVectors license system.
     * Results are cached locally and revalidated daily to avoid repeated API calls.
     *
     * Returns cached legacy license data or false if no legacy license.
     */
    private function check_legacy_license( string $plugin_slug ): array {
        $cached = $this->get_cached_legacy_license( $plugin_slug );
        if( $cached !== false ) return $cached;
        
        $response = $this->licenseService->apiService->check_legacy_license( $plugin_slug );
        
        if( ! empty( $response['success'] ) && ! empty( $response['data'] ) ) {
            return $this->save_cached_legacy_license( $plugin_slug, self::legacy_result_from_api( $response['data'] ) );
        }
        
        // API call failed — keep the last known answer, or record "unknown" (callers never flag on it).
        // Either way retry in an hour instead of hammering the server on every check.
        $all_legacy = get_option( $this->legacy_licenses_option, [] );
        $known      = $all_legacy[ $plugin_slug ] ?? [
            'has_license'  => false,
            'unknown'      => true,
            'status'       => '',
            'expired'      => false,
            'expired_time' => 0,
        ];
        $known['last_checked']      = time() - $this->config->get_legacy_check_period() + HOUR_IN_SECONDS;
        $all_legacy[ $plugin_slug ] = $known;
        update_option( $this->legacy_licenses_option, $all_legacy );
        
        return $known;
    }
    
    /**
     * Normalize a proxy legacy-check result (single or batch entry) into the local cache format.
     */
    private static function legacy_result_from_api( array $data ): array {
        return [
            'has_license'  => ! empty( $data['has_legacy_license'] ),
            'status'       => $data['status'] ?? '',
            'expired'      => ! empty( $data['expired'] ),
            'expired_time' => isset( $data['expired_time'] ) ? (int) $data['expired_time'] : 0,
            'last_checked' => time(),
        ];
    }

    /**
     * Merge a fresh legacy-check result into the cached one. Legitimacy is sticky: once a legacy license
     * was confirmed for this site, a later negative answer never revokes it — the legacy database is a
     * frozen snapshot, so a negative can only come from a server-side problem. forget_addon() (addon
     * deleted) is the only way to drop it.
     */
    private static function merge_legacy_result( array $previous, array $fresh ): array {
        if( empty( $fresh['has_license'] ) && ! empty( $previous['has_license'] ) ) {
            $previous['last_checked'] = $fresh['last_checked'] ?? time();
        
            return $previous;
        }
        
        return $fresh;
    }
    
    /**
     * Get cached legacy license data for a slug.
     * Returns the cached array or false if not cached or stale.
     */
    private function get_cached_legacy_license( string $plugin_slug ) {
        $all_legacy = get_option( $this->legacy_licenses_option, [] );
        if( ! isset( $all_legacy[ $plugin_slug ] ) ) return false;
        
        $cached = $all_legacy[ $plugin_slug ];
        $last   = isset( $cached['last_checked'] ) ? (int) $cached['last_checked'] : 0;
        
        // Stale if older than LEGACY_CHECK_PERIOD
        if( ( time() - $last ) > $this->config->get_legacy_check_period() ) return false;
        
        return $cached;
    }
    
    // ==========================================
    // Activation Gate
    // ==========================================
    
    /**
     * Save a legacy license check result to the persistent cache (see merge_legacy_result()) and return what was stored.
     */
    private function save_cached_legacy_license( string $plugin_slug, array $data ): array {
        $all_legacy                 = get_option( $this->legacy_licenses_option, [] );
        $all_legacy[ $plugin_slug ] = self::merge_legacy_result( $all_legacy[ $plugin_slug ] ?? [], $data );
        update_option( $this->legacy_licenses_option, $all_legacy );
        
        return $all_legacy[ $plugin_slug ];
    }
    
    // ==========================================
    // Signature & Piracy Verification
    // ==========================================
    
    /**
     * Clear tamper flag for an addon
     *
     * @param bool $restore The addon now verifies: re-activate it if the tamper check had deactivated it
     *                      (e.g. an old-store license that wasn't recognized before)
     */
    private function clear_tamper_flag( string $plugin_slug, bool $restore = false ): void {
        $tampered = get_option( $this->tampered_option, [] );
        if( isset( $tampered[ $plugin_slug ] ) ) {
            $deactivated = ! empty( $tampered[ $plugin_slug ]['deactivated_at'] );
            unset( $tampered[ $plugin_slug ] );
            update_option( $this->tampered_option, $tampered );
            if( $restore && $deactivated ) $this->reactivate_addon( $plugin_slug );
        }
        
        // Also clear the seen flag
        $seen = get_option( $this->tamper_dismissed_option, [] );
        if( isset( $seen[ $plugin_slug ] ) ) {
            unset( $seen[ $plugin_slug ] );
            update_option( $this->tamper_dismissed_option, $seen );
        }
    }
    
    /**
     * Re-activate an addon the tamper check had deactivated but that now verifies.
     * Activated silently (the activation gate would wp_die() in cron on its own checks), then its own
     * activation hook runs — deactivating it ran the deactivation hook. Skipped while a plugin
     * activation is in progress: WordPress is activating it right now (nesting would duplicate it).
     */
    private function reactivate_addon( string $plugin_slug ): void {
        if( doing_action( 'activate_plugin' ) ) return;
        if( ! function_exists( 'activate_plugin' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        
        $plugin_file = $this->get_installed_plugin_file( $plugin_slug );
        if( ! $plugin_file || is_plugin_active( $plugin_file ) ) return;
        
        // A WP_Error for unexpected output still leaves the plugin active — check the result, not the return value
        activate_plugin( $plugin_file, '', false, true );
        if( ! is_plugin_active( $plugin_file ) ) return;
        do_action( 'activate_' . $plugin_file, false );
    }
    
    /**
     * Track legacy-licensed addons that have expired licenses for admin notice.
     */
    private function update_legacy_notice( string $plugin_slug, array $legacy_data ): void {
        $notices = get_option( $this->legacy_notice_option, [] );
        
        if( ! empty( $legacy_data['expired'] ) ) {
            $plugin_file = $this->get_installed_plugin_file( $plugin_slug );
            $plugin_name = $plugin_slug;
            if( $plugin_file ) {
                $plugin_data = get_plugin_data( WP_PLUGIN_DIR . '/' . $plugin_file, false, false );
                $plugin_name = $plugin_data['Name'] ?? $plugin_slug;
            }
            $notices[ $plugin_slug ] = [
                'plugin_name'  => $plugin_name,
                'status'       => 'expired',
                'expired_time' => $legacy_data['expired_time'] ?? 0,
            ];
        } else {
            // Active legacy license — remove any notice
            unset( $notices[ $plugin_slug ] );
        }
        
        update_option( $this->legacy_notice_option, $notices );
    }
    
    /**
     * Verify that PHP files contain valid embedded signature headers.
     * Checks both @addon-signature (HMAC hash) and @addon-domain (base64 site URL).
     * Validates the domain hash matches this site and the signature hash matches the manifest.
     */
    private function verify_php_header_signatures( string $plugin_slug, array $manifest ): string {
        $plugin_dir     = WP_PLUGIN_DIR . '/' . $plugin_slug;
        $site_domain    = LicenseModule::get_site_domain();
        $missing_sigs   = [];
        $invalid_domain = [];
        $invalid_hash   = [];
        
        foreach( $manifest as $relative_path => $info ) {
            if( strpos( $relative_path, '..' ) !== false || strpos( $relative_path, '/' ) === 0 ) continue;
            $file_path = $plugin_dir . '/' . $relative_path;
            if( ! file_exists( $file_path ) ) continue;
            if( pathinfo( $file_path, PATHINFO_EXTENSION ) !== 'php' ) continue;
            
            $header = file_get_contents( $file_path, false, null, 0, 4096 );
            if( $header === false ) continue;
            
            // Extract @addon-signature hash
            if( ! preg_match( '/\/\*\s*@addon-signature\s+([a-f0-9]{64})\s*\*\//', $header, $sig_match ) ) {
                $missing_sigs[] = $relative_path . ' (missing @addon-signature header)';
                continue;
            }
            
            // Extract @addon-domain base64-encoded site URL
            if( ! preg_match( '/\/\*\s*@addon-domain\s+([A-Za-z0-9+\/=]+)\s*\*\//', $header, $domain_match ) ) {
                $missing_sigs[] = $relative_path . ' (missing @addon-domain header)';
                continue;
            }
            
            // Validate domain matched this site
            $signed_domain = base64_decode( $domain_match[1] );
            if( $signed_domain === false ) {
                $invalid_domain[] = $relative_path . ' (corrupted domain encoding)';
                continue;
            }
            if( LicenseModule::normalize_domain( $signed_domain ) !== LicenseModule::normalize_domain( $site_domain ) ) {
                $invalid_domain[] = $relative_path . ' (domain: ' . $signed_domain . ' vs ' . $site_domain . ')';
                continue;
            }
            
            // Validate signature hash matches the one stored in manifest
            if( ! empty( $info['signature'] ) && $sig_match[1] !== $info['signature'] ) {
                $invalid_hash[] = $relative_path . ' (signature hash mismatch)';
            }
        }
        
        if( ! empty( $missing_sigs ) ) {
            $this->mark_addon_tampered( $plugin_slug, $missing_sigs, 'no_signatures' );
            
            return 'no_signatures';
        }
        
        if( ! empty( $invalid_domain ) ) {
            $this->mark_addon_tampered( $plugin_slug, $invalid_domain, 'domain_mismatch' );
            
            return 'domain_mismatch';
        }
        
        if( ! empty( $invalid_hash ) ) {
            $this->mark_addon_tampered( $plugin_slug, $invalid_hash );
            
            return 'tampered';
        }
        
        return 'valid';
    }
    
    /**
     * Activate an installed addon
     */
    /**
     * The Addons page switches on and off only what the store sells: an installed plugin that is a store
     * addon this host manages. Any other plugin, a host plugin, and an addon that is active for the whole
     * network belong to WordPress's own Plugins screens.
     *
     * @return string '' when the plugin may be toggled from the Addons page, otherwise the reason it may not
     */
    private function addon_toggle_error( string $plugin_file ): string {
        if( ! function_exists( 'get_plugins' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        
        $slug = dirname( $plugin_file );
        // A license held here names a store product by itself, also one added to the store after the
        // addon list was last fetched; without a license the store's list decides
        $store_addon = $slug !== '.' && ! $this->is_host_plugin( $slug )
                       && ( $this->addon_has_license( $slug ) || ( $this->is_known_addon( $slug ) && $this->manages_addon( $slug ) ) );
        if( ! $store_addon || ! isset( get_plugins()[ $plugin_file ] ) ) {
            return __( 'Only addons from the gVectors store can be managed here. Use the Plugins page for other plugins.', 'gvectors' );
        }
        
        if( is_multisite() && is_plugin_active_for_network( $plugin_file ) ) {
            return __( 'This addon is active for the whole network. Manage it on the network Plugins page.', 'gvectors' );
        }
        
        return '';
    }
    
    public function activate( string $plugin_file ): array {
        if( ! current_user_can( 'activate_plugins' ) ) {
            return [ 'success' => false, 'error' => __( 'Permission denied', 'gvectors' ) ];
        }
        
        $error = $this->addon_toggle_error( $plugin_file );
        if( $error !== '' ) return [ 'success' => false, 'error' => $error ];
        
        // WordPress's own per-plugin rule (on a network: site admins only when the network lets them manage plugins)
        if( ! current_user_can( 'activate_plugin', $plugin_file ) ) {
            return [ 'success' => false, 'error' => __( 'Permission denied', 'gvectors' ) ];
        }
        
        // On the current site only, never for a whole network
        $result = activate_plugin( $plugin_file, '', false );
        
        if( is_wp_error( $result ) ) {
            return [ 'success' => false, 'error' => $result->get_error_message() ];
        }
        
        return [ 'success' => true, 'message' => __( 'Addon activated successfully', 'gvectors' ) ];
    }
    
    /**
     * Deactivate an addon
     */
    public function deactivate_addon( string $plugin_file ): array {
        if( ! current_user_can( 'activate_plugins' ) ) {
            return [ 'success' => false, 'error' => __( 'Permission denied', 'gvectors' ) ];
        }
        
        $error = $this->addon_toggle_error( $plugin_file );
        if( $error !== '' ) return [ 'success' => false, 'error' => $error ];
        
        if( ! current_user_can( 'deactivate_plugin', $plugin_file ) ) {
            return [ 'success' => false, 'error' => __( 'Permission denied', 'gvectors' ) ];
        }
        
        // On the current site only, never for a whole network
        deactivate_plugins( $plugin_file, false, false );
        
        return [ 'success' => true, 'message' => __( 'Addon deactivated successfully', 'gvectors' ) ];
    }
    
    // ==========================================
    // Legacy License Checking (old gVectors system)
    // ==========================================
    
    /**
     * Does this site use the gVectors store (a license, a checkout, an installed store addon)?
     * Without that the update check, the plugin details popup and the update cache refresh do nothing,
     * and no background request is sent to the store — see LicenseModule::has_store_footprint().
     */
    private function has_store_footprint(): bool {
        return LicenseModule::has_store_footprint( $this->config->get_core_plugin_slug() );
    }

    /**
     * Is the host plugin active for the whole network (not activated site by site)?
     */
    private function host_is_network_active(): bool {
        if( ! is_multisite() ) return false;
        
        $prefix = $this->config->get_core_plugin_slug() . '/';
        foreach( array_keys( (array) get_site_option( 'active_sitewide_plugins', [] ) ) as $plugin_file ) {
            if( strpos( (string) $plugin_file, $prefix ) === 0 ) return true;
        }
        
        return false;
    }
    
    /**
     * Does the current site hold a license of its own: a usable license, or a confirmed old-store license?
     */
    private function holds_licenses(): bool {
        foreach( $this->licenseService->get_all() as $license ) {
            if( is_array( $license ) && ! empty( $license['license_key'] ) && LicenseService::is_usable( $license ) ) return true;
        }
        
        $legacy = get_option( $this->legacy_licenses_option, [] );
        foreach( is_array( $legacy ) ? $legacy : [] as $row ) {
            if( ! empty( $row['has_license'] ) ) return true;
        }
        
        return false;
    }
    
    /**
     * On a multisite network the plugin files and WordPress's update list are shared by every site, while
     * licenses belong to the site they were activated on. When the host plugin is active for the whole
     * network, a site that holds no license of its own leaves the shared work to the main site: it runs no
     * integrity scan, shows no license notices, switches nothing off, and uses the main site's licenses
     * when WordPress builds the update list or activates an addon.
     *
     * A site that holds licenses, and every site of a network where the host plugin is activated site by
     * site, works on its own exactly like a single site.
     */
    private function defers_to_main_site(): bool {
        return is_multisite() && ! is_main_site() && $this->host_is_network_active() && ! $this->holds_licenses();
    }
    
    public function check_for_updates( $transient ) {
        if( empty( $transient->checked ) ) return $transient;
        
        // The update list belongs to the whole network: a site without licenses of its own builds the offers
        // from the main site's licenses, so the list is the same whichever site triggers the check
        if( $this->defers_to_main_site() ) {
            switch_to_blog( get_main_site_id() );
            try {
                return $this->check_for_updates( $transient );
            } finally {
                restore_current_blog();
            }
        }

        // No gVectors store product on this site: nothing to offer, WordPress's update data stays as it is
        if( ! $this->has_store_footprint() ) return $transient;
        
        $licenses = $this->licenseService->get_all();
        
        // Clear cached addon data only once per request, so we fetch fresh version info without DDOSing the server
        if( ! $this->update_check_done ) {
            delete_transient( $this->all_addons_transient_name );
            $this->update_check_done = true;
        }
        
        // Fetch all addon info from proxy server (version, requires, tested, etc.)
        $proxy_addons = $this->get_proxy_addons_map();
        if( empty( $proxy_addons ) ) return $transient;
        
        $site_domain = LicenseModule::get_site_domain();
        
        // Track which plugin files already got a licensed update (so we don't override with unlicensed)
        $licensed_plugin_files = [];
        
        if( ! empty( $licenses ) ) {
            foreach( $licenses as $product_id => $license ) {
                if( empty( $license['license_key'] ) ) continue;
                
                // Only active/trial licenses get updates - expired licenses do NOT
                if( ! in_array( $license['status'], [ 'active', 'trial' ], true ) ) continue;
                
                // Verify license is activated for this specific domain
                if( ! empty( $site_domain ) ) {
                    $activated_site = $license['site_domain'] ?? '';
                    if( ! empty( $activated_site ) && LicenseModule::normalize_domain( $activated_site ) !== LicenseModule::normalize_domain( $site_domain ) ) {
                        continue;
                    }
                }
                
                // Check expiry date - do not offer updates for expired licenses
                $expires_ts = ! empty( $license['expires_at'] ) ? strtotime( $license['expires_at'] ) : false;
                if( $expires_ts !== false && $expires_ts < time() ) {
                    continue;
                }
                
                $plugin_slug = $license['plugin_slug'] ?? '';
                if( empty( $plugin_slug ) || $this->is_host_plugin( $plugin_slug ) ) continue;
                
                $plugin_file = $this->get_installed_plugin_file( $plugin_slug );
                if( ! $plugin_file ) continue;
                
                $current_version = $transient->checked[ $plugin_file ] ?? '0.0.0';
                
                // Use proxy server version (from addon file header) instead of local options
                $proxy_info     = $proxy_addons[ $plugin_slug ] ?? [];
                $latest_version = ! empty( $proxy_info['version'] ) ? $proxy_info['version'] : '';
                
                if( $latest_version && version_compare( $latest_version, $current_version, '>' ) ) {
                    $update              = new stdClass();
                    $update->slug        = $plugin_slug;
                    $update->plugin      = $plugin_file;
                    $update->new_version = $latest_version;
                    $update->url         = ! empty( $proxy_info['plugin_uri'] ) ? $proxy_info['plugin_uri'] : '';
                    
                    // The saved link names the product only: it tells the download handler which update this
                    // is. The license key and the site identity go to the store when the download starts, and
                    // not in a URL — see download_update_package()
                    $update->package = $this->update_package_url( (string) $product_id );
                    
                    $update->icons        = ! empty( $proxy_info['logo'] ) ? [ '1x' => $proxy_info['logo'], '2x' => $proxy_info['logo'] ] : [];
                    $update->banners      = [];
                    $update->tested       = ! empty( $proxy_info['tested'] ) ? $proxy_info['tested'] : '';
                    $update->requires     = ! empty( $proxy_info['requires'] ) ? $proxy_info['requires'] : '';
                    $update->requires_php = ! empty( $proxy_info['requires_php'] ) ? $proxy_info['requires_php'] : '';
                    
                    $transient->response[ $plugin_file ] = $update;
                    $licensed_plugin_files[]             = $plugin_file;
                }
            }
        }
        
        // Also check installed addons with an active (non-expired) legacy license.
        // These users purchased before the new Paddle system and still deserve updates.
        $all_legacy = get_option( $this->legacy_licenses_option, [] );
        if( ! empty( $all_legacy ) ) {
            foreach( $all_legacy as $plugin_slug => $legacy ) {
                // Only active, non-expired legacy licenses get updates
                if( empty( $legacy['has_license'] ) || ! empty( $legacy['expired'] ) ) continue;
                
                $plugin_file = $this->get_installed_plugin_file( $plugin_slug );
                if( ! $plugin_file ) continue;
                
                // Skip if already handled by a new Paddle license above
                if( in_array( $plugin_file, $licensed_plugin_files, true ) ) continue;
                
                // Only process known gVectors addons from the proxy
                if( ! isset( $proxy_addons[ $plugin_slug ] ) ) continue;

                // Licensed via / belongs to another host plugin — its instance builds this addon's update entry
                if( ! $this->manages_addon( $plugin_slug ) ) continue;
                
                // Migrate legacy license to new system eagerly — even without a pending update.
                // On success, save() stores the license in gvectors_licenses so the Paddle loop
                // handles this slug on the next check_for_updates() call.
                $migrated = $this->maybe_migrate_legacy_license( $plugin_slug );
                
                $proxy_info      = $proxy_addons[ $plugin_slug ];
                $latest_version  = ! empty( $proxy_info['version'] ) ? $proxy_info['version'] : '';
                $current_version = $transient->checked[ $plugin_file ] ?? '0.0.0';
                
                if( $latest_version && version_compare( $latest_version, $current_version, '>' ) ) {
                    $update              = new stdClass();
                    $update->slug        = $plugin_slug;
                    $update->plugin      = $plugin_file;
                    $update->new_version = $latest_version;
                    $update->url         = ! empty( $proxy_info['plugin_uri'] ) ? $proxy_info['plugin_uri'] : '';
                    if( $migrated && ! empty( $migrated['license_key'] ) ) {
                        $update->package = $this->update_package_url( (string) $migrated['product_id'] );
                    } else {
                        $update->package = $this->legacy_update_package_url( (string) $plugin_slug );
                    }
                    
                    $update->icons        = ! empty( $proxy_info['logo'] ) ? [ '1x' => $proxy_info['logo'], '2x' => $proxy_info['logo'] ] : [];
                    $update->banners      = [];
                    $update->tested       = ! empty( $proxy_info['tested'] ) ? $proxy_info['tested'] : '';
                    $update->requires     = ! empty( $proxy_info['requires'] ) ? $proxy_info['requires'] : '';
                    $update->requires_php = ! empty( $proxy_info['requires_php'] ) ? $proxy_info['requires_php'] : '';
                    
                    $transient->response[ $plugin_file ] = $update;
                    $licensed_plugin_files[]             = $plugin_file;
                }
            }
        }
        
        // Also check installed addons that have a new version but NO active license
        // Show them as available updates but with empty package (download blocked)
        if( ! function_exists( 'get_plugins' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $all_plugins = get_plugins();
        
        // Batch-check legacy license status for any installed gVectors addon slugs
        // that are not yet in the local cache (e.g. first run before cron has executed).
        // This prevents showing "Automatic update is unavailable" for legitimate legacy users.
        $uncached_slugs = [];
        foreach( $all_plugins as $_pf => $_pd ) {
            if( in_array( $_pf, $licensed_plugin_files, true ) ) continue;
            $_slug = dirname( $_pf );
            // Store addons only (host plugins are never in the proxy map)
            if( $_slug === '.' || ! isset( $proxy_addons[ $_slug ] ) ) continue;
            if( ! $this->manages_addon( $_slug ) ) continue;
            if( ! isset( $all_legacy[ $_slug ] ) ) $uncached_slugs[] = $_slug;
        }
        if( ! empty( $uncached_slugs ) ) {
            $this->check_legacy_licenses_batch( array_unique( $uncached_slugs ) );
            $all_legacy = get_option( $this->legacy_licenses_option, [] );
            // Apply legacy download URLs for newly-discovered active licenses
            foreach( $uncached_slugs as $_slug ) {
                $_legacy = $all_legacy[ $_slug ] ?? [];
                if( empty( $_legacy['has_license'] ) || ! empty( $_legacy['expired'] ) ) continue;
                $_plugin_file = $this->get_installed_plugin_file( $_slug );
                if( ! $_plugin_file || in_array( $_plugin_file, $licensed_plugin_files, true ) ) continue;
                if( ! isset( $proxy_addons[ $_slug ] ) ) continue;
                // Migrate eagerly — even without a pending update
                $_migrated = $this->maybe_migrate_legacy_license( $_slug );
                $_proxy    = $proxy_addons[ $_slug ];
                $_latest   = $_proxy['version'] ?? '';
                $_current  = $transient->checked[ $_plugin_file ] ?? '0.0.0';
                if( ! $_latest || ! version_compare( $_latest, $_current, '>' ) ) continue;
                $_update              = new stdClass();
                $_update->slug        = $_slug;
                $_update->plugin      = $_plugin_file;
                $_update->new_version = $_latest;
                $_update->url         = $_proxy['plugin_uri'] ?? '';
                if( $_migrated && ! empty( $_migrated['license_key'] ) ) {
                    $_update->package = $this->update_package_url( (string) $_migrated['product_id'] );
                } else {
                    $_update->package = $this->legacy_update_package_url( (string) $_slug );
                }
                $_update->icons                       = ! empty( $_proxy['logo'] ) ? [ '1x' => $_proxy['logo'], '2x' => $_proxy['logo'] ] : [];
                $_update->banners                     = [];
                $_update->tested                      = $_proxy['tested'] ?? '';
                $_update->requires                    = $_proxy['requires'] ?? '';
                $_update->requires_php                = $_proxy['requires_php'] ?? '';
                $transient->response[ $_plugin_file ] = $_update;
                $licensed_plugin_files[]              = $_plugin_file;
            }
        }
        
        foreach( $all_plugins as $plugin_file => $plugin_data ) {
            // Skip if already handled by licensed update above
            if( in_array( $plugin_file, $licensed_plugin_files, true ) ) continue;
            
            $slug = dirname( $plugin_file );
            
            // Only process known gVectors addons from the proxy (host plugins are never in the map)
            if( $slug === '.' || ! isset( $proxy_addons[ $slug ] ) ) continue;

            // Licensed via / belongs to another host plugin — don't overwrite that host's update entry
            if( ! $this->manages_addon( $slug ) ) continue;
            
            $proxy_info      = $proxy_addons[ $slug ];
            $latest_version  = ! empty( $proxy_info['version'] ) ? $proxy_info['version'] : '';
            $current_version = $transient->checked[ $plugin_file ] ?? '0.0.0';
            
            if( $latest_version && version_compare( $latest_version, $current_version, '>' ) ) {
                $update               = new stdClass();
                $update->slug         = $slug;
                $update->plugin       = $plugin_file;
                $update->new_version  = $latest_version;
                $update->url          = ! empty( $proxy_info['plugin_uri'] ) ? $proxy_info['plugin_uri'] : '';
                $update->package      = ''; // Empty package — download blocked without active license
                $update->icons        = ! empty( $proxy_info['logo'] ) ? [ '1x' => $proxy_info['logo'], '2x' => $proxy_info['logo'] ] : [];
                $update->banners      = [];
                $update->tested       = ! empty( $proxy_info['tested'] ) ? $proxy_info['tested'] : '';
                $update->requires     = ! empty( $proxy_info['requires'] ) ? $proxy_info['requires'] : '';
                $update->requires_php = ! empty( $proxy_info['requires_php'] ) ? $proxy_info['requires_php'] : '';
                
                $transient->response[ $plugin_file ] = $update;
            }
        }
        
        // Entitled updates (licensed / legacy-licensed, with a download package) this site can't install
        $entitled = [];
        foreach( array_unique( $licensed_plugin_files ) as $plugin_file ) {
            $update = $transient->response[ $plugin_file ] ?? null;
            if( ! $update || empty( $update->package ) ) continue;
            $entitled[ $update->slug ] = [
                'name'            => ! empty( $all_plugins[ $plugin_file ]['Name'] ) ? $all_plugins[ $plugin_file ]['Name'] : ( $proxy_addons[ $update->slug ]['name'] ?? $update->slug ),
                'current_version' => (string) ( $transient->checked[ $plugin_file ] ?? '' ),
                'new_version'     => (string) $update->new_version,
            ];
        }
        $this->queue_blocked_updates( $entitled );
        
        return $transient;
    }
    
    /**
     * Attempt to migrate an active legacy gVectors license to the new Paddle license system.
     *
     * Calls addon/activate-legacy-license on the proxy server, which creates a row in the
     * new licenses table using the original activation key.  On success the returned data
     * is stored in gvectors_licenses, so from this point forward:
     *   - validate / batch-validate resolve the license from the new table
     *   - check_for_updates() builds an addon/wp-download package URL (not legacy-wp-download)
     *   - downloaded files arrive with a manifest + signed PHP headers
     *   - the addon never re-enters the legacy scan scope (it's in $licensed_slugs)
     *
     * The call is idempotent — running it multiple times is safe.
     * Rate-limited: won't retry for 6 hours after a failure to avoid API spam.
     *
     * @return array|null  [ 'product_id' => ..., 'license_key' => ... ] on success, null on failure
     */
    private function maybe_migrate_legacy_license( string $plugin_slug ): ?array {
        // Rate limit: don't retry within 6 hours after a failure
        $attempt_key = 'gvectors_lgc_mig_' . md5( $plugin_slug );
        if( get_transient( $attempt_key ) ) return null;
        
        $response = $this->licenseService->apiService->activate_legacy_license( $plugin_slug );
        
        if( ! empty( $response['success'] ) && ! empty( $response['data'] ) ) {
            $data       = $response['data'];
            $product_id = $data['product_id'] ?? '';
            if( ! empty( $product_id ) && ! empty( $data['license_key'] ) ) {
                $this->licenseService->save( $product_id, $data );
                
                // Remove slug from legacy caches — it's now a first-class new-system license
                $all_legacy = get_option( $this->legacy_licenses_option, [] );
                if( isset( $all_legacy[ $plugin_slug ] ) ) {
                    unset( $all_legacy[ $plugin_slug ] );
                    update_option( $this->legacy_licenses_option, $all_legacy );
                }
                $notices = get_option( $this->legacy_notice_option, [] );
                if( isset( $notices[ $plugin_slug ] ) ) {
                    unset( $notices[ $plugin_slug ] );
                    update_option( $this->legacy_notice_option, $notices );
                }
                
                return [
                    'product_id'  => $product_id,
                    'license_key' => $data['license_key'],
                ];
            }
        }
        
        // Cache failure to prevent repeated attempts on every page load
        set_transient( $attempt_key, 1, 6 * HOUR_IN_SECONDS );
        
        return null;
    }
    
    /**
     * Batch-check legacy licenses for multiple addon slugs.
     * Populates the local cache for all slugs in one API call (slugs the server didn't return count as negative).
     * When the store can't be reached the cache is left untouched.
     */
    private function check_legacy_licenses_batch( array $plugin_slugs ): void {
        if( empty( $plugin_slugs ) ) return;
        
        $response = $this->licenseService->apiService->check_legacy_licenses_batch( $plugin_slugs );
        
        if( ! empty( $response['success'] ) && ! empty( $response['data']['addons'] ) && is_array( $response['data']['addons'] ) ) {
            $all_legacy = get_option( $this->legacy_licenses_option, [] );
            foreach( $plugin_slugs as $slug ) {
                $data                = $response['data']['addons'][ $slug ] ?? [];
                $all_legacy[ $slug ] = self::merge_legacy_result( $all_legacy[ $slug ] ?? [], self::legacy_result_from_api( is_array( $data ) ? $data : [] ) );
            }
            update_option( $this->legacy_licenses_option, $all_legacy );
        }
    }
    
    /**
     * WordPress's update check (twice-daily wp_update_plugins cron, or the Updates/Plugins screens)
     * found new versions of licensed addons, but this site blocks plugin installs — so neither the
     * auto-updater (disabled outright by DISALLOW_FILE_MODS) nor the Updates screen can install them.
     * The versions are merged into a shared queue and a single cron event hands them to the news
     * module (`gvectors_blocked_updates` → one email per admin, deduped per addon version). Never
     * sends from here: the update check can run during a page load.
     */
    private function queue_blocked_updates( array $updates ): void {
        if( ! $updates || self::site_can_install_plugins() ) return;
        
        $queued = get_option( self::BLOCKED_UPDATES_OPTION, [] );
        $queued = is_array( $queued ) ? $queued : [];
        $merged = array_merge( $queued, $updates );
        if( $merged !== $queued ) {
            update_option( self::BLOCKED_UPDATES_OPTION, $merged, false );
        }
        if( ! wp_next_scheduled( self::BLOCKED_UPDATES_HOOK ) ) {
            wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::BLOCKED_UPDATES_HOOK );
        }
    }
    
    /**
     * Cron: hand the queued blocked updates to the news module (sends the admin emails via wp_mail).
     * Skipped when the site can install plugins again by now — WordPress will just update normally.
     */
    public static function notify_blocked_updates(): void {
        $updates = get_option( self::BLOCKED_UPDATES_OPTION, [] );
        delete_option( self::BLOCKED_UPDATES_OPTION );
        if( ! is_array( $updates ) || ! $updates || self::site_can_install_plugins() ) return;
        
        do_action( 'gvectors_blocked_updates', $updates );
    }
    
    /**
     * Update link for a licensed addon, as saved in WordPress's update list and printed on the Updates
     * screen: it names the product only, never the license key or the site token.
     */
    private function update_package_url( string $product_id ): string {
        return add_query_arg( [ 'product_id' => $product_id ], trailingslashit( $this->config->get_proxy_server_url() ) . 'addon/wp-download' );
    }
    
    /**
     * The same for an addon covered by an old-store license that hasn't been migrated yet.
     */
    private function legacy_update_package_url( string $plugin_slug ): string {
        return add_query_arg( [ 'plugin_slug' => $plugin_slug ], trailingslashit( $this->config->get_proxy_server_url() ) . 'addon/legacy-wp-download' );
    }
    
    /**
     * Download an addon update. The saved link names only the product, so the license key and the site
     * token are never stored in WordPress's update list and never printed on the Updates screen. They don't
     * travel in a URL here either: the store is asked for a one-time download link the way the Install
     * button asks (ApiService: the site identity in the request headers, the key in the request body), and
     * the file is then downloaded from that link.
     *
     * @param string $package   The saved update link (already checked to point at the store)
     * @param bool   $is_legacy An old-store license: the store finds it by plugin slug and site
     * @param array  $parsed    The link's query arguments
     * @param mixed  $upgrader  The running WP_Upgrader, when WordPress passed it
     *
     * @return string|WP_Error Path of the downloaded ZIP, or the error WordPress should show
     */
    private function download_update_package( string $package, bool $is_legacy, array $parsed, $upgrader ) {
        $product_id = (string) ( $parsed['product_id'] ?? '' );
        $license    = [];
        if( ! $is_legacy ) {
            $license = $this->licenseService->get( $product_id );
            if( empty( $license['license_key'] ) ) {
                return new WP_Error( 'gvectors_no_license', __( 'No active license for this product', 'gvectors' ) );
            }
        }
        
        // What WordPress itself prints before a download, with the link as it was saved
        if( is_object( $upgrader ) && isset( $upgrader->skin ) && is_object( $upgrader->skin ) && method_exists( $upgrader->skin, 'feedback' ) ) {
            $upgrader->skin->feedback( 'downloading_package', $package );
        }
        
        $failed = static function( string $reason ) use ( $upgrader ): WP_Error {
            $message = ( is_object( $upgrader ) && ! empty( $upgrader->strings['download_failed'] ) ) ? $upgrader->strings['download_failed'] : __( 'Download failed.', 'gvectors' );
            
            return new WP_Error( 'download_failed', $message, $reason );
        };
        
        $api      = $this->licenseService->apiService;
        $response = $is_legacy
            ? $api->get_legacy_addon_download_url( self::sanitize_slug( $parsed['plugin_slug'] ?? '' ) )
            : $api->get_addon_download_url( $product_id, (string) $license['license_key'], true );
        
        if( ! empty( $response['success'] ) && ! empty( $response['data']['download_url'] ) ) {
            $url = add_query_arg( 'site_domain', rawurlencode( LicenseModule::get_site_domain() ), (string) $response['data']['download_url'] );
        } elseif( $is_legacy && ( 404 === ( $response['code'] ?? 0 ) || 'no_store_footprint' === ( $response['reason'] ?? '' ) ) ) {
            // The store doesn't have the link endpoint for old-store licenses yet (404), or this host plugin
            // itself has no store product and its requests stay silent (another host plugin on the site built
            // this update). The store's download address for these licenses takes the site identity in the URL
            $url = add_query_arg( [ 'site_domain' => LicenseModule::get_site_domain(), 'site_token' => LicenseModule::get_site_token() ], $package );
        } else {
            // The store's own words when it gave any ("License has expired"), next to WordPress's "Download failed."
            $reason = $response['data']['error'] ?? ( $response['error'] ?? '' );
            
            return $failed( is_string( $reason ) ? $reason : '' );
        }
        
        if( ! function_exists( 'download_url' ) ) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        $file = download_url( $url, 300 );
        
        return is_wp_error( $file ) ? $failed( $file->get_error_message() ) : $file;
    }
    
    /**
     * Intercept WordPress updater package downloads of store addons: a tampered addon is refused with a
     * visible error, any other gets its package downloaded here — see download_update_package().
     * This hooks into 'upgrader_pre_download' so the user sees a clear message in the update UI.
     * A link saved by an older version (it carries the license key) is left to WordPress, which downloads it
     * from the store's addon/wp-download endpoint as before.
     */
    public function block_tampered_update_download( $reply, $package, $upgrader = null ) {
        if( is_wp_error( $reply ) || ! is_string( $package ) ) return $reply;
        
        // Intercept our own addon download URLs (both regular and legacy-wp-download endpoints)
        $is_regular = strpos( $package, 'addon/wp-download' ) !== false;
        $is_legacy  = strpos( $package, 'addon/legacy-wp-download' ) !== false;
        if( ! $is_regular && ! $is_legacy ) return $reply;
        
        $parsed = [];
        parse_str( wp_parse_url( $package, PHP_URL_QUERY ) ?: '', $parsed );
        
        if( $is_legacy ) {
            // Legacy download — plugin_slug is a direct query param
            $plugin_slug = self::sanitize_slug( $parsed['plugin_slug'] ?? '' );
        } else {
            // Regular download — resolve plugin_slug via product_id
            $product_id = $parsed['product_id'] ?? '';
            if( empty( $product_id ) ) return $reply;
            $license     = $this->licenseService->get( $product_id );
            $plugin_slug = $license['plugin_slug'] ?? '';
        }
        
        if( $plugin_slug && $this->is_addon_tampered( $plugin_slug ) ) {
            return new WP_Error(
                'tampered_addon',
                __(
                    'This addon cannot be updated because its files have been modified or are not original. To resolve this, open the gVectors Addons page and click "Reinstall Addon" for this addon (your license must be active): its files are replaced with a clean copy and everything works normally again.',
                    'gvectors'
                )
            );
        }
        
        // Another filter already took over this download
        if( $reply !== false ) return $reply;
        
        // A link saved before this version still carries the key: WordPress downloads it as it always did
        if( isset( $parsed['license_key'] ) || isset( $parsed['site_token'] ) ) return $reply;
        
        // The key and the token go to the store only: the link must point at the store's own endpoint
        $endpoint = trailingslashit( $this->config->get_proxy_server_url() ) . ( $is_legacy ? 'addon/legacy-wp-download' : 'addon/wp-download' );
        if( strpos( $package, $endpoint . '?' ) !== 0 ) return $reply;
        
        // A product another gVectors host plugin on this site holds the license for: that host's handler
        // does the download. With no license on any host, download_update_package() says so.
        if( ! $is_legacy && empty( $license['license_key'] ) && $this->product_licensed_by_other_host( (string) $product_id ) ) return $reply;
        
        return $this->download_update_package( $package, $is_legacy, $parsed, $upgrader );
    }
    
    /**
     * Get addon status: 'not_installed', 'installed', 'active'
     */
    public function get_status( string $plugin_slug ): string {
        if( ! $this->is_installed( $plugin_slug ) ) return 'not_installed';
        if( $this->is_active( $plugin_slug ) ) return 'active';
        
        return 'installed';
    }
    
    /**
     * Check if an addon is installed
     */
    public function is_installed( string $plugin_slug ): bool {
        return ! empty( $this->get_installed_plugin_file( $plugin_slug ) );
    }
    
    /**
     * Check if an addon is active
     */
    public function is_active( string $plugin_slug ): bool {
        $file = $this->get_installed_plugin_file( $plugin_slug );
        if( empty( $file ) ) return false;
        
        return is_plugin_active( $file );
    }
    
    /**
     * Intercept plugin activation. If the plugin is a known gVectors addon,
     * run full validity checks (license, signatures, domain, nulled patterns).
     * Block activation with wp_die() if any check fails.
     */
    public function validate_on_activation( string $plugin_file ): void {
        $slug = dirname( $plugin_file );
        if( $slug === '.' || $this->is_host_plugin( $slug ) ) return;
        
        // A network site without licenses of its own: the main site's licenses decide
        if( $this->defers_to_main_site() ) {
            switch_to_blog( get_main_site_id() );
            try {
                $this->validate_on_activation( $plugin_file );
            } finally {
                restore_current_blog();
            }
            
            return;
        }
        
        // Skip all checks on development/local/staging environments
        if( LicenseModule::is_development_site() ) return;
        
        // Check if this is an addon from the gVectors store list
        if( ! $this->is_known_addon( $slug ) ) return;

        // Licensed via / belongs to another host plugin (e.g. wpDiscuz) — that host's activation gate validates it
        if( ! $this->manages_addon( $slug ) ) return;

        $reasons = [];

        // 1) License check — new Paddle license OR legacy gVectors license
        $has_new_license    = $this->addon_has_license( $slug );
        $has_legacy_license = false;
        if( ! $has_new_license ) {
            $has_legacy_license = $this->has_legacy_license( $slug );
        }
        if( ! $has_new_license && ! $has_legacy_license ) {
            $reasons[] = __( 'No valid license found for this addon on this site.', 'gvectors' );
        }
        
        // 2) Signature & integrity checks. They always run, so a copy that fails them is flagged and gets its
        // notice; but only a copy without a license is refused. A licensed copy is activated and its notice
        // offers "Reinstall Addon". Licensed means confirmed here: while the store can't be asked about an
        // old-store license (unknown), the license reason above stays open, but bad files are still refused.
        $sig_result = $this->verify_addon_signatures( $slug );
        if( $sig_result !== 'valid' && $sig_result !== 'legacy_valid' && ! $this->is_licensed_copy( $slug ) ) {
            $reasons[] = self::signature_failure_reason( $sig_result );
        }
        
        if( ! empty( $reasons ) ) {
            // Store a transient so we can show an admin notice on redirect back
            set_transient( 'gvectors_activation_blocked_' . $slug, $reasons, 60 );
            
            wp_die(
                '<h2>' . esc_html__( 'gVectors Addon Activation Blocked', 'gvectors' ) . '</h2>'
                . '<p><strong>' . esc_html( $slug ) . '</strong></p>'
                . '<ul><li>' . implode( '</li><li>', array_map( 'esc_html', $reasons ) ) . '</li></ul>'
                . '<p>' . esc_html__( 'Please install a valid licensed copy from the gVectors Store Addons dashboard.', 'gvectors' ) . '</p>',
                esc_html__( 'Activation Blocked', 'gvectors' ),
                [ 'back_link' => true ]
            );
        }
    }
    
    /**
     * Human-readable reason for a failed verify_addon_signatures() result
     */
    private static function signature_failure_reason( string $sig_result ): string {
        $labels = [
            'no_manifest'     => __( 'No license was found for this copy on this site. If you bought it on our old gVectors store, enter your old license key on the Addons page to link it to this site.', 'gvectors' ),
            'tampered'        => __( 'File integrity check failed — one or more addon files have been modified.', 'gvectors' ),
            'domain_mismatch' => __( 'Domain mismatch — this addon copy is signed for a different website.', 'gvectors' ),
            'no_signatures'   => __( 'Missing PHP header signatures — addon files lack required security headers.', 'gvectors' ),
            'patched'         => __( 'Nulled/patched code detected — this addon appears to be a pirated copy.', 'gvectors' ),
        ];
        
        return $labels[ $sig_result ] ?? __( 'Addon verification failed.', 'gvectors' );
    }
    
    /**
     * Check if a plugin slug is a gVectors store addon — decided only by the store server's addon list,
     * never by the plugin's name (e.g. "forums-censure-pro" is recognized just like "wpforo-polls").
     * When no store list has ever been fetched, nothing is treated as an addon (fail open).
     *
     * @param bool $allow_remote false = never make an HTTP request (for page-load paths like admin_init)
     */
    private function is_known_addon( string $plugin_slug, bool $allow_remote = true ): bool {
        if( $plugin_slug === '' || $this->is_host_plugin( $plugin_slug ) ) return false;
        
        return isset( $this->get_store_addons( $allow_remote )[ $plugin_slug ] );
    }
    
    /**
     * Check if an addon slug has an associated license (local) or is a known addon from proxy.
     */
    private function addon_has_license( string $plugin_slug ): bool {
        $licenses = $this->licenseService->get_all();
        foreach( $licenses as $license ) {
            // A refunded or invalid license is kept only to show what happened: it licenses nothing
            if( isset( $license['plugin_slug'] ) && $license['plugin_slug'] === $plugin_slug && LicenseService::is_usable( $license ) ) {
                return true;
            }
        }
        
        return false;
    }
    
    /**
     * Does this host hold an active (or trial, not expired) license for the addon?
     */
    private function has_active_license( string $plugin_slug ): bool {
        foreach( $this->licenseService->get_all() as $product_id => $license ) {
            if( ( $license['plugin_slug'] ?? '' ) === $plugin_slug && $this->licenseService->is_active( (string) $product_id ) ) return true;
        }
        
        return false;
    }
    
    /**
     * Quick check: does this addon have a legacy license (from cache)?
     * Returns true if the cached legacy license exists and is valid, or when the store couldn't be
     * asked yet (unknown — fail open, never block a customer on missing data).
     */
    private function has_legacy_license( string $plugin_slug ): bool {
        $legacy = $this->check_legacy_license( $plugin_slug );
        
        return ! empty( $legacy['has_license'] ) || ! empty( $legacy['unknown'] );
    }
    
    /**
     * Verify all installed addons — uses the proxy's full addon list (not just local licenses).
     * Checks every installed plugin that matches a known addon slug from the proxy.
     * Uses a grace period: show FATAL notice first, deactivate after TAMPER_GRACE_DAYS.
     */
    public function verify_all_addon_signatures(): void {
        $this->prune_missing_addons();
        
        // A network site without licenses of its own leaves the scan to the main site, and drops what an
        // earlier version may have flagged here: those flags only said "not licensed on THIS site"
        if( $this->defers_to_main_site() ) {
            if( get_option( $this->tampered_option, [] ) ) update_option( $this->tampered_option, [] );
            if( get_option( $this->tamper_dismissed_option, [] ) ) update_option( $this->tamper_dismissed_option, [] );
            
            return;
        }

        // Skip all checks on development/local/staging environments
        if( LicenseModule::is_development_site() ) return;
        
        // Collect locally licensed plugin slugs
        $licenses       = $this->licenseService->get_all();
        $licensed_slugs = [];
        foreach( $licenses as $product_id => $license ) {
            $slug = $license['plugin_slug'] ?? '';
            if( ! empty( $slug ) && LicenseService::is_usable( $license ) ) $licensed_slugs[] = $slug;
        }
        
        // Scan for installed addons that are known to the proxy but have no license
        $this->scan_unlicensed_addons( $licensed_slugs );
        
        // Verify signatures for all installed plugins that are in the store addon list
        if( ! function_exists( 'get_plugins' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $all_plugins = get_plugins();
        
        foreach( $all_plugins as $file => $data ) {
            $slug = dirname( $file );
            if( $slug === '.' ) continue;
            
            // Check against the store's addon list (host plugins excluded)
            if( ! $this->is_known_addon( $slug ) ) continue;
            if( ! $this->is_installed( $slug ) ) continue;

            // Licensed via / belongs to another host plugin — that host verifies it; drop this host's stale tracking
            if( ! $this->manages_addon( $slug ) ) {
                $this->clear_tamper_flag( $slug );
                $this->clear_legacy_cache( $slug );
                continue;
            }
            
            $result = $this->verify_addon_signatures( $slug );
            if( $result !== 'valid' && $result !== 'legacy_valid' ) {
                $this->maybe_deactivate_tampered( $slug );
            }
        }
    }
    
    /**
     * Right after licenses were activated on the Addons page: re-verify this host's licensed addons that
     * are flagged, so an addon flagged only for lacking a license (e.g. installed from the old store and
     * now linked by its old key) is cleared — and re-activated if the tamper check deactivated it —
     * at once instead of on the next cron run.
     */
    public function reverify_licensed_addons(): void {
        if( LicenseModule::is_development_site() ) return;
        
        $tampered = get_option( $this->tampered_option, [] );
        if( empty( $tampered ) ) return;
        
        foreach( $this->licenseService->get_all() as $license ) {
            $slug = self::sanitize_slug( (string) ( $license['plugin_slug'] ?? '' ) );
            if( $slug === '' || ! isset( $tampered[ $slug ] ) || ! $this->is_installed( $slug ) ) continue;
            $this->verify_addon_signatures( $slug );
        }
    }
    
    /**
     * Scan for installed plugins that are known gVectors addons (from the proxy list) but have no license.
     * These could be pirated copies installed manually, OR legacy-licensed installations.
     * Checks legacy license before flagging as tampered.
     */
    private function scan_unlicensed_addons( array $licensed_slugs ): void {
        if( ! function_exists( 'get_plugins' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        
        $all_plugins = get_plugins();
        
        // Two buckets for unlicensed known addons:
        // - $needs_legacy_check: no manifest → must verify legacy license or flag as tampered
        // - $needs_legacy_refresh: has manifest (updated via legacy-wp-download) → refresh legacy
        //   cache so check_for_updates() keeps offering update packages; no tamper action here
        //   since verify_all_addon_signatures() handles file integrity for manifest-having addons.
        $needs_legacy_check   = [];
        $needs_legacy_refresh = [];
        foreach( $all_plugins as $file => $data ) {
            $slug = dirname( $file );
            if( $slug === '.' ) continue;
            if( ! $this->is_known_addon( $slug ) ) continue;
            if( in_array( $slug, $licensed_slugs, true ) ) continue;
            if( ! $this->manages_addon( $slug ) ) continue;
            if( ! is_plugin_active( $file ) ) continue;
            
            $manifest_file = WP_PLUGIN_DIR . '/' . $slug . '/.addon-signatures.json';
            if( ! file_exists( $manifest_file ) ) {
                $needs_legacy_check[] = $slug;
            } else {
                $needs_legacy_refresh[] = $slug;
            }
        }
        
        // Batch-check legacy licenses for all unlicensed addons in a single API call
        $all_to_check = array_values( array_unique( array_merge( $needs_legacy_check, $needs_legacy_refresh ) ) );
        if( ! empty( $all_to_check ) ) {
            $this->check_legacy_licenses_batch( $all_to_check );
        }
        
        // No-manifest addons: apply tamper/clear logic based on legacy license presence
        foreach( $needs_legacy_check as $slug ) {
            $legacy = $this->get_cached_legacy_license( $slug );
            if( $legacy !== false && ! empty( $legacy['has_license'] ) ) {
                // Legacy licensed — not piracy. Track for admin notice if expired.
                $this->clear_tamper_flag( $slug, true );
                $this->update_legacy_notice( $slug, $legacy );
                
                // Proactively migrate active legacy licenses to the new system.
                // Once migrated, the slug enters $licensed_slugs and exits this scan
                // scope permanently — future updates go through addon/wp-download.
                if( empty( $legacy['expired'] ) ) {
                    $this->maybe_migrate_legacy_license( $slug );
                }
                
                continue;
            }
            
            // The store couldn't be asked (no fresh answer) — never flag on missing data, retry next run
            if( $legacy === false || ! empty( $legacy['unknown'] ) ) continue;
            
            // No legacy license — suspicious, flag as tampered
            $this->mark_addon_tampered( $slug, [
                'Active gVectors addon without a valid license or signature manifest',
            ],                          'no_manifest' );
            $this->maybe_deactivate_tampered( $slug );
        }
        
        // Manifest-having addons: only refresh legacy notice so update offers stay active.
        // Tamper/integrity decisions are handled by verify_all_addon_signatures() above.
        foreach( $needs_legacy_refresh as $slug ) {
            $legacy = $this->get_cached_legacy_license( $slug );
            if( $legacy !== false && ! empty( $legacy['has_license'] ) ) {
                $this->update_legacy_notice( $slug, $legacy );
            }
        }
    }
    
    /**
     * Is the addon a licensed copy on this site: a usable license here (active, expired or cancelled — not
     * refunded or invalid), or a confirmed license from the old gVectors store, active or expired?
     * Read from what is already stored; no request is made.
     */
    private function is_licensed_copy( string $plugin_slug ): bool {
        if( $this->addon_has_license( $plugin_slug ) ) return true;
        
        $legacy = get_option( $this->legacy_licenses_option, [] );
        
        return is_array( $legacy ) && ! empty( $legacy[ $plugin_slug ]['has_license'] );
    }
    
    /**
     * May a manifest without a signature be accepted for this addon?
     *
     * The store signs every manifest since April 2026; copies it handed out before that carry an unsigned
     * one (the flat format). Such a copy is accepted only on the strength of a license: a usable license on
     * this site, or an old-store license. Its other file checks still run, and its next update or
     * "Reinstall Addon" brings a signed copy. A copy with no license has only its manifest to show, and an
     * unsigned manifest can be written by anyone, so it is refused.
     *
     * While the store can't be asked about an old-store license nothing is decided (never flag on missing
     * data), the same as for a copy with no manifest at all.
     */
    private function unsigned_manifest_allowed( string $plugin_slug ): bool {
        if( $this->is_licensed_copy( $plugin_slug ) ) return true;
        
        $legacy = $this->check_legacy_license( $plugin_slug );
        
        return ! empty( $legacy['has_license'] ) || ! empty( $legacy['unknown'] );
    }
    
    /**
     * Decide whether to deactivate a tampered addon based on the grace period.
     * Grace period: show FATAL notice for TAMPER_GRACE_DAYS days.
     * After the grace period AND admin has viewed the notice, deactivate.
     */
    private function maybe_deactivate_tampered( string $plugin_slug ): void {
        $tampered = get_option( $this->tampered_option, [] );
        if( ! isset( $tampered[ $plugin_slug ] ) ) return;
        
        // A copy licensed on this site is never switched off for its files: it stays flagged and its notice
        // offers "Reinstall Addon". The grace period below is only for copies with no license anywhere.
        if( $this->is_licensed_copy( $plugin_slug ) ) return;
        
        $info        = $tampered[ $plugin_slug ];
        $detected_at = isset( $info['detected_at'] ) ? strtotime( $info['detected_at'] ) : false;
        if( $detected_at === false || $detected_at <= 0 ) {
            // Invalid timestamp — reset now so grace period starts fresh
            $tampered[ $plugin_slug ]['detected_at'] = current_time( 'mysql' );
            update_option( $this->tampered_option, $tampered );
            
            return;
        }
        $days_since = ( time() - $detected_at ) / DAY_IN_SECONDS;
        
        // Check if admin has seen the notice
        $seen           = get_option( $this->tamper_dismissed_option, [] );
        $admin_has_seen = ! empty( $seen[ $plugin_slug ] );
        
        // Deactivate after grace period if admin has viewed the notice
        if( $days_since >= $this->config->get_tamper_grace_days() && $admin_has_seen ) {
            $plugin_file = $this->get_installed_plugin_file( $plugin_slug );
            // An addon that is active for the whole network is never switched off by one site
            if( $plugin_file && is_multisite() && is_plugin_active_for_network( $plugin_file ) ) return;
            
            if( $plugin_file && is_plugin_active( $plugin_file ) ) {
                // On this site only
                deactivate_plugins( $plugin_file, false, false );
                // Update tamper record to note deactivation
                $tampered[ $plugin_slug ]['deactivated_at'] = current_time( 'mysql' );
                update_option( $this->tampered_option, $tampered );
            }
        }
    }
    
    // ==========================================
    // Tamper Flags
    // ==========================================
    
    /**
     * Remember that an administrator was shown the integrity notice of these addons. The grace period of an
     * unlicensed copy only ends after the notice was really on someone's screen, so this is called from the
     * notice itself with the addons it printed — never from a page load that showed nothing.
     */
    private function mark_tamper_notice_seen( array $slugs ): void {
        if( ! $slugs ) return;
        
        $seen    = get_option( $this->tamper_dismissed_option, [] );
        $seen    = is_array( $seen ) ? $seen : [];
        $updated = false;
        foreach( $slugs as $slug ) {
            if( ! isset( $seen[ $slug ] ) ) {
                $seen[ $slug ] = current_time( 'mysql' );
                $updated       = true;
            }
        }
        
        if( $updated ) {
            update_option( $this->tamper_dismissed_option, $seen );
        }
    }
    
    /**
     * Force-delete the update_plugins transient once per 12-hour cycle.
     *
     * This ensures check_for_updates() runs on the next transient access, which:
     * - Discovers legacy licenses (populates LEGACY_LICENSES_OPTION)
     * - Triggers migration (maybe_migrate_legacy_license)
     * - Builds correct download URLs for all addons
     *
     * Without this, the transient may contain stale package URLs (from before
     * migration) that cause "Download failed. Forbidden" on the first update attempt.
     *
     * Cost: one extra wp_update_plugins() call per 12h — same as the normal WP refresh interval.
     * Skips AJAX requests to avoid interfering with in-progress update downloads.
     */
    public function maybe_refresh_update_transient(): void {
        if( wp_doing_ajax() ) return;
        
        // The shared update list is the main site's to refresh
        if( $this->defers_to_main_site() ) return;

        // No gVectors store product on this site: WordPress's update cache is not ours to reset
        if( ! $this->has_store_footprint() ) return;
        
        $flag = $this->config->get_core_plugin_slug() . '_gvectors_update_transient_refreshed';
        if( get_transient( $flag ) ) return;
        
        delete_site_transient( 'update_plugins' );
        set_transient( $flag, 1, 12 * HOUR_IN_SECONDS );
    }
    
    /**
     * When a plugin is deleted, forget all stored notice/tamper/legacy data for it.
     */
    public function on_plugin_deleted( string $plugin_file, bool $deleted ): void {
        if( ! $deleted ) return;

        $slug = dirname( $plugin_file );
        if( $slug && $slug !== '.' ) {
            $this->forget_addon( $slug );
        }
    }

    /**
     * Check if an addon physically exists on disk as a real plugin.
     * An empty leftover folder (no plugin header file) counts as not present.
     */
    private function is_addon_present( string $plugin_slug ): bool {
        if( empty( $plugin_slug ) || ! is_dir( WP_PLUGIN_DIR . '/' . $plugin_slug ) ) return false;

        return ! empty( $this->get_installed_plugin_file( $plugin_slug ) );
    }

    /**
     * Remove all per-addon notice, tamper and legacy-cache data for a slug.
     * License records are intentionally kept — they are paid entitlements used by the store page.
     */
    private function forget_addon( string $plugin_slug ): void {
        $expired = get_option( $this->expired_notice_option, [] );
        if( isset( $expired[ $plugin_slug ] ) ) {
            unset( $expired[ $plugin_slug ] );
            update_option( $this->expired_notice_option, $expired );
        }

        $this->clear_tamper_flag( $plugin_slug );
        $this->clear_legacy_cache( $plugin_slug );

        foreach( [ 'tampered', 'expired', 'legacy' ] as $type ) {
            delete_transient( 'gvectors_' . $type . '_dismissed_' . $plugin_slug );
        }
    }

    /**
     * Rewind stored per-addon data for addons that no longer physically exist
     * (e.g. deleted via FTP / file manager, bypassing the deleted_plugin hook).
     * Runs once per request per instance.
     */
    public function prune_missing_addons(): void {
        if( $this->pruned ) return;
        $this->pruned = true;

        $slugs = [];
        foreach( [ $this->expired_notice_option, $this->tampered_option, $this->tamper_dismissed_option, $this->legacy_licenses_option, $this->legacy_notice_option ] as $option ) {
            $data = get_option( $option, [] );
            if( is_array( $data ) ) $slugs = array_merge( $slugs, array_keys( $data ) );
        }

        foreach( array_unique( $slugs ) as $slug ) {
            $slug = (string) $slug;
            if( ! $this->is_addon_present( $slug ) ) {
                $this->forget_addon( $slug );
            }
        }
    }
    
    /**
     * Clear the legacy license cache for a specific addon.
     */
    private function clear_legacy_cache( string $plugin_slug ): void {
        $all_legacy = get_option( $this->legacy_licenses_option, [] );
        if( isset( $all_legacy[ $plugin_slug ] ) ) {
            unset( $all_legacy[ $plugin_slug ] );
            update_option( $this->legacy_licenses_option, $all_legacy );
        }
        $notices = get_option( $this->legacy_notice_option, [] );
        if( isset( $notices[ $plugin_slug ] ) ) {
            unset( $notices[ $plugin_slug ] );
            update_option( $this->legacy_notice_option, $notices );
        }
    }
    
    // ==========================================
    // License Validity Check
    // ==========================================
    
    /**
     * Periodically check all license validity (called by daily cron).
     * Marks expired licenses for admin notice display.
     * Does NOT deactivate addons for expired licenses - they keep working.
     */
    public function check_all_license_validity(): void {
        $this->prune_missing_addons();

        $licenses = $this->licenseService->get_all();
        if( empty( $licenses ) ) return;

        $expired_notices = get_option( $this->expired_notice_option, [] );

        foreach( $licenses as $license ) {
            $plugin_slug = $license['plugin_slug'] ?? '';
            if( empty( $plugin_slug ) ) continue;
            if( ! $this->is_installed( $plugin_slug ) ) {
                unset( $expired_notices[ $plugin_slug ] );
                continue;
            }
            
            $status     = $license['status'] ?? '';
            $expires_at = $license['expires_at'] ?? '';
            $is_expired = false;
            
            // Check if status is expired/canceled
            if( in_array( $status, [ 'expired', 'cancelled' ], true ) ) {
                $is_expired = true;
            }
            
            // Check if expiry date has passed
            $expires_ts = ! empty( $expires_at ) ? strtotime( $expires_at ) : false;
            if( $expires_ts !== false && $expires_ts < time() ) {
                $is_expired = true;
            }
            
            if( $is_expired ) {
                $latest_version  = $license['latest_version'] ?? '';
                $plugin_file     = $this->get_installed_plugin_file( $plugin_slug );
                $current_version = '';
                if( $plugin_file ) {
                    $plugin_data     = get_plugin_data( WP_PLUGIN_DIR . '/' . $plugin_file, false, false );
                    $current_version = $plugin_data['Version'] ?? '';
                }
                
                $has_update = $latest_version && $current_version && version_compare( $latest_version, $current_version, '>' );
                
                $expired_notices[ $plugin_slug ] = [
                    'product_name'    => $license['product_name'] ?? $plugin_slug,
                    'status'          => $status,
                    'expires_at'      => $expires_at,
                    'has_update'      => $has_update,
                    'latest_version'  => $latest_version,
                    'current_version' => $current_version,
                ];
            } else {
                // License is valid - remove any expired notice
                unset( $expired_notices[ $plugin_slug ] );
            }
        }
        
        update_option( $this->expired_notice_option, $expired_notices );
    }
    
    // ==========================================
    // Admin Notices
    // ==========================================

    /**
     * Check if the current admin page should display this host's addon notices (see LicenseModule::is_notice_page()).
     */
    private function is_notice_page(): bool {
        return LicenseModule::is_notice_page( $this->config->get_core_plugin_slug() );
    }
    
    /**
     * Handle dismissal of dev environment admin notices via a nonce-secured GET parameter.
     * Saves a transient so the notice is suppressed for a set period.
     */
    public function handle_dev_notice_dismiss(): void {
        if( ! current_user_can( 'activate_plugins' ) ) return;

        if( ! empty( $_GET['gvectors_dismiss_dev_env'] ) ) {
            check_admin_referer( 'gvectors_dismiss_dev_env' );
            set_transient( self::$shared_dev_env_transient, 1, 7 * DAY_IN_SECONDS );
            wp_safe_redirect( remove_query_arg( [ 'gvectors_dismiss_dev_env', '_wpnonce' ] ) );
            exit;
        }

        if( ! empty( $_GET['gvectors_dismiss_dev_licenses'] ) ) {
            check_admin_referer( 'gvectors_dismiss_dev_licenses' );
            set_transient( self::$shared_dev_licenses_transient, 1, DAY_IN_SECONDS );
            wp_safe_redirect( remove_query_arg( [ 'gvectors_dismiss_dev_licenses', '_wpnonce' ] ) );
            exit;
        }

        if( ! empty( $_GET['gvectors_dismiss_addon_notice'] ) && ! empty( $_GET['gvectors_notice_slug'] ) ) {
            $type = sanitize_key( $_GET['gvectors_dismiss_addon_notice'] );
            $slug = sanitize_key( $_GET['gvectors_notice_slug'] );
            if( in_array( $type, [ 'tampered', 'expired', 'legacy' ], true ) ) {
                check_admin_referer( 'gvectors_dismiss_' . $type . '_' . $slug );
                set_transient( 'gvectors_' . $type . '_dismissed_' . $slug, 1, 5 * DAY_IN_SECONDS );
                wp_safe_redirect( remove_query_arg( [ 'gvectors_dismiss_addon_notice', 'gvectors_notice_slug', '_wpnonce' ] ) );
                exit;
            }
        }
    }
    
    /**
     * Warn administrators that the site is running in a development/staging environment.
     * All local addon validation and tamper checks are bypassed in this state.
     * Dismissible for 7 days; reappears automatically as a periodic reminder.
     */
    public function dev_environment_notice(): void {
        if( ! $this->is_notice_page() ) return;
        if( self::$dev_env_notice_shown ) return;
        if( ! current_user_can( 'activate_plugins' ) ) return;
        if( ! LicenseModule::is_development_site() ) return;
        if( get_transient( self::$shared_dev_env_transient ) ) return;

        self::$dev_env_notice_shown = true;

        $dismiss_url = wp_nonce_url(
            add_query_arg( 'gvectors_dismiss_dev_env', '1' ),
            'gvectors_dismiss_dev_env'
        );

        printf(
            '<div class="notice notice-warning">'
            . '<p><strong>⚠️ %s</strong></p>'
            . '<p>%s</p>'
            . '<p><a href="%s">%s</a></p>'
            . '</div>',
            esc_html__( 'gVectors: Development Environment Detected', 'gvectors' ),
            esc_html__(
                'This site is running in a development environment. Some features, including gVectors-Addons updates are disabled. Please contact your developer to configure the site for production.',
                'gvectors'
            ),
            esc_url( $dismiss_url ),
            esc_html__( 'Dismiss for 7 days', 'gvectors' )
        );
    }
    
    /**
     * Warn administrators about active licenses on the current development domain.
     * Lists each active license with its Transaction ID or License Key so the admin
     * can note them before deactivating and re-activating on the production domain.
     * Dismissible for 24 hours.
     */
    public function dev_licenses_notice(): void {
        if( ! $this->is_notice_page() ) return;
        if( ! current_user_can( 'activate_plugins' ) ) return;
        if( ! LicenseModule::is_development_site() ) return;
        if( get_transient( self::$shared_dev_licenses_transient ) ) return;

        // Collect this instance's active licenses into the shared static array
        $licenses = $this->licenseService->get_all();
        foreach( $licenses as $product_id => $license ) {
            if( empty( $license['status'] ) ) continue;
            if( ! in_array( $license['status'], [ 'active', 'trial' ], true ) ) continue;
            if( ! empty( $license['expires_at'] ) && strtotime( $license['expires_at'] ) < time() ) continue;
            self::$dev_licenses_collected[ $product_id ] = $license;
        }
        if( self::$dev_licenses_store_url === '' ) {
            self::$dev_licenses_store_url = admin_url( $this->config->get_dashboard_addons_store_url() );
        }

        // Register the actual rendering callback once (fires after all instances have collected)
        if( ! self::$dev_licenses_registered ) {
            self::$dev_licenses_registered = true;
            add_action( 'admin_notices', [ __CLASS__, 'render_dev_licenses_notice' ], 999 );
        }
    }

    /**
     * Render a single consolidated dev-licenses notice with licenses from all plugin instances.
     * Fires at priority 999 so all instances have collected their licenses first.
     */
    public static function render_dev_licenses_notice(): void {
        if( empty( self::$dev_licenses_collected ) ) return;

        $dismiss_url = wp_nonce_url(
            add_query_arg( 'gvectors_dismiss_dev_licenses', '1' ),
            'gvectors_dismiss_dev_licenses'
        );

        $rows = '';
        foreach( self::$dev_licenses_collected as $product_id => $license ) {
            $name = ! empty( $license['product_name'] ) ? $license['product_name'] : ( $license['plugin_slug'] ?? '' );
            $plan = ! empty( $license['plan_name'] ) ? $license['plan_name'] : $product_id;
            $txn  = ! empty( $license['transaction_id'] ) ? $license['transaction_id'] : '';
            $key  = ! empty( $license['license_key'] ) ? $license['license_key'] : '';

            if( $txn ) {
                $rows .= '<li><strong>' . esc_html( $name . ' (' . $plan . ')' ) . '</strong> &mdash; '
                         . esc_html__( 'Transaction ID', 'gvectors' ) . ': <code>' . esc_html( $txn ) . '</code>';
            } elseif( $key ) {
                $rows .= '<li><strong>' . esc_html( $name . ' (' . $plan . ')' ) . '</strong> &mdash; '
                         . esc_html__( 'License Key', 'gvectors' ) . ': <code>' . esc_html( $key ) . '</code>';
            } else {
                $rows .= '<li><strong>' . esc_html( $name . ' (' . $plan . ')' ) . '</strong>';
            }

            if( ! empty( $license['status'] ) && $license['status'] === 'trial' ) {
                $rows .= ' <em>(' . esc_html__( 'Trial', 'gvectors' ) . ')</em>';
            }
            $rows .= '</li>';
        }

        printf(
            '<div class="notice notice-info">'
            . '<p><strong>ℹ️ %s</strong></p>'
            . '<p>%s</p>'
            . '<ul style="list-style:disc;padding-left:20px;margin:.4em 0 .8em;">%s</ul>'
            . '<p>%s</p>'
            . '<p><a href="%s">%s</a></p>'
            . '</div>',
            esc_html__( 'gVectors: Active Licenses on Development Domain', 'gvectors' ),
            esc_html__(
                'You have active addon licenses on this development/staging site. Before deploying to production, note the Transaction IDs or License Keys below, deactivate all licenses from this domain, then re-activate them on your live site using the Transaction ID or License Key:',
                'gvectors'
            ),
            wp_kses_post( $rows ),
            sprintf(
                /* translators: %s: link to the gVectors Store Addons page */
                esc_html__( 'On your production site go to %s and activate each license using its Transaction ID or License Key.', 'gvectors' ),
                '<a href="' . esc_url( self::$dev_licenses_store_url ) . '">' . esc_html__( 'gVectors Store Addons', 'gvectors' ) . '</a>'
            ),
            esc_url( $dismiss_url ),
            esc_html__( 'Dismiss for 24 hours', 'gvectors' )
        );
    }
    
    /**
     * Display FATAL admin notice for tampered/nulled/pirated addons.
     * Shows permanently until resolved. After the grace period + admin view, addon gets deactivated.
     */
    public function tampered_addon_notice(): void {
        if( ! $this->is_notice_page() ) return;
        if( ! current_user_can( 'activate_plugins' ) ) return;
        // The main site holds the network's licenses and shows what concerns them
        if( $this->defers_to_main_site() ) return;

        $this->prune_missing_addons();

        if( LicenseModule::is_development_site() ) return;

        $tampered = get_option( $this->tampered_option, [] );
        if( empty( $tampered ) ) return;

        $printed = [];
        foreach( $tampered as $slug => $info ) {
            if( ! $this->is_addon_present( $slug ) ) continue;
            if( get_transient( 'gvectors_tampered_dismissed_' . $slug ) ) continue;
            if( ! self::claim_notice( 'tampered', $slug ) ) continue;

            $files       = $info['files'] ?? [];
            $reason      = $info['reason'] ?? 'tampered';
            $detected    = $info['detected_at'] ?? '';
            $deactivated = $info['deactivated_at'] ?? '';
            
            // No license found (often a copy from the old gVectors store) — not proof of piracy: gentler text + how to link the old key
            $unlicensed    = $reason === 'no_manifest';
            $reason_labels = [
                'tampered'        => __( 'File integrity check failed — files have been modified.', 'gvectors' ),
                'no_manifest'     => __( 'We couldn\'t find a license for this addon on this domain.', 'gvectors' ),
                'domain_mismatch' => __( 'Domain signature mismatch — this addon was licensed for a different website.', 'gvectors' ),
                'no_signatures'   => __( 'Missing file header signatures — files have been stripped of authorization data.', 'gvectors' ),
                'patched'         => __( 'Suspicious code patterns detected — this appears to be a nulled or patched version.', 'gvectors' ),
            ];
            
            $reason_text = $reason_labels[ $reason ] ?? $reason_labels['tampered'];
            
            // A copy licensed on this site (also with an expired license, or one from the old store) is never
            // switched off for its files: its notice has no countdown, it only asks for a clean copy
            $licensed_copy = ! $unlicensed && $this->is_licensed_copy( $slug );
            
            if( $deactivated ) {
                $status_text = sprintf(
                    '<strong style="color:#dc3232;">%s %s</strong>',
                    esc_html__( 'This addon has been deactivated on:', 'gvectors' ),
                    esc_html( $deactivated )
                );
            } elseif( $licensed_copy ) {
                $status_text = sprintf(
                    '<strong>%s</strong>',
                    esc_html__( 'The addon keeps working. Only its files need to be replaced with a clean copy.', 'gvectors' )
                );
            } else {
                $days_left = $this->config->get_tamper_grace_days();
                if( $detected ) {
                    $detected_ts = strtotime( $detected );
                    if( $detected_ts !== false && $detected_ts > 0 ) {
                        $days_since = ( time() - $detected_ts ) / DAY_IN_SECONDS;
                        $days_left  = max( 0, ceil( $this->config->get_tamper_grace_days() - $days_since ) );
                    }
                }
                if( $days_left > 0 ) {
                    $status_text = sprintf(
                        '<strong style="color:#dc3232;">%s</strong>',
                        sprintf(
                            /* translators: %d: number of days left */
                            esc_html__( 'This addon will be automatically deactivated in %d day(s) if not resolved.', 'gvectors' ),
                            $days_left
                        )
                    );
                } else {
                    $status_text = sprintf(
                        '<strong style="color:#dc3232;">%s</strong>',
                        esc_html__( 'This addon will be deactivated on the next security check.', 'gvectors' )
                    );
                }
            }
            
            $dismiss_url = wp_nonce_url(
                add_query_arg( [ 'gvectors_dismiss_addon_notice' => 'tampered', 'gvectors_notice_slug' => $slug ] ),
                'gvectors_dismiss_tampered_' . $slug
            );

            $store_link = '<a href="' . esc_url( admin_url( $this->config->get_dashboard_addons_store_url() ) ) . '">Addons Store</a>';
            // A paying customer's copy that fails verification: one click on the Addons page replaces it with a clean copy
            $licensed = $licensed_copy && $this->has_active_license( $slug );
            if( $licensed ) {
                $title       = esc_html__( 'gVectors Security Alert — Addon Files Not Verified', 'gvectors' );
                $action_text = sprintf(
                    /* translators: %s: Addons Store page link */
                    esc_html__( 'Your license is active: open the %s page and click "Reinstall Addon" for this addon to replace its files with a clean copy.', 'gvectors' ),
                    $store_link
                );
            } elseif( $licensed_copy ) {
                // Licensed, but "Reinstall Addon" needs an active license
                $title       = esc_html__( 'gVectors Security Alert — Addon Files Not Verified', 'gvectors' );
                $action_text = sprintf(
                    /* translators: %s: Addons Store page link */
                    esc_html__( 'Your license for this addon is not active. Renew it on the %s page, then click "Reinstall Addon" there to replace its files with a clean copy.', 'gvectors' ),
                    $store_link
                );
            } elseif( $unlicensed ) {
                $title       = esc_html__( 'gVectors — License Not Found for This Site', 'gvectors' );
                $action_text = sprintf(
                    /* translators: %s: Addons Store page link */
                    esc_html__( 'If you bought this addon on our old gVectors store, enter your old license key in the license field of the %s page: it will be linked to this site and this notice disappears. Otherwise, please purchase a license there.', 'gvectors' ),
                    $store_link
                );
            } else {
                $title       = esc_html__( 'gVectors Security Alert — Unauthorized Addon Detected', 'gvectors' );
                $action_text = sprintf(
                    /* translators: %s: Addons Store page link */
                    esc_html__( 'Please purchase a valid license at %s or remove the unauthorized addon.', 'gvectors' ),
                    $store_link
                );
            }
            printf(
                '<div class="notice %s" style="border-left-width:4px;%s">'
                . '<p><strong style="font-size:14px;">⚠️ %s</strong> %s</p>'
                . '<p>%s</p>'
                . '<p>%s</p>'
                . '<p>%s</p>'
                . '<p><a href="%s">%s</a></p>'
                . '</div>',
                $unlicensed ? 'notice-warning' : 'notice-error',
                $unlicensed ? '' : 'border-left-color:#dc3232;',
                esc_html( $title ),
                '<code>' . esc_html( $slug ) . '</code>',
                esc_html( $reason_text ),
                wp_kses_post( $status_text ),
                wp_kses_post( $action_text ),
                esc_url( $dismiss_url ),
                esc_html__( 'Dismiss for 5 days', 'gvectors' )
            );
            $printed[] = $slug;
        }
        
        // The notice was really shown: only now does it count as seen (the grace period of an unlicensed copy needs that)
        $this->mark_tamper_notice_seen( $printed );
    }
    
    /**
     * Register after_plugin_row hooks for installed addons that have updates but no active license.
     * Shows a notice row on the Plugins page explaining that a license is required to update.
     */
    public function register_unlicensed_update_row_hooks(): void {
        if( ! is_admin() ) return;
        if( $this->defers_to_main_site() ) return;
        
        $update_plugins = get_site_transient( 'update_plugins' );
        if( empty( $update_plugins->response ) ) return;
        
        $licenses = $this->licenseService->get_all();
        
        // Build a set of plugin slugs that have an active/trial license for this domain
        $active_licensed_slugs = [];
        $site_domain           = LicenseModule::get_site_domain();
        foreach( $licenses as $license ) {
            if( empty( $license['license_key'] ) ) continue;
            if( ! in_array( $license['status'] ?? '', [ 'active', 'trial' ], true ) ) continue;
            if( ! empty( $license['expires_at'] ) && strtotime( $license['expires_at'] ) < time() ) continue;
            if( ! empty( $site_domain ) ) {
                $activated_site = $license['site_domain'] ?? '';
                if( ! empty( $activated_site ) && LicenseModule::normalize_domain( $activated_site ) !== LicenseModule::normalize_domain( $site_domain ) ) continue;
            }
            $slug = $license['plugin_slug'] ?? '';
            if( ! empty( $slug ) ) $active_licensed_slugs[] = $slug;
        }
        
        // Also include slugs that have an active (non-expired) legacy license
        $all_legacy = get_option( $this->legacy_licenses_option, [] );
        foreach( $all_legacy as $legacy_slug => $legacy ) {
            if( empty( $legacy['has_license'] ) || ! empty( $legacy['expired'] ) ) continue;
            $active_licensed_slugs[] = $legacy_slug;
        }
        
        foreach( $update_plugins->response as $plugin_file => $update_data ) {
            $slug = dirname( $plugin_file );
            if( $slug === '.' ) continue;
            
            // Only for our addons that have empty package (no active license)
            $package = is_object( $update_data ) ? ( $update_data->package ?? '' ) : '';
            if( ! empty( $package ) ) continue;
            
            // Confirm it's an addon from the gVectors store list (no HTTP request on page load)
            if( ! $this->is_known_addon( $slug, false ) ) continue;
            
            // Confirm no active license
            if( in_array( $slug, $active_licensed_slugs, true ) ) continue;

            // Licensed via / belongs to another host plugin — that host's instance renders the row (and its store link)
            if( ! $this->manages_addon( $slug, false ) ) continue;

            if( ! self::claim_notice( 'unlicensed_row', $slug ) ) continue;
            
            add_action( "after_plugin_row_$plugin_file", [ $this, 'unlicensed_update_notice_row' ] );
        }
    }
    
    /**
     * Display an inline notice row on the Plugins page for addons that need a license to update.
     */
    public function unlicensed_update_notice_row( $plugin_file ): void {
        $update_plugins = get_site_transient( 'update_plugins' );
        $update         = $update_plugins->response[ $plugin_file ] ?? null;
        if( ! $update ) return;
        
        $wp_list_table = _get_list_table( 'WP_Plugins_List_Table' );
        $columns_count = $wp_list_table ? $wp_list_table->get_column_count() : 3;
        
        echo '<tr class="plugin-update-tr' . ( is_plugin_active( $plugin_file ) ? ' active' : '' ) . '" id="' . esc_attr( dirname( $plugin_file ) ) . '-update-license-notice">';
        echo '<td colspan="' . esc_attr( $columns_count ) . '" class="colspanchange" style="padding:0;">';
        echo '<div class="update-message notice inline notice-warning notice-alt" style="padding:9px 12px;">';
        printf(
            '<p>' .
            /* translators: %1$s: URL of the Addons Store page */
            wp_kses_post( __( 'Warning: your license is not active. Please <a href="%1$s">activate your existing license</a> or <a href="%1$s">purchase a new one</a> to receive updates.', 'gvectors' ) ) .
            '</p>',
            esc_url( admin_url( $this->config->get_dashboard_addons_store_url() ) )
        );
        echo '</div>';
        echo '</td>';
        echo '</tr>';
    }
    
    /**
     * Display persistent admin notice for expired licenses.
     * Addon keeps working, but no updates are available.
     */
    public function expired_license_notice(): void {
        if( ! $this->is_notice_page() ) return;
        if( ! current_user_can( 'activate_plugins' ) ) return;
        // The main site holds the network's licenses and shows what concerns them
        if( $this->defers_to_main_site() ) return;
        
        $this->prune_missing_addons();

        $expired = get_option( $this->expired_notice_option, [] );
        if( empty( $expired ) ) return;

        foreach( $expired as $slug => $info ) {
            if( ! $this->is_addon_present( $slug ) ) continue;
            if( get_transient( 'gvectors_expired_dismissed_' . $slug ) ) continue;
            if( ! self::claim_notice( 'expired', $slug ) ) continue;

            $product_name = $info['product_name'] ?? $slug;
            $has_update   = ! empty( $info['has_update'] );
            $latest       = $info['latest_version'] ?? '';
            $current      = $info['current_version'] ?? '';

            $update_text = '';
            if( $has_update ) {
                $update_text = sprintf(
                    /* translators: 1: new version number, 2: installed version number */
                    ' ' . esc_html__( 'A new version (%1$s) is available but your current version (%2$s) cannot be updated without an active subscription.', 'gvectors' ),
                    '<strong>' . esc_html( $latest ) . '</strong>',
                    '<strong>' . esc_html( $current ) . '</strong>'
                );
            }

            $dismiss_url = wp_nonce_url(
                add_query_arg( [ 'gvectors_dismiss_addon_notice' => 'expired', 'gvectors_notice_slug' => $slug ] ),
                'gvectors_dismiss_expired_' . $slug
            );

            printf(
                '<div class="notice notice-warning" style="border-left-color:#ffb900;border-left-width:4px;">'
                . '<p><strong>%s</strong> %s%s</p>'
                . '<p>%s</p>'
                . '<p><a href="%s">%s</a></p>'
                . '</div>',
                esc_html__( 'gVectors License Expired:', 'gvectors' ),
                sprintf(
                    /* translators: %s: addon name */
                    esc_html__( 'Your license for "%s" has expired. The addon will continue to work, but you will not receive updates or support.', 'gvectors' ),
                    '<strong>' . esc_html( $product_name ) . '</strong>'
                ),
                wp_kses_post( $update_text ),
                sprintf(
                    /* translators: %s: Addons Store page link */
                    esc_html__( 'Renew your subscription at %s to receive updates and support.', 'gvectors' ),
                    '<a href="' . esc_url( admin_url( $this->config->get_dashboard_addons_store_url() ) ) . '">Addons Store</a>'
                ),
                esc_url( $dismiss_url ),
                esc_html__( 'Dismiss for 5 days', 'gvectors' )
            );
        }
    }
    
    /**
     * Display admin notice for expired legacy-licensed addons.
     * Informs admin that addon works but cannot receive updates without a new subscription.
     * Active (non-expired) legacy licenses show NO notice — completely silent.
     */
    public function legacy_license_notice(): void {
        if( ! $this->is_notice_page() ) return;
        if( ! current_user_can( 'activate_plugins' ) ) return;
        // The main site holds the network's licenses and shows what concerns them
        if( $this->defers_to_main_site() ) return;
        
        $this->prune_missing_addons();

        $notices = get_option( $this->legacy_notice_option, [] );
        if( empty( $notices ) ) return;

        $addons_page_url = admin_url( $this->config->get_dashboard_addons_store_url() );
        
        foreach( $notices as $slug => $info ) {
            // Only show notices for expired legacy licenses
            if( empty( $info['status'] ) || $info['status'] !== 'expired' ) continue;

            // Verify the addon is still installed
            if( ! $this->is_addon_present( $slug ) ) continue;

            if( get_transient( 'gvectors_legacy_dismissed_' . $slug ) ) continue;
            if( ! self::claim_notice( 'legacy', $slug ) ) continue;

            $plugin_name = $info['plugin_name'] ?? $slug;

            $dismiss_url = wp_nonce_url(
                add_query_arg( [ 'gvectors_dismiss_addon_notice' => 'legacy', 'gvectors_notice_slug' => $slug ] ),
                'gvectors_dismiss_legacy_' . $slug
            );

            printf(
                '<div class="notice notice-info" style="border-left-color:#0073aa;border-left-width:4px;">'
                . '<p><strong>%s</strong> %s</p>'
                . '<p>%s</p>'
                . '<p><a href="%s">%s</a></p>'
                . '</div>',
                esc_html__( 'gVectors Addon — Legacy License:', 'gvectors' ),
                sprintf(
                    /* translators: %s: addon name */
                    esc_html__(
                        'Your "%s" addon is using a legacy license that has expired. The addon will continue to work without any issues, but automatic updates are not available.',
                        'gvectors'
                    ),
                    '<strong>' . esc_html( $plugin_name ) . '</strong>'
                ),
                sprintf(
                    /* translators: %1$s: Addons Store page link */
                    esc_html__(
                        'To receive new updates, please purchase a new subscription at the %1$s. After completing the transaction, re-download and install the addon to get the latest version with full license activation.',
                        'gvectors'
                    ),
                    '<a href="' . esc_url( $addons_page_url ) . '">' . esc_html__( 'Addons Store', 'gvectors' ) . '</a>'
                ),
                esc_url( $dismiss_url ),
                esc_html__( 'Dismiss for 5 days', 'gvectors' )
            );
        }
    }
}
