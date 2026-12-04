<?php

namespace gVectors\License;

// Exit if accessed directly
if( ! defined( 'ABSPATH' ) ) exit;

/**
 * Admin UI: enqueues admin CSS/JS and renders the addon store page.
 */
class AdminPage {
    private $config;
    /** Hook suffixes of the Addons page; the module's assets load only there */
    private $page_hooks = [];
    
    public function __construct( Config $config ) {
        $this->config = $config;
        $this->init_hooks();
    }
    
    private function init_hooks() {
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
        add_action( $this->config->get_dashboard_menu_hook(), function( $parent_slug ) {
            $slug    = $this->config->get_core_plugin_slug();
            $default = __( 'Addons', 'gvectors' );

            /**
             * Label of the Addons item in the dashboard menu.
             *
             * The module runs once per host plugin (wpForo, wpDiscuz…), so check
             * $core_plugin_slug and change only your own plugin's label.
             *
             * @param string $menu_title       Default label
             * @param string $core_plugin_slug Slug of the host plugin this menu item belongs to
             * @param string $parent_slug      Slug of the parent dashboard menu
             */
            $menu_title = apply_filters( 'gvectors_license_menu_title', $default, $slug, $parent_slug );
            if( ! is_string( $menu_title ) || '' === trim( $menu_title ) ) $menu_title = $default;

            /**
             * Title of the Addons page (the browser tab title). Same arguments as above.
             */
            $page_title = apply_filters( 'gvectors_license_page_title', $default, $slug, $parent_slug );
            if( ! is_string( $page_title ) || '' === trim( $page_title ) ) $page_title = $default;

            $page_hook = add_submenu_page(
                $parent_slug,
                $page_title,
                $menu_title,
                'activate_plugins',
                $this->config->get_dashboard_addons_page_slug(),
                function() {
                    $this->render_store_page();
                }
            );
            if( $page_hook ) $this->page_hooks[] = $page_hook;
        } );
    }
    
    /**
     * Render the addon store page (called from admin/pages/addons.php replacement or new page)
     */
    private function render_store_page(): void {
        if( ! current_user_can( 'activate_plugins' ) ) return;
        $slug = $this->config->get_core_plugin_slug();
        require __DIR__ . '/../admin/store-page.php';
    }

