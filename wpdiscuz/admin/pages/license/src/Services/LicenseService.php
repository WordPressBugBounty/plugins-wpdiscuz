<?php

namespace gVectors\License\Services;

use gVectors\License\Config;
use gVectors\License\LicenseModule;

// Exit if accessed directly
if( ! defined( 'ABSPATH' ) ) exit;

/**
 * Manages license storage, validation, and revalidation.
 * Licenses are stored locally, but the proxy server is the source of truth.
 */
class LicenseService {
    /**
     * Final answers from the store: the license is over. It is kept, marked 'refunded' or 'invalid', so the
     * Addons page can show what happened. Nothing is removed from the site and no addon is ever deleted;
     * only a refund the store itself reports switches the addon off.
     */
    const TERMINAL_STATUSES = [ 'invalid' ];
    const REFUND_REASONS    = [ 'refunded' ];
    /**
     * A kept license in one of these statuses is not a usable license: it gets no updates, and its addon
     * no longer counts as licensed.
     */
    const UNUSABLE_STATUSES = [ 'refunded', 'invalid' ];
    public  $apiService;
    public  $tampered_option;
    public  $expired_notice_option;
    private $config;
    private $batch_cache_key;
    private $option_key;
    
    public function __construct( Config $config, ApiService $apiService ) {
        $this->config                = $config;
        $this->apiService            = $apiService;
        $this->batch_cache_key       = $this->config->get_core_plugin_slug() . '_gvectors_batch_validation';
        $this->option_key            = $this->config->get_core_plugin_slug() . '_gvectors_licenses';
        $this->tampered_option       = $this->config->get_core_plugin_slug() . '_gvectors_tampered_addons';
        $this->expired_notice_option = $this->config->get_core_plugin_slug() . '_gvectors_expired_license_notices';
        $this->init_hooks();
    }
    
    private function init_hooks() {
        add_action( 'gvectors_daily_cron', [ $this, 'maybe_revalidate_all' ] );
        if( ! wp_next_scheduled( 'gvectors_revalidate' ) ) {
            wp_schedule_event( time(), 'daily', 'gvectors_revalidate' );
        }
        add_action( 'gvectors_revalidate', [ $this, 'maybe_revalidate_all' ] );
    }
    
    /**
     * Check if a product has an active license
     */
    public function is_active( string $product_id ): bool {
        $license = $this->get( $product_id );
        if( empty( $license ) || empty( $license['status'] ) ) return false;
        if( ! in_array( $license['status'], [ 'active', 'trial' ], true ) ) return false;
        $expires_ts = ! empty( $license['expires_at'] ) ? strtotime( $license['expires_at'] ) : false;
        if( $expires_ts !== false && $expires_ts < time() ) return false;
        
        return true;
    }
    
    /**
     * Can the site rely on this stored license? Anything but a refunded or invalid one: an expired or
     * cancelled license still makes its addon a licensed copy, it only stops the updates.
     */
    public static function is_usable( array $license ): bool {
        return ! in_array( $license['status'] ?? '', self::UNUSABLE_STATUSES, true );
    }
    
    /**
     * Get a license for a specific product
     */
    public function get( string $product_id ): array {
        $licenses = $this->get_all();
        
        return $licenses[ $product_id ] ?? [];
    }
    
    /**
     * Get all stored licenses
     */
    public function get_all(): array {
        return get_option( $this->option_key, [] );
    }
    
    /**
     * Check if a product is on trial
     */
    public function is_trial( string $product_id ): bool {
        $license = $this->get( $product_id );
        
        return ! empty( $license ) && $license['status'] === 'trial';
    }
    
