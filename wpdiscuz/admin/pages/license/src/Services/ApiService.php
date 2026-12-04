<?php

namespace gVectors\License\Services;

// Exit if accessed directly
use gVectors\License\Config;
use gVectors\License\LicenseModule;

if( ! defined( 'ABSPATH' ) ) exit;

/**
 * Handles all communication with the gVectors proxy server.
 * NEVER communicates directly with Paddle API - all requests go through the proxy.
 */
class ApiService {
    /**
     * Background requests (update checks, scheduled checks, the activation gate, the plugin details popup)
     * run inside someone's page load or in cron, where nobody asked for them: they get a short time limit,
     * and after a failure the store is left alone for a while.
     */
    const BACKGROUND_TIMEOUT      = 10;
    const BACKGROUND_TIMEOUT_CRON = 20;
    const PAUSE_AFTER_FAILURE     = 900; // 15 minutes
    
    private $config;
    private $proxy_url;
    /** Time limit of a request an administrator started on the Addons page: a checkout or an activation waits for the payment provider */
    private $timeout = 30;
    private $store_down_transient_name;
    private $products_transient_name;
    private $all_addons_transient_name;
    private $prices_transient_name;
    /** True once an administrator's own action on the Addons page allowed store requests for this request */
    private $user_request = false;
    
    public function __construct( Config $config ) {
        $this->config                    = $config;
        $this->proxy_url                 = trailingslashit( $this->config->get_proxy_server_url() );
        $this->products_transient_name   = $this->config->get_core_plugin_slug() . '_gvectors_products';
        $this->all_addons_transient_name = $this->config->get_core_plugin_slug() . '_gvectors_all_addons';
        $this->prices_transient_name     = $this->config->get_core_plugin_slug() . '_gvectors_prices_';
        $this->store_down_transient_name = $this->config->get_core_plugin_slug() . '_gvectors_store_down';
    }
    
    /**
     * Get single product details
     */
    public function get_product( string $product_id ): array {
        $data     = $this->get_products();
        $products = $data['products'] ?? $data;
        foreach( $products as $product ) {
            if( $product['id'] === $product_id ) return $product;
        }
        
        return [];
    }
    
    // ==========================================
    // Products
    // ==========================================
    
    /**
     * Get all available gVectors products/addons from the License Server
     */
    public function get_products(): array {
        $cached = get_transient( $this->products_transient_name );
        if( $cached !== false ) return $cached;
        
        $response = $this->request( 'products', [], 'GET' );
        if( ! empty( $response['success'] ) && ! empty( $response['data'] ) ) {
            $data = $response['data'];
            // Handle wrapped response with checkout_mode
            if( isset( $data['products'] ) && is_array( $data['products'] ) ) {
                $result = [
                    'products'      => $data['products'],
                    'checkout_mode' => ! empty( $data['checkout_mode'] ) ? $data['checkout_mode'] : 'both',
                ];
            } else {
                // Backward compatibility: plain array of products
                $result = [
                    'products'      => $data,
                    'checkout_mode' => 'both',
                ];
            }
            set_transient( $this->products_transient_name, $result, 6 * HOUR_IN_SECONDS );
            
            return $result;
        }
        
        return [ 'products' => [], 'checkout_mode' => 'both' ];
    }
    
    /**
     * An administrator is using the Addons page (the AJAX handlers call this after the capability and nonce
     * checks), or a checkout they started is being followed up: requests to the store are allowed for the
     * rest of this request, whether or not the site has a store footprint yet.
     */
    public function allow_user_requests(): void {
        $this->user_request = true;
    }
    
