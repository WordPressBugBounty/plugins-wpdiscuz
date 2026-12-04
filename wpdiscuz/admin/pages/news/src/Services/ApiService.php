<?php

namespace gVectors\News\Services;

use gVectors\News\Config;
use gVectors\News\NewsModule;

// Exit if accessed directly
if( ! defined( 'ABSPATH' ) ) exit;

/**
 * Thin HTTP client for the gVectors proxy server (news + at-risk endpoints).
 *
 * IMPORTANT: every request passes is_allowed(), which request() checks itself as a
 * hard guard, so a coding mistake can never produce an outbound request the site did
 * not agree to. A new endpoint is refused until it is given a rule there.
 */
class ApiService {
    public const ENDPOINT_NEWS    = 'news';
    public const ENDPOINT_AT_RISK = 'at-risk-licenses';

    private $config;
    private $prefs;
    private $proxy_url;

    public function __construct( Config $config, PrefsService $prefs ) {
        $this->config    = $config;
        $this->prefs     = $prefs;
        $this->proxy_url = trailingslashit( $config->get_proxy_server_url() );
    }

    /**
     * May this site send the given request to the store right now?
     *
     *  - /news: only after the administrator's opt-in (the master switch).
     *  - /at-risk-licenses: only for a site that holds an addon license. The reminders are about
     *    licenses bought for this site, like the license module's own daily check, so they need no
     *    opt-in; and the opt-in is for news, so it does not send addon data from a site that has
     *    no license to be reminded about. Without the opt-in the request also needs at least one
     *    of the two license email categories to be on for the site: with both off there is nothing
     *    to send, so nothing is asked.
     *  - anything else: never.
     */
    public function is_allowed( string $endpoint ): bool {
        $opted_in = (bool) get_option( $this->config->get_service_enabled_option() );

        if( $endpoint === self::ENDPOINT_NEWS ) return $opted_in;
        if( $endpoint !== self::ENDPOINT_AT_RISK ) return false;
        if( ! NewsModule::holds_licenses() ) return false;

        return $opted_in
            || $this->prefs->site_allows( PrefsService::CHANNEL_EMAILS, 'expiry_reminder' )
            || $this->prefs->site_allows( PrefsService::CHANNEL_EMAILS, 'renewal_offer' );
    }

    /**
     * GET /news — global news items + the news digest email wrapper template.
     * Returns ['news' => [...], 'email_wrapper' => [...]] or null on failure.
     */
    public function get_news( ?int $since = null ): ?array {
        $query = [];
        if( $since !== null && $since > 0 ) {
            $query['since'] = $since;
        }

        $response = $this->request( self::ENDPOINT_NEWS, $query );
        if( empty( $response['success'] ) || ! isset( $response['data']['news'] ) || ! is_array( $response['data']['news'] ) ) {
            return null;
        }

        $purchase   = $response['data']['purchase_email'] ?? null;
        $blocked    = $response['data']['blocked_update_email'] ?? null;
        $cross_sell = $response['data']['cross_sell'] ?? null;

        $recommendations = [];
        foreach( (array) ( $response['data']['recommendations'] ?? [] ) as $rec ) {
            if( ! is_array( $rec ) || empty( $rec['plugin_slug'] ) || ! is_string( $rec['plugin_slug'] ) ) continue;
            if( ! preg_match( '/^[a-zA-Z0-9_\-]+$/', $rec['plugin_slug'] ) ) continue;
            $recommendations[] = [
                'plugin_slug'  => $rec['plugin_slug'],
                'product_name' => isset( $rec['product_name'] ) && is_string( $rec['product_name'] ) ? $rec['product_name'] : $rec['plugin_slug'],
                'reason'       => isset( $rec['reason'] ) && is_string( $rec['reason'] ) ? $rec['reason'] : '',
            ];
        }

        return [
            'news'            => array_values( array_filter( $response['data']['news'], [ $this, 'is_valid_news_item' ] ) ),
            'email_wrapper'   => $this->sanitize_wrapper( $response['data']['email_wrapper'] ?? null ),
            'purchase_email'  => is_array( $purchase ) && ! empty( $purchase['body_html'] ) && is_string( $purchase['body_html'] ) ? [
                'subject'     => isset( $purchase['subject'] ) && is_string( $purchase['subject'] ) ? $purchase['subject'] : '',
                'body_html'   => $purchase['body_html'],
                'license_row' => isset( $purchase['license_row'] ) && is_string( $purchase['license_row'] ) ? $purchase['license_row'] : '',
            ] : null,
            // Cached with the payload for EmailService::handle_blocked_updates(), which sends without a request
            'blocked_update_email' => is_array( $blocked ) && ! empty( $blocked['body_html'] ) && is_string( $blocked['body_html'] ) ? [
                'subject'   => isset( $blocked['subject'] ) && is_string( $blocked['subject'] ) ? $blocked['subject'] : '',
                'body_html' => $blocked['body_html'],
                'row'       => isset( $blocked['row'] ) && is_string( $blocked['row'] ) ? $blocked['row'] : '',
            ] : null,
            'recommendations' => $recommendations,
            'cross_sell'      => is_array( $cross_sell ) && ! empty( $cross_sell['section'] ) && is_string( $cross_sell['section'] ) ? [
                'subject' => isset( $cross_sell['subject'] ) && is_string( $cross_sell['subject'] ) ? $cross_sell['subject'] : '',
                'section' => $cross_sell['section'],
                'item'    => isset( $cross_sell['item'] ) && is_string( $cross_sell['item'] ) ? $cross_sell['item'] : '',
            ] : null,
        ];
    }