    /**
     * Validate all licenses via a single batch call (or use cache), then return
     * the result for the requested product along with ALL updated licenses.
     *
     * Called by the AJAX validate button. One click validates everything.
     *
     * Returns valid / reason / error / status / removed / addon_deleted (the last two are always false now), plus:
     *   'all_licenses' => array (full refreshed licenses keyed by product_id)
     *   'cached' => bool
     */
    public function validate_with_cache( string $product_id = '' ): array {
        // If a recent batch cache exists, all local data is already up to date
        $cached    = get_transient( $this->batch_cache_key );
        $is_cached = ! empty( $cached ) && ! empty( $cached['time'] );
        
        if( ! $is_cached ) {
            // No cache — fetch fresh batch and process ALL licenses
            $status = $this->batch_validate_and_cache();
            
            if( $status === 'server_unavailable' ) {
                return [
                    'valid'         => false,
                    'reason'        => 'server_unavailable',
                    'error'         => __( 'Could not reach the license server. Your current license status is preserved. Will retry automatically.', 'gvectors' ),
                    'status'        => '',
                    'removed'       => false,
                    'addon_deleted' => false,
                    'all_licenses'  => $this->get_all(),
                ];
            }
        }
        
        $all_licenses = $this->get_all();
        
        // If a specific product was requested, return its individual result
        if( ! empty( $product_id ) ) {
            $license = $this->get( $product_id );
            $valid   = ! empty( $license ) && ! empty( $license['status'] ) && in_array( $license['status'], [ 'active', 'trial' ], true );
            
            if( $valid && ! empty( $license['expires_at'] ) ) {
                $expires_ts = strtotime( $license['expires_at'] );
                if( $expires_ts !== false && $expires_ts < time() ) {
                    $valid = false;
                }
            }
            
            $reason = '';
            if( ! $valid && ! empty( $license['status'] ) ) {
                $reason = $license['status'];
            }
            if( empty( $license ) ) {
                $reason = 'missing';
            }
            
            return [
                'valid'         => $valid,
                'reason'        => $reason,
                'error'         => '',
                'status'        => $license['status'] ?? '',
                'removed'       => empty( $license ),
                'addon_deleted' => false,
                'all_licenses'  => $all_licenses,
                'cached'        => $is_cached,
            ];
        }
        
        // No specific product — return summary for all
        // Consider valid if all licenses are active/trial
        $all_valid = true;
        foreach( $all_licenses as $lic ) {
            if( empty( $lic['status'] ) || ! in_array( $lic['status'], [ 'active', 'trial' ], true ) ) {
                $all_valid = false;
                break;
            }
            if( ! empty( $lic['expires_at'] ) ) {
                $expires_ts = strtotime( $lic['expires_at'] );
                if( $expires_ts !== false && $expires_ts < time() ) {
                    $all_valid = false;
                    break;
                }
            }
        }
        
        return [
            'valid'         => $all_valid,
            'reason'        => $all_valid ? '' : 'some_invalid',
            'error'         => '',
            'status'        => '',
            'removed'       => false,
            'addon_deleted' => false,
            'all_licenses'  => $all_licenses,
            'cached'        => $is_cached,
        ];
    }
    
    /**
     * Statuses that indicate a license is permanently invalid and should be removed locally.
     */
    
    /**
     * Perform a batch validation for all stored licenses, process each result
     * (update local DB/options), and cache the raw results.
     *
     * Returns 'server_unavailable' on server error, 'ok' on success, 'empty' if no licenses.
     */
    public function batch_validate_and_cache(): string {
        $licenses = $this->get_all();
        if( empty( $licenses ) ) return 'empty';
        
        $key_to_product = []; // license_key => product_id
        foreach( $licenses as $product_id => $license ) {
            if( ! empty( $license['license_key'] ) ) {
                $key_to_product[ $license['license_key'] ] = $product_id;
            }
        }
        if( empty( $key_to_product ) ) return 'empty';
        
        $response = $this->apiService->validate_licenses_batch( array_keys( $key_to_product ) );
        
        if( $this->is_server_error( $response ) ) return 'server_unavailable';
        
        if( empty( $response['success'] ) || empty( $response['data']['licenses'] ) ) return 'empty';
        
        $batch_results = $response['data']['licenses'];
        
        // Cache the raw batch results
        set_transient( $this->batch_cache_key, [
            'time'     => time(),
            'licenses' => $batch_results,
        ],             $this->config->get_license_batch_cache_ttl() );
        
        // Process every license result — update local storage and notices
        foreach( $key_to_product as $license_key => $product_id ) {
            if( ! isset( $batch_results[ $license_key ] ) ) continue;

            $result     = $batch_results[ $license_key ];
            $license    = $licenses[ $product_id ];
            $product_id = $this->sync_product_key( $product_id, $result );
            if( $product_id === '' ) continue;

            if( ! empty( $result['success'] ) && ! empty( $result['data'] ) ) {
                $this->save( $product_id, $result['data'] );
                
                // Clear any expired notice for this license
                $plugin_slug = $result['data']['plugin_slug'] ?? '';
                if( $plugin_slug ) {
                    $expired_notices = get_option( $this->expired_notice_option, [] );
                    if( isset( $expired_notices[ $plugin_slug ] ) ) {
                        unset( $expired_notices[ $plugin_slug ] );
                        update_option( $this->expired_notice_option, $expired_notices );
                    }
                }
            } else {
                $this->process_failed_revalidation( $product_id, $license, $result );
            }
        }
        
        return 'ok';
    }
    