    /**
     * Make an authenticated request to the proxy server
     *
     * @param bool $awaited WordPress is installing an addon update right now and waits for this answer. Like an
     *                      administrator's own action, the request is not held back by the pause after a store
     *                      failure and gets the longer time limit. The store-footprint check stays as it is.
     */
    private function request( string $endpoint, array $body = [], string $method = 'POST', bool $awaited = false ): array {
        // A site that never used the store stays silent: without an administrator's own action, the store is
        // contacted only when the site has a store footprint (a license, a checkout, an installed store addon).
        // The answer is the one a failed connection gives, so every caller keeps its local state untouched.
        if( ! $this->user_request && ! LicenseModule::has_store_footprint( $this->config->get_core_plugin_slug() ) ) {
            return [
                'success' => false,
                'error'   => 'This site does not use the gVectors store',
                'code'    => 'wp_error',
                'reason'  => 'no_store_footprint',
            ];
        }
        
        // The store didn't answer a moment ago: background work doesn't try again for 15 minutes, so a store
        // outage can't slow wp-admin down request after request. An administrator's own action always tries,
        // and so does the download of an update WordPress is installing.
        $background = ! $this->user_request && ! $awaited;
        $paused     = [
            'success' => false,
            'error'   => 'The gVectors store did not answer; background requests are paused for a few minutes',
            'code'    => 'wp_error',
            'reason'  => 'store_paused',
        ];
        if( $background && get_transient( $this->store_down_transient_name ) ) return $paused;
        
        // A site token anyone can compute (sample salts in wp-config.php) is replaced by a random one, with the
        // store's agreement, before it is presented again. Sites with real salts send nothing here
        $store_failed = false;
        LicenseModule::replace_weak_site_token( function( string $current_token, string $new_token ) use ( &$store_failed ): array {
            $answer       = $this->send_token_replacement( $current_token, $new_token );
            $store_failed = $answer['code'] === 0 || $answer['code'] >= 500;
            
            return $answer;
        } );
        // The store did not answer that question: the pause it started counts for this request too
        if( $background && $store_failed ) return $paused;
        
        $url = $this->proxy_url . ltrim( $endpoint, '/' );
        
        // The site identity travels in the X-gVectors-* headers below, which the store reads first.
        // A GET request has only its URL to carry the body, and a URL ends up in server and proxy logs,
        // so the token never goes there
        if( $method !== 'GET' ) {
            $body['site_domain'] = LicenseModule::get_site_domain();
            $body['site_token']  = LicenseModule::get_site_token();
        }
        $body['wp_version']   = get_bloginfo( 'version' );
        $body['core_slug']    = $this->config->get_core_plugin_slug();
        $body['core_version'] = $this->config->get_core_plugin_slug() . '-' . $this->config->get_core_plugin_version();
        $body['php_version']  = phpversion();
        
        $args = [
            'timeout'   => $background ? ( wp_doing_cron() ? self::BACKGROUND_TIMEOUT_CRON : self::BACKGROUND_TIMEOUT ) : $this->timeout,
            'sslverify' => true,
            'headers'   => [
                'Content-Type'     => 'application/json',
                'Accept'           => 'application/json',
                'X-gVectors-Site'  => LicenseModule::get_site_domain(),
                'X-gVectors-Token' => LicenseModule::get_site_token(),
            ],
        ];
        
        if( $method === 'GET' ) {
            $url            = add_query_arg( $body, $url );
            $args['method'] = 'GET';
            $response       = wp_remote_get( $url, $args );
        } else {
            $args['body']   = wp_json_encode( $body );
            $args['method'] = $method;
            $response       = wp_remote_post( $url, $args );
        }
        
        if( is_wp_error( $response ) ) {
            $this->pause_background_requests();
            
            return [
                'success' => false,
                'error'   => $response->get_error_message(),
                'code'    => 'wp_error',
            ];
        }
        
        $code = wp_remote_retrieve_response_code( $response );
        $body = wp_remote_retrieve_body( $response );
        $data = json_decode( $body, true );
        
        if( $code < 200 || $code >= 300 ) {
            // 5xx: the store is in trouble. A 4xx is an answer (unknown key, refused request): no pause
            if( $code >= 500 ) $this->pause_background_requests();
            
            return [
                'success' => false,
                'error'   => $data['error'] ?? 'HTTP Error ' . $code,
                'code'    => $code,
                'data'    => $data,
            ];
        }
        
        if( ! is_array( $data ) ) {
            // Something else answered in the store's place (a maintenance or error page)
            $this->pause_background_requests();
            
            return [
                'success' => false,
                'error'   => 'Invalid response from server',
                'code'    => 'invalid_response',
            ];
        }
        
        // The store answered an administrator's request or an update download: it is back, background work may go on
        if( ! $background && get_transient( $this->store_down_transient_name ) ) {
            delete_transient( $this->store_down_transient_name );
        }
        
        return $data;
    }
    