    /**
     * Enqueue admin assets only on the Addons page: the script, the styles and the nonce are of no use anywhere else
     */
    public function enqueue_assets( $hook ): void {
        if( ! in_array( $hook, $this->page_hooks, true ) ) return;

        $slug       = $this->config->get_core_plugin_slug();
        $module_url = $this->config->get_license_module_url() . '/admin/assets';
        $module_dir = __DIR__ . '/../admin/assets';

        // Module CSS (handle prefixed per plugin to avoid dedup conflicts)
        wp_enqueue_style(
            $slug . '-gvlicense-admin',
            $module_url . '/css/admin.css',
            [],
            filemtime( $module_dir . '/css/admin.css' )
        );

        // Module JS (handle prefixed per plugin to avoid dedup conflicts)
        wp_enqueue_script(
            $slug . '-gvlicense-admin',
            $module_url . '/js/admin.js',
            [ 'jquery', 'wp-util' ],
            filemtime( $module_dir . '/js/admin.js' ),
            true
        );

        // Pass config to JS (global name prefixed per plugin: e.g. wpforoLicense, wpdiscuzLicense)
        wp_localize_script( $slug . '-gvlicense-admin', $slug . 'License', [
            'ajaxUrl'              => admin_url( 'admin-ajax.php' ),
            'nonce'                => wp_create_nonce( $slug . '_gvectors_nonce' ),
            'ajaxPrefix'           => $slug . '_gvectors_',
            'proxy_server_url'         => $this->config->get_proxy_server_url(),
            'checkout_loading_url' => $this->config->get_proxy_checkout_loading_url(),
            'checkout_url'         => $this->config->get_proxy_checkout_base_url(),
            'siteDomain'           => LicenseModule::get_site_domain(),
            'pluginUploadUrl'      => is_multisite() ? network_admin_url( 'plugin-install.php?tab=upload' ) : admin_url( 'plugin-install.php?tab=upload' ),
            'i18n'                 => [
                'loading'            => __( 'Loading...', 'gvectors' ),
                'buy'                => __( 'Buy Now', 'gvectors' ),
                'startTrial'         => __( 'Start Free Trial', 'gvectors' ),
                'activateLicense'    => __( 'Activate License', 'gvectors' ),
                'deactivateLicense'  => __( 'Deactivate', 'gvectors' ),
                'install'            => __( 'Install', 'gvectors' ),
                'activate'           => __( 'Activate', 'gvectors' ),
                'installed'          => __( 'Installed', 'gvectors' ),
                'active'             => __( 'Active', 'gvectors' ),
                'expired'            => __( 'Expired', 'gvectors' ),
                'trial'              => __( 'Trial', 'gvectors' ),
                'cancelled'          => __( 'Cancelled', 'gvectors' ),
                'enterLicenseKey'    => __( 'Enter license key', 'gvectors' ),
                'enterKeyOrId'       => __( 'Enter license key or transaction ID', 'gvectors' ),
                'activatingByDomain' => __( 'Searching for licenses registered to this domain...', 'gvectors' ),
                'noLicensesFound'    => __( 'No licenses found for this domain', 'gvectors' ),
                'confirmCancel'      => __( 'Are you sure you want to cancel this subscription?', 'gvectors' ),
                'processing'         => __( 'Processing...', 'gvectors' ),
                'success'            => __( 'Success!', 'gvectors' ),
                'error'              => __( 'Error', 'gvectors' ),
                'perMonth'           => __( '/month', 'gvectors' ),
                'perYear'            => __( '/year', 'gvectors' ),
                'oneTime'            => __( 'one-time', 'gvectors' ),
                'manageSubscription' => __( 'Manage Subscription', 'gvectors' ),
                'updatePayment'      => __( 'Update Payment Method', 'gvectors' ),
                'cancelSubscription' => __( 'Cancel Subscription', 'gvectors' ),
                'pauseSubscription'  => __( 'Pause Subscription', 'gvectors' ),
                'resumeSubscription' => __( 'Resume Subscription', 'gvectors' ),
                'refreshProducts'    => __( 'Refresh', 'gvectors' ),
                'noProducts'         => __( 'No products available at this time.', 'gvectors' ),
                'checkoutError'      => __( 'Checkout could not be opened. Please try again.', 'gvectors' ),
                'downloadZip'        => __( 'Download ZIP', 'gvectors' ),
                'downloadStarted'    => __( 'Your download has started.', 'gvectors' ),
                'verifiedCopy'       => __( 'Reinstall Addon', 'gvectors' ),
                'verifiedCopyConfirm' => __( 'Reinstall this addon with a fresh copy from gVectors? Your settings and data are kept; changes made directly to the addon\'s files are lost.', 'gvectors' ),
                'manualInstallTitle' => __( 'Manual Installation', 'gvectors' ),
                'manualInstallIntro' => __( 'WordPress can\'t install this addon automatically on this site, so install it manually:', 'gvectors' ),
                'manualInstallHow'   => __( 'To install this addon manually:', 'gvectors' ),
                'manualStepDownload' => __( 'Download the addon ZIP file.', 'gvectors' ),
                /* translators: %s: "Plugins → Add New Plugin → Upload Plugin" link */
                'manualStepDashboard' => __( 'Upload it in WordPress: go to %s, choose the ZIP file (don\'t unzip it), click "Install Now" and then "Activate Plugin".', 'gvectors' ),
                'manualUploadPath'   => __( 'Plugins → Add New Plugin → Upload Plugin', 'gvectors' ),
                'manualFtpIntro'     => __( 'If that doesn\'t work (the Upload Plugin button is missing or the upload fails), install it via FTP/SFTP instead, using the same ZIP file:', 'gvectors' ),
                /* translators: %s: addon folder name */
                'manualStepUnzip'    => __( 'Unzip it on your computer. You will get a folder named %s.', 'gvectors' ),
                'manualStepUpload'   => __( 'Upload the whole folder to wp-content/plugins/ on your server via FTP/SFTP. Use binary transfer mode and make sure the hidden .addon-signatures.json file is uploaded too (enable "show hidden files" in your FTP client) — without it the addon is treated as modified.', 'gvectors' ),
                'manualStepActivate' => __( 'Reload this page and click "Activate" on the addon (or activate it on the Plugins page).', 'gvectors' ),
                'manualInstallNote'  => __( 'The ZIP is signed for this website only.', 'gvectors' ),
                'manualUpdatesNotice' => __( 'While WordPress can\'t install plugins on this site, new addon releases can\'t be delivered through the standard WordPress update process.', 'gvectors' ),
                'manualRecommendTitle' => __( 'Recommended — get updates immediately:', 'gvectors' ),
                'manualRecommend'    => __( 'restore the default WordPress permissions and let the built-in WordPress updater do the work. Remove DISALLOW_FILE_MODS from wp-config.php (or set it to false) and make sure WordPress can write to wp-content/plugins/ — your hosting provider can help with that. New versions then appear in Dashboard → Updates as soon as they are released and install with one click, like any other plugin, while your license is active.', 'gvectors' ),
                'manualRecommendTip' => __( 'Tip: if you only want to block code editing in the dashboard, DISALLOW_FILE_EDIT does that without blocking updates.', 'gvectors' ),
            ],
        ] );
    }
}