    /**
     * Store/update a license locally
     */
    public function save( string $product_id, array $license_data ): bool {
        $licenses = $this->get_all();
        
        // Guard: Never overwrite a locally-stored active lifetime license with a subscription license.
        // Only protect lifetime licenses that are still valid (active/trial status), and only against
        // ANOTHER license: what the store says about the same key (a corrected expiry date, a new status)
        // is always taken, which also refreshes last_validated so the key isn't re-sent every day.
        $existing        = $licenses[ $product_id ] ?? [];
        $existing_status = $existing['status'] ?? '';
        $incoming_key    = (string) ( $license_data['license_key'] ?? '' );
        $same_license    = $incoming_key !== '' && $incoming_key === (string) ( $existing['license_key'] ?? '' );
        if( ! empty( $existing ) && empty( $existing['expires_at'] ) && ! empty( $license_data['expires_at'] )
            && in_array( $existing_status, [ 'active', 'trial', '' ] ) && ! $same_license ) {
            return true;
        }
        
        $license_data['last_validated'] = time();
        $licenses[ $product_id ]        = wp_parse_args( $license_data, [
            'license_key'     => '',
            'product_id'      => $product_id,
            'subscription_id' => '',
            'status'          => '',
            'expires_at'      => '',
            'activated_at'    => '',
            'site_domain'     => LicenseModule::get_site_domain(),
            'customer_id'     => '',
            'plan_name'       => '',
            'last_validated'  => time(),
        ] );
        
        return update_option( $this->option_key, $licenses );
    }
    
    /**
     * Did the store fail to answer at all (connection failure, non-JSON answer, 5xx, 401, 403, 429)?
     * Such an answer says nothing about any license: local state stays as it is and the check is retried.
     */
    private function is_server_error( array $response ): bool {
        $code = $response['code'] ?? 0;
        
        return $code === 'wp_error'
               || $code === 'invalid_response'
               || ( is_int( $code ) && ( $code >= 500 || $code === 401 || $code === 403 || $code === 429 ) );
    }
    
    /**
     * What a failed validation of one license means. The store's own fields decide (`data.invalid_reason`,
     * `data.status`); the English error text is read only when the store sent neither.
     *
     * @return array {
     *     @type string $status   Status reported by the store ('' when unknown)
     *     @type string $reason   Why the license is not valid: 'refunded', 'expired', 'not_found', ... ('' when unknown)
     *     @type bool   $terminal The license is over: refunded, unknown to the store, or reported invalid
     *     @type bool   $refunded The store itself reported a refund in `data.invalid_reason`
     * }
     */
    private function classify_failure( array $result ): array {
        $data     = ( isset( $result['data'] ) && is_array( $result['data'] ) ) ? $result['data'] : [];
        $status   = ( isset( $data['status'] ) && is_string( $data['status'] ) ) ? $data['status'] : '';
        $reason   = ( isset( $data['invalid_reason'] ) && is_string( $data['invalid_reason'] ) ) ? $data['invalid_reason'] : '';
        $refunded = in_array( $reason, self::REFUND_REASONS, true );
        
        if( $reason === '' && $status === '' ) {
            $error = (string) ( $result['error'] ?? '' );
            if( preg_match( '/invalid:\s*(.+)$/i', $error, $m ) ) {
                $reason = trim( $m[1] );
            } elseif( stripos( $error, 'expired' ) !== false ) {
                $reason = 'expired';
            } elseif( stripos( $error, 'not found' ) !== false ) {
                $reason = 'not_found';
                $status = 'invalid';
            }
        }
        
        return [
            'status'   => $status,
            'reason'   => $reason,
            'terminal' => in_array( $reason, self::REFUND_REASONS, true ) || in_array( $status, self::TERMINAL_STATUSES, true ) || $reason === 'not_found',
            'refunded' => $refunded,
        ];
    }
    
