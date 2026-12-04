<?php

namespace gVectors\News\Services;

use gVectors\News\Config;
use gVectors\News\NewsModule;

// Exit if accessed directly
if( ! defined( 'ABSPATH' ) ) exit;

/**
 * Daily sync with the proxy server. Two independent parts, each behind its own
 * rule (ApiService::is_allowed()):
 *
 *  News, only after the administrator's opt-in:
 *   - fetch news → cache in a transient for the admin notices
 *   - dispatch news digest emails
 *
 *  License reminders, for a site that holds an addon license (no opt-in needed):
 *   - build the installed-versions map of licensed addons
 *   - fetch at-risk licenses (proxy computes phases + builds the emails)
 *   - dispatch the expiry, winback, failed-payment and unused-discount emails
 *
 * A site with neither has no scheduled event and sends nothing.
 */
class CronService {
    private $config;
    private $api;
    private $email;

    public function __construct( Config $config, ApiService $api, EmailService $email ) {
        $this->config = $config;
        $this->api    = $api;
        $this->email  = $email;

        add_action( $this->config->get_cron_hook(), [ $this, 'sync' ] );
        add_action( 'init', [ $this, 'maybe_schedule' ] );
    }

    /**
     * Self-healing scheduler: keep the daily event scheduled while the sync has
     * something to do (news after opt-in, license reminders for a license holder),
     * clear it when it has nothing left.
     */
    public function maybe_schedule(): void {
        $scheduled = wp_next_scheduled( $this->config->get_cron_hook() );
        if( $this->api->is_allowed( ApiService::ENDPOINT_NEWS ) || $this->api->is_allowed( ApiService::ENDPOINT_AT_RISK ) ) {
            if( ! $scheduled ) {
                wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', $this->config->get_cron_hook() );
            }
        } elseif( $scheduled ) {
            wp_clear_scheduled_hook( $this->config->get_cron_hook() );
        }
    }

    /**
     * Daily sync handler.
     */
    public function sync(): void {
        $with_news    = $this->api->is_allowed( ApiService::ENDPOINT_NEWS );
        $with_at_risk = $this->api->is_allowed( ApiService::ENDPOINT_AT_RISK );
        if( ! $with_news && ! $with_at_risk ) return;

        // 1. News → transient (admin notices read from here; no request per pageload).
        //    Opt-in only: without it the store is not asked for news at all.
        $news_payload = null;
        if( $with_news ) {
            $news_payload = $this->api->get_news();
            if( $news_payload !== null ) {
                $news_payload['fetched_at'] = time();
                set_transient( $this->config->get_news_transient(), $news_payload, $this->config->get_news_cache_ttl() );
            }
        }

        // 2. At-risk licenses. Allowed only for a site that holds an addon license; the versions map
        //    may be empty (license rows that name no addon), the store selects by the site's identity.
        $at_risk = null;
        if( $with_at_risk ) {
            $at_risk = $this->api->get_at_risk_licenses( $this->get_installed_versions_map() );
        }

        // 3. Emails — EmailService filters through the site + per-admin
        //    channel/category matrix (PrefsService), so no gating needed here.
        if( $news_payload !== null ) {
            $this->email->send_news_digest( $news_payload );
        }
        if( $at_risk !== null ) {
            $this->email->send_expiry_reminders( $at_risk );  // upcoming expirations (phase > 0)
            $this->email->send_winback_reminders( $at_risk ); // already expired (phase < 0)
            $this->email->send_dunning_notices( $at_risk );   // failed payments (past_due)
            $this->email->send_offer_reminders( $at_risk );   // unused personal discounts
        }
    }

    /**
     * Cached news payload for the notices renderer.
     */
    public function get_cached_news(): array {
        $payload = get_transient( $this->config->get_news_transient() );

        return is_array( $payload ) && ! empty( $payload['news'] ) && is_array( $payload['news'] ) ? $payload['news'] : [];
    }

    /**
     * plugin_slug => installed version map for every addon ANY gVectors host
     * plugin has a local license for. Licenses are gVectors-wide, so the map
     * merges the license storage of every host (wpForo addon licenses +
     * wpDiscuz addon licenses + ...), and the proxy answers with at-risk
     * licenses for all of them in one request. The store selects the licenses
     * by the site's identity; the map only tells it which updates are pending.
     */
    private function get_installed_versions_map(): array {
        $slugs = [];
        foreach( NewsModule::get_license_options() as $option ) {
            $licenses = get_option( $option, [] );
            if( ! is_array( $licenses ) ) continue;
            foreach( $licenses as $license ) {
                if( is_array( $license ) && ! empty( $license['plugin_slug'] ) && is_string( $license['plugin_slug'] ) ) {
                    $slugs[ $license['plugin_slug'] ] = true;
                }
            }
        }
        if( empty( $slugs ) ) return [];

        if( ! function_exists( 'get_plugins' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $versions = [];
        foreach( get_plugins() as $plugin_file => $plugin_data ) {
            $dir = dirname( $plugin_file );
            if( isset( $slugs[ $dir ] ) ) {
                $versions[ $dir ] = (string) ( $plugin_data['Version'] ?? '' );
            }
        }

        // Licensed but not installed addons are still reported (version unknown) so
        // the proxy can include them in expiry reminders.
        foreach( array_keys( $slugs ) as $slug ) {
            if( ! isset( $versions[ $slug ] ) ) {
                $versions[ $slug ] = '';
            }
        }

        return $versions;
    }
}