    /**
     * Ask the store to register a new token for this site (POST site/rotate-token). The request is signed
     * with the token given here, not with the saved one: LicenseModule::replace_weak_site_token() decides
     * which token proves what, this method only carries the question.
     *
     * @return array [ 'code' => HTTP status, 0 when the store did not answer, 'data' => the decoded answer or null ]
     */
    private function send_token_replacement( string $current_token, string $new_token ): array {
        $response = wp_remote_post( $this->proxy_url . 'site/rotate-token', [
            'timeout'   => wp_doing_cron() ? self::BACKGROUND_TIMEOUT_CRON : self::BACKGROUND_TIMEOUT,
            'sslverify' => true,
            'headers'   => [
                'Content-Type'     => 'application/json',
                'Accept'           => 'application/json',
                'X-gVectors-Site'  => LicenseModule::get_site_domain(),
                'X-gVectors-Token' => $current_token,
            ],
            'body'      => wp_json_encode( [ 'new_token' => $new_token ] ),
        ] );
        
        if( is_wp_error( $response ) ) {
            $this->pause_background_requests();
            
            return [ 'code' => 0, 'data' => null ];
        }
        
        $code = (int) wp_remote_retrieve_response_code( $response );
        if( $code >= 500 ) $this->pause_background_requests();
        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        
        return [ 'code' => $code, 'data' => is_array( $data ) ? $data : null ];
    }
    
    /**
     * The store could not be reached or failed: background requests are skipped for PAUSE_AFTER_FAILURE.
     * Their callers get the answer of a failed connection, which changes nothing locally.
     */
    private function pause_background_requests(): void {
        set_transient( $this->store_down_transient_name, time(), self::PAUSE_AFTER_FAILURE );
    }
    
    /**
     * Get product prices
     */
    public function get_prices( string $product_id ): array {
        $cached = get_transient( $this->prices_transient_name . $product_id );
        if( $cached !== false ) return $cached;
        
        $response = $this->request( 'products/' . $product_id . '/prices', [], 'GET' );
        if( ! empty( $response['success'] ) && ! empty( $response['data'] ) ) {
            set_transient( $this->prices_transient_name . $product_id, $response['data'], 6 * HOUR_IN_SECONDS );
            
            return $response['data'];
        }
        
        return [];
    }
    
    // ==========================================
    // Checkout
    // ==========================================
    
    /**
     * Create a checkout transaction server-side via the proxy.
     * Returns transaction_id for Paddle.js to open the checkout overlay.
     */
    public function check_overlap( string $price_id, string $product_id ): array {
        return $this->request( 'checkout/check-overlap', [
            'price_id'   => $price_id,
            'product_id' => $product_id,
        ] );
    }
    
    public function create_checkout( string $price_id, string $product_id = '', array $custom_data = [], ?array $checkout_options = null ): array {
        $body = [
            'price_id'    => $price_id,
            'product_id'  => $product_id,
            'custom_data' => $custom_data,
        ];
        if( $checkout_options ) {
            $body['checkout_options'] = $checkout_options;
        }
        
        return $this->request( 'checkout', $body );
    }
    
    /**
     * Poll/verify a transaction status after checkout
     */
    public function verify_transaction( string $transaction_id ): array {
        return $this->request( 'verify-transaction', [
            'transaction_id' => $transaction_id,
        ],                     'GET' );
    }