    /**
     * Process a failed batch revalidation result for a single license.
     */
    private function process_failed_revalidation( string $product_id, array $license, array $result ): void {
        $failure       = $this->classify_failure( $result );
        $server_status = $failure['status'];
        $server_reason = $failure['reason'];
        
        if( $failure['terminal'] && self::is_legacy_license( $license ) ) {
            $this->keep_legacy_license( $product_id, $license );
        } elseif( $failure['terminal'] ) {
            // The license is over, but nothing leaves the site: the row stays, marked, so the Addons page
            // shows what happened, and the addon stays installed with all its data and settings
            $plugin_slug               = $license['plugin_slug'] ?? '';
            $license['status']         = in_array( $server_reason, self::REFUND_REASONS, true ) ? 'refunded' : 'invalid';
            $license['invalid_reason'] = $server_reason;
            $license['last_validated'] = time();
            $this->save( $product_id, $license );
            
            if( $plugin_slug ) {
                // No longer an expired license waiting for a renewal
                $expired_notices = get_option( $this->expired_notice_option, [] );
                if( isset( $expired_notices[ $plugin_slug ] ) ) {
                    unset( $expired_notices[ $plugin_slug ] );
                    update_option( $this->expired_notice_option, $expired_notices );
                }
                
                // Only a refund the store itself reported switches the addon off, and not while another
                // usable license on this site (a bundle, a second purchase) still covers the same addon
                if( $failure['refunded'] && ! $this->has_other_usable_license( $plugin_slug, $product_id ) ) {
                    $this->deactivate_refunded_addon( $plugin_slug );
                }
            }
        } else {
            // Non-terminal: update local license with server data
            $server_data        = ( ! empty( $result['data'] ) && is_array( $result['data'] ) ) ? $result['data'] : [];
            $has_license_fields = ! empty( $server_data['license_key'] ) || ! empty( $server_data['status'] ) || ! empty( $server_data['expires_at'] );
            
            if( $has_license_fields ) {
                $updated                   = wp_parse_args( $server_data, $license );
                $updated['last_validated'] = time();
                $this->save( $product_id, $updated );
            } else {
                if( $server_status ) {
                    $license['status'] = $server_status;
                } elseif( $server_reason === 'expired' ) {
                    $license['status'] = 'expired';
                }
                $license['last_validated'] = time();
                $this->save( $product_id, $license );
            }
            
            if( in_array( $server_status, [ 'expired', 'cancelled' ], true ) || $server_reason === 'expired' ) {
                $this->update_expired_notice( $product_id );
            }
        }
    }
    
    /**
     * A license migrated from the old gVectors store (legacy activation key).
     */
    private static function is_legacy_license( array $license ): bool {
        return ( $license['plan_name'] ?? '' ) === 'Legacy License';
    }
    
    /**
     * A legacy license the server no longer knows or reports invalid: old-store owners keep using their
     * addon for life, so the license is kept as expired (no updates) and the addon is never deactivated or deleted.
     */
    private function keep_legacy_license( string $product_id, array $license ): void {
        $license['status']         = 'expired';
        $license['last_validated'] = time();
        $this->save( $product_id, $license );
        $this->update_expired_notice( $product_id );
    }
    
    /**
     * If the server reports a real Paddle product_id different from the local key
     * (e.g. a migrated legacy license stored under its plugin slug), move the local
     * license to that key so the store UI treats it like any purchased license.
     * Returns the key to continue with, or '' when the entry was dropped because an
     * active license already exists under the server's product_id.
     */
    private function sync_product_key( string $product_id, array $result ): string {
        $server_pid = $result['data']['product_id'] ?? '';
        if( ! is_string( $server_pid ) || strpos( $server_pid, 'pro_' ) !== 0 || $server_pid === $product_id ) return $product_id;

        $licenses = $this->get_all();
        if( ! isset( $licenses[ $product_id ] ) ) return $product_id;

        $keep_existing = isset( $licenses[ $server_pid ] ) && $this->is_active( $server_pid );
        if( ! $keep_existing ) {
            $licenses[ $server_pid ]               = $licenses[ $product_id ];
            $licenses[ $server_pid ]['product_id'] = $server_pid;
        }
        unset( $licenses[ $product_id ] );
        update_option( $this->option_key, $licenses );

        return $keep_existing ? '' : $server_pid;
    }

    /**
     * Remove a license for a product
     */
    public function remove( string $product_id ): bool {
        $licenses = $this->get_all();
        if( isset( $licenses[ $product_id ] ) ) {
            unset( $licenses[ $product_id ] );
            
            return update_option( $this->option_key, $licenses );
        }
        
        return true;
    }
    
