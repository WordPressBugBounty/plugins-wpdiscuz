<?php

namespace gVectors\News\Services;

use gVectors\News\Config;
use gVectors\News\NewsModule;

// Exit if accessed directly
if( ! defined( 'ABSPATH' ) ) exit;

/**
 * Explicit opt-in gate for the news service (WordPress.org Guideline 7).
 *
 * Shows a one-time notice to users who can activate plugins, explaining what
 * connects to the gVectors server and what data is sent. Until the admin
 * clicks [Enable], this module asks the store for no news.
 *
 * The license reminders are not behind this gate: a site that holds an addon
 * license asks the store about its licenses whether or not news is enabled
 * (ApiService::is_allowed()).
 */
class ConsentService {
    private $config;

    public function __construct( Config $config ) {
        $this->config = $config;
        add_action( 'admin_notices', [ $this, 'render_optin_notice' ] );
        add_action( 'wp_ajax_' . $this->config->get_prefix() . 'news_optin', [ $this, 'ajax_optin' ] );
        add_action( 'wp_ajax_' . $this->config->get_prefix() . 'news_settings', [ $this, 'ajax_settings' ] );
    }

    public function is_enabled(): bool {
        return (bool) get_option( $this->config->get_service_enabled_option(), false );
    }

    public function should_show_optin_notice(): bool {
        return false; // Temporarily disabled: no opt-in notice until it is reviewed. Remove this line to restore it.
        // phpcs:ignore Squiz.PHP.NonExecutableCode.Unreachable
        if( $this->is_enabled()
            || get_option( $this->config->get_optin_notice_dismissed_option(), false )
            || ! current_user_can( 'activate_plugins' ) ) {
            return false;
        }

        /**
         * Lets a host plugin hold the opt-in notice back for the current user, for example while
         * a notice of its own is still waiting for an answer. Asked only when the notice would be
         * shown. The switch on the News & Emails page is not affected.
         *
         * @param bool $show True.
         */
        return (bool) apply_filters( $this->config->get_prefix() . 'news_show_optin_notice', true );
    }

    /**
     * Should the current user be reminded that addon news is off? Drives the dot on the
     * "News & Emails" menu item and on the host's menu, and the highlight of the switch on
     * the page (AdminPage).
     *
     * Yes while news is off, for a user who can switch it on, unless that user clicked
     * "Remind me later" less than Config::get_badge_snooze_days() ago. The period is read
     * when asked, not when clicked: a site that buys an addon afterwards gets the shorter one.
     *
     * "Not now" on the opt-in notice does not count as "Remind me later": it only closes the
     * notice, and the dot is what stays behind.
     */
    public function needs_attention(): bool {
        return false; // Temporarily disabled: no menu dot, no highlight, no "Remind me later". Remove this line to restore it.
        // phpcs:ignore Squiz.PHP.NonExecutableCode.Unreachable
        if( $this->is_enabled() || ! current_user_can( 'activate_plugins' ) ) return false;

        $snoozed_at = $this->get_snoozed_sites()[ get_current_blog_id() ] ?? 0;
        if( $snoozed_at <= 0 ) return true;

        return time() >= $snoozed_at + $this->get_snooze_days() * DAY_IN_SECONDS;
    }

    /**
     * When the current user clicked "Remind me later", per site: [ blog id => Unix time ].
     * The opt-in is one per site, and user meta is one per network, so the answer given on one
     * site of a multisite network must not hide the reminder on the others.
     *
     * @return int[]
     */
    private function get_snoozed_sites(): array {
        $saved = get_user_meta( get_current_user_id(), $this->config->get_badge_snoozed_meta(), true );
        if( ! is_array( $saved ) ) return [];

        $sites = [];
        foreach( $saved as $blog_id => $time ) {
            if( (int) $blog_id > 0 && (int) $time > 0 ) $sites[ (int) $blog_id ] = (int) $time;
        }

        return $sites;
    }

    /** Days the reminder stays away for this site after "Remind me later". */
    public function get_snooze_days(): int {
        return max( 1, $this->config->get_badge_snooze_days( NewsModule::has_purchases() ) );
    }

