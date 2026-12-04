<?php

namespace gVectors\News;

use gVectors\News\Services\ConsentService;
use gVectors\News\Services\PrefsService;

// Exit if accessed directly
if( ! defined( 'ABSPATH' ) ) exit;

/**
 * News & Emails settings page.
 *
 * Every registered gVectors plugin gets its own menu entry, but all entries
 * render the SAME page over the SAME shared options.
 *
 * Two mirrored sections, each a channel × category matrix:
 *  A) My Preferences  — the logged-in administrator's own choices (user meta):
 *     master email unsubscribe + per-category checkboxes for dashboard notices
 *     and for emails, including installed/not-installed addon relevance.
 *  B) Site-Wide       — the same matrix applied to the whole site for all
 *     admins, plus the master switch of the news service (opt-in / opt-out).
 *     The license email categories work without that switch on a site that
 *     holds addon licenses.
 */
class AdminPage {

    /** category key → [label, description] */
    private const CATEGORY_LABELS = [
        'expiry_reminder'      => [ 'License expiry & billing reminders', 'Transactional — expiring/expired license warnings and failed-payment notices. Email only.' ],
        'renewal_offer'        => [ 'Renewal discount offers', 'Reminders about unused personal renewal discounts reserved for this site, before they expire. Email only.' ],
        'abandoned_checkout'   => [ 'Unfinished purchase reminders', 'Reminders when a checkout you started was not completed, including any recovery discount. Sent only to the administrator who started the purchase. Email only.' ],
        'blocked_update'       => [ 'Addon updates blocked by site permissions', 'Notice when WordPress found new versions of your licensed addons but this site does not allow it to install plugins. Sent once per new version. Email only.' ],
        'recommendations'      => [ 'Addon recommendations', 'Personalized suggestions of addons other sites with a similar setup use. Each recommendation is sent at most once. Email only.' ],
        'new_addon'            => [ 'New addon announcements', 'Marketing — when a new addon is released.' ],
        'new_feature'          => [ 'New feature announcements', 'Marketing — when an addon gets a major new feature.' ],
        'new_version'          => [ 'New version releases', 'Version releases — changelogs, scheduled release dates, and actions required before or after an update.' ],
        'discount'             => [ 'Discounts & promotions', 'Marketing — sales, coupon codes and limited-time offers.' ],
        'announcement'         => [ 'General announcements', 'Marketing — other news from gVectors.' ],
        'addons_installed'     => [ 'News about installed addons', 'Addon-targeted news for addons this site has installed.' ],
        'addons_not_installed' => [ 'News about addons not installed here', 'Addon-targeted news for addons this site does not have — disable to skip irrelevant news.' ],
    ];

    /**
     * Id of the box around the news switch on the page, and the anchor the menu link carries
     * while the dot is shown (enqueue_menu_anchor()). notices.js knows the same name.
     */
    private const SWITCH_ANCHOR = 'gvectors-news-service';

    private $config;
    private $consent;
    private $prefs;