    /**
     * Does another license row on this site, a usable one, cover the same addon?
     */
    private function has_other_usable_license( string $plugin_slug, string $except_product_id ): bool {
        foreach( $this->get_all() as $product_id => $license ) {
            if( (string) $product_id === $except_product_id || ! is_array( $license ) ) continue;
            if( ( $license['plugin_slug'] ?? '' ) === $plugin_slug && ! empty( $license['license_key'] ) && self::is_usable( $license ) ) return true;
        }

        return false;
    }

    /**
     * A refunded license: switch its addon off on this site, without its deactivation routine and never
     * for a whole network. Nothing is deleted: the addon's files, data and settings stay, so buying it
     * again brings everything back.
     */
    private function deactivate_refunded_addon( string $plugin_slug ): void {
        if( empty( $plugin_slug ) ) return;
        
        if( ! function_exists( 'get_plugins' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        
        foreach( array_keys( get_plugins() ) as $plugin_file ) {
            if( strpos( $plugin_file, $plugin_slug . '/' ) === 0 && is_plugin_active( $plugin_file ) ) {
                deactivate_plugins( $plugin_file, true, false );
            }
        }
    }
    
    /**
     * Update the expired license notice for a specific product.
     */
    private function update_expired_notice( string $product_id ): void {
        $license = $this->get( $product_id );
        if( empty( $license ) ) return;
        
        $plugin_slug = $license['plugin_slug'] ?? '';
        if( empty( $plugin_slug ) ) return;
        // Addon not physically installed — no notice needed
        if( ! is_dir( WP_PLUGIN_DIR . '/' . $plugin_slug ) ) return;

        $expired_notices                 = get_option( $this->expired_notice_option, [] );
        $expired_notices[ $plugin_slug ] = [
            'product_name' => $license['product_name'] ?? $plugin_slug,
            'status'       => $license['status'] ?? 'expired',
            'expires_at'   => $license['expires_at'] ?? '',
            'has_update'   => false,
        ];
        update_option( $this->expired_notice_option, $expired_notices );
    }
    
    /**
     * Revalidate all stored licenses (called by cron).
     * Uses batch validation to check all licenses in a single API call.
     */
    public function maybe_revalidate_all(): void {
        $licenses = $this->get_all();
        if( empty( $licenses ) ) return;
        
        // Collect license keys that need revalidation
        $keys_to_validate = []; // license_key => product_id
        foreach( $licenses as $product_id => $license ) {
            if( $this->needs_revalidation( $product_id ) && ! empty( $license['license_key'] ) ) {
                $keys_to_validate[ $license['license_key'] ] = $product_id;
            }
        }
        
        if( empty( $keys_to_validate ) ) return;
        
        $response = $this->apiService->validate_licenses_batch( array_keys( $keys_to_validate ) );
        
        // Server/network error — don't touch local state, retry on next cron
        if( $this->is_server_error( $response ) ) return;
        
        if( empty( $response['success'] ) || empty( $response['data']['licenses'] ) ) return;
        
        $batch_results = $response['data']['licenses'];
        
        // Cache the raw batch results so individual Validate clicks can reuse them
        set_transient( $this->batch_cache_key, [
            'time'     => time(),
            'licenses' => $batch_results,
        ],             $this->config->get_license_batch_cache_ttl() );
        
        foreach( $keys_to_validate as $license_key => $product_id ) {
            if( ! isset( $batch_results[ $license_key ] ) ) continue;
            
            $result     = $batch_results[ $license_key ];
            $license    = $licenses[ $product_id ];
            $product_id = $this->sync_product_key( $product_id, $result );
            if( $product_id === '' ) continue;

            if( ! empty( $result['success'] ) && ! empty( $result['data'] ) ) {
                // License is valid — update local data
                $this->save( $product_id, $result['data'] );
            } else {
                // License validation failed — process like single "revalidate"
                $this->process_failed_revalidation( $product_id, $license, $result );
            }
        }
    }
    
    /**
     * Check if the license needs revalidation
     */
    public function needs_revalidation( string $product_id ): bool {
        $license = $this->get( $product_id );
        if( empty( $license ) ) return false;
        $last = isset( $license['last_validated'] ) ? (int) $license['last_validated'] : 0;
        
        return ( time() - $last ) > $this->config->get_license_revalidation_period();
    }
    
    /**
     * Unified activation: proxy detects key type (gvl_*, txn_*, legacy, or empty=by-domain).
     * Saves whatever license(s) the proxy returns into the local gvectors_licenses option.
     */
    public function activate_unified( string $key, string $product_id = '' ): array {
        $response = $this->apiService->activate_unified( $key, $product_id );
        
        if( ! empty( $response['success'] ) ) {
            // Transaction / by-domain response: data.activated[] array
            if( ! empty( $response['data']['activated'] ) ) {
                foreach( $response['data']['activated'] as $license_data ) {
                    $pid = ! empty( $license_data['product_id'] ) ? $license_data['product_id'] : '';
                    if( $pid ) {
                        $this->save( $pid, $license_data );
                    }
                }
            } // Single license response (gvl_* or legacy key): data.license_key present
            elseif( ! empty( $response['data']['license_key'] ) ) {
                $pid = ! empty( $response['data']['product_id'] ) ? $response['data']['product_id'] : $product_id;
                if( $pid ) {
                    $this->save( $pid, $response['data'] );
                }
            }
        }
        
        return $response;
    }
    
    /**
     * Activate a license key
     */
    public function activate( string $license_key, string $product_id = '' ): array {
        $response = $this->apiService->activate_license( $license_key, $product_id );
        
        if( ! empty( $response['success'] ) && ! empty( $response['data'] ) ) {
            $pid = ! empty( $response['data']['product_id'] ) ? $response['data']['product_id'] : $product_id;
            if( $pid ) {
                $this->save( $pid, $response['data'] );
            }
        }
        
        return $response;
    }
    
    /**
     * Activate licenses by transaction ID
     */
    public function activate_by_transaction( string $transaction_id, string $product_id = '' ): array {
        $response = $this->apiService->activate_license_by_transaction( $transaction_id, $product_id );
        
        if( ! empty( $response['success'] ) && ! empty( $response['data']['activated'] ) ) {
            foreach( $response['data']['activated'] as $license_data ) {
                $pid = ! empty( $license_data['product_id'] ) ? $license_data['product_id'] : '';
                if( $pid ) {
                    $this->save( $pid, $license_data );
                }
            }
        }
        
        return $response;
    }
    
    /**
     * Activate all licenses registered for this site's domain
     */
    public function activate_by_domain(): array {
        $response = $this->apiService->activate_licenses_by_domain();
        
        if( ! empty( $response['success'] ) && ! empty( $response['data']['activated'] ) ) {
            foreach( $response['data']['activated'] as $license_data ) {
                $pid = ! empty( $license_data['product_id'] ) ? $license_data['product_id'] : '';
                if( $pid ) {
                    $this->save( $pid, $license_data );
                }
            }
        }
        
        return $response;
    }
    
    /**
     * Deactivate a license key
     */
    public function deactivate( string $product_id ): array {
        $license = $this->get( $product_id );
        if( empty( $license ) || empty( $license['license_key'] ) ) {
            return [ 'success' => false, 'error' => 'No license found for this product' ];
        }
        
        $response = $this->apiService->deactivate_license( $license['license_key'] );
        
        if( ! empty( $response['success'] ) ) {
            $this->remove( $product_id );
        } elseif( ! self::is_usable( $license ) ) {
            // A refunded or invalid license has nothing left to release on the store (the store may not
            // even know the key any more): the row can always be cleared from this site
            $this->remove( $product_id );
            
            return [ 'success' => true ];
        }
        
        return $response;
    }
    
    /**
     * Get a license status label
     */
    public function get_status_label( string $product_id ): string {
        $license = $this->get( $product_id );
        if( empty( $license ) ) return __( 'Not Licensed', 'gvectors' );
        
        $labels = [
            'active'    => __( 'Active', 'gvectors' ),
            'trial'     => __( 'Trial', 'gvectors' ),
            'expired'   => __( 'Expired', 'gvectors' ),
            'cancelled' => __( 'Cancelled', 'gvectors' ),
            'past_due'  => __( 'Past Due', 'gvectors' ),
            'paused'    => __( 'Paused', 'gvectors' ),
            'refunded'  => __( 'Refunded', 'gvectors' ),
            'invalid'   => __( 'Invalid', 'gvectors' ),
        ];
        
        $status = $license['status'] ?? '';
        
        return $labels[ $status ] ?? __( 'Unknown', 'gvectors' );
    }
}
