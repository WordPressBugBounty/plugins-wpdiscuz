<?php

if (!defined("ABSPATH")) {
    exit();
}

use gVectors\License\LicenseModule;
use gVectors\News\NewsModule;

// Load at plugin startup so wpDiscuz and other hosts can share a single copy of each module.
(function () {
    $version  = WpdiscuzCore::getVersion();
    $menuHook = "wpdiscuz_gvectors_admin_menu";

    add_filter("gvectors_license_menu_title", static function ($title, $corePluginSlug) {
        return "wpdiscuz" === $corePluginSlug ? __("&raquo; Addons", "wpdiscuz") : $title;
    }, 10, 2);

    add_filter("gvectors_news_menu_title", static function ($title, $corePluginSlug) {
        return "wpdiscuz" === $corePluginSlug ? __("&raquo; News", "wpdiscuz") : $title;
    }, 10, 2);

    $licensePath = __DIR__ . "/pages/license";
    if (is_file($licensePath . "/vendor/autoload.php") && is_file($licensePath . "/src/LicenseModule.php") && is_file($licensePath . "/admin/store-page.php")) {
        if (!class_exists(LicenseModule::class)) {
            require_once $licensePath . "/vendor/autoload.php";
        }

        $hasLicenseModule = class_exists(LicenseModule::class);
        // Older shared modules can remove addons after a failed license check.
        if ($hasLicenseModule && is_callable([LicenseModule::class, "has_store_footprint"])) {
            require_once __DIR__ . "/class.WpdiscuzLicenseConfig.php";
            new LicenseModule(new WpdiscuzLicenseConfig(
                $version,
                "wpdiscuz",
                WPDISCUZ_DIR_URL . "/admin/pages/license",
                WpDiscuzConstants::PAGE_ADDONS,
                $menuHook
            ));
        } elseif ($hasLicenseModule) {
            // Register after the wpDiscuz settings page clears third-party notices.
            add_action("admin_head", static function () {
                if (!current_user_can("activate_plugins")) {
                    return;
                }

                add_action("all_admin_notices", static function () {
                    echo '<div class="notice notice-warning"><p>';
                    esc_html_e("The wpDiscuz Addons Store and the updates it provides are paused because an older gVectors license module is loaded. If you use wpForo, update it to version 3.2.6 or later.", "wpdiscuz");
                    echo "</p></div>";
                });
            });
        }
    }

    $newsPath = __DIR__ . "/pages/news";
    if (is_file($newsPath . "/vendor/autoload.php") && is_file($newsPath . "/src/NewsModule.php")) {
        if (!class_exists(NewsModule::class)) {
            require_once $newsPath . "/vendor/autoload.php";
        }

        if (class_exists(NewsModule::class)) {
            require_once __DIR__ . "/class.WpdiscuzNewsConfig.php";
            new NewsModule(new WpdiscuzNewsConfig(
                $version,
                "wpdiscuz",
                WPDISCUZ_DIR_URL . "/admin/pages/news",
                WpDiscuzConstants::PAGE_ADDONS,
                $menuHook
            ));
        }
    }
})();