    /**
     * Abandoned-checkout phase check: is the transaction still unpaid?
     * The proxy attaches the phase discount and returns the recovery email.
     */
    public function check_abandoned( string $transaction_id, int $phase_minutes ): array {
        return $this->request( 'abandoned-checkout', [
            'transaction_id' => $transaction_id,
            'phase'          => $phase_minutes,
        ],                     'GET' );
    }
    
    // ==========================================
    // License
    // ==========================================
    
    /**
     * Activate a license key for this site
     */
    public function activate_license( string $license_key, string $product_id = '' ): array {
        return $this->request( 'license/activate', [
            'license_key' => $license_key,
            'product_id'  => $product_id,
        ] );
    }
    
    /**
     * Unified activation — send any key type to license/activate; proxy detects the type.
     * Pass an empty string for $key to trigger activate-by-domain.
     */
    public function activate_unified( string $key, string $product_id = '' ): array {
        return $this->request( 'license/activate', [
            'key'        => $key,
            'product_id' => $product_id,
        ] );
    }
    
    /**
     * Activate licenses by transaction ID (optionally for a specific product)
     */
    public function activate_license_by_transaction( string $transaction_id, string $product_id = '' ): array {
        return $this->request( 'license/activate', [
            'key'        => $transaction_id,
            'product_id' => $product_id,
        ] );
    }
    
    /**
     * Activate all licenses registered for this site's domain
     */
    public function activate_licenses_by_domain(): array {
        return $this->request( 'license/activate', [ 'key' => '' ] );
    }
    
    /**
     * Deactivate a license key for this site
     */
    public function deactivate_license( string $license_key ): array {
        return $this->request( 'license/deactivate', [
            'license_key' => $license_key,
        ] );
    }
    
    /**
     * Validate/check a license key status
     */
    public function validate_license( string $license_key ): array {
        return $this->request( 'license/validate', [
            'license_key' => $license_key,
        ] );
    }
    
    /**
     * Validate multiple license keys in a single request.
     * Returns: { success: true, data: { licenses: { 'gvl_xxx': { status, valid, ... }, ... } } }
     */
    public function validate_licenses_batch( array $license_keys ): array {
        return $this->request( 'license/validate-batch', [
            'license_keys' => $license_keys,
        ] );
    }
    
    // ==========================================
    // Subscription
    // ==========================================
    
    /**
     * Get subscription details
     */
    public function get_subscription( string $subscription_id ): array {
        return $this->request( 'subscription/' . $subscription_id, [], 'GET' );
    }
    
    public function get_license_timeline( string $license_key ): array {
        return $this->request( 'license/timeline', [ 'license_key' => $license_key ] );
    }
    
    /**
     * Cancel a subscription
     */
    public function cancel_subscription( string $subscription_id ): array {
        return $this->request( 'subscription/' . $subscription_id . '/cancel' );
    }
    
    /**
     * Pause a subscription
     */
    public function pause_subscription( string $subscription_id ): array {
        return $this->request( 'subscription/' . $subscription_id . '/pause' );
    }
    
    /**
     * Resume a paused subscription
     */
    public function resume_subscription( string $subscription_id ): array {
        return $this->request( 'subscription/' . $subscription_id . '/resume' );
    }
    
    /**
     * Update subscription payment method
     */
    public function update_subscription_payment( string $subscription_id ): array {
        return $this->request( 'subscription/' . $subscription_id . '/update-payment' );
    }
    
    /**
     * Get Paddle customer portal URL for a subscription
     */
    public function get_subscription_portal_url( string $subscription_id ): array {
        return $this->request( 'subscription/' . $subscription_id . '/portal-url' );
    }
    
    // ==========================================
    // Legacy License (old gVectors license system)
    // ==========================================
    