    public function __construct( Config $config, ConsentService $consent, PrefsService $prefs ) {
        $this->config  = $config;
        $this->consent = $consent;
        $this->prefs   = $prefs;

        // Form handlers are shared — registered once, whichever menu the form was opened from
        add_action( 'admin_post_' . $this->config->get_prefix() . 'save_my_email_prefs', [ $this, 'handle_save_my_prefs' ] );
        add_action( 'admin_post_' . $this->config->get_prefix() . 'save_site_email_settings', [ $this, 'handle_save_site_settings' ] );
        add_action( 'admin_post_' . $this->config->get_prefix() . 'news_enable', [ $this, 'handle_enable_news' ] );
        add_action( 'admin_post_' . $this->config->get_prefix() . 'news_remind_later', [ $this, 'handle_remind_later' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_menu_anchor' ] );

        $this->add_context( $config );
    }

    /**
     * While the dot is shown, the "News & Emails" menu link leads straight to the news switch:
     * its address gets the anchor of the box around it (#gvectors-news-service). The browser
     * jumps there by itself, and notices.js, seeing the anchor, centres the box and lets it beat.
     * Every other way to the page (an email footer, the opt-in notice, a redirect after a save)
     * has no anchor, so the page stays at its top.
     *
     * WordPress builds the menu links itself and has no filter for them, and a page slug cannot
     * carry an anchor, so a few lines of script add it, on the screens where the dot is.
     */
    public function enqueue_menu_anchor(): void {
        if( ! $this->consent->needs_attention() ) return;

        $handle = 'gvectors-news-menu';
        wp_register_script( $handle, false, [], '1', true ); // no file: only the lines below, in the footer
        wp_enqueue_script( $handle );
        wp_add_inline_script(
            $handle,
            '(function(){var a=document.querySelectorAll("#adminmenu .wp-submenu a"),i;'
            . 'for(i=0;i<a.length;i++){if(a[i].querySelector(".gvectors-news-dot")&&a[i].href.indexOf("#")<0){a[i].href+="#' . self::SWITCH_ANCHOR . '";}}})();'
        );
    }

    /**
     * The orange dot printed after a menu label while addon news is off
     * (ConsentService::needs_attention()). Hovering it explains what it is about.
     *
     * Styled inline: no stylesheet of this module, or of its hosts, loads on every admin screen,
     * and the dot has to show wherever the menu does.
     */
    private function attention_dot(): string {
        $text = __( 'Addon news is off. Enable it to get release news, promo codes and discounts.', 'gvectors' );

        return ' <span class="gvectors-news-dot" title="' . esc_attr( $text ) . '" aria-hidden="true" style="display:inline-block;width:8px;height:8px;margin-inline-start:6px;border-radius:50%;background:#f0821e;vertical-align:middle;"></span>'
            . '<span class="screen-reader-text">' . esc_html( $text ) . '</span>';
    }

    /**
     * Put the dot on the host's own dashboard menu too: the News & Emails item under it is out
     * of sight until that menu is opened.
     *
     * Only the menu whose slug the host passed to its menu hook is touched, so a host with more
     * menus (wpForo's board menus) gets one dot, on its base menu. A host that hangs its pages
     * under a WordPress menu (Settings, Tools…) gets none there: that menu is not ours to mark.
     */
    private function mark_parent_menu( string $parent_slug ): void {
        global $menu;
        if( $parent_slug === '' || strpos( $parent_slug, '.php' ) !== false || ! is_array( $menu ) ) return;

        foreach( $menu as $index => $item ) {
            if( ! isset( $item[0], $item[2] ) || $item[2] !== $parent_slug ) continue;
            if( strpos( (string) $item[0], 'gvectors-news-dot' ) === false ) {
                $menu[ $index ][0] .= $this->attention_dot(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Appends a marker to the label of the host plugin's own menu item; WordPress has no filter for a menu label.
            }
            break;
        }
    }

    /**
     * Register one gVectors plugin's "News & Emails" menu item.
     * Every registered plugin gets its own menu entry under its own admin menu,
     * but they all render the SAME page and store the SAME shared options.
     */
    public function add_context( Config $config ): void {
        add_action( $config->get_dashboard_menu_hook(), function( $parent_slug ) use ( $config ) {
            $slug    = $config->get_core_plugin_slug();
            $default = __( 'News & Emails', 'gvectors' );

            /**
             * Label of the News & Emails item in the dashboard menu.
             *
             * Every host plugin (wpForo, wpDiscuz…) gets its own menu item, so check
             * $core_plugin_slug and change only your own plugin's label.
             *
             * @param string $menu_title       Default label
             * @param string $core_plugin_slug Slug of the host plugin this menu item belongs to
             * @param string $parent_slug      Slug of the parent dashboard menu
             */
            $menu_title = apply_filters( 'gvectors_news_menu_title', $default, $slug, $parent_slug );
            if( ! is_string( $menu_title ) || '' === trim( $menu_title ) ) $menu_title = $default;

            /**
             * Title of the News & Emails page (the browser tab title). Same arguments as above.
             */
            $page_title = apply_filters( 'gvectors_news_page_title', $default, $slug, $parent_slug );
            if( ! is_string( $page_title ) || '' === trim( $page_title ) ) $page_title = $default;

            // News is off and this user did not ask to be reminded later: mark the way to the switch.
            // Added after the filter, so a host that renames the item keeps the dot.
            $attention = $this->consent->needs_attention();
            if( $attention ) $menu_title .= $this->attention_dot();

            add_submenu_page(
                $parent_slug,
                $page_title,
                $menu_title,
                'activate_plugins',
                $config->get_settings_page_slug(),
                function() {
                    $this->render_page();
                }
            );

            // After the item is added: for the first item under a menu WordPress copies the menu's
            // own label into the submenu, and a label marked before that would carry a third dot there.
            if( $attention ) $this->mark_parent_menu( is_string( $parent_slug ) ? $parent_slug : '' );
        } );
    }

    // ==========================================
    // Form handlers (admin-post.php)
    // ==========================================

    /**
     * Save the current administrator's own preference matrix.
     */
    public function handle_save_my_prefs(): void {
        if( ! current_user_can( 'activate_plugins' ) ) {
            wp_die( esc_html__( 'Permission denied', 'gvectors' ) );
        }
        check_admin_referer( $this->config->get_prefix() . 'save_my_email_prefs' );

        $this->prefs->save_user_prefs(
            get_current_user_id(),
            ! empty( $_POST['gv_unsubscribed'] ),
            $this->read_matrix_input( 'my' )
        );

        $this->redirect_back( 'prefs' );
    }

    /**
     * Save the site-wide matrix + the master service switch.
     */
    public function handle_save_site_settings(): void {
        if( ! current_user_can( 'activate_plugins' ) ) {
            wp_die( esc_html__( 'Permission denied', 'gvectors' ) );
        }
        check_admin_referer( $this->config->get_prefix() . 'save_site_email_settings' );

        $was_enabled = $this->consent->is_enabled();
        $enable      = ! empty( $_POST['gv_service_enabled'] );

        update_option( $this->config->get_service_enabled_option(), $enable );
        $this->prefs->save_site_prefs( $this->read_matrix_input( 'site' ) );

        if( $enable && ! $was_enabled ) {
            // Opt-in from this page counts as consent — suppress the opt-in notice
            // and run the first sync right away instead of waiting for the daily cron
            // (a site with addon licenses already has the daily event, so don't look for one).
            update_option( $this->config->get_optin_notice_dismissed_option(), true );
            wp_schedule_single_event( time() + 10, $this->config->get_cron_hook() );
        }
        if( ! $enable && $was_enabled ) {
            // Switching news off is an answer: do not bring the dot and the highlight back to
            // this administrator the moment they said no. They return like after "Remind me later".
            $this->consent->snooze();
        }
        // Opt-out, or the license categories switched off: the scheduler on `init`
        // (CronService::maybe_schedule()) runs on the redirect that follows and drops the
        // daily event when the sync has nothing left to do. A site with addon licenses keeps it.

        $this->redirect_back( 'site' );
    }

    /**
     * "Enable news & offers" in the box of the news switch: the opt-in in one click, and nothing
     * else. The checkboxes of the site-wide form are not saved by it.
     */
    public function handle_enable_news(): void {
        if( ! current_user_can( 'activate_plugins' ) ) {
            wp_die( esc_html__( 'Permission denied', 'gvectors' ) );
        }
        check_admin_referer( $this->config->get_prefix() . 'news_enable' );

        $this->consent->enable();

        $this->redirect_back( 'enabled' );
    }

    /**
     * "Remind me later" in the box of the news switch: the menu dot and the highlight of the
     * switch leave the current administrator alone for ConsentService::get_snooze_days().
     * A link, not a form: the box sits inside the site-wide settings form.
     */
    public function handle_remind_later(): void {
        if( ! current_user_can( 'activate_plugins' ) ) {
            wp_die( esc_html__( 'Permission denied', 'gvectors' ) );
        }
        check_admin_referer( $this->config->get_prefix() . 'news_remind_later' );

        $this->consent->snooze();

        $this->redirect_back( 'later' );
    }

    /**
     * Collect checked channel/category checkboxes from the submitted form.
     * Field names: gv_{scope}_{channel}_{category}, e.g. gv_my_notices_new_addon.
     */
    private function read_matrix_input( string $scope ): array {
        $enabled = [];
        foreach( PrefsService::CHANNELS as $channel ) {
            $enabled[ $channel ] = [];
            foreach( PrefsService::channel_categories( $channel ) as $category ) {
                if( ! empty( $_POST[ 'gv_' . $scope . '_' . $channel . '_' . $category ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Helper for the save handlers, which call check_admin_referer() first.
                    $enabled[ $channel ][] = $category;
                }
            }
        }

        return $enabled;
    }

    /**
     * Settings page URL to return to after saving — the page the form was
     * submitted from (each registered plugin has its own menu entry).
     */
    private function get_return_url(): string {
        // The forms post it; the "Remind me later" link carries it in its address
        $requested = isset( $_REQUEST['gv_return'] ) ? sanitize_key( $_REQUEST['gv_return'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Helper for the handlers, which call check_admin_referer() first.
        foreach( NewsModule::get_contexts() as $config ) {
            if( $requested === $config->get_settings_page_slug() ) {
                return $config->get_settings_page_url();
            }
        }

        return $this->config->get_settings_page_url();
    }

    private function redirect_back( string $section ): void {
        wp_safe_redirect( add_query_arg( 'updated', $section, $this->get_return_url() ) );
        exit;
    }

    // ==========================================
    // Page rendering
    // ==========================================

    /**
     * One channel × category checkbox matrix.
     *
     * @param string $scope  'my' | 'site' — field name prefix
     * @param array  $matrix ['notices' => [cat => bool], 'emails' => [cat => bool]]
     */
    private function render_matrix( string $scope, array $matrix ): void {
        $all_categories = array_merge(
            PrefsService::EMAIL_ONLY_CATEGORIES,
            PrefsService::NEWS_CATEGORIES,
            PrefsService::RELEVANCE_CATEGORIES
        );
        ?>
        <table class="widefat striped" style="max-width:860px;">
            <thead>
                <tr>
                    <th><?php esc_html_e( 'Category', 'gvectors' ); ?></th>
                    <th style="width:130px;text-align:center;"><?php esc_html_e( 'Dashboard notices', 'gvectors' ); ?></th>
                    <th style="width:130px;text-align:center;"><?php esc_html_e( 'Emails', 'gvectors' ); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach( $all_categories as $category ) :
                    $label = self::CATEGORY_LABELS[ $category ] ?? [ $category, '' ];
                    ?>
                    <tr>
                        <td>
                            <strong><?php echo esc_html( __( $label[0], 'gvectors' ) ); ?></strong>
                            <?php if( $label[1] ) : ?>
                                <br><span class="description"><?php echo esc_html( __( $label[1], 'gvectors' ) ); ?></span>
                            <?php endif; ?>
                        </td>
                        <?php foreach( PrefsService::CHANNELS as $channel ) : ?>
                            <td style="text-align:center;">
                                <?php if( in_array( $category, PrefsService::channel_categories( $channel ), true ) ) : ?>
                                    <input type="checkbox"
                                           name="gv_<?php echo esc_attr( $scope . '_' . $channel . '_' . $category ); ?>"
                                           value="1" <?php checked( ! empty( $matrix[ $channel ][ $category ] ) ); ?>>
                                <?php else : ?>
                                    <span aria-hidden="true">&mdash;</span>
                                <?php endif; ?>
                            </td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }

    private function render_page(): void {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only request parameters that select what this admin screen displays.
        if( ! current_user_can( 'activate_plugins' ) ) return;

        $user       = wp_get_current_user();
        $user_prefs = $this->prefs->get_user_prefs( $user->ID );
        $site_prefs = $this->prefs->get_site_prefs();
        $updated    = isset( $_GET['updated'] ) ? sanitize_key( $_GET['updated'] ) : '';
        $prefix     = $this->config->get_prefix();
        $current    = isset( $_GET['page'] ) ? sanitize_key( $_GET['page'] ) : '';
        $products   = array_keys( NewsModule::get_contexts() );
        $enabled    = $this->consent->is_enabled();
        // This admin is still being reminded: the box may beat. Whether it does is decided by the
        // anchor in the address, which only the menu link with the dot has (enqueue_menu_anchor()).
        $attention  = $this->consent->needs_attention();
        $later_url  = wp_nonce_url(
            add_query_arg( [ 'action' => $prefix . 'news_remind_later', 'gv_return' => $current ], admin_url( 'admin-post.php' ) ),
            $prefix . 'news_remind_later'
        );
        $later_days = $this->consent->get_snooze_days();
        ?>
        <div class="wrap gvectors-news-settings">
            <h1><?php esc_html_e( 'News & Emails', 'gvectors' ); ?></h1>

            <?php if( $updated === 'prefs' ) : ?>
                <div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Your preferences have been saved.', 'gvectors' ); ?></p></div>
            <?php elseif( $updated === 'site' ) : ?>
                <div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Site-wide settings have been saved.', 'gvectors' ); ?></p></div>
            <?php elseif( $updated === 'enabled' ) : ?>
                <div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Addon news is enabled. Thank you!', 'gvectors' ); ?></p></div>
            <?php elseif( $updated === 'later' ) : ?>
                <div class="notice notice-info is-dismissible"><p>
                    <?php
                    printf(
                        /* translators: %d: number of days */
                        esc_html( _n( 'OK, you will be reminded again in %d day. You can enable addon news on this page at any time.', 'OK, you will be reminded again in %d days. You can enable addon news on this page at any time.', $later_days, 'gvectors' ) ),
                        (int) $later_days
                    );
                    ?>
                </p></div>
            <?php endif; ?>

            <!-- ── Section A: this administrator's own preferences ── -->
            <h2><?php esc_html_e( 'My Preferences', 'gvectors' ); ?></h2>
            <p class="description">
                <?php
                printf(
                    /* translators: %s: the administrator's email address */
                    esc_html__( 'These settings apply only to your own account (%s). Other administrators manage their preferences on this same page. A dashboard notice you dismiss is dismissed only for you.', 'gvectors' ),
                    '<strong>' . esc_html( $user->user_email ) . '</strong>'
                );
                ?>
            </p>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr( $prefix . 'save_my_email_prefs' ); ?>">
                <input type="hidden" name="gv_return" value="<?php echo esc_attr( $current ); ?>">
                <?php wp_nonce_field( $prefix . 'save_my_email_prefs' ); ?>

                <p>
                    <label>
                        <input type="checkbox" name="gv_unsubscribed" value="1" <?php checked( $user_prefs['unsubscribed'] ); ?>>
                        <strong><?php esc_html_e( 'Unsubscribe my email from ALL news module emails', 'gvectors' ); ?></strong>
                    </label>
                    <br><span class="description"><?php esc_html_e( 'When checked, you receive no emails from this module regardless of the matrix below. Dashboard notices are not affected.', 'gvectors' ); ?></span>
                </p>

                <?php $this->render_matrix( 'my', $user_prefs ); ?>

                <p class="submit"><input type="submit" class="button button-primary" value="<?php esc_attr_e( 'Save My Preferences', 'gvectors' ); ?>"></p>
            </form>

            <hr>

            <!-- ── Section B: site-wide switches (all administrators) ── -->
            <h2><?php esc_html_e( 'Site-Wide Settings', 'gvectors' ); ?></h2>
            <p class="description">
                <?php esc_html_e( 'These settings apply to the whole site and all administrators: a category disabled here is off for everyone, regardless of personal preferences.', 'gvectors' ); ?>
                <?php
                if( count( $products ) > 1 ) {
                    printf(
                        /* translators: %s: comma-separated list of gVectors plugin slugs */
                        esc_html__( 'They are shared by all installed gVectors products (%s) — news, emails and license reminders are managed once for all of them.', 'gvectors' ),
                        '<strong>' . esc_html( implode( ', ', $products ) ) . '</strong>'
                    );
                }
                ?>
            </p>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr( $prefix . 'save_site_email_settings' ); ?>">
                <input type="hidden" name="gv_return" value="<?php echo esc_attr( $current ); ?>">
                <?php wp_nonce_field( $prefix . 'save_site_email_settings' ); ?>

                <div id="<?php echo esc_attr( self::SWITCH_ANCHOR ); ?>" class="gvectors-news-service<?php echo $enabled ? '' : ' gvectors-news-service-off'; ?>"<?php echo $attention ? ' data-gv-attention="1"' : ''; ?>>
                    <?php if( ! $enabled ) : ?>
                        <p class="gvectors-news-service-title"><strong><?php esc_html_e( 'Addon news is off on this site', 'gvectors' ); ?></strong></p>
                        <p>
                            <?php esc_html_e( 'You are missing new version announcements, promo codes and limited-time discounts. When enabled, this site connects to the gVectors server once a day and sends your site address and an anonymous site identifier (a hash). No personal data, email addresses or content is ever sent.', 'gvectors' ); ?>
                            <a href="<?php echo esc_url( $this->config->get_privacy_policy_url() ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Privacy policy', 'gvectors' ); ?></a>
                        </p>
                        <p>
                            <?php // Submits its own form (printed after this one): Enter in a checkbox below must never count as the opt-in ?>
                            <button type="submit" form="gvectors-news-enable-form" class="button button-primary gvectors-news-enable"><?php esc_html_e( 'Enable news & offers', 'gvectors' ); ?></button>
                            <?php if( $this->consent->needs_attention() ) : ?>
                                <a href="<?php echo esc_url( $later_url ); ?>" class="gvectors-news-later" style="margin-inline-start:10px;"><?php esc_html_e( 'Remind me later', 'gvectors' ); ?></a>
                            <?php endif; ?>
                        </p>
                    <?php endif; ?>
                    <p>
                        <label>
                            <input type="checkbox" name="gv_service_enabled" value="1" <?php checked( $enabled ); ?>>
                            <strong><?php esc_html_e( 'Enable the addon news service', 'gvectors' ); ?></strong>
                        </label>
                        <br><span class="description">
                            <?php esc_html_e( 'Master switch for addon news. When enabled, this site connects to the gVectors server once a day to fetch addon news. When disabled, no news is fetched.', 'gvectors' ); ?>
                            <a href="<?php echo esc_url( $this->config->get_privacy_policy_url() ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Privacy policy', 'gvectors' ); ?></a>
                        </span>
                    </p>
                </div>

                <p class="description" style="max-width:860px;">
                    <?php esc_html_e( 'License emails do not depend on this switch. While addon licenses are activated on this site, it asks the gVectors server about them once a day, so that "License expiry & billing reminders" and "Renewal discount offers" can be sent. With the news service off and both of these unchecked in the Emails column below, that request is not made either.', 'gvectors' ); ?>
                </p>

                <?php $this->render_matrix( 'site', $site_prefs ); ?>

                <p class="submit"><input type="submit" class="button button-primary" value="<?php esc_attr_e( 'Save Site-Wide Settings', 'gvectors' ); ?>"></p>
            </form>

            <?php if( ! $enabled ) : ?>
                <form id="gvectors-news-enable-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                    <input type="hidden" name="action" value="<?php echo esc_attr( $prefix . 'news_enable' ); ?>">
                    <input type="hidden" name="gv_return" value="<?php echo esc_attr( $current ); ?>">
                    <?php wp_nonce_field( $prefix . 'news_enable' ); ?>
                </form>
            <?php endif; ?>
        </div>
        <?php
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
    }
}