    /**
     * The opt-in: switch addon news on, close the opt-in notice for good, and run the first sync
     * right away so the news appears without waiting a day. A daily event may already exist (a
     * site with addon licenses has one before the opt-in), so this one is scheduled next to it;
     * WordPress itself skips it when the daily run is due anyway.
     */
    public function enable(): void {
        update_option( $this->config->get_service_enabled_option(), true );
        update_option( $this->config->get_optin_notice_dismissed_option(), true );
        wp_schedule_single_event( time() + 10, $this->config->get_cron_hook() );
    }

    /**
     * "Remind me later": hide the reminder from the current user, on this site, for
     * get_snooze_days(). Switching news off on the News & Emails page counts as the same answer.
     */
    public function snooze(): void {
        $sites                          = $this->get_snoozed_sites();
        $sites[ get_current_blog_id() ] = time();
        update_user_meta( get_current_user_id(), $this->config->get_badge_snoozed_meta(), $sites );
    }

    /**
     * First-activation opt-in notice: what connects, what is sent, why.
     */
    public function render_optin_notice(): void {
        if( ! NewsModule::is_notice_page() ) return;
        // The News & Emails page asks the same question in the box around its switch
        if( NewsModule::is_settings_page() ) return;
        if( ! $this->should_show_optin_notice() ) return;
        ?>
        <div class="notice notice-info gvectors-news-optin">
            <p>
                <strong><?php esc_html_e( 'Enable addon news?', 'gvectors' ); ?></strong>
            </p>
            <p>
                <?php esc_html_e( 'Get notified about new addons, new features and announcements. When enabled, this site connects to the gVectors server once a day and sends your site address and an anonymous site identifier (a hash). No personal data, email addresses or content is ever sent.', 'gvectors' ); ?>
                <?php
                printf(
                    /* translators: %s: link to the News & Emails settings page */
                    esc_html__( 'You can change this decision or manage email preferences anytime on the %s page.', 'gvectors' ),
                    '<a href="' . esc_url( $this->config->get_settings_page_url() ) . '">' . esc_html__( 'News & Emails', 'gvectors' ) . '</a>'
                );
                ?>
                <a href="<?php echo esc_url( $this->config->get_privacy_policy_url() ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Privacy policy', 'gvectors' ); ?></a>
            </p>
            <p>
                <button type="button" class="button button-primary gvectors-news-optin-enable"><?php esc_html_e( 'Enable', 'gvectors' ); ?></button>
                <button type="button" class="button gvectors-news-optin-later"><?php esc_html_e( 'Not now', 'gvectors' ); ?></button>
            </p>
        </div>
        <?php
    }

    /**
     * AJAX: [Enable] / [Not now] on the opt-in notice.
     */
    public function ajax_optin(): void {
        check_ajax_referer( $this->config->get_nonce_action(), 'nonce' );
        if( ! current_user_can( 'activate_plugins' ) ) {
            wp_send_json_error( [ 'message' => 'Permission denied' ], 403 );
        }

        $enable = ! empty( $_POST['enable'] );
        if( $enable ) {
            $this->enable();
        } else {
            update_option( $this->config->get_optin_notice_dismissed_option(), true );
        }

        wp_send_json_success( [ 'enabled' => $enable ] );
    }

    /**
     * AJAX: master service switch toggle. Category-level control lives in the
     * PrefsService matrices, managed from the News & Emails settings page.
     */
    public function ajax_settings(): void {
        check_ajax_referer( $this->config->get_nonce_action(), 'nonce' );
        if( ! current_user_can( 'activate_plugins' ) ) {
            wp_send_json_error( [ 'message' => 'Permission denied' ], 403 );
        }

        if( isset( $_POST['service_enabled'] ) ) {
            $was_enabled = $this->is_enabled();
            $enable      = (bool) (int) $_POST['service_enabled'];
            update_option( $this->config->get_service_enabled_option(), $enable );
            // Switching news off is an answer, like on the page (AdminPage::handle_save_site_settings())
            if( $was_enabled && ! $enable ) $this->snooze();
        }

        wp_send_json_success( [ 'service_enabled' => $this->is_enabled() ] );
    }
}