    /**
     * Check if an addon has a valid legacy license (from the old wp_gvt_activation_keys system)
     * for this site domain. The proxy server checks the old license tables.
     *
     * Returns: { success: true, data: { has_legacy_license: bool, status: 'active'|'expired', expired: bool, ... } }
     */
    public function check_legacy_license( string $plugin_slug ): array {
        return $this->request( 'addon/check-legacy-license', [
            'plugin_slug' => $plugin_slug,
        ] );
    }
    
    /**
     * Batch-check legacy licenses for multiple addon slugs in a single request.
     * More efficient than individual calls during cron verification.
     *
     * Returns: { success: true, data: { addons: { 'slug' => { has_legacy_license: bool, status: ..., ... }, ... } } }
     */
    public function check_legacy_licenses_batch( array $plugin_slugs ): array {
        return $this->request( 'addon/check-legacy-licenses', [
            'plugin_slugs' => $plugin_slugs,
        ] );
    }
    
    /**
     * Migrate an active legacy gVectors license to the new Paddle-based license system.
     * The proxy server creates a new row in the licenses table using the original activation
     * key.  Returns full license data that the client stores in gvectors_licenses so that
     * all future validation and update flows run through the new system.
     */
    public function activate_legacy_license( string $plugin_slug ): array {
        return $this->request( 'addon/activate-legacy-license', [
            'plugin_slug' => $plugin_slug,
        ] );
    }
    
    // ==========================================
    // Addon Updates
    // ==========================================
    
    /**
     * Get the full list of all available addons from the proxy server (installed or not).
     * Returns an array of addons with slug, name, version, description.
     */
    public function get_all_addons(): array {
        $cached = get_transient( $this->all_addons_transient_name );
        if( $cached !== false ) return [ 'success' => true, 'data' => $cached ];
        
        $response = $this->request( 'addon/list', [], 'GET' );
        if( ! empty( $response['success'] ) && ! empty( $response['data']['addons'] ) ) {
            set_transient( $this->all_addons_transient_name, $response['data'], 12 * HOUR_IN_SECONDS );
            
            return $response;
        }
        
        return $response;
    }
    
    // ==========================================
    // Addon Downloads
    // ==========================================
    
    /**
     * Get a signed download URL for an addon
     *
     * @param bool $awaited WordPress is installing an update of this addon right now — see request()
     */
    public function get_addon_download_url( string $product_id, string $license_key, bool $awaited = false ): array {
        return $this->request( 'addon/download-url', [
            'product_id'  => $product_id,
            'license_key' => $license_key,
        ], 'POST', $awaited );
    }
    
    /**
     * The same for an update of an addon covered by an old-store license: there is no license key, the
     * store finds the license by plugin slug and site. A store that doesn't have this endpoint yet
     * answers with code 404.
     */
    public function get_legacy_addon_download_url( string $plugin_slug ): array {
        return $this->request( 'addon/legacy-download-url', [
            'plugin_slug' => $plugin_slug,
        ], 'POST', true );
    }
    
    // ==========================================
    // Trial
    // ==========================================
    
    /**
     * Start a free trial for a product
     */
    public function start_trial( string $product_id ): array {
        return $this->request( 'trial/start', [
            'product_id' => $product_id,
        ] );
    }
    
    // ==========================================
    // Account / Customer
    // ==========================================
    
    /**
     * Get customer account info (purchases, subscriptions, licenses)
     */
    public function get_account(): array {
        return $this->request( 'account', [], 'GET' );
    }
    
    /**
     * Clear all cached data
     */
    public function clear_cache(): void {
        delete_transient( $this->products_transient_name );
        delete_transient( $this->all_addons_transient_name );
        
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Removes the cached price transients by name prefix; WordPress has no function to delete transients by prefix.
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM $wpdb->options WHERE option_name LIKE %s OR option_name LIKE %s",
                '_transient_' . $this->prices_transient_name . '%',
                '_transient_timeout_' . $this->prices_transient_name . '%'
            )
        );
    }
}