    /**
     * GET /at-risk-licenses — subscriptions expiring soon with no active billing.
     * The proxy computes phases and pre-builds the reminder email; this client does no date math.
     *
     * @param array $versions plugin_slug => installed version
     */
    public function get_at_risk_licenses( array $versions ): ?array {
        $query = [];
        foreach( $versions as $slug => $version ) {
            $slug = preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $slug );
            if( $slug === '' ) continue;
            $query[ 'versions[' . $slug . ']' ] = substr( (string) $version, 0, 20 );
        }

        $response = $this->request( self::ENDPOINT_AT_RISK, $query );
        if( empty( $response['success'] ) || ! isset( $response['data']['licenses'] ) || ! is_array( $response['data']['licenses'] ) ) {
            return null;
        }

        return [
            'warning_phases' => array_map( 'intval', (array) ( $response['data']['warning_phases'] ?? [] ) ),
            'winback_phases' => array_map( 'intval', (array) ( $response['data']['winback_phases'] ?? [] ) ),
            'licenses'       => $response['data']['licenses'],
            'past_due'       => is_array( $response['data']['past_due'] ?? null ) ? $response['data']['past_due'] : [],
            'active_offers'  => is_array( $response['data']['active_offers'] ?? null ) ? $response['data']['active_offers'] : [],
            'email'          => $this->sanitize_wrapper( $response['data']['email'] ?? null ),
            'winback_email'  => $this->sanitize_wrapper( $response['data']['winback_email'] ?? null ),
            'dunning_email'  => $this->sanitize_wrapper( $response['data']['dunning_email'] ?? null ),
            'offer_email'    => $this->sanitize_wrapper( $response['data']['offer_email'] ?? null ),
        ];
    }

    /**
     * Authenticated GET request to the proxy server.
     * Hard guard: a request is_allowed() refuses is never sent.
     */
    private function request( string $endpoint, array $query = [] ): array {
        if( ! $this->is_allowed( $endpoint ) ) {
            return [ 'success' => false, 'error' => 'This request is not enabled on this site', 'code' => 'consent_missing' ];
        }

        $url = add_query_arg( $query, $this->proxy_url . ltrim( $endpoint, '/' ) );

        $response = wp_remote_get( $url, [
            'timeout'   => $this->config->get_request_timeout(),
            'sslverify' => true,
            'headers'   => [
                'Accept'           => 'application/json',
                'X-gVectors-Site'  => NewsModule::get_site_domain(),
                'X-gVectors-Token' => NewsModule::get_site_token(),
            ],
        ] );

        if( is_wp_error( $response ) ) {
            $this->log( $endpoint, $response->get_error_message() );

            return [ 'success' => false, 'error' => $response->get_error_message(), 'code' => 'wp_error' ];
        }

        $code = wp_remote_retrieve_response_code( $response );
        $data = json_decode( wp_remote_retrieve_body( $response ), true );

        if( $code < 200 || $code >= 300 || ! is_array( $data ) ) {
            $this->log( $endpoint, 'HTTP ' . $code );

            return [ 'success' => false, 'error' => $data['error'] ?? 'HTTP Error ' . $code, 'code' => $code ];
        }

        return $data;
    }

    /**
     * Schema sanity check for a news item coming from the proxy.
     */
    private function is_valid_news_item( $item ): bool {
        return is_array( $item )
            && ! empty( $item['id'] ) && is_string( $item['id'] )
            && preg_match( '/^[a-f0-9\-]{36}$/', $item['id'] )
            && isset( $item['title'] ) && is_string( $item['title'] )
            && isset( $item['type'] ) && is_string( $item['type'] );
    }

    /**
     * Schema sanity check for email wrapper/body structures.
     */
    private function sanitize_wrapper( $wrapper ): ?array {
        if( ! is_array( $wrapper ) || empty( $wrapper['body_html'] ) || ! is_string( $wrapper['body_html'] ) ) {
            return null;
        }

        return [
            'subject'   => isset( $wrapper['subject'] ) && is_string( $wrapper['subject'] ) ? $wrapper['subject'] : '',
            'body_html' => $wrapper['body_html'],
            'item_card' => isset( $wrapper['item_card'] ) && is_string( $wrapper['item_card'] ) ? $wrapper['item_card'] : '',
        ];
    }

    private function log( string $endpoint, string $message ): void {
        if( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Failed store requests are logged only while WP_DEBUG is on.
            error_log( sprintf( '[%snews] %s request failed: %s', $this->config->get_prefix(), $endpoint, $message ) );
        }
    }
}
