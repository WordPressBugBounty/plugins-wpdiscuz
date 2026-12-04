<?php
/*
 * Plugin Name: wpDiscuz
 * Plugin URI: https://wpdiscuz.com/
 * Description: #1 WordPress Comment Plugin. Innovative, modern and feature-rich comment system to supercharge your website comment section.
 * Version: 7.8.0
 * Author: gVectors Team
 * Author URI: https://gvectors.com/
 * Text Domain: wpdiscuz
 * Domain Path: /languages/
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Requires at least: 6.4
 * Requires PHP: 8.1
 * wpDiscuz Update: auto
 */
if (!defined("ABSPATH")) {
    exit();
}

use gVectors\License\LicenseModule;
use gVectors\News\NewsModule;

define("WPDISCUZ_DIR_PATH", dirname(__FILE__));
define("WPDISCUZ_DIR_NAME", basename(WPDISCUZ_DIR_PATH));
define("WPDISCUZ_DIR_URL", rtrim(plugin_dir_url(__FILE__), '/\\'));

include_once WPDISCUZ_DIR_PATH . "/includes/interface.WpDiscuzConstants.php";
include_once WPDISCUZ_DIR_PATH . "/utils/functions.php";
include_once WPDISCUZ_DIR_PATH . "/options/class.WpdiscuzOptions.php";
include_once WPDISCUZ_DIR_PATH . "/utils/class.WpdiscuzHelper.php";
include_once WPDISCUZ_DIR_PATH . "/utils/class.WpdiscuzHelperEmail.php";
include_once WPDISCUZ_DIR_PATH . "/utils/class.WpdiscuzHelperOptimization.php";
include_once WPDISCUZ_DIR_PATH . "/utils/class.WpdiscuzHelperUpload.php";
include_once WPDISCUZ_DIR_PATH . "/includes/class.WpdiscuzDBManager.php";
include_once WPDISCUZ_DIR_PATH . "/forms/wpDiscuzForm.php";
include_once WPDISCUZ_DIR_PATH . "/utils/class.WpdiscuzCache.php";
include_once WPDISCUZ_DIR_PATH . "/utils/class.WpdiscuzHelperAjax.php";
include_once WPDISCUZ_DIR_PATH . "/includes/class.WpdiscuzRest.php";

class WpdiscuzCore implements WpDiscuzConstants {

    /**
     * @var WpdiscuzDBManager
     */
    public $dbManager;
    /**
     * @var WpdiscuzHelper
     */
    public $helper;
    /**
     * @var WpdiscuzHelperAjax
     */
    public $helperAjax;
    /**
     * @var WpdiscuzHelperEmail
     */
    public $helperEmail;
    /**
     * @var WpdiscuzHelperOptimization
     */
    public $helperOptimization;
    /**
     * @var WpdiscuzHelperUpload
     */
    public $helperUpload;
    public $wpdiscuzOptionsJs;

    /**
     * @var WpdiscuzOptions
     */
    public $options;
    public $commentsArgs;
    private $version;
    /**
     * @var wpDiscuzForm
     */
    public $wpdiscuzForm;
    /**
     * @var \wpdFormAttr\Form
     */
    public $form;
    private $cache;
    public $subscriptionData;
    public $isWpdiscuzLoaded;
    private $requestUri;
    public static $DEFAULT_COMMENT_TYPE;
    private static $_instance = null;

    private function __construct() {
        add_option(self::OPTION_SLUG_VERSION, "1.0.0");
        $this->version = get_option(self::OPTION_SLUG_VERSION, "1.0.0");
        wp_cookie_constants();
        self::$DEFAULT_COMMENT_TYPE = version_compare(get_bloginfo("version"), "5.5", ">=") ? "comment" : "";
        $this->dbManager            = new WpdiscuzDBManager();

        register_activation_hook(__FILE__, [$this, "registerJobs"]);
        register_deactivation_hook(__FILE__, [$this, "deregisterJobs"]);
        register_activation_hook(__FILE__, [$this, "pluginActivation"]);
        add_filter("cron_schedules", [$this, "setIntervals"]);
        add_action("init", [$this, "wpdiscuzTextDomain"], 10);
        add_action("init", [$this, "wpdiscuzInit"], 11);
        add_action("init", [$this, "wpdiscuzBlockInit"], 12);

    }

    public function wpdiscuzInit() {
        $this->options            = new WpdiscuzOptions($this->dbManager, $this->version);
        $this->wpdiscuzForm       = new wpDiscuzForm($this->options, $this->version);
        $this->helper             = new WpdiscuzHelper($this->options, $this->dbManager, $this->wpdiscuzForm);
        $this->helperEmail        = new WpdiscuzHelperEmail($this->options, $this->dbManager, $this->helper);
        $this->helperOptimization = new WpdiscuzHelperOptimization($this->options, $this->dbManager, $this->helperEmail, $this->helper);
        $this->helperAjax         = new WpdiscuzHelperAjax($this->options, $this->dbManager, $this->helper, $this->helperEmail, $this->wpdiscuzForm);
        $this->helperUpload       = new WpdiscuzHelperUpload($this->options, $this->dbManager, $this->wpdiscuzForm, $this->helper);
        $this->cache              = new WpdiscuzCache($this->options, $this->helper, $this->dbManager);

        add_action(self::LEGACY_CACHE_CLEANUP_ACTION, [$this->cache, "deleteLegacyCacheBatch"]);
        add_action(self::LEGACY_CACHE_ENUM_ACTION, [$this->cache, "deleteLegacyCacheNames"]);
        // Retire plaintext caches on frontend requests too, independently of
        // the installed version. Bulk deletion runs in background batches.
        if (!$this->cache->deleteLegacyCacheDirs()) {
            add_action("admin_notices", [$this->cache, "legacyCacheCleanupNotice"]);
        }

        $this->requestUri = !empty($_SERVER["REQUEST_URI"]) ? wp_unslash($_SERVER["REQUEST_URI"]) : "";

        do_action("wpdiscuz_init");

        if ($this->options->thread_display["isLoadOnlyParentComments"]) {
            add_action("wp_ajax_wpdShowReplies", [$this, "showReplies"]);
            add_action("wp_ajax_nopriv_wpdShowReplies", [$this, "showReplies"]);
        }

        /* /CRON JOBS */
        add_action("wp_insert_site", [$this, "addNewBlog"]);
        add_action("delete_blog", [$this, "deleteBlog"]);
        add_action("wp", [$this, "initCurrentPostType"]);

        add_action("admin_init", [$this, "uninstall"], 1);

        add_action("admin_init", [$this, "pluginNewVersion"], 1);
        add_action("admin_enqueue_scripts", [$this, "backendFiles"], 100);
        add_action("wp_enqueue_scripts", [$this, "frontendFiles"]);
        add_action("admin_menu", [$this, "addPluginOptionsPage"], 1);
        add_action("admin_head", [$this, "addInlineStyle"], 1);
        add_shortcode("wpdiscuz_comments", [$this, "wpdiscuzShortcode"]);

        add_action("wp_ajax_wpdLoadMoreComments", [$this, "loadMoreComments"]);
        add_action("wp_ajax_nopriv_wpdLoadMoreComments", [$this, "loadMoreComments"]);
        add_action("wp_ajax_wpdSorting", [$this, "sorting"]);
        add_action("wp_ajax_nopriv_wpdSorting", [$this, "sorting"]);
        add_action("wp_ajax_wpdAddComment", [$this, "addComment"]);
        add_action("wp_ajax_nopriv_wpdAddComment", [$this, "addComment"]);
        add_action("wp_ajax_wpdGetSingleComment", [$this, "getSingleComment"]);
        add_action("wp_ajax_nopriv_wpdGetSingleComment", [$this, "getSingleComment"]);
        add_action("wp_ajax_wpdMostReactedComment", [$this, "mostReactedComment"]);
        add_action("wp_ajax_nopriv_wpdMostReactedComment", [$this, "mostReactedComment"]);
        add_action("wp_ajax_wpdHottestThread", [$this, "hottestThread"]);
        add_action("wp_ajax_nopriv_wpdHottestThread", [$this, "hottestThread"]);

        add_action("wp_ajax_wpdGetInlineFilterCta", [$this, "getInlineFilterCta"]);
        add_action("wp_ajax_nopriv_wpdGetInlineFilterCta", [$this, "getInlineFilterCta"]);

        $plugin = plugin_basename(__FILE__);
        add_filter("plugin_action_links_$plugin", [$this, "addPluginSettingsLink"]);
        add_filter("comments_clauses", [$this, "commentsClauses"]);

        add_action("wp_ajax_wpdSaveEditedComment", [$this, "saveEditedComment"]);
        add_action("wp_ajax_nopriv_wpdSaveEditedComment", [$this, "saveEditedComment"]);

        if ($this->options->live["commentListUpdateType"]) {
            add_action("wp_ajax_wpdUpdateAutomatically", [$this, "updateAutomatically"]);
            add_action("wp_ajax_nopriv_wpdUpdateAutomatically", [$this, "updateAutomatically"]);
        }

        add_action("wp_loaded", [$this, "addNewRoles"]);
        add_filter("comments_template_query_args", [$this, "commentsTemplateQueryArgs"]);
        add_action("pre_get_comments", [$this, "preGetComments"]);
        add_filter("found_comments_query", [$this, "foundCommentsQuery"], 10, 2);

        add_action("rest_api_init", [$this, "registerRestRoutes"], 10);

        if ($this->options->live["enableBubble"] && $this->options->live["bubbleLiveUpdate"]) {
            add_action("wp_ajax_wpdBubbleUpdate", [$this, "bubbleUpdate"]);
            add_action("wp_ajax_nopriv_wpdBubbleUpdate", [$this, "bubbleUpdate"]);
        }

        add_action("admin_footer", [$this, "feedbackDialog"]);
        add_filter("mce_buttons", [$this, "mceButton"]);
        add_filter("mce_external_plugins", [$this, "mceExternalPlugin"]);
        add_shortcode(self::WPDISCUZ_FEEDBACK_SHORTCODE, [$this, "feedbackShortcode"]);
        add_action("wp_ajax_wpdAddInlineComment", [$this, "addInlineComment"]);
        add_action("wp_ajax_nopriv_wpdAddInlineComment", [$this, "addInlineComment"]);
        add_action("wp_footer", [$this, "footerContents"]);
        add_action("enqueue_block_editor_assets", [$this, "gutenbergButton"]);
        add_action("enqueue_block_editor_assets", [$this, "blocksFiles"]);

        add_filter("extra_plugin_headers", [$this, "extraPluginHeaders"]);
        add_filter("auto_update_plugin", [$this, "shouldUpdate"], 10, 2);

        add_filter("preprocess_comment", [$this, "validateRecaptcha"], 10, 2);
        add_filter("preprocess_comment", [$this, "validateWebSite"], 11, 2);

        add_action("admin_bar_menu", [$this, "addToolbarItems"], 300);

        add_filter('pre_render_block', [$this, "preRenderCoreCommentsBlock"], 99, 3);

        add_action("elementor/editor/after_enqueue_scripts", [$this, "inlineCommentForElementorJS"]);
        add_action("elementor/editor/after_enqueue_styles", [$this, "inlineCommentForElementorCSS"]);
        add_action("elementor/editor/footer", [$this, "feedbackDialog"]);
        add_action("elementor/widgets/register", [$this, "registerWpdiscuzWidgetInElementor"]);
    }

    public static function getInstance() {
        if (is_null(self::$_instance)) {
            self::$_instance = new self();
        }

        return self::$_instance;
    }

    public function extraPluginHeaders($headers) {
        $headers[] = "wpDiscuz Update";

        return $headers;
    }

    public function shouldUpdate($shouldUpdate, $plugin) {
        if (!isset($plugin->plugin, $plugin->new_version)) {
            return $shouldUpdate;
        }

        if ("wpdiscuz/class.WpdiscuzCore.php" !== $plugin->plugin) {
            return $shouldUpdate;
        }

        $pluginData = get_plugin_data(__FILE__);

        if (isset($pluginData["wpDiscuz Update"]) && $pluginData["wpDiscuz Update"] === "manual") {
            return false;
        }

        return $shouldUpdate;
    }

    public function pluginActivation($networkwide) {
        if (function_exists("is_multisite") && is_multisite() && $networkwide) {
            $oldBlogID            = $this->dbManager->getBlogID();
            $oldSitePluginVersion = $this->version;
            $blogIDs              = $this->dbManager->getBlogIDs();
            foreach ($blogIDs as $blogID) {
                switch_to_blog($blogID);
                $this->version = get_option(self::OPTION_SLUG_VERSION, "1.0.0");
                $this->activateWpDiscuz();
            }
            switch_to_blog($oldBlogID);
            $this->version = $oldSitePluginVersion;

            return;
        }
        $this->activateWpDiscuz();
    }

    public function addNewBlog($new_site) {
        if (is_plugin_active_for_network("wpdiscuz/class.WpdiscuzCore.php")) {
            $oldBlogID            = $this->dbManager->getBlogID();
            $oldSitePluginVersion = $this->version;
            switch_to_blog($new_site->blogID);
            $this->version = get_option(self::OPTION_SLUG_VERSION, "1.0.0");
            $this->activateWpDiscuz();
            switch_to_blog($oldBlogID);
            $this->version = $oldSitePluginVersion;
        }
    }

    public function deleteBlog($blogID) {
        if (is_plugin_active_for_network("wpdiscuz/class.WpdiscuzCore.php")) {
            $oldBlogID = $this->dbManager->getBlogID();
            switch_to_blog($blogID);
            $this->dbManager->dropTables();
            switch_to_blog($oldBlogID);
        }
    }

    private function activateWpDiscuz() {
        $this->dbManager->dbCreateTables();
        //$this->pluginNewVersion();
    }

    public function wpdiscuzTextDomain() {
        load_plugin_textdomain("wpdiscuz", false, dirname(plugin_basename(__FILE__)) . "/languages/");
    }

    public function registerJobs() {
        if (!wp_next_scheduled(self::DELETE_UNATTACHED_FILES_ACTION)) {
            wp_schedule_event(current_time("timestamp"), self::DELETE_UNATTACHED_FILES_KEY_RECURRENCE, self::DELETE_UNATTACHED_FILES_ACTION);
        }
    }

    public function deregisterJobs() {
        wp_unschedule_hook(self::LEGACY_CACHE_CLEANUP_ACTION);
        wp_unschedule_hook(self::LEGACY_CACHE_ENUM_ACTION);
        if (wp_next_scheduled(self::DELETE_UNATTACHED_FILES_ACTION)) {
            wp_clear_scheduled_hook(self::DELETE_UNATTACHED_FILES_ACTION);
        }
        wp_clear_scheduled_hook("wpdiscuz_gvectors_addon_signature_check");
        wp_clear_scheduled_hook("wpdiscuz_gvectors_addon_license_check");

        if (class_exists(NewsModule::class) && count(NewsModule::get_contexts()) === 1) {
            $newsConfig = NewsModule::get("wpdiscuz");
            if ($newsConfig) {
                NewsModule::clear_scheduled_events($newsConfig);
            }
        }
    }

    public function setIntervals($schedules) {
        $schedules[self::DELETE_UNATTACHED_FILES_KEY_RECURRENCE] = [
            "interval" => self::DELETE_UNATTACHED_FILES_RECURRENCE * HOUR_IN_SECONDS,
            "display"  => "Every 48 hours"
        ];

        return $schedules;
    }

    public function updateAutomatically() {
        $this->helper->validateNonce();
        $postId            = WpdiscuzHelper::sanitize(INPUT_POST, "postId", FILTER_SANITIZE_NUMBER_INT, 0);
        $loadLastCommentId = WpdiscuzHelper::sanitize(INPUT_POST, "loadLastCommentId", FILTER_SANITIZE_NUMBER_INT, 0);
        if ($postId) {
            $post = get_post($postId);
            WpdiscuzHelper::validatePostAccess($post);
            $this->isWpdiscuzLoaded = true;
            $visibleCommentIds      = rtrim(WpdiscuzHelper::sanitize(INPUT_POST, "visibleCommentIds", "FILTER_SANITIZE_STRING"), ",");
            $this->commentsArgs     = $this->getDefaultCommentsArgs($postId);
            $commentListArgs        = $this->getCommentListArgs($postId);
            if ($this->form->isUserCanSeeComments($commentListArgs["current_user"], $postId)) {
                $lastCommentId = $this->dbManager->getLastCommentId($this->commentsArgs);
                if ($lastCommentId > $loadLastCommentId) {
                    $response                            = [];
                    $response["loadLastCommentId"]       = $lastCommentId;
                    $commentListArgs["new_loaded_class"] = "wpd-new-loaded-comment";
                    $sentEmail                           = isset($_COOKIE["comment_author_email_" . COOKIEHASH]) ? trim(sanitize_email($_COOKIE["comment_author_email_" . COOKIEHASH])) : "";
                    $email                               = !empty($commentListArgs["current_user"]->ID) ? $commentListArgs["current_user"]->user_email : $sentEmail;
                    $newCommentIds                       = $this->dbManager->getNewCommentIds($this->commentsArgs, $loadLastCommentId, $email, $visibleCommentIds);
                    $newCommentIds                       = apply_filters("wpdiscuz_live_update_new_comment_ids", $newCommentIds, $postId, $commentListArgs["current_user"]);
                    $response["message"]                 = [];
                    foreach ($newCommentIds as $newCommentId) {
                        $comment = get_comment($newCommentId);
                        if (!$comment || !WpdiscuzHelper::isCommentTypeShown($comment)) {
                            continue;
                        }
                        if (($comment->comment_parent && (in_array($comment->comment_parent, explode(",", $visibleCommentIds)) || in_array($comment->comment_parent, $newCommentIds))) || !$comment->comment_parent) {
                            $commentHtml   = wp_list_comments($commentListArgs, [$comment]);
                            $commentObject = [
                                "comment_parent" => $comment->comment_parent,
                                "comment_html"   => $commentHtml
                            ];
                            if ($comment->comment_parent) {
                                array_push($response["message"], $commentObject);
                            } else {
                                array_unshift($response["message"], $commentObject);
                            }
                        }
                    }
                    $response["wc_all_comments_count_new"]                 = get_comments_number($postId);
                    $response["wc_all_comments_count_before_threads_html"] = "<span class='wpdtc' title='" . esc_attr($response["wc_all_comments_count_new"]) . "'>" . esc_html($this->helper->getNumber($response["wc_all_comments_count_new"])) . "</span> " . esc_html(apply_filters("wpdiscuz_comment_count_phrase", (1 == $response["wc_all_comments_count_new"] ? $this->form->getHeaderTextSingle() : $this->form->getHeaderTextPlural()), $response["wc_all_comments_count_new"]));
                    $response["wc_all_comments_count_bubble_html"]         = "<span id='wpd-bubble-all-comments-count'" . ($response["wc_all_comments_count_new"] ? "" : " style='display:none;'") . " title='" . esc_attr($response["wc_all_comments_count_new"]) . "'>" . esc_html($this->helper->getNumber($response["wc_all_comments_count_new"])) . "</span>";
                    wp_send_json_success($response);
                }
            }
        }
    }

    public function bubbleUpdate() {
        $this->helper->validateNonce();
        $postId        = WpdiscuzHelper::sanitize(INPUT_POST, "postId", FILTER_SANITIZE_NUMBER_INT, 0);
        $newCommentIds = WpdiscuzHelper::sanitize(INPUT_POST, "newCommentIds", "FILTER_SANITIZE_STRING");
        if ($postId && $newCommentIds) {
            $post = get_post($postId);
            WpdiscuzHelper::validatePostAccess($post);
            $this->isWpdiscuzLoaded = true;
            $this->form             = $this->wpdiscuzForm->getForm($postId);
            $commentListArgs        = $this->getCommentListArgs($postId);
            if ($this->form->isUserCanSeeComments($commentListArgs["current_user"], $postId)) {
                $newCommentIds                       = explode(",", trim($newCommentIds, ","));
                $commentListArgs["new_loaded_class"] = "wpd-new-loaded-comment";
                $response                            = ["message" => []];
                foreach ($newCommentIds as $newCommentId) {
                    $comment = get_comment((int)$newCommentId);
                    if (empty($comment->comment_ID) || ($comment->comment_post_ID) ||
                        ((int)$comment->comment_post_ID !== (int)$postId) || ($comment->comment_approved !== "1")) {
                        continue;
                    }
                    $commentHtml           = wp_list_comments($commentListArgs, [$comment]);
                    $response["message"][] = [
                        "comment_id"     => $comment->comment_ID,
                        "comment_parent" => $comment->comment_parent,
                        "comment_html"   => $commentHtml
                    ];
                }
                $response = apply_filters("wpdiscuz_ajax_callbacks", $response, $action = "wpdBubbleUpdate");
                wp_send_json_success($response);
            }
        }
    }

    public function addComment() {
        $this->helper->validateNonce();
        $isAnonymous = false;
        $uniqueId    = WpdiscuzHelper::sanitize(INPUT_POST, "wpdiscuz_unique_id", "FILTER_SANITIZE_STRING");
        $postId      = WpdiscuzHelper::sanitize(INPUT_POST, "postId", FILTER_SANITIZE_NUMBER_INT, 0);
        // $comment_content is filtered in function "$this->helper->filterCommentText" by WP's native function wp_kses
        $comment_content = isset($_POST["wc_comment"]) ? $_POST["wc_comment"] : "";

        if ($uniqueId && $postId) {

            $this->isWpdiscuzLoaded = true;
            $this->form             = $this->wpdiscuzForm->getForm($postId);
            $this->form->initFormFields();
            $currentUser = WpdiscuzHelper::getCurrentUser();
            if ($this->form->isUserCanSeeComments($currentUser, $postId) && $this->form->isUserCanComment($currentUser, $postId)) {
                $post = get_post($postId);
                WpdiscuzHelper::validatePostAccess($post);
                $uid_data       = $this->helper->getUIDData($uniqueId);
                $comment_parent = intval($uid_data[0]);
                $result         = $this->helper->handleCommentSubmission($post, $comment_parent);
                if (is_wp_error($result)) {
                    wp_die(esc_html($result->get_error_message()));
                }

                $commentDepth      = WpdiscuzHelper::sanitize(INPUT_POST, "wpd_comment_depth", FILTER_SANITIZE_NUMBER_INT, 1);
                $isInSameContainer = "1";
                $wooExists         = class_exists("WooCommerce") && get_post_type($postId) === "product";
                $replyForWoo       = apply_filters("wpdiscuz_product_review_replies", true, $postId);
                if ($wooExists && !$replyForWoo) {
                    $isInSameContainer = "0";
                } else if ($commentDepth > $this->options->wp["threadCommentsDepth"]) {
                    $commentDepth      = $this->options->wp["threadCommentsDepth"];
                    $isInSameContainer = "0";
                } else if (!$this->options->wp["threadComments"]) {
                    $isInSameContainer = "0";
                }
                $notificationType = WpdiscuzHelper::sanitize(INPUT_POST, "wpdiscuz_notification_type", "FILTER_SANITIZE_STRING");

                $this->form->validateFields($currentUser);

                $website_url = "";
                if ($currentUser && $currentUser->ID) {
                    $user_id = $currentUser->ID;
                    $name    = $this->helper->getCurrentUserDisplayName($currentUser);
                    $email   = $currentUser->user_email;
                } else {
                    $user_id     = 0;
                    $name        = urldecode($this->form->validateDefaultName($currentUser));
                    $email       = urldecode($this->form->validateDefaultEmail($currentUser, $isAnonymous));
                    $website_url = $this->form->validateDefaultWebsite($currentUser);
                }
                $email = apply_filters("wpdiscuz_commenter_email", $email);

                $comment_content = ($this->options->form["richEditor"] === "both" || (!wp_is_mobile() && $this->options->form["richEditor"] === "desktop")) && !$this->options->showEditorToolbar() ? html_entity_decode($comment_content) : $comment_content;
                $comment_content = $this->helper->replaceCommentContentCode($comment_content);
                $comment_content = $this->helper->filterCommentText($comment_content);

                $parentComment  = $comment_parent ? get_comment($comment_parent) : null;
                if ($parentComment && !WpdiscuzHelper::isCommentTypeShown($parentComment)) {
                    // block editor notes and other hidden types are not part of the discussion
                    $parentComment = null;
                }
                $comment_parent = isset($parentComment->comment_ID) ? $parentComment->comment_ID : 0;
                if ($parentComment && intval(get_comment_meta($comment_parent, self::META_KEY_CLOSED, true))) {
                    wp_die(esc_html($this->options->getPhrase("wc_closed_comment_thread", ["comment" => $parentComment])));
                }
                $isReply = $wooExists && !$replyForWoo ? 0 : $comment_parent;
                if ($isReply) {
                    $commentMinLength = intval($this->options->content["replyTextMinLength"]);
                    $commentMaxLength = intval($this->options->content["replyTextMaxLength"]);
                } else {
                    $commentMinLength = intval($this->options->content["commentTextMinLength"]);
                    $commentMaxLength = intval($this->options->content["commentTextMaxLength"]);
                }
                $contentLength = function_exists("mb_strlen") ? mb_strlen(strip_tags($comment_content)) : strlen(strip_tags($comment_content));
                if ($commentMinLength > 0 && $contentLength < $commentMinLength) {
                    wp_send_json_error("wc_msg_input_min_length");
                }

                if ($commentMaxLength > 0 && $contentLength > $commentMaxLength) {
                    wp_send_json_error("wc_msg_input_max_length");
                }

                $website_url   = $website_url ?: "";
                $stickyComment = "";
                $closedComment = 0;
                if ($comment_parent === 0 && (current_user_can("moderate_comments") || ($post && isset($post->post_author) && $post->post_author == $currentUser->ID))) {
                    $stickyComment = WpdiscuzHelper::sanitize(INPUT_POST, "wc_sticky_comment", FILTER_SANITIZE_NUMBER_INT, "");
                    $closedComment = absint(WpdiscuzHelper::sanitize(INPUT_POST, "wc_closed_comment", FILTER_SANITIZE_NUMBER_INT, 0));
                }

                $this->helper->restrictCommentingPerUser($email, $comment_parent, $postId);
                $wc_user_agent   = isset($_SERVER["HTTP_USER_AGENT"]) ? sanitize_text_field($_SERVER["HTTP_USER_AGENT"]) : "";
                $new_commentdata = [
                    "user_id"              => $user_id,
                    "comment_post_ID"      => $postId,
                    "comment_parent"       => $wooExists && !$replyForWoo ? 0 : $comment_parent,
                    "comment_author"       => $name,
                    "comment_author_email" => $email,
                    "comment_content"      => $comment_content,
                    "comment_author_url"   => $website_url,
                    "comment_agent"        => $wc_user_agent,
                    "comment_type"         => $wooExists ? "review" : ($stickyComment ? self::WPDISCUZ_STICKY_COMMENT : self::$DEFAULT_COMMENT_TYPE),
                ];

                $allow_empty_comment = apply_filters("allow_empty_comment", false, $new_commentdata);
                if ("" === $comment_content && !$allow_empty_comment) {
                    wp_send_json_error("wc_msg_required_fields");
                }
                do_action("wpdiscuz_before_wp_new_comment", $new_commentdata);
                [$new_comment_id, $newComment] = $this->insertComment($new_commentdata);
                if ($closedComment) {
                    add_comment_meta($new_comment_id, self::META_KEY_CLOSED, "1");
                }

                $this->sendRejectedCommentResponse($newComment, $new_commentdata);

                $held_moderate = 1;
                if ($newComment->comment_approved === "1") {
                    $held_moderate = 0;
                    if ($wooExists) {
                        update_post_meta($postId, "_wc_review_count", get_comments([
                            "count"   => true,
                            "post_id" => $postId
                        ]));
                    }
                }
                if (!$isAnonymous && $notificationType) {
                    $subscriptionData = $this->dbManager->hasSubscription($postId, $email);
                    if (!$subscriptionData || ($subscriptionData["type"] === self::SUBSCRIPTION_COMMENT)) {
                        $noNeedMemberConfirm = ($currentUser->ID && !$this->options->subscription["enableMemberConfirm"]);
                        $noNeedGuestsConfirm = (!$currentUser->ID && !$this->options->subscription["enableGuestsConfirm"]);
                        if ($noNeedMemberConfirm || $noNeedGuestsConfirm) {
                            $this->dbManager->addEmailNotification($new_comment_id, $postId, $email, self::SUBSCRIPTION_COMMENT, 1);
                        } else {
                            $confirmData = $this->dbManager->addEmailNotification($new_comment_id, $postId, $email, self::SUBSCRIPTION_COMMENT);
                            if ($confirmData) {
                                $this->helperEmail->confirmEmailSender($confirmData["id"], $confirmData["activation_key"], $postId, $email);
                            }
                        }
                    }
                }

                do_action("wpdiscuz_add_comment_before_wp_list_comments", $newComment, $currentUser);

                $response                                              = [];
                $response["redirect"]                                  = $this->options->general["redirectPage"];
                $response["new_comment_id"]                            = $new_comment_id;
                $response["comment_author"]                            = $name;
                $response["comment_author_email"]                      = $email;
                $response["comment_author_url"]                        = $website_url;
                $response["is_main"]                                   = $wooExists && !$replyForWoo ? 1 : ($comment_parent ? 0 : 1);
                $response["held_moderate"]                             = $held_moderate;
                $response["is_in_same_container"]                      = $isInSameContainer;
                $response["wc_all_comments_count_new"]                 = get_comments_number($postId);
                $response["wc_all_comments_count_before_threads_html"] = "<span class='wpdtc' title='" . esc_attr($response["wc_all_comments_count_new"]) . "'>" . esc_html($this->helper->getNumber($response["wc_all_comments_count_new"])) . "</span> " . esc_html(apply_filters("wpdiscuz_comment_count_phrase", (1 == $response["wc_all_comments_count_new"] ? $this->form->getHeaderTextSingle() : $this->form->getHeaderTextPlural()), $response["wc_all_comments_count_new"]));
                $response["wc_all_comments_count_bubble_html"]         = "<span id='wpd-bubble-all-comments-count'" . ($response["wc_all_comments_count_new"] ? "" : " style='display:none;'") . " title='" . esc_attr($response["wc_all_comments_count_new"]) . "'>" . esc_html($this->helper->getNumber($response["wc_all_comments_count_new"])) . "</span>";

                $commentListArgs                         = $this->getCommentListArgs($postId);
                $commentListArgs["addComment"]           = $commentDepth;
                $commentListArgs["comment_author_email"] = $email;

                $response["uniqueid"] = $uniqueId;
                $response["message"]  = wp_list_comments($commentListArgs, [$newComment]);
                if (apply_filters("wpdiscuz_unslash_response", true)) {
                    $response["message"] = wp_unslash($response["message"]);
                }
                do_action("wpdiscuz_after_comment_post", $newComment, $currentUser);
                $response["callbackFunctions"] = [];
                $response                      = apply_filters("wpdiscuz_ajax_callbacks", $response, $action = "wpdAddComment");
                $response                      = apply_filters("wpdiscuz_comment_post", $response);
                do_action("wpdiscuz_clean_post_cache", $postId, "comment_posted");
                wp_send_json_success($response);
            } else {
                wp_die(esc_html($this->options->getPhrase("wc_commenting_is_closed")));
            }
        } else {
            wp_send_json_error("wc_msg_required_fields");
        }
    }

    /**
     * insert and retrieve a comment, or end the request with a safe ajax error
     *
     * when WordPress refuses the comment as a duplicate of one it stored as spam or
     * trash, a commenter sending a spam comment again for instance, the request ends
     * with the rejected comment response instead of the duplicate error. WordPress's own
     * duplicate check skips trashed comments, so a trash match can only come from another
     * duplicate_comment_id callback
     *
     * @param array $commentData comment data passed to WordPress
     * @return array comment id and comment object
     */
    private function insertComment($commentData) {
        $duplicateOfId   = 0;
        $recordDuplicate = function ($dupeId) use (&$duplicateOfId) {
            $duplicateOfId = is_numeric($dupeId) ? (int)$dupeId : 0;
            return $dupeId;
        };
        // records which comment WordPress matched as a duplicate, without changing the result
        add_filter("duplicate_comment_id", $recordDuplicate, PHP_INT_MAX);
        try {
            $commentId = wp_new_comment(wp_slash($commentData), true);
        } finally {
            remove_filter("duplicate_comment_id", $recordDuplicate, PHP_INT_MAX);
        }
        if (is_wp_error($commentId)) {
            if ($commentId->get_error_code() === "comment_duplicate" && $duplicateOfId > 0) {
                $this->sendRejectedCommentResponse(get_comment($duplicateOfId), $commentData, true);
            }
            $this->sendCommentInsertionError($commentId->get_error_message());
        }
        if (!is_numeric($commentId) || (int)$commentId <= 0) {
            $this->sendCommentInsertionError();
        }
        $commentId = (int)$commentId;
        $comment   = get_comment($commentId);
        if (!($comment instanceof WP_Comment) || (int)$comment->comment_ID !== $commentId) {
            $this->sendCommentInsertionError();
        }

        return [$commentId, $comment];
    }

    /**
     * send a plain-text ajax error when WordPress cannot create a comment
     */
    private function sendCommentInsertionError($message = "") {
        $message = trim(wp_strip_all_tags((string)$message));
        if ($message === "") {
            $message = wp_strip_all_tags(__("<strong>Error:</strong> The comment could not be saved. Please try again later."));
        }
        wp_send_json_error(["error" => esc_html($message)]);
    }

    /**
     * send the ajax error response for a comment WordPress stored as spam or trash
     *
     * does nothing for any other comment status, so both the normal and the inline
     * comment handlers can call it unconditionally right after the comment is created,
     * and a duplicate of a published or pending comment keeps WordPress's duplicate error
     *
     * @param WP_Comment $comment the comment as it was stored, or the earlier comment a duplicate matched
     * @param array $commentData the data the comment was created from
     * @param bool $isDuplicateRetry whether WordPress refused the comment as a duplicate of $comment, so nothing new was stored
     */
    private function sendRejectedCommentResponse($comment, $commentData = [], $isDuplicateRetry = false) {
        if (!($comment instanceof WP_Comment) || ($comment->comment_approved !== "trash" && $comment->comment_approved !== "spam")) {
            return;
        }
        $phraseKey = $comment->comment_approved === "trash" ? "wc_msg_comment_is_trash" : "wc_msg_comment_is_spam";
        /**
         * Filters the ajax error payload sent when a new comment is stored as spam or trash,
         * or refused as a duplicate of a comment stored as spam or trash.
         *
         * Return a phrase key to keep using a wpDiscuz phrase, or ["error" => "message"] to
         * display a literal message instead. Moderation plugins that set the spam or trash
         * status can use this to explain why the comment was rejected.
         *
         * WordPress refuses a comment identical to one it already stored, spam included, so a
         * commenter who sends a spam comment again reaches this filter again with
         * $isDuplicateRetry set to true. Nothing is stored for that attempt and $comment is the
         * earlier comment, so a reason recorded only while that comment was being rejected is
         * not available to the retry. WordPress's own duplicate check skips trashed comments, so
         * a trashed comment sent again is stored again as a new comment, and reaches this filter
         * as one when it is caught again.
         *
         * The message is escaped here, so a filter passes plain text and not markup. A
         * return value that could not be displayed falls back to the phrase key, so the
         * commenter is never left looking at an empty message.
         *
         * @param string|array $response phrase key, or ["error" => "message"]
         * @param WP_Comment $comment the comment as it was stored, or the earlier comment on a duplicate retry
         * @param array $commentData the data the comment was created from, or the data of the refused retry
         * @param bool $isDuplicateRetry true when the comment was refused as a duplicate of $comment and nothing was stored
         */
        $response = apply_filters("wpdiscuz_comment_rejected_response", $phraseKey, $comment, $commentData, $isDuplicateRetry);
        if (is_array($response) && isset($response["error"]) && is_string($response["error"]) && trim($response["error"]) !== "") {
            $response = ["error" => esc_html($response["error"])];
        } else if (!is_string($response) || trim($response) === "") {
            $response = $phraseKey;
        }
        wp_send_json_error($response);
    }

    /**
     * save edited comment via ajax
     */
    public function saveEditedComment() {
        $this->helper->validateNonce();
        $commentId      = WpdiscuzHelper::sanitize(INPUT_POST, "commentId", FILTER_SANITIZE_NUMBER_INT, 0);
        $trimmedContent = isset($_POST["wc_comment"]) ? trim($_POST["wc_comment"]) : "";
        $trimmedContent = ($this->options->form["richEditor"] === "both" || (!wp_is_mobile() && $this->options->form["richEditor"] === "desktop")) && !$this->options->showEditorToolbar() ? html_entity_decode($trimmedContent) : $trimmedContent;
        if ($commentId) {
            $this->isWpdiscuzLoaded = true;
            $comment                = get_comment($commentId);
            // checking comment status as well to prevent editing of deleted/spammed comments using wpDiscuz ajax edit action
            if (!$comment || in_array($comment->comment_approved, ["trash", "spam"], true) || !WpdiscuzHelper::isCommentTypeShown($comment)) {
                wp_send_json_error("wc_comment_edit_not_possible");
            }
            $commentPost = get_post($comment->comment_post_ID);
            WpdiscuzHelper::validatePostAccess($commentPost);
            $result = $this->helper->handleCommentSubmission($comment->comment_post_ID, $comment->comment_parent, false);

            if (is_wp_error($result)) {
                wp_die($result->get_error_message());
            }

            $currentUser          = WpdiscuzHelper::getCurrentUser();
            $uniqueId             = $comment->comment_ID . "_" . $comment->comment_parent;
            $highLevelUser        = current_user_can("moderate_comments");
            $isCurrentUserCanEdit = $this->helper->isCommentEditable($comment) && $this->helper->canUserEditComment($comment, $currentUser);
            $this->form           = $this->wpdiscuzForm->getForm($comment->comment_post_ID);
            $this->form->initFormFields();
            $this->form->validateFields($currentUser);
            if (!((int)get_comment_meta($comment->comment_ID, self::META_KEY_CLOSED, true)) && ($highLevelUser || $isCurrentUserCanEdit) && $this->form->isUserCanSeeComments($currentUser, $comment->comment_post_ID) && $this->form->isUserCanComment($currentUser, $comment->comment_post_ID)) {
                $isInRange = $this->helper->isContentInRange($trimmedContent, $comment->comment_parent);

                if (!$isInRange && !$highLevelUser) {
                    if ($comment->comment_parent) {
                        $commentMinLength = intval($this->options->content["replyTextMinLength"]);
                        $commentMaxLength = intval($this->options->content["replyTextMaxLength"]);
                    } else {
                        $commentMinLength = intval($this->options->content["commentTextMinLength"]);
                        $commentMaxLength = intval($this->options->content["commentTextMaxLength"]);
                    }
                    $contentLength = function_exists("mb_strlen") ? mb_strlen(strip_tags($trimmedContent)) : strlen(strip_tags($trimmedContent));
                    if ($commentMinLength > 0 && $contentLength < $commentMinLength) {
                        wp_send_json_error("wc_msg_input_min_length");
                    }

                    if ($commentMaxLength > 0 && $contentLength > $commentMaxLength) {
                        wp_send_json_error("wc_msg_input_max_length");
                    }
                }

                if ($isInRange || $highLevelUser) {
                    $userAgent  = isset($_SERVER["HTTP_USER_AGENT"]) ? $_SERVER["HTTP_USER_AGENT"] : "";
                    $response   = [];
                    $commentarr = [
                        "comment_ID"           => $commentId,
                        "comment_content"      => $comment->comment_content,
                        "comment_approved"     => $comment->comment_approved,
                        "comment_post_ID"      => $comment->comment_post_ID,
                        "comment_author"       => $comment->comment_author,
                        "comment_author_url"   => $comment->comment_author_url,
                        "comment_author_email" => $comment->comment_author_email,
                        "comment_type"         => $comment->comment_type,
                        "comment_parent"       => $comment->comment_parent,
                        "user_id"              => $comment->user_id,
                        "comment_author_IP"    => $comment->comment_author_IP,
                        "comment_date_gmt"     => $comment->comment_date_gmt,
                        "comment_agent"        => $userAgent
                    ];

//	                remove_filter( 'wp_is_comment_flood', 'wp_check_comment_flood', 10);

                    add_filter('wp_is_comment_flood', '__return_false', 99);
                    $commentOldStatus               = $comment->comment_approved;
                    $commentdata                    = wp_slash($commentarr);
                    $commentdata['comment_content'] = wp_slash($trimmedContent);
                    $commentarr['comment_approved'] = wp_allow_comment($commentdata, true);

                    if (is_wp_error($commentarr['comment_approved'])) {
                        wp_die($commentarr['comment_approved']->get_error_message());
                    }
                    if ($highLevelUser) {
                        $commentarr['comment_approved'] = $commentOldStatus;
                    }

                    // the submitted text still carries the slashes WordPress adds to request data
                    if (wp_unslash($trimmedContent) !== $comment->comment_content) {

                        $trimmedContent                = $this->helper->replaceCommentContentCode($trimmedContent);
                        $commentContent                = $this->helper->filterCommentText($trimmedContent);
                        $commentarr["comment_content"] = $commentContent;


                        if (class_exists("Akismet") && method_exists('Akismet', 'auto_check_comment')) {

                            $commentarr = Akismet::auto_check_comment($commentarr);
                            if ($commentarr["akismet_result"] === "false" && $comment->comment_approved == "spam") {
                                $commentarr["comment_approved"] = 0;
                            } else if ($commentarr["akismet_result"] === "true") {
                                $commentarr["comment_approved"] = "spam";
                            }
                        }

                        $allow_empty_comment = apply_filters("allow_empty_comment", false, $commentarr);

                        if ("" === $commentContent && !$allow_empty_comment) {
                            wp_send_json_error("wc_msg_required_fields");
                        }

                        $this->helper->updateComment(wp_slash($commentarr));
                        $savedComment    = get_comment($commentId);
                        $commentContent = $savedComment ? $savedComment->comment_content : $comment->comment_content;
                        $lastEditedAt = current_time("mysql", 1);
                        update_comment_meta($commentId, self::META_KEY_LAST_EDITED_AT, $lastEditedAt);
                        update_comment_meta($commentId, self::META_KEY_LAST_EDITED_BY, !empty($currentUser->ID) ? $currentUser->ID : $comment->comment_author_email);
                        if ($this->options->moderation["displayEditingInfo"]) {
                            if (!empty($currentUser->ID)) {
                                $lastEditedBy = get_user_by("id", $currentUser->ID);
                            } else {
                                $lastEditedBy = get_user_by("email", $currentUser->comment_author_email);
                            }
                            $username       = $lastEditedBy ? $lastEditedBy->display_name : $comment->comment_author;
                            $lastEditedInfo = esc_html(sprintf($this->options->getPhrase("wc_last_edited", ["comment" => $comment, "default" => ""]), $this->helper->dateDiff($lastEditedAt), $username));
                            // an icon on its own tells nobody who edited the comment or when
                            if ($lastEditedInfo) {
                                $response["lastEdited"] = "<div class='wpd-comment-last-edited'><i class='far fa-edit'></i>" . $lastEditedInfo . "</div>";
                            }
                        }
                        do_action("wpdiscuz_clean_post_cache", $comment->comment_post_ID, "comment_edited");
                        do_action("wpdiscuz_reset_comments_cache", $comment->comment_post_ID);
                    }

                    $this->form->saveCommentMeta($comment->comment_ID);
                    $commentContent = isset($commentContent) ? $commentContent : $comment->comment_content;
                    $commentArgs    = ["is_wpdiscuz_comment" => true, "wpdiscuz_shortcode_body_hash" => hash("sha256", $commentContent)];
                    if ($this->options->content["enableImageConversion"]) {
                        $commentContent = $this->helper->makeClickable($commentContent);
                    }
                    $commentLink          = get_comment_link($comment);
                    $commentContent       = apply_filters("comment_text", $commentContent, $comment, $commentArgs);
                    $commentReadMoreLimit = $this->options->content["commentReadMoreLimit"];
                    if (stripos($commentContent, "[/spoiler]") !== false) {
                        $commentReadMoreLimit = 0;
                        $commentContent       = $this->helper->spoiler($commentContent);
                    }
                    if ($commentReadMoreLimit && WpdiscuzHelper::strWordCount(wp_strip_all_tags($commentContent)) > $commentReadMoreLimit) {
                        $commentContent = WpdiscuzHelper::getCommentExcerpt($commentContent, $uniqueId, $this->options);
                    }
                    $commentContent = apply_filters("wpdiscuz_after_read_more", $commentContent, $comment, ["is_wpdiscuz_comment" => true]);
                    if ($this->options->social["enableTwitterShare"]) {
                        $response["twitterShareLink"] = esc_url_raw("https://x.com/intent/post?text=" . $this->helper->getTwitterShareContent($commentContent, $commentLink) . "&url=" . urlencode($commentLink));
                    }
                    if ($this->options->social["enableWhatsappShare"]) {
                        $response["whatsappShareLink"] = esc_url_raw((wp_is_mobile() ? "https://api.whatsapp.com" : "https://web.whatsapp.com") . "/send?text=" . $this->helper->getWhatsappShareContent($commentContent, $commentLink));
                    }

                    $components    = $this->helper->getComponents($this->form->getTheme(), $this->form->getLayout());
                    $inlineContent = "";
                    if ($inlineFormID = intval(get_comment_meta($comment->comment_ID, self::META_KEY_FEEDBACK_FORM_ID, true))) {
                        $feedbackForm  = $this->dbManager->getFeedbackForm($inlineFormID);
                        $inlineContent = "<div class='wpd-inline-feedback-wrapper'><span class='wpd-inline-feedback-info'>" . esc_html($this->options->getPhrase("wc_feedback_content_text")) . "</span> <i class='fas fa-quote-left'></i>" . wp_trim_words($feedbackForm->content, apply_filters("wpdiscuz_feedback_content_words_count", 20)) . "&quot;  <a class='wpd-feedback-content-link' data-feedback-content-id='{$feedbackForm->id}' href='#wpd-inline-{$feedbackForm->id}'>" . esc_html($this->options->getPhrase("wc_read_more")) . "</a></div>";
                    }
                    if ($commentarr["comment_approved"] === "spam") {
                        $commentContent = "<span style='color:#fc9007;'>" . esc_html($this->options->getPhrase("wc_awaiting_for_approval", ["comment" => $comment])) . ": " . esc_html__("Spam") . "</span>";
                    }
                    $response["message"] = str_replace(["{TEXT_WRAPPER_CLASSES}", "{TEXT}"], [
                        "wpd-comment-text",
                        $inlineContent . $commentContent
                    ], $components["text.html"]);

                    $response["callbackFunctions"] = [];
                    $response                      = apply_filters("wpdiscuz_ajax_callbacks", $response, $action = "wpdSaveEditedComment");
                    $response                      = apply_filters("wpdiscuz_comment_edit_save", $response);
                    wp_send_json_success($response);
                } else {
                    wp_send_json_error("wc_comment_edit_not_possible");
                }
            } else {
                wp_send_json_error("wc_comment_edit_not_possible");
            }
        }
    }

    /**
     * Gets single comment with its full thread and displays in comment list
     */
    public function getSingleComment() {
        $this->helper->validateNonce();
        $commentId = WpdiscuzHelper::sanitize(INPUT_POST, "commentId", FILTER_SANITIZE_NUMBER_INT, 0);
        $comment   = get_comment($commentId);
        $postId    = WpdiscuzHelper::sanitize(INPUT_POST, "postId", FILTER_SANITIZE_NUMBER_INT, 0);
        if ($commentId && $postId && $comment && $comment->comment_post_ID == $postId && WpdiscuzHelper::isCommentTypeShown($comment)) {
            $post = get_post($comment->comment_post_ID);
            WpdiscuzHelper::validatePostAccess($post);
            $commentListArgs    = $this->getCommentListArgs($postId);
            $this->commentsArgs = $this->getDefaultCommentsArgs($postId);
            if ($this->form->isUserCanSeeComments($commentListArgs["current_user"], $postId)) {
                $showUnapprovedComment = false;
                $includeUnapproved     = null;
                if ($comment->comment_approved === "0") {
                    if ($commentListArgs["high_level_user"]) {
                        $showUnapprovedComment = true;
                    } else if (!empty($this->commentsArgs["include_unapproved"])) {
                        $includeUnapproved = $this->commentsArgs["include_unapproved"][0];
                        if (is_numeric($this->commentsArgs["include_unapproved"][0])) {
                            if ($comment->user_id == $this->commentsArgs["include_unapproved"][0]) {
                                $showUnapprovedComment = true;
                            }
                        } else if ($comment->comment_author_email === $this->commentsArgs["include_unapproved"][0]) {
                            $showUnapprovedComment = true;
                        }
                    }
                }
                if ($comment->comment_approved === "1" || $showUnapprovedComment) {
                    $this->isWpdiscuzLoaded = true;
                    $commentStatusIn        = ["1"];
                    if ($this->commentsArgs["status"] === "all") {
                        $commentStatusIn[] = "0";
                    }

                    if (!$this->options->wp["threadComments"]) {
                        $comments      = [$comment];
                        $parentComment = $comment;
                    } else if ($parentComment = $this->helperOptimization->getCommentRoot($commentId, $commentStatusIn, $includeUnapproved)) {
                        $args = [
                            "format"  => "flat",
                            "status"  => $this->commentsArgs["status"],
                            "orderby" => $this->commentsArgs["orderby"],
                            "post_id" => $this->commentsArgs["post_id"],
                        ];
                        if (!empty($this->commentsArgs["include_unapproved"])) {
                            $args["include_unapproved"] = $this->commentsArgs["include_unapproved"];
                        }
                        $tree     = $parentComment->get_children($args);
                        $comments = array_merge([$parentComment], $tree);
                    }
                    if ($parentComment) {
                        $commentListArgs["isSingle"]         = true;
                        $commentListArgs["new_loaded_class"] = "wpd-new-loaded-comment";
                        $this->setCommentListUserVotes($comments, $commentListArgs);
                        $response                      = [];
                        $response["message"]           = wp_list_comments($commentListArgs, $comments);
                        $response["parentCommentID"]   = $parentComment->comment_ID;
                        $response["callbackFunctions"] = [];
                        $response                      = apply_filters("wpdiscuz_ajax_callbacks", $response, $action = "wpdGetSingleComment");
                        wp_send_json_success($response);
                    }
                }
            }
        }
    }

    public function loadMoreComments() {
        $this->helper->validateNonce();
        $postId       = WpdiscuzHelper::sanitize(INPUT_POST, "postId", FILTER_SANITIZE_NUMBER_INT, 0);
        $lastParentId = (int)WpdiscuzHelper::sanitize(INPUT_POST, "lastParentId", FILTER_SANITIZE_NUMBER_INT, 0);
        if ($lastParentId >= 0 && $postId) {
            $post = get_post($postId);
            WpdiscuzHelper::validatePostAccess($post);
            $this->form = $this->wpdiscuzForm->getForm($postId);
            if ($this->form->isUserCanSeeComments(WpdiscuzHelper::getCurrentUser(), $postId)) {
                $this->isWpdiscuzLoaded = true;
                $isFirstLoad            = WpdiscuzHelper::sanitize(INPUT_POST, "isFirstLoad", FILTER_SANITIZE_NUMBER_INT, 0);
                // max value of php int for limit
                $limit           = ($isFirstLoad && $this->options->thread_display["commentListLoadType"] == 3) || (!$isFirstLoad && $this->options->thread_display["commentListLoadType"] == 1) ? PHP_INT_MAX - 1 : $this->options->wp["commentPerPage"];
                $args            = ["number" => $limit];
                $args["wpdType"] = WpdiscuzHelper::sanitize(INPUT_POST, "wpdType", "FILTER_SANITIZE_STRING");
                if ($isFirstLoad) {
                    $args["first_load"] = true;
                }
                $sorting = WpdiscuzHelper::sanitize(INPUT_POST, "sorting", "FILTER_SANITIZE_STRING");
                if ($sorting === "newest") {
                    $args["orderby"] = $this->options->thread_display["orderCommentsBy"];
                    $args["order"]   = "desc";
                } else if ($sorting === "oldest") {
                    $args["orderby"] = $this->options->thread_display["orderCommentsBy"];
                    $args["order"]   = "asc";
                } else if ($sorting === "by_vote") {
                    $args["orderby"] = "by_vote";
                    $args["order"]   = $this->options->wp["commentOrder"];
                }
                if (isset($args["orderby"]) && $args["orderby"] === "by_vote" && ($offset = WpdiscuzHelper::sanitize(INPUT_POST, "offset", FILTER_SANITIZE_NUMBER_INT, 0))) {
                    $args["offset"] = $offset * ($isFirstLoad && $this->options->thread_display["commentListLoadType"] == 3 ? 0 : $this->options->wp["commentPerPage"]);
                }
                $args["last_parent_id"] = $lastParentId;
                $args["post_id"]        = $postId;
                $args                   = apply_filters("wpdiscuz_filter_args", $args);
                $commentData            = $this->getWPComments($args);
                if ($this->options->live["commentListUpdateType"] || ($this->options->live["enableBubble"] && $this->options->live["bubbleLiveUpdate"])) {
                    $commentData["loadLastCommentId"] = $this->dbManager->getLastCommentId($this->commentsArgs);
                }
                $commentData["callbackFunctions"] = [];
                $commentData                      = apply_filters("wpdiscuz_ajax_callbacks", $commentData, $action = "wpdLoadMoreComments");
                wp_send_json_success($commentData);
            }
        }
    }

    public function sorting() {
        $this->helper->validateNonce();
        $postId  = WpdiscuzHelper::sanitize(INPUT_POST, "postId", FILTER_SANITIZE_NUMBER_INT, 0);
        $sorting = WpdiscuzHelper::sanitize(INPUT_POST, "sorting", "FILTER_SANITIZE_STRING");
        if ($postId && $sorting) {
            $post = get_post($postId);
            WpdiscuzHelper::validatePostAccess($post);
            $this->form = $this->wpdiscuzForm->getForm($postId);
            if ($this->form->isUserCanSeeComments(WpdiscuzHelper::getCurrentUser(), $postId)) {
                $this->isWpdiscuzLoaded = true;
                $args                   = ["post_id" => $postId];
                if ($sorting === "newest") {
                    $args["orderby"] = $this->options->thread_display["orderCommentsBy"];
                    $args["order"]   = "desc";
                } else if ($sorting === "oldest") {
                    $args["orderby"] = $this->options->thread_display["orderCommentsBy"];
                    $args["order"]   = "asc";
                } else if ($sorting === "by_vote") {
                    $args["orderby"] = "by_vote";
                    $args["order"]   = $this->options->wp["commentOrder"];
                }
                $args["first_load"] = 1;
                $args["wpdType"]    = WpdiscuzHelper::sanitize(INPUT_POST, "wpdType", "FILTER_SANITIZE_STRING");
                $args               = apply_filters("wpdiscuz_filter_args", $args);
                $commentData        = $this->getWPComments($args);
                $response           = [
                    "last_parent_id"    => $commentData["last_parent_id"],
                    "is_show_load_more" => $commentData["is_show_load_more"],
                    "message"           => $commentData["comment_list"],
                    "callbackFunctions" => [],
                ];
                $response           = apply_filters("wpdiscuz_ajax_callbacks", $response, $action = "wpdSorting");
                wp_send_json_success($response);
            }
        }
    }

    /**
     * get comments by comment type
     */
    public function getWPComments($args = []) {
        global $post;
        $postId             = isset($args["post_id"]) ? $args["post_id"] : $post->ID;
        $defaults           = $this->getDefaultCommentsArgs($postId);
        $this->commentsArgs = wp_parse_args($args, $defaults);
        // Security: canonicalize the comment cursor to an integer before it is
        // used as a cache key or built into the comments SQL clause. This runs
        // after wp_parse_args() (so it also covers any value injected through
        // the "wpdiscuz_filter_args" filter) and before the cache lookup below,
        // so a poisoned value can neither be stored under a tainted cache key
        // nor reach commentsClauses().
        $this->commentsArgs["last_parent_id"] = (int)$this->commentsArgs["last_parent_id"];
        $commentListArgs                      = $this->getCommentListArgs($postId);
        do_action("wpdiscuz_before_getcomments", $this->commentsArgs, $commentListArgs["current_user"], $args);
        $commentData = [];

        if ($commentCache = $this->cache->getCommentsCache($this->commentsArgs)) {
            $commentList = $commentCache["commentList"];
            $commentData = $commentCache["commentData"];
            $this->setCommentListUserVotes($commentList, $commentListArgs);
            if ($this->options->wp["isPaginate"]) {
                $commentListArgs["page"]              = 0;
                $commentListArgs["per_page"]          = 0;
                $commentListArgs["reverse_top_level"] = $this->options->wp["commentOrder"] === "desc";
            }
            if ($this->options->wp["threadComments"] && $this->options->thread_display["isLoadOnlyParentComments"] && $commentList) {
                $commentList = $this->getChildren($commentList, $commentListArgs);
            }
        } else {
            $commentList = $this->_getWPComments($commentListArgs, $commentData);
            $this->cache->setCommentsCache($this->commentsArgs, $commentList, $commentData);
        }

        if (is_array($commentList) && ($count = count($commentList)) && array_key_exists($count - 1, $commentList) && ($commentList[$count - 1] instanceof WP_Comment)) {
            $commentListArgs["lastCommentIdInList"] = $commentList[$count - 1]->comment_ID;
        }

        $commentData["comments_count"] = $commentList && is_array($commentList) ? count($commentList) : -1;
        $commentData["comment_list"]   = wp_list_comments($commentListArgs, $commentList);
        $commentData["comment_list"]   .= $commentCache ? "<!-- // From wpDiscuz's Caches // -->" : "";
        $this->commentsArgs["caller"]  = "";

        return $commentData;
    }

    private function getSingleThreadComments($commentId, &$commentListArgs) {
        if (!$commentId) {
            return [];
        }
        $commentStatusIn   = $this->commentsArgs["status"] === "all" ? ["1", "0"] : ["1"];
        $includeUnapproved = !empty($this->commentsArgs["include_unapproved"]) ? $this->commentsArgs["include_unapproved"] : null;
        $parentComment     = $this->helperOptimization->getCommentRoot($commentId, $commentStatusIn, $includeUnapproved);
        if (!$parentComment) {
            return [];
        }
        $args = [
            "format"  => "flat",
            "status"  => $this->commentsArgs["status"],
            "orderby" => $this->commentsArgs["orderby"],
            "post_id" => $this->commentsArgs["post_id"],
        ];
        if (!empty($this->commentsArgs["include_unapproved"])) {
            $args["include_unapproved"] = $this->commentsArgs["include_unapproved"];
        }
        $commentListArgs["isSingle"]         = true;
        $commentListArgs["new_loaded_class"] = "wpd-new-loaded-comment";
        $tree                                = $parentComment->get_children($args);
        return array_merge([$parentComment], $tree);
    }

    public function _getWPComments(&$commentListArgs, &$commentData) {
        if ($this->options->wp["isPaginate"]) {// PAGINATION
            $oldOrder                     = $this->commentsArgs["order"];
            $page                         = get_query_var("cpage");
            $this->commentsArgs["number"] = $this->options->wp["commentPerPage"];
            $this->commentsArgs["order"]  = "asc";
            $this->commentsArgs["caller"] = "";
            if ($this->options->wp["threadComments"]) {
                $this->commentsArgs["parent"] = 0;
            }

            if ($page) {
                $this->commentsArgs["offset"] = ($page - 1) * $this->options->wp["commentPerPage"];
            } else if ($this->options->wp["defaultCommentsPage"] === "oldest") {
                $this->commentsArgs["offset"] = 0;
            }

            $commentListArgs["page"]              = 0;
            $commentListArgs["per_page"]          = 0;
            $commentListArgs["reverse_top_level"] = $this->options->wp["commentOrder"] === "desc";

            $commentList = get_comments($this->commentsArgs);
            if ($this->options->wp["threadComments"] && $commentList) {
                $commentList = $this->getChildren($commentList, $commentListArgs);
            }
            $this->getStickyComments(true, $commentList, $commentListArgs);
            $this->commentsArgs["order"] = $oldOrder;
        } else { // AJAX LOAD MORE
            $limitBefore = $this->commentsArgs["number"];
            if ($this->commentsArgs["wpdType"] === "most_reacted") {
                $commentId                         = $this->dbManager->getMostReactedCommentId($this->commentsArgs["post_id"]);
                $commentList                       = $this->getSingleThreadComments($commentId, $commentListArgs);
                $commentData["is_show_load_more"]  = false;
                $commentData["last_parent_id"]     = 0;
                $commentListArgs["page"]           = 1;
                $commentListArgs["last_parent_id"] = 0;
            } elseif ($this->commentsArgs["wpdType"] === "hottest_thread") {
                $commentStatusIn = $this->commentsArgs["status"] === "all" ? ["1", "0"] : ["1"];
                $parentIds       = $this->dbManager->getParentCommentsHavingReplies($this->commentsArgs["post_id"], $commentStatusIn);
                $childCount      = 0;
                $hottestId       = 0;
                foreach ($parentIds as $parentId) {
                    $children = $this->dbManager->getHottestTree($parentId);
                    $tmpCount = count($children);
                    if ($childCount < $tmpCount) {
                        $childCount = $tmpCount;
                        $hottestId  = $parentId;
                    }
                }
                $commentList                       = $this->getSingleThreadComments($hottestId, $commentListArgs);
                $commentData["is_show_load_more"]  = false;
                $commentData["last_parent_id"]     = 0;
                $commentListArgs["page"]           = 1;
                $commentListArgs["last_parent_id"] = 0;
            } else {
                if ($this->commentsArgs["number"]) {
                    $this->commentsArgs["number"] += 1;
                }
                if ($this->commentsArgs["wpdType"] === "inline") {
                    $this->commentsArgs["meta_query"] = [
                        [
                            "key"     => self::META_KEY_FEEDBACK_FORM_ID,
                            "value"   => 0,
                            "compare" => "!=",
                        ],
                    ];
                }
                $commentList      = get_comments($this->commentsArgs);
                $commentListCount = $commentList && is_array($commentList) ? count($commentList) : 0;
                if ($limitBefore && $commentListCount > $limitBefore) {
                    unset($commentList[$commentListCount - 1]);
                    $commentListCount--;
                    $commentData["is_show_load_more"] = true;
                } else {
                    $commentData["is_show_load_more"] = false;
                }
                if ($commentList && is_array($commentList)) {
                    $commentData["last_parent_id"] = $commentList[$commentListCount - 1]->comment_ID;
                    // get count of left comments
                    if (apply_filters("wpdiscuz_show_comments_left", false)) {
                        $lastId                               = $this->commentsArgs["last_parent_id"];
                        $this->commentsArgs["last_parent_id"] = $commentData["last_parent_id"];
                        $this->commentsArgs["count"]          = true;
                        $this->commentsArgs["caller"]         = "wpdiscuz";
                        $commentsLeft                         = get_comments($this->commentsArgs);
                        $this->commentsArgs["last_parent_id"] = $lastId;
                        $this->commentsArgs["count"]          = false;
                        $this->commentsArgs["caller"]         = "";
                        $commentData["comments_left"]         = $commentsLeft;
                        $commentData["comments_left_text"]    = apply_filters("wpdiscuz_comments_left_text",
                            "({$commentsLeft})",
                            [
                                "post"          => $this->commentsArgs["post_id"],
                                "user"          => $this->commentsArgs["user"],
                                "comments_left" => $commentsLeft
                            ]
                        );
                    }
                    if ($this->options->wp["threadComments"]) {
                        $commentList = $this->getChildren($commentList, $commentListArgs);
                    }
                } else {
                    $commentData["last_parent_id"] = 0;
                }
                $this->getStickyComments(false, $commentList, $commentListArgs);
                $commentListArgs["page"]           = 1;
                $commentListArgs["last_parent_id"] = $commentData["last_parent_id"];
            }
        }
        $this->setCommentListUserVotes($commentList, $commentListArgs);

        return apply_filters("comments_array", $commentList, $this->commentsArgs["post_id"]);
    }

    private function getChildren($commentList, &$commentListArgs) {
        $parentComments = [];
        $args           = [
            "format"                    => "flat",
            "status"                    => $this->commentsArgs["status"],
            "orderby"                   => $this->commentsArgs["orderby"],
            "post_id"                   => $this->commentsArgs["post_id"],
            "update_comment_meta_cache" => false,
            "no_found_rows"             => false,
            "update_comment_post_cache" => false,
        ];
        if (!empty($this->commentsArgs["include_unapproved"])) {
            $args["include_unapproved"] = $this->commentsArgs["include_unapproved"];
        }
        foreach ($commentList as $parentComment) {
            $parentComments[] = $parentComment;
            $children         = $parentComment->get_children($args);
            if ($this->options->thread_display["isLoadOnlyParentComments"]) {
                $commentListArgs["wpdiscuz_child_count_" . $parentComment->comment_ID] = count($children);
            } else {
                $parentComments = array_merge($parentComments, $children);
            }
        }

        return $parentComments;
    }

    public function commentsTemplateQueryArgs($args) {
        global $post;
        if ($this->isWpdiscuzLoaded) {
            if ($this->options->wp["isPaginate"]) {
                $args["caller"] = "wpdiscuz";
            } else {
                $args["post__not_in"] = $post->ID;
            }
        }

        return $args;
    }

    public function preGetComments($queryObj) {
        if (isset($this->commentsArgs["caller"]) && $this->commentsArgs["caller"] === "wpdiscuz-") {
            $vars                 = $queryObj->query_vars;
            $vars["comment__in"]  = "";
            $queryObj->query_vars = $vars;
        }
    }

    public function foundCommentsQuery($q, $qObj) {
        if ($this->options->wp["isPaginate"] && isset($qObj->query_vars["caller"]) && $qObj->query_vars["caller"] === "wpdiscuz" && empty($this->commentsArgs["sticky"])) {
            global $wpdb, $post;
            $where = "WHERE";
            if (!empty($qObj->query_vars["include_unapproved"][0])) {
                if (is_numeric($qObj->query_vars["include_unapproved"][0])) {
                    $where .= " (comment_approved = '1' OR " . $wpdb->prepare("(user_id = %d AND comment_approved = '0')", $qObj->query_vars["include_unapproved"][0]) . ")";
                } else {
                    $where .= " (comment_approved = '1' OR " . $wpdb->prepare("(comment_author_email = %s AND comment_approved = '0')", $qObj->query_vars["include_unapproved"][0]) . ")";
                }
            } else {
                $where .= " comment_approved = '1'";
            }
            $where .= " AND comment_post_ID = {$post->ID}";
            if ($this->options->wp["threadComments"]) {
                $where .= " AND comment_parent = 0";
            }
            $typesNotIn = apply_filters("wpdiscuz_found_comments_query", array_merge([self::WPDISCUZ_STICKY_COMMENT], WpdiscuzHelper::getHiddenCommentTypes()), $post->ID);
            foreach ($typesNotIn as &$type) {
                $type = esc_sql($type);
            }
            $where .= " AND comment_type NOT IN ('" . implode("','", $typesNotIn) . "')";
            $q     = "SELECT COUNT(*) FROM {$wpdb->comments} $where";
        }

        return $q;
    }

    /**
     * add comments clauses
     * add new orderby clause when sort type is vote and wordpress comments order is older (ASC)
     */
    public function commentsClauses($args) {
        global $wpdb;
        if (isset($this->commentsArgs["caller"]) && $this->commentsArgs["caller"] === "wpdiscuz" && !$this->options->wp["isPaginate"]) {
            $orderby        = "";
            $args["caller"] = $this->commentsArgs["caller"] = "wpdiscuz-";
            if ($this->options->thread_layouts["showVotingButtons"] && $this->commentsArgs["orderby"] === "by_vote") {
                $args["join"] .= " LEFT JOIN " . $wpdb->commentmeta . " AS `cm` ON " . $wpdb->comments . ".comment_ID = `cm`.comment_id  AND (`cm`.meta_key = '" . self::META_KEY_VOTES . "')";
                $orderby      = " IFNULL(`cm`.meta_value,0)+0 DESC, ";
            } else if ($this->commentsArgs["last_parent_id"] && empty($this->commentsArgs["sticky"])) {
                // Defensive cast, then bind via %d, so the cursor can never
                // carry a SQL comment token into the WHERE clause. The operator
                // is a fixed literal chosen by the ternary, not user input.
                $lastParentId  = (int)$this->commentsArgs["last_parent_id"];
                $operator      = $this->commentsArgs["order"] === 'desc' ? "<" : ">";
                $args["where"] = $wpdb->prepare($wpdb->comments . ".`comment_ID` {$operator} %d", $lastParentId) . ($args["where"] ? " AND " : "") . $args["where"];
            }
            $args["orderby"] = $orderby . $wpdb->comments . ".`{$this->options->thread_display["orderCommentsBy"]}` ";
            $args["orderby"] .= isset($args["order"]) ? "" : $this->commentsArgs["order"];
        }

        return $args;
    }

    public function getDefaultCommentsArgs($postId = 0) {
        global $user_ID;
        $commenter = wp_get_current_commenter();
        $args      = [
            "caller"                    => "wpdiscuz",
            "post_id"                   => intval($postId),
            "last_parent_id"            => 0,
            "orderby"                   => $this->options->thread_display["orderCommentsBy"],
            "order"                     => $this->options->wp["commentOrder"],
            // max value of php int for limit
            "number"                    => $this->options->thread_display["commentListLoadType"] == 3 ? PHP_INT_MAX - 1 : $this->options->wp["commentPerPage"],
            "status"                    => !$this->options->wp["isPaginate"] && current_user_can("moderate_comments") ? "all" : "approve",
            "update_comment_meta_cache" => false,
            "no_found_rows"             => false,
            "update_comment_post_cache" => false,
            "type__not_in"              => [self::WPDISCUZ_STICKY_COMMENT],
            "wpdType"                   => "",
            "page"                      => 1,
        ];
        if ($this->options->wp["isPaginate"]) {
            $args["page"] = intval(get_query_var("cpage"));
        }
        if ($this->options->wp["threadComments"]) {
            $args["parent"] = 0;
        }
        if (!current_user_can("moderate_comments")) {
            if ($user_ID) {
                $args["include_unapproved"] = [$user_ID];
            } elseif (!empty($commenter["comment_author_email"])) {
                $args["include_unapproved"] = [$commenter["comment_author_email"]];
            }
        }

        $user = WpdiscuzHelper::getCurrentUser();

        if (empty($user->ID) || empty($user->roles) || !is_array($user->roles)) {
            $args["user"]       = 0;
            $args["user_roles"] = ["guest"];
        } else {
            $args["user"]       = $user;
            $args["user_roles"] = $user->roles;
        }

        return apply_filters("wpdiscuz_comments_args", $args);
    }

    /**
     * register options page for plugin
     */
    public function addPluginOptionsPage() {
        $menuIcon = "data:image/svg+xml;base64,PD94bWwgdmVyc2lvbj0iMS4wIiBlbmNvZGluZz0iVVRGLTgiPz4KPHN2ZyB2ZXJzaW9uPSIxLjEiIHZpZXdCb3g9IjAgMCAyMDQ4IDIwNDgiIHdpZHRoPSI1MTIiIGhlaWdodD0iNTEyIiB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciPgo8cGF0aCB0cmFuc2Zvcm09InRyYW5zbGF0ZSg5OTQsMzIwKSIgZD0ibTAgMGg1OGwzNCAyIDQzIDUgMzkgNyAzOCA5IDM0IDEwIDI5IDEwIDMwIDEyIDI2IDEyIDE5IDkgMjIgMTIgMTYgOSAyMSAxMyAyNCAxNiAyOCAyMSAxNyAxNCAxMSA5IDE0IDEzIDggNyA4IDggOCA3IDQgNHYyaDJsNyA4IDEwIDEwIDcgOCAxMiAxNCAxMCAxMiA5IDExIDE0IDE5IDE0IDIwIDEyIDE5IDE5IDMyIDE4IDM1IDEzIDI4IDEzIDMzIDEyIDM2IDcgMjQgOCAzMiA3IDM3IDQgMjcgMyAyOCAyIDQwdjQxbC0yIDQwLTUgNDItNyAzOS03IDMxLTkgMzItMTIgMzYtMTMgMzMtMTUgMzMtMTEgMjItMTMgMjMtMTUgMjUtOCAxMi0xMSAxNi0xNCAxOS0xMSAxNC0xMyAxNi0xMCAxMS03IDgtOSAxMC0zNiAzNi04IDctMTQgMTItMTcgMTQtMTcgMTMtMTEgOC0xNiAxMS0xNSAxMC0xOCAxMS0xNyAxMC0zMiAxNy0yOCAxMy0zMiAxMy0yOCAxMC0yOSA5LTMwIDgtMzggOC0zMyA1LTM3IDQtMzYgMmgtNDJsLTQ5LTMtMzItNC0yNC00LTIzLTUtMzAtNy0zNy0xMS0yOS0xMC0zMC0xMi0yNC0xMS0yMS0xMC05IDItMzAgNy02NyAxNy0yMDEgNTAtNyAxaC0xM2wtMTYtNC0xMS02LTEwLTgtOS0xMS04LTE2LTMtMTkgMy0yMCAzMi0xMjggMTktNzUgMTUtNjAgNS0xOSAyLTExIDItMy0xLTUtMTUtMzEtMTMtMzEtMTMtMzYtMTEtMzctOC0zMi03LTM2LTQtMjctMy0yNi0yLTMydi02M2wzLTQzIDQtMzAgNC0yNCA3LTM0IDgtMzAgOC0yNiA4LTIzIDExLTI4IDEyLTI3IDktMTkgMTAtMTkgMTMtMjMgMTMtMjEgMTItMTggMTItMTcgOS0xMiA4LTEwIDE4LTIyIDEyLTEzIDctOCAxMi0xMyAyMC0yMCA4LTcgMTMtMTIgMTQtMTIgMjUtMjAgMTctMTIgMTQtMTAgMTctMTEgMjgtMTcgMjYtMTQgMjItMTEgMjQtMTEgMjgtMTEgMTktNyAzOS0xMiAzMi04IDE4LTQgMjItNCAyNi00IDI3LTN6bTAgMTI4LTM3IDMtMzQgNS0zNCA3LTM2IDEwLTMyIDExLTI5IDEyLTI5IDE0LTIxIDExLTIyIDEzLTIxIDE0LTE0IDEwLTE2IDEyLTE3IDE0LTIwIDE4LTE1IDE0LTkgOS03IDgtMTQgMTUtOSAxMS0xMyAxNi0xMiAxNy0xOCAyNy05IDE1LTE0IDI1LTE1IDMxLTEzIDMyLTEyIDM1LTEwIDM4LTcgMzUtNCAyOC0zIDQwdjUxbDMgMzggNSAzNiA2IDI5IDggMzEgOCAyNSAxMCAyOCAxMyAzMCA4IDE3IDEwIDE5IDYgMTIgNCAxNXYxNGwtNiAyNi0zMiAxMjgtMTggNzMtMSA2IDIyNS01NiA3LTFoMTdsMTQgNCA0NSAyMyAyOCAxMiAyNCA5IDMwIDEwIDMwIDggMzUgNyAzNyA1IDI0IDIgMjIgMWgzMGwzNC0yIDI3LTMgMjYtNCAzMy03IDI5LTggMzYtMTIgMjctMTEgMjYtMTIgMjUtMTMgMjItMTMgMTktMTIgMTgtMTMgMTYtMTIgMTQtMTEgMTEtMTAgOC03IDEwLTkgMjctMjcgNy04IDktMTAgMTEtMTQgMTItMTUgMTItMTcgOC0xMiAxMy0yMSAxMy0yMyA4LTE2IDExLTIzIDExLTI3IDctMTkgMTAtMzMgOC0zMyA3LTQxIDMtMjcgMi0zNHYtMzVsLTItMzQtNS00MC03LTM2LTctMjgtOS0yOS0xMC0yNy0xMi0yOC0xMC0yMS0xMi0yMi0xMy0yMi0xNi0yNC0xMC0xNC0xMC0xMy05LTExLTExLTEzLTExLTEyLTE0LTE1LTEyLTEyLTgtNy0xMi0xMS0xMS05LTE1LTEyLTE4LTEzLTI3LTE4LTE1LTktMjUtMTQtMzEtMTUtMTktOC0yNC05LTI3LTktMzQtOS0zNS03LTI5LTQtNDAtM3oiIGZpbGw9IiNBQUFEQUUiLz4KPHBhdGggdHJhbnNmb3JtPSJ0cmFuc2xhdGUoNzA4LDgwNCkiIGQ9Im0wIDBoMTIxbDIgMiAxNiA4OCAxNyA5MiA5IDUwIDE0IDc1IDMgOSA0LTIzIDE1LTY4IDI3LTEyMyAxOS04NyA0LTE1aDEwNWw2IDI1IDQwIDE4MCAxNyA3NiA2IDI5IDEgNmgxbDE0LTc0IDI0LTEzMiAxOC05OCAzLTEyaDEyMmwtMSA4LTEyIDU3LTI2IDEyMy0yOCAxMzItMjAgOTQtMTkgOTAtMiA3LTIgMWgtMTI2bC0zLTktMTItNTAtMzItMTM2LTE4LTc3LTQtMTUtMS0xLTUgMjUtMjAgODctMTQgNjEtMjAgODctNiAyNi0zIDJoLTEyNWwtMi0zLTIyLTEwMy0xNi03NS0yNy0xMjctMTMtNjEtMjAtOTQtOS00MnoiIGZpbGw9IiNBQUFEQUUiLz4KPC9zdmc+Cg==";
        add_menu_page("wpDiscuz", "wpDiscuz", "manage_options", self::PAGE_WPDISCUZ, "", $menuIcon, 26);
        add_submenu_page(self::PAGE_WPDISCUZ, "&raquo; " . esc_html__("Dashboard", "wpdiscuz"), "&raquo; " . esc_html__("Dashboard", "wpdiscuz"), "manage_options", self::PAGE_WPDISCUZ, [
            $this->options,
            "dashboard"
        ]);
        add_submenu_page(self::PAGE_WPDISCUZ, "&raquo; " . esc_html__("Settings", "wpdiscuz"), "&raquo; " . esc_html__("Settings", "wpdiscuz"), "manage_options", self::PAGE_SETTINGS, [
            $this->options,
            "mainOptionsForm"
        ]);
        if (!$this->options->general["isUsePoMo"]) {
            add_submenu_page(self::PAGE_WPDISCUZ, "&raquo; " . esc_html__("Phrases", "wpdiscuz"), "&raquo; " . esc_html__("Phrases", "wpdiscuz"), "manage_options", self::PAGE_PHRASES, [
                $this->options,
                "phrasesOptionsForm"
            ]);
        }
        add_submenu_page(self::PAGE_WPDISCUZ, "&raquo; " . esc_html__("Tools", "wpdiscuz"), "&raquo; " . esc_html__("Tools", "wpdiscuz"), "manage_options", self::PAGE_TOOLS, [
            $this->options,
            "tools"
        ]);

        do_action("wpdiscuz_submenu_page");

        // A failed capability check in add_submenu_page() would block the legacy Addons page at the same URL.
        if (current_user_can("activate_plugins")) {
            do_action("wpdiscuz_gvectors_admin_menu", self::PAGE_WPDISCUZ);
        }
    }

    public function addInlineStyle() {
        echo "<style>
                #toplevel_page_wpdiscuz .wp-menu-image img{width:24px;height:24px;padding:0;}
                #toplevel_page_wpdiscuz .wp-menu-image.dashicons-before{display:flex;justify-content:center;align-items:center;}
              </style>";
    }

    /**
     * Scripts and styles registration on administration pages
     */
    public function backendFiles() {
        global $typenow, $pagenow;
        $wp_version      = get_bloginfo("version");
        $wpdiscuzWpPages = apply_filters("wpdiscuz_wp_admin_pages", [
            "edit-comments.php",
            "admin.php",
            "comment.php"
        ]);
        $wpdiscuzPages = [
            self::PAGE_WPDISCUZ,
            self::PAGE_SETTINGS,
            self::PAGE_PHRASES,
            self::PAGE_TOOLS
        ];
        if (!WpdiscuzAddons::canUseAddonsStore()) {
            $wpdiscuzPages[] = self::PAGE_ADDONS;
        }
        $wpdiscuzPages = apply_filters("wpdiscuz_admin_pages", $wpdiscuzPages);
        wp_register_style("wpdiscuz-font-awesome", plugins_url(WPDISCUZ_DIR_NAME . "/assets/third-party/font-awesome-5.13.0/css/fontawesome-all.min.css"), null, $this->version);

        if ((isset($_GET["page"]) && in_array($_GET["page"], $wpdiscuzPages) && in_array($pagenow, $wpdiscuzWpPages)) || ($typenow === "wpdiscuz_form") || ($pagenow === self::PAGE_COMMENTS)) {
            $args = [
                "msgConfirmResetOptions"        => esc_html__("Do you really want to reset all options?", "wpdiscuz"),
                "msgConfirmResetTabOptions"     => esc_html__("Do you really want to reset tab options?", "wpdiscuz"),
                "msgConfirmRemoveVotes"         => esc_html__("Do you really want to remove voting data?", "wpdiscuz"),
                "msgConfirmRemoveSocialAvatars" => esc_html__("Do you really want to remove social network avatars ?", "wpdiscuz"),
                "msgConfirmResetPhrases"        => esc_html__("Do you really want to reset phrases?", "wpdiscuz"),
                "wmuMsgConfirmAttachmentDelete" => esc_html__("Do you really want to delete this attachment?", "wpdiscuz"),
                "msgConfirmPurgeCache"          => esc_html__("Do you really want to delete comments and users cache?", "wpdiscuz"),
                "wpdOptionNonce"                => wp_create_nonce("wpd-option-nonce"),
                "nonceName"                     => WpdiscuzHelper::GLOBAL_NONCE_NAME,
                "nonce"                         => $this->helper->generateNonce(),
                "postAttachmentsAsGallery"      => (bool)apply_filters("wpdiscuz_post_attachments_as_gallery", false),
            ];
            // Media Upload Lightbox
            wp_register_style("wmu-colorbox-css", plugins_url(WPDISCUZ_DIR_NAME . "/assets/third-party/colorbox/colorbox.css"));
            wp_enqueue_style("wmu-colorbox-css");
            wp_register_script("wmu-colorbox-js", plugins_url(WPDISCUZ_DIR_NAME . "/assets/third-party/colorbox/jquery.colorbox.min.js"), ["jquery"]);
            wp_enqueue_script("wmu-colorbox-js");

            wp_register_style("wpdiscuz-mu-css", plugins_url(WPDISCUZ_DIR_NAME . "/assets/css/wpdiscuz-mu-backend.css"));
            wp_enqueue_style("wpdiscuz-mu-css");
            wp_register_script("wpdiscuz-mu-js", plugins_url(WPDISCUZ_DIR_NAME . "/assets/js/wpdiscuz-mu-backend.js"), ["jquery"], $this->version, true);
            wp_localize_script("wpdiscuz-mu-js", "wpdiscuzMUJsObj", $args);
            wp_enqueue_script("wpdiscuz-mu-js");

            wp_enqueue_style("wpdiscuz-font-awesome");
            wp_enqueue_style("wp-color-picker");
            wp_enqueue_script("wp-color-picker");
            wp_register_style("wpdiscuz-options-css", plugins_url(WPDISCUZ_DIR_NAME . "/assets/css/wpdiscuz-options.css"), null, $this->version);
            wp_enqueue_style("wpdiscuz-options-css");
            wp_register_script("wpdiscuz-options-js", plugins_url(WPDISCUZ_DIR_NAME . "/assets/js/wpdiscuz-options.js"), ["jquery"], $this->version);
            wp_enqueue_script("wpdiscuz-options-js");
            wp_localize_script("wpdiscuz-options-js", "wpdiscuzObj", $args);
            wp_enqueue_script("thickbox");
            wp_register_script("wpdiscuz-contenthover", plugins_url(WPDISCUZ_DIR_NAME . "/assets/third-party/contenthover/jquery.contenthover.min.js"), ["jquery"], $this->version, true);
            wp_enqueue_script("wpdiscuz-contenthover");

            if (isset($_GET["page"])) {
                if ($_GET["page"] === self::PAGE_WPDISCUZ) {
                    wp_register_style("wpdiscuz-easy-responsive-tabs-css", plugins_url(WPDISCUZ_DIR_NAME . "/assets/third-party/easy-responsive-tabs/css/easy-responsive-tabs.min.css"), null, $this->version);
                    wp_enqueue_style("wpdiscuz-easy-responsive-tabs-css");
                    wp_register_script("wpdiscuz-easy-responsive-tabs-js", plugins_url(WPDISCUZ_DIR_NAME . "/assets/third-party/easy-responsive-tabs/js/easy-responsive-tabs.js"), ["jquery"], $this->version, true);
                    wp_enqueue_script("wpdiscuz-easy-responsive-tabs-js");
                    wp_register_script("wpdiscuz-jquery-cookie", plugins_url(WPDISCUZ_DIR_NAME . "/assets/third-party/wpdccjs/wpdcc.js"), ["jquery"], $this->version, true);
                    wp_enqueue_script("wpdiscuz-jquery-cookie");
                    wp_register_script("wpdiscuz-chart-js", plugins_url(WPDISCUZ_DIR_NAME . "/assets/third-party/chart/chart.min.js"), [], $this->version, true);
                    wp_enqueue_script("wpdiscuz-chart-js");
                } else if ($_GET["page"] === self::PAGE_PHRASES) {
                    wp_register_style("wpdiscuz-easy-responsive-tabs-css", plugins_url(WPDISCUZ_DIR_NAME . "/assets/third-party/easy-responsive-tabs/css/easy-responsive-tabs.min.css"), null, $this->version);
                    wp_enqueue_style("wpdiscuz-easy-responsive-tabs-css");
                    wp_register_script("wpdiscuz-easy-responsive-tabs-js", plugins_url(WPDISCUZ_DIR_NAME . "/assets/third-party/easy-responsive-tabs/js/easy-responsive-tabs.js"), ["jquery"], $this->version, true);
                    wp_enqueue_script("wpdiscuz-easy-responsive-tabs-js");
                    wp_register_script("wpdiscuz-jquery-cookie", plugins_url(WPDISCUZ_DIR_NAME . "/assets/third-party/wpdccjs/wpdcc.js"), ["jquery"], $this->version, true);
                    wp_enqueue_script("wpdiscuz-jquery-cookie");
                }
            }
        } else if ($pagenow === "comment.php") {
            wp_register_style("wpdiscuz-options-css", plugins_url(WPDISCUZ_DIR_NAME . "/assets/css/wpdiscuz-options.css"), null, $this->version);
            wp_enqueue_style("wpdiscuz-options-css");
            wp_enqueue_style("wpdiscuz-font-awesome");
        }
        if (version_compare($wp_version, "4.2.0", ">=")) {
            wp_register_script("wpdiscuz-addon-notes", plugins_url(WPDISCUZ_DIR_NAME . "/assets/js/wpdiscuz-notes.js"), ["jquery"], $this->version, true);
            wp_enqueue_script("wpdiscuz-addon-notes");
        }

        if (!get_option(self::OPTION_SLUG_DEACTIVATION) && (strpos($this->requestUri, "/plugins.php") !== false)) {
            $reasonArgs = [
                "msgReasonRequired"     => esc_html__("Please check one of reasons before sending feedback!", "wpdiscuz"),
                "msgReasonDescRequired" => esc_html__("Please provide more information", "wpdiscuz"),
                "adminUrl"              => get_admin_url(),
                "deactivationNonce"     => wp_create_nonce(self::DEACTIVATION_NONCE_ACTION),
            ];
            wp_register_style("wpdiscuz-lity-css", plugins_url(WPDISCUZ_DIR_NAME . "/assets/third-party/lity/lity.css"), null, $this->version);
            wp_enqueue_style("wpdiscuz-lity-css");
            wp_register_script("wpdiscuz-lity-js", plugins_url(WPDISCUZ_DIR_NAME . "/assets/third-party/lity/lity.js"), ["jquery"], $this->version);
            wp_enqueue_script("wpdiscuz-lity-js");
            wp_register_style("wpdiscuz-deactivation-css", plugins_url(WPDISCUZ_DIR_NAME . "/assets/css/wpdiscuz-deactivation.css"));
            wp_enqueue_style("wpdiscuz-deactivation-css");
            wp_register_script("wpdiscuz-deactivation-js", plugins_url(WPDISCUZ_DIR_NAME . "/assets/js/wpdiscuz-deactivation.js"), ["jquery"], $this->version);
            wp_enqueue_script("wpdiscuz-deactivation-js");
            wp_localize_script("wpdiscuz-deactivation-js", "wpdDeactivationObj", $reasonArgs);
        }
        wp_register_script(self::WPDISCUZ_FEEDBACK_SHORTCODE . "-shortcode-js", '');
        wp_enqueue_script(self::WPDISCUZ_FEEDBACK_SHORTCODE . "-shortcode-js");
        wp_localize_script(self::WPDISCUZ_FEEDBACK_SHORTCODE . "-shortcode-js", "wpdObject", [
            "ajaxUrl"          => admin_url("admin-ajax.php"),
            "shortcode"        => self::WPDISCUZ_FEEDBACK_SHORTCODE,
            "image"            => plugins_url(WPDISCUZ_DIR_NAME . "/assets/img/shortcode.png"),
            "tooltip"          => $this->options->getPhrase("wc_feedback_shortcode_tooltip"),
            "popup_title"      => $this->options->getPhrase("wc_feedback_popup_title"),
            "leave_feebdack"   => $this->options->getPhrase("wc_please_leave_feebdack"),
            "no_text_selected" => esc_html__("No text is selected. Please select a part of text from post content.", "wpdiscuz")
        ]);
    }

    /**
     * Styles and scripts registration to use on front page
     */
    public function frontendFiles() {
        global $post;
        $suf = $this->options->general["loadMinVersion"] ? ".min" : "";
        wp_register_style("wpdiscuz-font-awesome", plugins_url(WPDISCUZ_DIR_NAME . "/assets/third-party/font-awesome-5.13.0/css/fontawesome-all.min.css"), null, $this->version);
        wp_register_style("wpdiscuz-ratings", plugins_url(WPDISCUZ_DIR_NAME . "/assets/css/wpdiscuz-ratings$suf.css"), null, $this->version);
        wp_register_style("wpdiscuz-ratings-rtl", plugins_url(WPDISCUZ_DIR_NAME . "/assets/css/wpdiscuz-ratings-rtl$suf.css"), null, $this->version);
        if (!$this->isWpdiscuzLoaded && $this->options->rating["ratingCssOnNoneSingular"]) {
            wp_enqueue_style("wpdiscuz-ratings");
            // The comment area styles are not on this page, so the rating stars
            // get their colours here instead. They go with the stylesheet that
            // is printed last, otherwise its own default colours win.
            $ratingCssSlug = "wpdiscuz-ratings";
            if (is_rtl()) {
                wp_enqueue_style("wpdiscuz-ratings-rtl");
                $ratingCssSlug = "wpdiscuz-ratings-rtl";
            }
            wp_add_inline_style($ratingCssSlug, $this->helper->getRatingColorsCss());
        }
        if ($this->isWpdiscuzLoaded) {
            $this->form = $this->wpdiscuzForm->getForm($post->ID);
            // The form meta has to be loaded before its options are read, they
            // are empty until then.
            $this->form->initFormMeta();
            $formGeneralOptions                    = $this->form->getGeneralOptions();
            $this->wpdiscuzOptionsJs               = $this->options->getOptionsForJs();
            $this->wpdiscuzOptionsJs["version"]    = $this->version;
            $this->wpdiscuzOptionsJs["wc_post_id"] = $post->ID;
            // Sites of a subdirectory network share an origin, so anything the
            // browser stores per post has to be told them apart by blog id.
            $this->wpdiscuzOptionsJs["wc_blog_id"]        = get_current_blog_id();
            $this->wpdiscuzOptionsJs["isCookiesEnabled"]  = has_action("set_comment_cookies");
            $this->wpdiscuzOptionsJs["loadLastCommentId"] = 0;

            if ($this->options->live["commentListUpdateType"] || ($this->options->live["enableBubble"] && $this->options->live["bubbleLiveUpdate"])) {
                $cArgs                                        = $this->getDefaultCommentsArgs($post->ID);
                $this->wpdiscuzOptionsJs["loadLastCommentId"] = $this->dbManager->getLastCommentId($cArgs);
            }
            $this->wpdiscuzOptionsJs["dataFilterCallbacks"]         = [];
            $this->wpdiscuzOptionsJs["phraseFilters"]               = [];
            $this->wpdiscuzOptionsJs["scrollSize"]                  = 32;
            $this->wpdiscuzOptionsJs["url"]                         = admin_url("admin-ajax.php");
            $this->wpdiscuzOptionsJs["customAjaxUrl"]               = plugins_url(WPDISCUZ_DIR_NAME . "/utils/ajax/wpdiscuz-ajax.php");
            $this->wpdiscuzOptionsJs["bubbleUpdateUrl"]             = rest_url("wpdiscuz/v1/update");
            $this->wpdiscuzOptionsJs["restNonce"]                   = wp_create_nonce("wp_rest");
            $this->wpdiscuzOptionsJs["is_rate_editable"]            = isset($formGeneralOptions["is_rate_editable"]) ? $formGeneralOptions["is_rate_editable"] : 0;
            $this->wpdiscuzOptionsJs["menu_icon"]                   = WPDISCUZ_DIR_URL . "/assets/img/plugin-icon/wpdiscuz-svg.svg";
            $this->wpdiscuzOptionsJs["menu_icon_hover"]             = WPDISCUZ_DIR_URL . "/assets/img/plugin-icon/wpdiscuz-svg_hover.svg";
            $this->wpdiscuzOptionsJs["nonceName"]                   = WpdiscuzHelper::GLOBAL_NONCE_NAME;
            $this->wpdiscuzOptionsJs["postAttachmentsAsGallery"]    = apply_filters("wpdiscuz_post_attachments_as_gallery", false);
            $this->wpdiscuzOptionsJs["wmuPhraseNotAllowedFileType"] = __("File type is not allowed", "wpdiscuz");
            $this->wpdiscuzOptionsJs                                = apply_filters("wpdiscuz_js_options", $this->wpdiscuzOptionsJs, $this->options);
            $loadQuill                                              = $this->options->form["richEditor"] === "both" || (!wp_is_mobile() && $this->options->form["richEditor"] === "desktop");
            $customCSSSlug                                          = "wpdiscuz-frontend-custom-css";
            $customFileName                                         = "style-custom";
            if (is_rtl()) {
                $customCSSSlug  = "wpdiscuz-frontend-custom-rtl-css";
                $customFileName = "style-custom-rtl";
                if ($this->options->thread_styles["theme"] === "wpd-minimal") {
                    $cssSlug  = "wpdiscuz-frontend-minimal-rtl-css";
                    $fileName = "style-minimal-rtl";
                } else {
                    $cssSlug  = "wpdiscuz-frontend-rtl-css";
                    $fileName = "style-rtl";
                }
            } else if ($this->options->thread_styles["theme"] === "wpd-minimal") {
                $cssSlug  = "wpdiscuz-frontend-minimal-css";
                $fileName = "style-minimal";
            } else {
                $cssSlug  = "wpdiscuz-frontend-css";
                $fileName = "style";
            }
            $this->helper->enqueueWpDiscuzStyle($cssSlug, $fileName, $this->version, $this->form);
            $this->helper->enqueueWpDiscuzStyle($customCSSSlug, $customFileName, $this->version, $this->form);
            wp_add_inline_style($cssSlug, $this->helper->initCustomCss());
            $ucArgs = [
                "msgConfirmDeleteComment"      => esc_html($this->options->getPhrase("wc_confirm_comment_delete")),
                "msgConfirmCancelSubscription" => esc_html($this->options->getPhrase("wc_confirm_cancel_subscription")),
                "msgConfirmCancelFollow"       => esc_html($this->options->getPhrase("wc_confirm_cancel_follow")),
                "additionalTab"                => (int)apply_filters("wpdiscuz_enable_content_modal", false),
            ];
            if ($this->options->thread_styles["enableFontAwesome"]) {
                if ($this->form->hasIcon) {
                    wp_enqueue_style("wpdiscuz-font-awesome");
                } else {
                    wp_register_style("wpdiscuz-fa", plugins_url(WPDISCUZ_DIR_NAME . "/assets/third-party/font-awesome-5.13.0/css/fa.min.css"), null, $this->version);
                    wp_enqueue_style("wpdiscuz-fa");
                }
            }
            if ($this->options->general["loadComboVersion"]) {
                $combo_js  = "";
                $combo_css = "";
                if (!$loadQuill) {
                    $combo_js  = "-no_quill";
                    $combo_css = "-no_quill";
                }
                wp_register_style("wpdiscuz-combo-css", plugins_url(WPDISCUZ_DIR_NAME . "/assets/css/wpdiscuz-combo$combo_css.min.css"));
                wp_enqueue_style("wpdiscuz-combo-css");
                wp_register_script("wpdiscuz-combo-js", plugins_url(WPDISCUZ_DIR_NAME . "/assets/js/wpdiscuz-combo$combo_js.min.js"), ["jquery"], $this->version, true);
                wp_enqueue_script("wpdiscuz-combo-js");
                wp_localize_script("wpdiscuz-combo-js", "wpdiscuzAjaxObj", $this->wpdiscuzOptionsJs);
                wp_localize_script("wpdiscuz-combo-js", "wpdiscuzUCObj", $ucArgs);
                if ($loadQuill) {
                    wp_add_inline_script("wpdiscuz-combo-js", $this->options->editorOptions(), "before");
                }
            } else {
                wp_register_script("wpdiscuz-cookie-js", plugins_url(WPDISCUZ_DIR_NAME . "/assets/third-party/wpdccjs/wpdcc.js"), ["jquery"], $this->version, true);
                wp_enqueue_script("wpdiscuz-cookie-js");
                //
                if ($loadQuill) {
                    wp_register_style("quill-css", plugins_url(WPDISCUZ_DIR_NAME . "/assets/third-party/quill/quill.snow$suf.css"), null, "1.3.6");
                    wp_enqueue_style("quill-css");
                    wp_register_script("quill", plugins_url("/assets/third-party/quill/quill$suf.js", __FILE__), ["wpdiscuz-cookie-js"], "1.3.6", true);
                    wp_enqueue_script("quill");
                    wp_add_inline_script("quill", $this->options->editorOptions(), "before");
                    wp_register_script("wpd-editor", plugins_url("/assets/js/wpd-editor$suf.js", __FILE__), ["quill"], $this->version, true);
                    wp_enqueue_script("wpd-editor");
                }
                wp_register_script("autogrowtextarea-js", plugins_url("/assets/third-party/autogrow/jquery.autogrowtextarea.min.js", __FILE__), ["jquery"], "1.3.6", true);
                wp_enqueue_script("autogrowtextarea-js");
                wp_register_script("wpdiscuz-ajax-js", plugins_url(WPDISCUZ_DIR_NAME . "/assets/js/wpdiscuz$suf.js"), [$loadQuill ? "wpd-editor" : "jquery"], $this->version, true);
                wp_enqueue_script("wpdiscuz-ajax-js");
                wp_localize_script("wpdiscuz-ajax-js", "wpdiscuzAjaxObj", $this->wpdiscuzOptionsJs);
                //
                if ($this->options->content["wmuIsEnabled"]) {
                    // Media Upload Lightbox
                    if ($this->options->content["wmuIsLightbox"]) {
                        wp_register_style("wmu-colorbox-css", plugins_url(WPDISCUZ_DIR_NAME . "/assets/third-party/colorbox/colorbox$suf.css"));
                        wp_enqueue_style("wmu-colorbox-css");
                        wp_register_script("wmu-colorbox-js", plugins_url(WPDISCUZ_DIR_NAME . "/assets/third-party/colorbox/jquery.colorbox$suf.js"), ["jquery"], $this->version, true);
                        wp_enqueue_script("wmu-colorbox-js");
                    }
                    wp_register_style("wpdiscuz-mu-css", plugins_url(WPDISCUZ_DIR_NAME . "/assets/css/wpdiscuz-mu-frontend$suf.css"));
                    wp_enqueue_style("wpdiscuz-mu-css");
                    wp_register_script("wpdiscuz-mu-js", plugins_url(WPDISCUZ_DIR_NAME . "/assets/js/wpdiscuz-mu-frontend$suf.js"), ["wpdiscuz-ajax-js"], $this->version, true);
                    wp_enqueue_script("wpdiscuz-mu-js");
                }
                if ($this->options->login["showActivityTab"] || $this->options->login["showSubscriptionsTab"] || $this->options->login["showFollowsTab"] || apply_filters("wpdiscuz_enable_content_modal", false)) {
                    wp_register_style("wpdiscuz-user-content-css", plugins_url(WPDISCUZ_DIR_NAME . "/assets/css/wpdiscuz-user-content$suf.css"), null, $this->version);
                    wp_enqueue_style("wpdiscuz-user-content-css");
                    wp_register_script("wpdiscuz-lity-js", plugins_url(WPDISCUZ_DIR_NAME . "/assets/third-party/lity/lity$suf.js"), ["jquery"], $this->version, true);
                    wp_enqueue_script("wpdiscuz-lity-js");
                    wp_register_script("wpdiscuz-user-content-js", plugins_url(WPDISCUZ_DIR_NAME . "/assets/js/wpdiscuz-user-content$suf.js"), ["wpdiscuz-lity-js"], $this->version, true);
                    wp_enqueue_script("wpdiscuz-user-content-js");
                    wp_localize_script("wpdiscuz-user-content-js", "wpdiscuzUCObj", $ucArgs);
                }
            }
            if ($this->form->showRecaptcha() && apply_filters("wpdiscuz_recaptcha_site_key", $this->options->recaptcha["siteKey"]) && apply_filters("wpdiscuz_recaptcha_secret", $this->options->recaptcha["secretKey"])) {
                wp_register_script("wpdiscuz-google-recaptcha", apply_filters("wpdiscuz_recaptcha_url", $this->options->recaptcha["reCaptchaUrl"]), [$this->options->general["loadComboVersion"] ? "wpdiscuz-combo-js" : "wpdiscuz-ajax-js"], "1.0.0", true);
                wp_enqueue_script("wpdiscuz-google-recaptcha");
            }
            if (!$loadQuill && $this->options->form["enableQuickTags"]) {
                wp_enqueue_script("quicktags");
                wp_register_script("wpdiscuz-quicktags", plugins_url("/assets/third-party/quicktags/wpdiscuz-quictags.js", __FILE__), [$this->options->general["loadComboVersion"] ? "wpdiscuz-combo-js" : "wpdiscuz-ajax-js"], $this->version, true);
                wp_enqueue_script("wpdiscuz-quicktags");
            }
            do_action("wpdiscuz_front_scripts", $this->options);
        }
    }

    public function inlineCommentForElementorJS() {
        wp_register_script("wpdiscuz-for-elementor", plugins_url(WPDISCUZ_DIR_NAME . "/assets/js/wpdiscuz-shortcode-for-elementor.js"), ["jquery"], $this->version, true);
        wp_enqueue_script("wpdiscuz-for-elementor");
        wp_localize_script("wpdiscuz-for-elementor", "wpdObjectEl", [
            "shortcode"        => self::WPDISCUZ_FEEDBACK_SHORTCODE,
            "image"            => plugins_url(WPDISCUZ_DIR_NAME . "/assets/img/shortcode.png"),
            "tooltip"          => $this->options->getPhrase("wc_feedback_shortcode_tooltip"),
            "popup_title"      => $this->options->getPhrase("wc_feedback_popup_title"),
            "leave_feebdack"   => $this->options->getPhrase("wc_please_leave_feebdack"),
            "no_text_selected" => esc_html__("No text is selected. Please select a part of text from post content.", "wpdiscuz")
        ]);
        wp_enqueue_script("thickbox");
    }

    public function inlineCommentForElementorCSS() {
        wp_register_style("wpdiscuz-for-elementor", plugins_url(WPDISCUZ_DIR_NAME . "/assets/css/wpdiscuz-shortcode-for-elementor.css"));
        wp_enqueue_style("wpdiscuz-for-elementor");
    }

    public function uninstall() {
        if (is_admin() && !empty($_GET["action"]) && $_GET["action"] === "wpdiscuz-uninstall") {
            if (check_admin_referer("wpdiscuz_uninstall") && current_user_can("manage_options")) {
                $this->uninstallGvectorsModules();

                $this->dbManager->deleteCommentMeta(self::META_KEY_VOTES);
                $this->dbManager->deleteCommentMeta(self::META_KEY_VOTES_SEPARATE);
                $this->dbManager->deleteCommentMeta(self::META_KEY_CLOSED);
                $this->dbManager->deleteCommentMeta(self::META_KEY_FEEDBACK_FORM_ID);
                $this->dbManager->deleteCommentMeta(self::META_KEY_LAST_EDITED_AT);
                $this->dbManager->deleteCommentMeta(self::META_KEY_LAST_EDITED_BY);

                $this->dbManager->makeStickyCommentsRegular();

                $this->dbManager->deleteStatisticCaches();
                $this->dbManager->deletePostMeta(self::POSTMETA_RATING_COUNT);
                $this->dbManager->deletePostMeta(self::POSTMETA_POST_RATING);
                $this->dbManager->deletePostMeta(self::POSTMETA_POST_RATING_COUNT);
                $this->dbManager->deleteFieldsRatingsPostMeta();
                foreach (get_posts(["numberposts" => -1, "post_type" => "wpdiscuz_form"]) as $form) {
                    wp_delete_post($form->ID, true);
                }

                $this->dbManager->deleteUserMeta(self::USERMETA_LAST_VISIT);

                delete_option(self::OPTION_SLUG_OPTIONS);
                delete_option(self::OPTION_SLUG_VERSION);
                delete_option(self::OPTION_SLUG_DEACTIVATION);
                delete_option(self::OPTION_SLUG_SHOW_DEMO);
                delete_option(self::OPTION_SLUG_HASH_KEY);
                delete_option(self::OPTION_SLUG_LEGACY_CACHE_SCAN);
                delete_option(self::OPTION_SLUG_LEGACY_CACHE_ENUM);
                delete_option(self::OPTION_SLUG_LEGACY_CACHE_ENUM_PROGRESS);
                // The first installed version is kept on purpose: the cache folder below cannot be
                // removed on hosts without directory listing, and a later reinstall must still
                // know that this site may hold plaintext cache files.
                delete_option(self::OPTION_SLUG_SHOW_VOTE_REG_MESSAGE);
                delete_option(self::OPTION_SLUG_SHOW_CLOSED_REG_MESSAGE);
                delete_option(self::OPTION_SLUG_SHOW_VOTE_DATA_REG_MESSAGE);
                delete_option(self::OPTION_SLUG_SHOW_SYNC_COMMENTERS_MESSAGE);
                delete_option(self::OPTION_SLUG_WIZARD_COMPLETED);
                delete_option(self::OPTION_SLUG_WIZARD_AFTER_UPDATE);
                delete_option(self::OPTION_SLUG_WIZARD_SHOW_ADDONS_MSG);
                delete_option(self::OPTION_SLUG_SHOW_RATING_REBUIL_MSG);
                delete_option("wpdiscuz_form_content_type_rel");
                delete_option("wpdiscuz_form_post_rel");

                if (!class_exists("WP_Filesystem_Direct")) {
                    require_once ABSPATH . "wp-admin/includes/class-wp-filesystem-base.php";
                    require_once ABSPATH . "wp-admin/includes/class-wp-filesystem-direct.php";
                }
                $fs   = new WP_Filesystem_Direct([]);
                $path = wp_upload_dir();
                $fs->rmdir($path["basedir"] . self::WPDISCUZ_CACHE_DIR, true);

                $this->dbManager->dropTables();

                deactivate_plugins(plugin_basename(__FILE__));
            }
            wp_safe_redirect(admin_url("plugins.php"));
            exit();
        }
    }

    /**
     * Let the gVectors modules remove their own data before wpDiscuz deletes its options.
     * Older copies loaded by another plugin use the direct cleanup fallback.
     */
    private function uninstallGvectorsModules() {
        $hook = "gvectors_host_uninstall";
        $slug = "wpdiscuz";
        do_action($hook, $slug);

        $news = NewsModule::class;
        if (class_exists($news) && has_action($hook, [$news, "on_host_uninstall"]) === false) {
            $config = is_callable([$news, "get"]) ? $news::get($slug, "config") : null;
            if ($config && is_callable([$news, "uninstall"])) {
                $news::uninstall($config);
            }
        }

        $license = LicenseModule::class;
        if (class_exists($license) && has_action($hook, [$license, "on_host_uninstall"]) === false) {
            if (is_callable([$license, "uninstall"])) {
                $license::uninstall($slug);
            }
        }
    }

    public function pluginNewVersion() {
        $pluginData = get_plugin_data(__FILE__);
        if (version_compare($pluginData["Version"], $this->version, ">")) {
            $this->dbManager->dbCreateTables();
            $this->wpdiscuzForm->createDefaultForm($this->version);
            $options = $this->changeOldOptions(get_option(self::OPTION_SLUG_OPTIONS), $pluginData);
            if ($this->version === "5.3.2") {
                $this->mergeOptions($options);
            } else {
                $this->addNewOptions($options);
            }
            $this->addNewPhrases();

            // Security (7.6.66): comment caches produced by affected versions
            // (7.3.2 through 7.6.65) may have been generated from an untrusted
            // comment-loading query. Purge the comment caches once when
            // upgrading from that range so no pre-fix cached response survives.
            // Purge before stamping the new version, so a mid-request failure
            // retries on the next load instead of being skipped permanently.
            if (version_compare($this->version, "7.3.2", ">=") && version_compare($this->version, "7.6.66", "<")) {
                do_action("wpdiscuz_reset_comments_cache");
            }

            // Remember the earliest known version: the installed one on a new site,
            // otherwise the version updated from. It tells later cleanups which
            // legacy data this site can hold at all, and it survives an uninstall
            // so that a reinstall does not pass for a new site.
            add_option(self::OPTION_SLUG_FIRST_VERSION, $this->version === "1.0.0" ? $pluginData["Version"] : $this->version, "", false);
            // A site upgrading from a version with plaintext caches may hold
            // them whatever its forms and comments say; keep that fact.
            if ($this->version !== "1.0.0" && version_compare($this->version, "7.6.75", "<")) {
                $this->cache->markLegacyCacheUpgrade();
            }

            update_option(self::OPTION_SLUG_VERSION, $pluginData["Version"]);

            if (version_compare($this->version, "2.1.2", "<=") && version_compare($this->version, "1.0.0", "!=")) {
                $this->dbManager->alterPhrasesTable();
            }

            if (version_compare($this->version, "2.1.7", "<=") && version_compare($this->version, "1.0.0", "!=")) {
                $this->dbManager->alterVotingTable();
            }

            if (version_compare($this->version, "5.0.5", "<=") && version_compare($this->version, "1.0.0", "!=")) {
                $this->dbManager->alterNotificationTable();
            }

            if (version_compare($this->version, "5.1.2", "<=")) {
                $this->dbManager->deleteOldStatisticCaches();
            }

            if (version_compare($this->version, "7.0.0", "<")) {
                $this->deactivateAddons();
                if (version_compare($this->version, "1.0.0", "!=") && version_compare($this->version, "7.0.0-beta-1", "<")) {
                    $this->dbManager->alterVotingTableForDateAndPostId();
                    $this->options->replaceOldOptions($options);
                }
                $this->setRecaptchaOptions($options);
                $showVoteRegenerate = intval($this->dbManager->showVoteRegenerate());
                add_option(self::OPTION_SLUG_SHOW_VOTE_REG_MESSAGE, ($showVoteRegenerate ? "1" : "0"), "", "no");
                $showClosedRegenerate = intval($this->dbManager->showClosedRegenerate());
                add_option(self::OPTION_SLUG_SHOW_CLOSED_REG_MESSAGE, ($showClosedRegenerate ? "1" : "0"), "", "no");
                $showVoteDataRegenerate = intval($this->dbManager->showVoteDataRegenerate());
                add_option(self::OPTION_SLUG_SHOW_VOTE_DATA_REG_MESSAGE, ($showVoteDataRegenerate ? "1" : "0"), "", "no");
                add_option(self::OPTION_SLUG_SHOW_SYNC_COMMENTERS_MESSAGE, ($this->dbManager->usersHaveComments() ? "1" : "0"), "", "no");
                add_option(self::OPTION_SLUG_WIZARD_COMPLETED, "0", "", "no");
                add_option(self::OPTION_SLUG_WIZARD_AFTER_UPDATE, ($this->version === "1.0.0" ? "0" : "1"), "", "no");
                $this->removeOldFiles();
                $this->dbManager->deleteStatisticCaches();
                if (($advancedNocaptcha = get_option("anr_admin_options")) && !empty($advancedNocaptcha["enabled_forms"]) && ($key = array_search("comment", $advancedNocaptcha["enabled_forms"]))) {
                    unset($advancedNocaptcha["enabled_forms"][$key]);
                    update_option("anr_admin_options", $advancedNocaptcha);
                }
                if (($invisibleRecaptcha = get_option("ic-wordpress-settings")) && !empty($invisibleRecaptcha["CF"])) {
                    unset($invisibleRecaptcha["CF"]);
                    update_option("ic-wordpress-settings", $invisibleRecaptcha);
                }
            }
            if (version_compare($this->version, "7.0.3", "<") && version_compare($this->version, "1.0.0", "!=")) {
                $this->dbManager->alterSubscriptionTable();
            }
            if (version_compare($this->version, "7.1.4", "<") && version_compare($this->version, "1.0.0", "!=")) {
                $showRatingRebuildMsg = intval($this->dbManager->showRatingRebuildMsg());
                add_option(self::OPTION_SLUG_SHOW_RATING_REBUIL_MSG, ($showRatingRebuildMsg ? "1" : "0"), "", "no");
            }
            if (version_compare($this->version, "7.3.0", "<") && version_compare($this->version, "1.0.0", "!=")) {
                wp_clear_scheduled_hook("wpdiscuz_gravatars_cache_add");
                wp_clear_scheduled_hook("wpdiscuz_gravatars_cache_delete");
                $this->cache->deleteGravatarsFolder();
                $this->dbManager->deleteGravatarsTable();
            }
            // adding email templates as options
            if (version_compare($this->version, "7.3.17", "<=")) {
                $this->options->addEmailTemplates(true);
            }
            do_action("wpdiscuz_clean_all_caches", $pluginData["Version"], $this->version);
        }
        do_action("wpdiscuz_check_version");
    }

    /**
     * remove old captcha files
     */
    private function removeOldFiles() {
        $wpUploadsDir = wp_upload_dir();
        $captchaDir   = $wpUploadsDir["basedir"] . "/wpdiscuz/captcha/";
        if (file_exists($captchaDir)) {
            $files = function_exists("scandir") ? scandir($captchaDir) : false;
            if ($files && is_array($files)) {
                foreach ($files as $file) {
                    if ($file !== "." && $file !== "..") {
                        $fileName = $captchaDir . $file;
                        if (is_file($fileName)) {
                            @unlink($fileName);
                        } else {
                            @rmdir($fileName);
                        }
                    }
                }
            }
            @rmdir($captchaDir);
        }
    }

    private function deactivateAddons() {
        $plugins = [];
        if (is_plugin_active("wpdiscuz-buddypress-integration/wpDiscuzBPIntegration.php")) {
            $plugins[] = "wpdiscuz-buddypress-integration/wpDiscuzBPIntegration.php";
        }
        if (is_plugin_active("wpdiscuz-ads-manager/class-WpdiscuzAdsManager.php")) {
            $plugins[] = "wpdiscuz-ads-manager/class-WpdiscuzAdsManager.php";
        }
        if (is_plugin_active("wpdiscuz-advanced-likers/class.WpdiscuzVoters.php")) {
            $plugins[] = "wpdiscuz-advanced-likers/class.WpdiscuzVoters.php";
        }
        if (is_plugin_active("wpdiscuz-comment-author-info/wpdiscuz-comment-author-info.php")) {
            $plugins[] = "wpdiscuz-comment-author-info/wpdiscuz-comment-author-info.php";
        }
        if (is_plugin_active("wpdiscuz-comment-search/wpDiscuzCommentSearch.php")) {
            $plugins[] = "wpdiscuz-comment-search/wpDiscuzCommentSearch.php";
        }
        if (is_plugin_active("wpdiscuz-comment-translation/wpdiscuz-translate.php")) {
            $plugins[] = "wpdiscuz-comment-translation/wpdiscuz-translate.php";
        }
        if (is_plugin_active("wpdiscuz-emoticons/wpDiscuzSmile.php")) {
            $plugins[] = "wpdiscuz-emoticons/wpDiscuzSmile.php";
        }
        if (is_plugin_active("wpdiscuz-frontend-moderation/class.wpDiscuzFrontEndModeration.php")) {
            $plugins[] = "wpdiscuz-frontend-moderation/class.wpDiscuzFrontEndModeration.php";
        }
        if (is_plugin_active("wpdiscuz-media-uploader/class.WpdiscuzMediaUploader.php")) {
            $plugins[] = "wpdiscuz-media-uploader/class.WpdiscuzMediaUploader.php";
        }
        if (is_plugin_active("wpdiscuz-mycred/wpdiscuz-mc.php")) {
            $plugins[] = "wpdiscuz-mycred/wpdiscuz-mc.php";
        }
        if (is_plugin_active("wpdiscuz-online-users/wpdiscuz-ou.php")) {
            $plugins[] = "wpdiscuz-online-users/wpdiscuz-ou.php";
        }
        if (is_plugin_active("wpdiscuz-recaptcha/wpDiscuzReCaptcha.php")) {
            $plugins[] = "wpdiscuz-recaptcha/wpDiscuzReCaptcha.php";
        }
        if (is_plugin_active("wpdiscuz-report-flagging/wpDiscuzFlagComment.php")) {
            $plugins[] = "wpdiscuz-report-flagging/wpDiscuzFlagComment.php";
        }
        if (is_plugin_active("wpdiscuz-subscribe-manager/wpdSubscribeManager.php")) {
            $plugins[] = "wpdiscuz-subscribe-manager/wpdSubscribeManager.php";
        }
        if (is_plugin_active("wpdiscuz-user-comment-mentioning/WpdiscuzUCM.php")) {
            $plugins[] = "wpdiscuz-user-comment-mentioning/WpdiscuzUCM.php";
        }
        if (is_plugin_active("wpdiscuz-widgets/wpDiscuzWidgets.php")) {
            $plugins[] = "wpdiscuz-widgets/wpDiscuzWidgets.php";
        }
        if ($plugins) {
            deactivate_plugins($plugins);
            add_option(self::OPTION_SLUG_WIZARD_SHOW_ADDONS_MSG, "1", "", "no");
        }
    }

    /**
     * set recaptcha options
     */
    private function setRecaptchaOptions($options) {
        if (!$options[self::TAB_RECAPTCHA]["siteKey"] && ($recaptchaSettings = get_option("wpdiscuz_recaptcha"))) {
            $options[self::TAB_RECAPTCHA]["siteKey"]               = $recaptchaSettings["site_key"];
            $options[self::TAB_RECAPTCHA]["secretKey"]             = $recaptchaSettings["secret_key"];
            $options[self::TAB_RECAPTCHA]["theme"]                 = $recaptchaSettings["theme"];
            $options[self::TAB_RECAPTCHA]["lang"]                  = $recaptchaSettings["lang"];
            $options[self::TAB_RECAPTCHA]["showForGuests"]         = 1;
            $options[self::TAB_RECAPTCHA]["requestMethod"]         = $recaptchaSettings["request_method"];
            $options[self::TAB_RECAPTCHA]["isShowOnSubscribeForm"] = $recaptchaSettings["isShowOnSubscribeForm"] === "on" ? 1 : 0;
            $this->options->initOptions($options);
            $this->options->updateOptions();
        }
    }

    /**
     * merge old and new options
     */
    private function addNewOptions(&$options) {
        if (!is_array($options)) {
            $options = [];
        }
        $options = array_merge($this->options->getDefaultOptions(), $options);
        $this->options->initOptions($options);
        $this->options->updateOptions();
    }

    /**
     * merge old and new options recursively
     */
    private function mergeOptions(&$options) {
        $newOptions = [];
        $defaults   = $this->options->getDefaultOptions();
        foreach ($options as $key => $value) {
            $newOptions[$key] = array_merge($defaults[$key], $value);
        }
        $options = $newOptions;
        $this->options->initOptions($options);
        $this->options->updateOptions();
    }

    /**
     * merge old and new phrases
     */
    private function addNewPhrases() {
        if ($this->dbManager->isPhraseExists("wc_be_the_first_text")) {
            $wc_saved_phrases = $this->dbManager->getPhrases();
            $this->options->initPhrases();
            $wc_phrases     = $this->options->phrases;
            $wc_new_phrases = array_merge($wc_phrases, $wc_saved_phrases);
            $this->dbManager->updatePhrases($wc_new_phrases);
        }
    }

    /**
     * change old options if needed
     */
    private function changeOldOptions($options, $pluginData) {
        $oldOptions = maybe_unserialize($options);
        if (isset($oldOptions["wc_comment_list_order"])) {
            update_option("comment_order", $oldOptions["wc_comment_list_order"]);
        }
        if (isset($oldOptions["wc_comment_count"])) {
            update_option("comments_per_page", $oldOptions["wc_comment_count"]);
        }
        if (isset($oldOptions["wc_load_all_comments"])) {
            $this->options->commentListLoadType = 1;
        }
        if (isset($this->options->disableFontAwesome) && $this->options->disableFontAwesome && $pluginData["Version"] === "5.0.4") {
            $this->options->disableFontAwesome = 0;
            $oldOptions["disableFontAwesome"]  = 0;
        }

        if (version_compare($this->version, "5.2.1", "<=")) {
            $oldOptions["isNativeAjaxEnabled"] = 1;
        }
        if (version_compare($this->version, "7.0.0", ">=") && version_compare($this->version, "7.0.2", "<")) {
            $oldOptions[self::TAB_RATING]["enablePostRatingSchema"] = 0;
        }
        if (version_compare($this->version, "7.0.0", ">=") && version_compare($this->version, "7.0.4", "<")) {
            $newMimeTypes = [];
            foreach ($oldOptions[self::TAB_CONTENT]["wmuMimeTypes"] as $exts => $type) {
                foreach (explode('|', $exts) as $ext) {
                    $newMimeTypes[$ext] = $type;
                }
            }
            $oldOptions[self::TAB_CONTENT]["wmuMimeTypes"] = $newMimeTypes;
        }

        return $oldOptions;
    }

    // Add settings link on plugin page
    public function addPluginSettingsLink($links) {
        $links[] = "<a href='" . esc_url(admin_url("admin.php?page=" . self::PAGE_SETTINGS)) . "'>" . esc_html__("Settings", "wpdiscuz") . "</a>";
        $links[] = "<a href='" . esc_url(wp_nonce_url(admin_url("plugins.php?action=wpdiscuz-uninstall"), "wpdiscuz_uninstall")) . "' style='color:#b32d2e;' onclick='return confirm(\"" . esc_js("IMPORTANT! Uninstall is not a simple deactivation action. This action will permanently remove all data added by wpDiscuz (comment subscriptions, attachments, like/dislikes, and all other data that do not exist in the native comment system...) from database. Please backup database before this action. If you are sure that you want to delete all wpDiscuz data please confirm. If not, just cancel it, then you can deactivate this plugin.", "wpdiscuz") . "\")'>" . esc_html__("Uninstall", "wpdiscuz") . "</a>";

        return $links;
    }

    public function initCurrentPostType() {
        global $post;
        $this->isWpdiscuzLoaded = $this->helper->isLoadWpdiscuz($post);
        if ($this->isWpdiscuzLoaded) {
            $this->form = $this->wpdiscuzForm->getForm($post->ID);
            add_filter("comments_template", [$this, "addCommentForm"], 9999999);
        }
    }

    public function addContentModal() {
        // Lity marks the body's children aria-hidden before moving the inline content.
        echo "<div hidden><div id='wpdUserContentInfo' style='overflow:auto;background:#FDFDF6;padding:20px;width:760px;max-width:100%;border-radius:6px;' class='lity-hide'></div></div>";
    }

    public function saveLastVisit($post) {
        $currentUser = WpdiscuzHelper::getCurrentUser();
        if (!empty($currentUser->ID)) {
            $lastVisit            = get_user_meta($currentUser->ID, self::USERMETA_LAST_VISIT, true);
            $lastVisit            = is_array($lastVisit) ? $lastVisit : [];
            $lastVisit[$post->ID] = current_time("timestamp");
            update_user_meta($currentUser->ID, self::USERMETA_LAST_VISIT, $lastVisit);
        }
    }

    public function addCommentForm() {
        return $this->helper->getCommentFormPath($this->form->getTheme());
    }

    public function getCommentListArgs($postId) {
        $post             = get_post($postId);
        $postsAuthors     = $post->comment_count && $this->options->login["enableProfileURLs"] ? $this->dbManager->getPostsAuthors() : [];
        $voteSvgs         = [
            "fa-plus|fa-minus"              => [
                "<svg aria-hidden='true' focusable='false' data-prefix='fas' data-icon='plus' class='svg-inline--fa fa-plus fa-w-14' role='img' xmlns='https://www.w3.org/2000/svg' viewBox='0 0 448 512'><path d='M416 208H272V64c0-17.67-14.33-32-32-32h-32c-17.67 0-32 14.33-32 32v144H32c-17.67 0-32 14.33-32 32v32c0 17.67 14.33 32 32 32h144v144c0 17.67 14.33 32 32 32h32c17.67 0 32-14.33 32-32V304h144c17.67 0 32-14.33 32-32v-32c0-17.67-14.33-32-32-32z'></path></svg>",
                "<svg aria-hidden='true' focusable='false' data-prefix='fas' data-icon='minus' class='svg-inline--fa fa-minus fa-w-14' role='img' xmlns='https://www.w3.org/2000/svg' viewBox='0 0 448 512'><path d='M416 208H32c-17.67 0-32 14.33-32 32v32c0 17.67 14.33 32 32 32h384c17.67 0 32-14.33 32-32v-32c0-17.67-14.33-32-32-32z'></path></svg>",
            ],
            "fa-chevron-up|fa-chevron-down" => [
                "<svg aria-hidden='true' focusable='false' data-prefix='fas' data-icon='chevron-up' class='svg-inline--fa fa-chevron-up fa-w-14' role='img' xmlns='https://www.w3.org/2000/svg' viewBox='0 0 448 512'><path d='M240.971 130.524l194.343 194.343c9.373 9.373 9.373 24.569 0 33.941l-22.667 22.667c-9.357 9.357-24.522 9.375-33.901.04L224 227.495 69.255 381.516c-9.379 9.335-24.544 9.317-33.901-.04l-22.667-22.667c-9.373-9.373-9.373-24.569 0-33.941L207.03 130.525c9.372-9.373 24.568-9.373 33.941-.001z'></path></svg>",
                "<svg aria-hidden='true' focusable='false' data-prefix='fas' data-icon='chevron-down' class='svg-inline--fa fa-chevron-down fa-w-14' role='img' xmlns='https://www.w3.org/2000/svg' viewBox='0 0 448 512'><path d='M207.029 381.476L12.686 187.132c-9.373-9.373-9.373-24.569 0-33.941l22.667-22.667c9.357-9.357 24.522-9.375 33.901-.04L224 284.505l154.745-154.021c9.379-9.335 24.544-9.317 33.901.04l22.667 22.667c9.373 9.373 9.373 24.569 0 33.941L240.971 381.476c-9.373 9.372-24.569 9.372-33.942 0z'></path></svg>",
            ],
            "fa-thumbs-up|fa-thumbs-down"   => [
                "<svg xmlns='https://www.w3.org/2000/svg' viewBox='0 0 24 24'><path fill='none' d='M0 0h24v24H0V0z'/><path d='M1 21h4V9H1v12zm22-11c0-1.1-.9-2-2-2h-6.31l.95-4.57.03-.32c0-.41-.17-.79-.44-1.06L14.17 1 7.59 7.59C7.22 7.95 7 8.45 7 9v10c0 1.1.9 2 2 2h9c.83 0 1.54-.5 1.84-1.22l3.02-7.05c.09-.23.14-.47.14-.73v-2z'/></svg>",
                "<svg xmlns='https://www.w3.org/2000/svg' viewBox='0 0 24 24'><path fill='none' d='M0 0h24v24H0z'/><path d='M15 3H6c-.83 0-1.54.5-1.84 1.22l-3.02 7.05c-.09.23-.14.47-.14.73v2c0 1.1.9 2 2 2h6.31l-.95 4.57-.03.32c0 .41.17.79.44 1.06L9.83 23l6.59-6.59c.36-.36.58-.86.58-1.41V5c0-1.1-.9-2-2-2zm4 0v12h4V3h-4z'/></svg>",
            ],
            "fa-smile|fa-frown"             => [
                "<svg aria-hidden='true' focusable='false' data-prefix='far' data-icon='smile' class='svg-inline--fa fa-smile fa-w-16' role='img' xmlns='https://www.w3.org/2000/svg' viewBox='0 0 496 512'><path d='M248 8C111 8 0 119 0 256s111 248 248 248 248-111 248-248S385 8 248 8zm0 448c-110.3 0-200-89.7-200-200S137.7 56 248 56s200 89.7 200 200-89.7 200-200 200zm-80-216c17.7 0 32-14.3 32-32s-14.3-32-32-32-32 14.3-32 32 14.3 32 32 32zm160 0c17.7 0 32-14.3 32-32s-14.3-32-32-32-32 14.3-32 32 14.3 32 32 32zm4 72.6c-20.8 25-51.5 39.4-84 39.4s-63.2-14.3-84-39.4c-8.5-10.2-23.7-11.5-33.8-3.1-10.2 8.5-11.5 23.6-3.1 33.8 30 36 74.1 56.6 120.9 56.6s90.9-20.6 120.9-56.6c8.5-10.2 7.1-25.3-3.1-33.8-10.1-8.4-25.3-7.1-33.8 3.1z'></path></svg>",
                "<svg aria-hidden='true' focusable='false' data-prefix='far' data-icon='frown' class='svg-inline--fa fa-frown fa-w-16' role='img' xmlns='https://www.w3.org/2000/svg' viewBox='0 0 496 512'><path d='M248 8C111 8 0 119 0 256s111 248 248 248 248-111 248-248S385 8 248 8zm0 448c-110.3 0-200-89.7-200-200S137.7 56 248 56s200 89.7 200 200-89.7 200-200 200zm-80-216c17.7 0 32-14.3 32-32s-14.3-32-32-32-32 14.3-32 32 14.3 32 32 32zm160-64c-17.7 0-32 14.3-32 32s14.3 32 32 32 32-14.3 32-32-14.3-32-32-32zm-80 128c-40.2 0-78 17.7-103.8 48.6-8.5 10.2-7.1 25.3 3.1 33.8 10.2 8.4 25.3 7.1 33.8-3.1 16.6-19.9 41-31.4 66.9-31.4s50.3 11.4 66.9 31.4c8.1 9.7 23.1 11.9 33.8 3.1 10.2-8.5 11.5-23.6 3.1-33.8C326 321.7 288.2 304 248 304z'></path></svg>",
            ],
        ];
        $currentUser      = WpdiscuzHelper::getCurrentUser();
        $currentUserIP    = "";
        $currentUserEmail = "";
        $isUserLoggedIn   = false;
        if (!empty($currentUser->ID)) {
            $currentUserEmail = $currentUser->user_email;
            $isUserLoggedIn   = true;
        } else if (!empty($_COOKIE["comment_author_email_" . COOKIEHASH])) {
            $currentUserEmail = sanitize_email($_COOKIE["comment_author_email_" . COOKIEHASH]);
        }
        if (!$isUserLoggedIn && $this->options->thread_layouts["showVotingButtons"]) {
            $currentUserIP = (string)WpdiscuzHelper::getRealIPAddr();
        }
        $this->form         = $this->wpdiscuzForm->getForm($postId);
        $high_level_user    = current_user_can("moderate_comments");
        $can_stick_or_close = $post->post_author == $currentUser->ID;
        $post_permalink     = get_permalink($postId);
        $theme              = $this->form->getTheme();
        $layout             = $this->form->getLayout();
        $replyForWoo        = apply_filters("wpdiscuz_product_review_replies", true, $postId);
        $isMobile           = wp_is_mobile();
        include_once $this->helper->getWalkerPath($theme);
        $args = [
            "style"                        => "div",
            "echo"                         => false,
            "isSingle"                     => false,
            "reverse_top_level"            => false,
            "post_id"                      => $postId,
            "reverse_children"             => !$this->options->thread_display["reverseChildren"],
            "post_author"                  => $post->post_author,
            "posts_authors"                => $postsAuthors,
            "voting_icons"                 => $voteSvgs[$this->options->thread_layouts["votingButtonsIcon"]],
            "high_level_user"              => $high_level_user,
            "avatar_trackback"             => apply_filters("wpdiscuz_avatar_trackback", plugins_url(WPDISCUZ_DIR_NAME . "/assets/img/trackback.png")),
            "wpdiscuz_gravatar_size"       => apply_filters("wpdiscuz_gravatar_size", 64),
            "can_stick_or_close"           => $can_stick_or_close,
            "user_follows"                 => $this->dbManager->getUserFollows($currentUserEmail),
            "current_user"                 => $currentUser,
            "current_user_ip"              => $currentUserIP,
            "current_user_email"           => $currentUserEmail,
            "is_share_enabled"             => $this->options->isShareEnabled(),
            "post_permalink"               => $post_permalink,
            "can_user_reply"               => comments_open($post->ID) && $this->options->wp["threadComments"] && (($this->form ? $this->form->isUserCanComment($currentUser, $postId) : true) || $high_level_user) && !(class_exists("WooCommerce") && get_post_type($post) === "product" && !$replyForWoo),
            "can_user_follow"              => $this->options->subscription["isFollowActive"] && $isUserLoggedIn && !empty($currentUserEmail) && $this->helper->isUserCanFollowOrSubscribe($currentUserEmail),
            "can_user_vote"                => $currentUser->ID || $this->options->thread_layouts["isGuestCanVote"],
            "wpd_stick_btn"                => $this->options->moderation["enableStickButton"] && ($high_level_user || $can_stick_or_close) ? "<span class='wpd_stick_btn wpd-cta-button'>%s</span>" : "",
            "wpd_close_btn"                => $this->options->moderation["enableCloseButton"] && ($high_level_user || $can_stick_or_close) ? "<span class='wpd_close_btn wpd-cta-button'>%s</span>" : "",
            "is_wpdiscuz_comment"          => true,
            "share_buttons"                => "",
            "feedback_content_words_count" => apply_filters("wpdiscuz_feedback_content_words_count", 20),
            "user_votes"                   => [],
            "last_visit"                   => $this->options->thread_display["highlightUnreadComments"] && ($lastVisit = get_user_meta($currentUser->ID, self::USERMETA_LAST_VISIT, true)) && !empty($lastVisit[$postId]) ? $lastVisit[$postId] : "",
            "site_url"                     => get_site_url(),
            "layout"                       => $layout,
            "components"                   => $this->helper->getComponents($theme, $layout),
            "follow_tooltip_position"      => $layout ? (!is_rtl() ? ($isMobile ? 'left' : 'right') : ($isMobile ? 'right' : 'left')) : "top",
            "walker"                       => new WpdiscuzWalker($this->helper, $this->helperOptimization, $this->dbManager, $this->options, $this->cache),
            "commentsArgs"                 => $this->commentsArgs,
        ];
        if ($this->options->social["enableFbShare"] && $this->options->social["fbAppID"]) {
            $args["share_buttons"] .= "<span class='wc_fb'><i class='wpf-cta' aria-hidden='true' title='" . esc_attr($this->options->getPhrase("wc_share_facebook")) . "'><svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 320 512'><path d='M80 299.3V512H196V299.3h86.5l18-97.8H196V166.9c0-51.7 20.3-71.5 72.7-71.5c16.3 0 29.4 .4 37 1.2V7.9C291.4 4 256.4 0 236.2 0C129.3 0 80 50.5 80 159.4v42.1H14v97.8H80z'/></svg></i></span>";
        }
        if ($this->options->social["enableWhatsappShare"]) {
            $args["whatsapp_url"] = $isMobile ? "https://api.whatsapp.com" : "https://web.whatsapp.com";
        }

        return apply_filters("wpdiscuz_comment_list_args", $args);
    }

    private function setCommentListUserVotes($commentList, &$commentListArgs) {
        if (!$commentList || !$this->options->thread_layouts["highlightVotingButtons"]) {
            return;
        }

        if (!empty($commentListArgs["current_user"]->ID)) {
            $userIdOrIp = $commentListArgs["current_user"]->ID;
        } else {
            $currentUserIP = isset($commentListArgs["current_user_ip"]) ? (string)$commentListArgs["current_user_ip"] : "";
            $userIdOrIp    = WpdiscuzHelper::getGuestIdentity($currentUserIP);
        }

        if ($userIdOrIp !== false) {
            $commentListArgs["user_votes"] = $this->dbManager->getUserVotes($commentList, $userIdOrIp);
        }
    }

    public function addNewRoles() {
        global $wp_roles;
        $roles             = empty($wp_roles->roles) ? [] : $wp_roles->roles;
        $newBlogRoles      = [];
        $newBlogRoleLabels = [];
        $newRolePhrases    = [];
        foreach ($roles as $roleName => $roleInfo) {
            $newBlogRoles[$roleName] = isset($this->options->labels["blogRoles"][$roleName]) ? $this->options->labels["blogRoles"][$roleName] : "#00B38F";
            if ($roleName === "administrator") {
                $newBlogRoleLabels[$roleName]                = isset($this->options->labels["blogRoleLabels"][$roleName]) ? $this->options->labels["blogRoleLabels"][$roleName] : 1;
                $newRolePhrases["wc_blog_role_" . $roleName] = isset($this->options->phrases["wc_blog_role_" . $roleName]) ? $this->options->phrases["wc_blog_role_" . $roleName] : esc_html__("Admin", "wpdiscuz");
            } elseif ($roleName === "post_author") {
                $newBlogRoleLabels[$roleName]                = isset($this->options->labels["blogRoleLabels"][$roleName]) ? $this->options->labels["blogRoleLabels"][$roleName] : 1;
                $newRolePhrases["wc_blog_role_" . $roleName] = isset($this->options->phrases["wc_blog_role_" . $roleName]) ? $this->options->phrases["wc_blog_role_" . $roleName] : esc_html__("Author", "wpdiscuz");
            } elseif ($roleName === "editor") {
                $newBlogRoleLabels[$roleName]                = isset($this->options->labels["blogRoleLabels"][$roleName]) ? $this->options->labels["blogRoleLabels"][$roleName] : 1;
                $newRolePhrases["wc_blog_role_" . $roleName] = isset($this->options->phrases["wc_blog_role_" . $roleName]) ? $this->options->phrases["wc_blog_role_" . $roleName] : esc_html__("Editor", "wpdiscuz");
            } else {
                $newBlogRoleLabels[$roleName]                = isset($this->options->labels["blogRoleLabels"][$roleName]) ? $this->options->labels["blogRoleLabels"][$roleName] : 0;
                $newRolePhrases["wc_blog_role_" . $roleName] = isset($this->options->phrases["wc_blog_role_" . $roleName]) ? $this->options->phrases["wc_blog_role_" . $roleName] : esc_html__("Member", "wpdiscuz");
            }
        }
        $newBlogRoles["post_author"]                = isset($this->options->labels["blogRoles"]["post_author"]) ? $this->options->labels["blogRoles"]["post_author"] : "#00B38F";
        $newBlogRoleLabels["post_author"]           = isset($this->options->labels["blogRoleLabels"]["post_author"]) ? $this->options->labels["blogRoleLabels"]["post_author"] : 1;
        $newBlogRoles["guest"]                      = isset($this->options->labels["blogRoles"]["guest"]) ? $this->options->labels["blogRoles"]["guest"] : "#00B38F";
        $newBlogRoleLabels["guest"]                 = isset($this->options->labels["blogRoleLabels"]["guest"]) ? $this->options->labels["blogRoleLabels"]["guest"] : 0;
        $newRolePhrases["wc_blog_role_post_author"] = isset($this->options->phrases["wc_blog_role_post_author"]) ? $this->options->phrases["wc_blog_role_post_author"] : esc_html__("Author", "wpdiscuz");
        $newRolePhrases["wc_blog_role_guest"]       = isset($this->options->phrases["wc_blog_role_guest"]) ? $this->options->phrases["wc_blog_role_guest"] : esc_html__("Guest", "wpdiscuz");
        foreach ($this->options->phrases as $key => $value) {
            if (strpos("wc_blog_role_", $key) === 0) {
                unset($this->options->phrases[$key]);
            }
        }
        foreach ($newRolePhrases as $key => $value) {
            $this->options->phrases[$key] = $value;
        }
        $this->options->labels["blogRoles"]      = $newBlogRoles;
        $this->options->labels["blogRoleLabels"] = $newBlogRoleLabels;
    }

    public function showReplies() {
        $postId    = WpdiscuzHelper::sanitize(INPUT_POST, "postId", FILTER_SANITIZE_NUMBER_INT, 0);
        $commentId = WpdiscuzHelper::sanitize(INPUT_POST, "commentId", FILTER_SANITIZE_NUMBER_INT, 0);
        if ($postId) {
            $comment = get_comment($commentId);

            if (empty($comment) || ((int)$comment->comment_post_ID != (int)$postId) || !WpdiscuzHelper::isCommentTypeShown($comment)) {
                wp_send_json_error(esc_html__("Invalid comment", "wpdiscuz"));
            }

            $post = get_post($comment->comment_post_ID);
            WpdiscuzHelper::validatePostAccess($post);
            $this->isWpdiscuzLoaded = true;
            $this->commentsArgs     = $this->getDefaultCommentsArgs($postId);
            $commentListArgs        = $this->getCommentListArgs($postId);
            if ($this->form->isUserCanSeeComments($commentListArgs["current_user"], $postId)) {
                $this->commentsArgs["parent"] = $commentId;
                $this->commentsArgs["number"] = null;
                $comment                      = get_comment($commentId);
                $args                         = [
                    "format"                    => "flat",
                    "status"                    => $this->commentsArgs["status"],
                    "orderby"                   => $this->commentsArgs["orderby"],
                    "post_id"                   => $this->commentsArgs["post_id"],
                    "update_comment_meta_cache" => false,
                    "no_found_rows"             => false,
                    "update_comment_post_cache" => false,
                ];
                if (!empty($this->commentsArgs["include_unapproved"])) {
                    $args["include_unapproved"] = $this->commentsArgs["include_unapproved"];
                }
                $children                                                        = $comment->get_children($args);
                $commentListArgs["wpdiscuz_child_count_" . $comment->comment_ID] = count($children);
                $comments                                                        = array_merge([$comment], $children);
                if ($comments) {
                    $response = [];
                    $this->setCommentListUserVotes($comments, $commentListArgs);
                    do_action("wpdiscuz_before_show_replies", $this->commentsArgs, $commentListArgs["current_user"]);
                    $response["comment_list"] = wp_list_comments($commentListArgs, $comments);
                    do_action("wpdiscuz_after_show_replies", $this->commentsArgs, $commentListArgs["current_user"]);
                    $response["callbackFunctions"] = [];
                    $response                      = apply_filters("wpdiscuz_ajax_callbacks", $response, $action = "wpdShowReplies");
                    wp_send_json_success($response);
                }
            }
        }
    }

    public function mostReactedComment() {
        $postId = WpdiscuzHelper::sanitize(INPUT_POST, "postId", FILTER_SANITIZE_NUMBER_INT, 0);
        if ($postId) {
            $post = get_post($postId);
            WpdiscuzHelper::validatePostAccess($post);
            $this->isWpdiscuzLoaded = true;
            $commentListArgs        = $this->getCommentListArgs($postId);
            if ($this->form->isUserCanSeeComments($commentListArgs["current_user"], $postId)) {
                $commentId = $this->dbManager->getMostReactedCommentId($postId);
                $comment   = get_comment($commentId);
                if ($comment && $comment->comment_post_ID == $postId) {
                    $this->commentsArgs = $this->getDefaultCommentsArgs($postId);
                    $commentStatusIn    = ["1"];
                    if ($this->commentsArgs["status"] === "all") {
                        $commentStatusIn[] = "0";
                    }
                    $args              = [
                        "format"  => "flat",
                        "status"  => $this->commentsArgs["status"],
                        "orderby" => $this->commentsArgs["orderby"],
                        "post_id" => $this->commentsArgs["post_id"],
                    ];
                    $includeUnapproved = null;
                    if (!empty($this->commentsArgs["include_unapproved"])) {
                        $args["include_unapproved"] = $this->commentsArgs["include_unapproved"];
                        $includeUnapproved          = $this->commentsArgs["include_unapproved"];
                    }
                    $parentComment                       = $this->helperOptimization->getCommentRoot($commentId, $commentStatusIn, $includeUnapproved);
                    if (!$parentComment) {
                        wp_send_json_error("wc_msg_comment_not_found");
                    }
                    $tree                                = $parentComment->get_children($args);
                    $comments                            = array_merge([$parentComment], $tree);
                    $commentListArgs["isSingle"]         = true;
                    $commentListArgs["new_loaded_class"] = "wpd-new-loaded-comment";
                    $response                            = [];
                    $this->setCommentListUserVotes($comments, $commentListArgs);
                    $response["message"]           = wp_list_comments($commentListArgs, $comments);
                    $response["commentId"]         = $commentId;
                    $response["parentCommentID"]   = $parentComment->comment_ID;
                    $response["callbackFunctions"] = [];
                    $response                      = apply_filters("wpdiscuz_ajax_callbacks", $response, $action = "wpdMostReactedComment");
                    wp_send_json_success($response);
                }
            }
        }
    }

    public function hottestThread() {
        $postId = WpdiscuzHelper::sanitize(INPUT_POST, "postId", FILTER_SANITIZE_NUMBER_INT, 0);
        if ($postId) {
            $post = get_post($postId);
            WpdiscuzHelper::validatePostAccess($post);
            $this->isWpdiscuzLoaded = true;
            $commentListArgs        = $this->getCommentListArgs($postId);
            if ($this->form->isUserCanSeeComments($commentListArgs["current_user"], $postId)) {
                $this->commentsArgs = $this->getDefaultCommentsArgs($postId);
                $commentStatusIn    = ["1"];
                if ($this->commentsArgs["status"] === "all") {
                    $commentStatusIn[] = "0";
                }
                $parentCommentIds = $this->dbManager->getParentCommentsHavingReplies($postId, $commentStatusIn);
                $childCount       = 0;
                $hottestCommentId = 0;
                $hottestChildren  = [];
                foreach ($parentCommentIds as $parentCommentId) {
                    $children = $this->dbManager->getHottestTree($parentCommentId);
                    $tmpCount = count($children);
                    if ($childCount < $tmpCount) {
                        $childCount       = $tmpCount;
                        $hottestCommentId = $parentCommentId;
                        $hottestChildren  = $children;
                    }
                }

                if ($hottestCommentId && $hottestChildren) {
                    $args              = [
                        "format"  => "flat",
                        "status"  => $this->commentsArgs["status"],
                        "orderby" => $this->commentsArgs["orderby"],
                        "post_id" => $this->commentsArgs["post_id"],
                    ];
                    $includeUnapproved = null;
                    if (!empty($this->commentsArgs["include_unapproved"])) {
                        $args["include_unapproved"] = $this->commentsArgs["include_unapproved"];
                        $includeUnapproved          = $this->commentsArgs["include_unapproved"];
                    }
                    $parentComment                       = $this->helperOptimization->getCommentRoot($hottestCommentId, $commentStatusIn, $includeUnapproved);
                    if (!$parentComment) {
                        wp_send_json_error("wc_msg_comment_not_found");
                    }
                    $tree                                = $parentComment->get_children($args);
                    $comments                            = array_merge([$parentComment], $tree);
                    $commentListArgs["isSingle"]         = true;
                    $commentListArgs["new_loaded_class"] = "wpd-new-loaded-comment";
                    $response                            = [];
                    $this->setCommentListUserVotes($comments, $commentListArgs);
                    $response["message"]           = wp_list_comments($commentListArgs, $comments);
                    $response["commentId"]         = $hottestCommentId;
                    $response["callbackFunctions"] = [];
                    $response                      = apply_filters("wpdiscuz_ajax_callbacks", $response, $action = "wpdHottestThread");
                    wp_send_json_success($response);
                }
            }
        }
    }

    public function getInlineFilterCta() {
        wpDiscuz()->helper->validateNonce();

        $postId = absint($_POST['postId'] ?? 0);

        if (!$postId) {
            wp_send_json_error();
        }

        ob_start();
        include WPDISCUZ_DIR_PATH . "/themes/default/wpd-inline-filter-cta.php";
        $html = ob_get_clean();

        wp_send_json_success(['html' => $html]);
    }

    private function getStickyComments($isPaginate, &$commentList, &$commentListArgs) {
        if (!empty($this->commentsArgs["first_load"])) {
            $this->commentsArgs["sticky"] = 1;
            $this->commentsArgs["number"] = null;
            if ($isPaginate) {
                $this->commentsArgs["number"] = "";
                $this->commentsArgs["offset"] = "";
                $this->commentsArgs["parent"] = "";
            }
            $this->commentsArgs["caller"]       = "wpdiscuz";
            $this->commentsArgs["type__not_in"] = [];
            $this->commentsArgs["type__in"]     = [self::WPDISCUZ_STICKY_COMMENT];
            $stickyComments                     = get_comments($this->commentsArgs);
            if ($stickyComments) {
                if ($this->options->wp["threadComments"]) {
                    $stickyComments = $this->getChildren($stickyComments, $commentListArgs);
                }
                $commentList = ($isPaginate && $this->options->wp["commentOrder"] === "desc") ? array_merge($commentList, $stickyComments) : array_merge($stickyComments, $commentList);
            }
        }
    }

    public function footerContents() {
        if ($this->isWpdiscuzLoaded) {
            global $post;
            if ($this->options->login["showActivityTab"] || $this->options->login["showSubscriptionsTab"] || $this->options->login["showFollowsTab"] || apply_filters("wpdiscuz_enable_content_modal", false)) {
                $this->addContentModal();
            }
            if ($this->options->live["enableBubble"]) {
                $this->addBubble($post);
            }
            if ($this->options->thread_display["highlightUnreadComments"]) {
                $this->saveLastVisit($post);
            }
            echo "<div id='wpd-editor-source-code-wrapper-bg'></div><div id='wpd-editor-source-code-wrapper'><textarea id='wpd-editor-source-code'></textarea><button id='wpd-insert-source-code'>Insert</button><input type='hidden' id='wpd-editor-uid' /></div>";
        }
    }

    public function addBubble($post) {
        if (comments_open($post->ID)) {
            echo "<div id='wpd-bubble-wrapper'>";
            $commentsNumber = get_comments_number($post->ID);
            echo "<span id='wpd-bubble-all-comments-count'" . ($commentsNumber ? "" : " style='display:none;'") . " title='" . esc_attr($commentsNumber) . "'>" . esc_html($this->helper->getNumber($commentsNumber)) . "</span>";
            echo "<div id='wpd-bubble-count'>";
            echo "<svg xmlns='https://www.w3.org/2000/svg' width='24' height='24' viewBox='0 0 24 24'><path class='wpd-bubble-count-first' d='M20 2H4c-1.1 0-1.99.9-1.99 2L2 22l4-4h14c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2zm-2 12H6v-2h12v2zm0-3H6V9h12v2zm0-3H6V6h12v2z'/><path class='wpd-bubble-count-second' d='M0 0h24v24H0z' /></svg>";
            echo "<span class='wpd-new-comments-count'>0</span>";
            echo "</div>";
            echo "<div id='wpd-bubble'>";
            echo "<svg xmlns='https://www.w3.org/2000/svg' width='24' height='24' viewBox='0 0 24 24'><path class='wpd-bubble-plus-first' d='M19 13h-6v6h-2v-6H5v-2h6V5h2v6h6v2z'/><path class='wpd-bubble-plus-second' d='M0 0h24v24H0z' /></svg>";
            echo "<div id='wpd-bubble-add-message'>" . esc_html($this->options->getPhrase("wc_bubble_invite_message")) . "<span id='wpd-bubble-add-message-close'><a href='#'>x</a></span></div>";
            echo "</div>";
            echo "<div id='wpd-bubble-notification'><svg xmlns='https://www.w3.org/2000/svg' width='24' height='24' viewBox='0 0 24 24'><path class='wpd-bubble-notification-first' d='M20 2H4c-1.1 0-1.99.9-1.99 2L2 22l4-4h14c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2zm-2 12H6v-2h12v2zm0-3H6V9h12v2zm0-3H6V6h12v2z'/><path class='wpd-bubble-notification-second' d='M0 0h24v24H0z' /></svg>";
            if ($this->options->live["bubbleShowNewCommentMessage"]) {
                echo "<div id='wpd-bubble-notification-message'>";
                echo "<div id='wpd-bubble-author'>";
                echo "<div>";
                echo "<span id='wpd-bubble-author-avatar'></span>";
                echo "<span id='wpd-bubble-author-name'></span>";
                echo "<span id='wpd-bubble-comment-date'>(<span class='wpd-bubble-spans'></span>)</span>";
                echo "</div>";
                echo "<span id='wpd-bubble-comment-close'><a href='#'>x</a></span>";
                echo "</div>";
                echo "<div id='wpd-bubble-comment'>";
                echo "<span id='wpd-bubble-comment-text'></span>";
                echo "<span id='wpd-bubble-comment-reply-link'>| <a href='#'>" . $this->options->getPhrase("wc_reply_text") . "</a></span>";
                echo "</div>";
                echo "</div>";
            }
            echo "</div>";
            echo "</div>";
        }
    }

    public function registerRestRoutes() {
        $controller = new WpdiscuzRest($this->dbManager, $this->options, $this->helper, $this->wpdiscuzForm);
        $controller->registerRoutes();
    }

    public function mceButton($buttons) {
        global $post;
        if (!empty($post->ID) && comments_open($post->ID) && apply_filters("wpdiscuz_enable_feedback_shortcode_button", true) && ($form = $this->wpdiscuzForm->getForm($post->ID)) && $form->getFormID()) {
            array_push($buttons, "|", "wpDiscuz");
        }

        return $buttons;
    }

    public function mceExternalPlugin($plugin_array) {
        global $post;
        if (!empty($post->ID) && comments_open($post->ID) && apply_filters("wpdiscuz_enable_feedback_shortcode_button", true) && ($form = $this->wpdiscuzForm->getForm($post->ID)) && $form->getFormID()) {
            $plugin_array["wpDiscuz"] = esc_url_raw(plugins_url("assets/js/wpdiscuz-shortcode-tinymce.js", __FILE__));
        }

        return $plugin_array;
    }

    public function gutenbergButton() {
        global $post;
        if (!empty($post->ID) && comments_open($post->ID) && apply_filters("wpdiscuz_enable_feedback_shortcode_button", true) && ($form = $this->wpdiscuzForm->getForm($post->ID)) && $form->getFormID()) {
            wp_register_script(self::WPDISCUZ_FEEDBACK_SHORTCODE . "-shortcode-gutenberg-js", plugins_url(WPDISCUZ_DIR_NAME . "/assets/js/wpdiscuz-shortcode-gutenberg.js"), [
                "wp-blocks",
                "wp-block-editor",
                "wp-element",
                "wp-components"
            ]);
            wp_enqueue_script(self::WPDISCUZ_FEEDBACK_SHORTCODE . "-shortcode-gutenberg-js");
            wp_localize_script(self::WPDISCUZ_FEEDBACK_SHORTCODE . "-shortcode-gutenberg-js", "wpdObject", [
                "shortcode"      => self::WPDISCUZ_FEEDBACK_SHORTCODE,
                "image"          => plugins_url(WPDISCUZ_DIR_NAME . "/assets/img/shortcode.png"),
                "tooltip"        => $this->options->getPhrase("wc_feedback_shortcode_tooltip"),
                "popup_title"    => $this->options->getPhrase("wc_feedback_popup_title"),
                "leave_feebdack" => $this->options->getPhrase("wc_please_leave_feebdack")
            ]);
        }
    }

    public function feedbackDialog() {
        global $post;
        if (!empty($post->ID) && comments_open($post->ID) && apply_filters("wpdiscuz_enable_feedback_shortcode_button", true) && ($form = $this->wpdiscuzForm->getForm($post->ID)) && $form->getFormID()) {
            ?>
            <style type="text/css">
                #TB_title {
                    background: #E9E9E9 !important;
                    font-size: 16px !important;
                    font-weight: normal !important;
                    line-height: 20px !important;
                    padding: 5px 10px;
                }

                #TB_ajaxContent {
                    width: 100% !important;
                    box-sizing: border-box;
                    height: 80vh !important;
                    overflow-y: auto;
                }

                #TB_ajaxContent .wpd-put-shortcode-parent {
                    padding-top: 20px;
                    text-align: center;
                }

                #TB_ajaxContent p {
                    padding: 0;
                    margin-top: 2px;
                }

                #TB_ajaxContent input[type="text"] {
                    width: 98%;
                    padding: 7px 10px;
                    box-sizing: border-box;
                }

                #TB_ajaxContent .wpd-shortcode-inline-form h3 {
                    font-size: 14px;
                    color: #000000;
                    padding-top: 0;
                    margin-bottom: 5px;
                }

                #TB_ajaxContent img.wpd-fbs-screen {
                    width: 100%;
                }

                #TB_ajaxContent .wpd-inline-type {
                    width: 100%;
                    text-align: center;
                    font-weight: 600;
                    padding: 1px 0 5px 0;
                    box-sizing: border-box;
                    margin-top: 5px;
                    line-height: 10px;
                }

                #wpd-inline-content {
                    padding: 10px;
                    background-color: #f5f5f5;
                    margin: 10px 0 0 0;
                    max-height: 55px;
                    overflow-y: auto;
                    font-size: 12px;
                    line-height: 15px;
                }

                #wpd-inline-content p {
                    font-size: 12px;
                    line-height: 15px;
                }

                #wpd-inline-content .wpd-text-error {
                    color: #DD0000;
                    font-size: 13px;
                }
            </style>
            <div id="wpdiscuz_feedback_dialog" style="display:none">
                <div class="wpd-shortcode-inline-form">
                    <h3><?php esc_html_e("Selected Text", "wpdiscuz") ?></h3>
                    <div id="wpd-inline-content">
                        <span class="wpd-text-error"><?php esc_html_e("No text is selected. Please select a part of text from post content.", "wpdiscuz"); ?></span>
                    </div>
                    <table>
                        <tr>
                            <td colspan="2">
                                <h3><?php esc_html_e("Your Question to Readers", "wpdiscuz"); ?></h3>
                                <p class="description"
                                   style="line-height: 17px; color: #777; font-size: 12px;"><?php esc_html_e("A simple question or a call to leave a feedback on the selected part of text. Something like &quot;By the way. Do you agree with this?&quot; or &quot;Would love your thoughts, please comment on this.&quot;", "wpdiscuz"); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <td colspan="2">
                                <input type="text" id="wpd-inline-question" name="wpd-inline-question"
                                       placeholder="<?php esc_attr_e("e.g: Any thoughts on this?", "wpdiscuz") ?>"/>
                            </td>
                        </tr>
                        <tr>
                            <td colspan="2">
                                <h3><?php esc_html_e("Feedback Button Display Type", "wpdiscuz"); ?></h3>
                                <p class="description"
                                   style="line-height: 17px; color: #777; font-size: 12px;"><?php esc_html_e("By default the inline feedback form is closed and only the button is displayed. Once reader scrolled and reached to the selected text part, this button animates with comment button size and color changes attracting readers attention. Readers click on the button and open your question with feedback form. Using this option you can keep opened the feedback form. Readers can close it using [x] button.", "wpdiscuz"); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <td style="width: 50%;">
                                <div class="wpd-inline-type">
                                    <label>
                                        <input type="radio" name="wpd-inline-type" value="0" checked="checked"/>
                                        <?php esc_html_e("CLOSED", "wpdiscuz") ?>
                                    </label>
                                </div>
                                <img src="<?php echo esc_url(plugins_url(WPDISCUZ_DIR_NAME . "/assets/img/dashboard/inline-feedback-closed.png")) ?>"
                                     class="wpd-fbs-screen">
                            </td>
                            <td style="width: 50%">
                                <div class="wpd-inline-type">
                                    <label>
                                        <input type="radio" name="wpd-inline-type" value="1"/>
                                        <?php esc_html_e("OPENED", "wpdiscuz") ?>
                                    </label>
                                </div>
                                <img src="<?php echo esc_url(plugins_url(WPDISCUZ_DIR_NAME . "/assets/img/dashboard/inline-feedback-opened.png")) ?>"
                                     class="wpd-fbs-screen">
                            </td>
                        </tr>
                    </table>
                </div>
                <div class="wpd-put-shortcode-parent">
                    <button type="button" class="button button-primary button-large"
                            id="wpd-put-shortcode"><?php esc_html_e("Add Inline Feedback Button", "wpdiscuz"); ?></button>
                </div>
            </div>
            <?php
        }
    }

    public function registerWpdiscuzWidgetInElementor($widgets_manager) {

        require_once(WPDISCUZ_DIR_PATH . "/utils/WpdiscuzElementorIntegration.php");

        $widgets_manager->register(new WpdiscuzElementorIntegration());

    }

    public function feedbackShortcode($atts, $content = "") {
        global $post;
        if ($this->isWpdiscuzLoaded && comments_open($post->ID) && apply_filters("wpdiscuz_enable_feedback_shortcode_button", true) && $this->form->isUserCanSeeComments(WpdiscuzHelper::getCurrentUser(), $post->ID)) {
            $atts = shortcode_atts([
                "id"       => "",
                "question" => "",
                "opened"   => 0
            ], $atts, self::WPDISCUZ_FEEDBACK_SHORTCODE);
            if ($atts["id"] && $atts["question"] && ($inline_form = $this->dbManager->getFeedbackFormByUid($post->ID, $atts["id"]))) {
                $content = "<div class='wpd-inline-shortcode wpd-inline-" . ($inline_form->opened && $this->form->isUserCanComment(WpdiscuzHelper::getCurrentUser(), $post->ID) ? "opened" : "closed") . "' id='wpd-inline-" . $inline_form->id . "'>" . wp_kses_post(html_entity_decode($content));
                $content .= "<div class='wpd-inline-icon-wrapper'>";
                $content .= "<svg class='wpd-inline-icon" . ($this->options->inline["inlineFeedbackAttractionType"] === "blink" ? " wpd-ignored" : "") . "' xmlns='https://www.w3.org/2000/svg' width='24' height='24' viewBox='0 0 24 24'><path class='wpd-inline-icon-first' d='M20 2H4c-1.1 0-1.99.9-1.99 2L2 22l4-4h14c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2zm-2 12H6v-2h12v2zm0-3H6V9h12v2zm0-3H6V6h12v2z'/><path class='wpd-inline-icon-second' d='M0 0h24v24H0z' /></svg>";
                $args    = [
                    "count"      => true,
                    "status"     => !$this->options->wp["isPaginate"] && current_user_can("moderate_comments") ? "all" : "approve",
                    "meta_query" => [
                        [
                            "key"     => self::META_KEY_FEEDBACK_FORM_ID,
                            "value"   => $inline_form->id,
                            "compare" => "=",
                        ],
                    ],
                ];
                $count   = get_comments($args);
                $content .= "<div class='wpd-inline-icon-count" . esc_attr($count ? " wpd-has-comments" : "") . "'>" . esc_html($count) . "</div>";
                $content .= "<div class='wpd-inline-form-wrapper'>";
                $content .= "<div class='wpd-inline-form-question'>" . esc_html($inline_form->question);
                $content .= "<span class='wpd-inline-form-close'><a href='#'>x</a></span>";
                $content .= "</div>";
                $content .= "</div>";
                $content .= "</div>";
                $content .= "</div>";
            }
        }

        return $content;
    }

    public function addInlineComment() {
        $inline_form_id = WpdiscuzHelper::sanitize(INPUT_POST, "inline_form_id", FILTER_SANITIZE_NUMBER_INT, 0);
        if ($inline_form_id && apply_filters("wpdiscuz_enable_feedback_shortcode_button", true) && ($inline_form = $this->dbManager->getFeedbackForm($inline_form_id))) {
            if (wp_verify_nonce(WpdiscuzHelper::sanitize(INPUT_POST, "_wpd_inline_nonce", "FILTER_SANITIZE_STRING"), "wpd_inline_nonce_" . $inline_form->post_id)) {
                $result = $this->helper->handleCommentSubmission($inline_form->post_id, 0);
                if (is_wp_error($result)) {
                    wp_die(esc_html($result->get_error_message()));
                }
                $this->isWpdiscuzLoaded = true;
                $currentUser            = WpdiscuzHelper::getCurrentUser();
                $this->form             = $this->wpdiscuzForm->getForm($inline_form->post_id);
                $inlineFormPost         = get_post($inline_form->post_id);
                WpdiscuzHelper::validatePostAccess($inlineFormPost);
                if ($this->form->isUserCanSeeComments($currentUser, $inline_form->post_id)) {
                    $isAnonymous = false;
                    if (!empty($currentUser->ID)) {
                        $user_id = $currentUser->ID;
                        $name    = $this->helper->getCurrentUserDisplayName($currentUser);
                        $email   = $currentUser->user_email;
                    } else {
                        $user_id = 0;
                        $name    = trim(sanitize_text_field(wp_unslash($_POST["wpd_inline_name"])));
                        if (!empty($_POST["wpd_inline_email"]) && ($email = sanitize_email(trim(wp_unslash($_POST["wpd_inline_email"]))))) {
                            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                                wp_send_json_error("wc_error_email_text");
                            }
                        } else {
                            $email       = uniqid() . "@example.com";
                            $isAnonymous = true;
                        }
                    }
                    $email = apply_filters("wpdiscuz_feedback_commenter_email", $email);

                    // $comment_content is filtered in function "$this->helper->filterCommentText" by WP's native function wp_kses
                    $comment_content = !empty($_POST["wpd_inline_comment"]) ? stripslashes(trim($_POST["wpd_inline_comment"])) : "";
                    $comment_content = $this->helper->filterCommentText($comment_content);

                    $commentMinLength = intval($this->options->content["commentTextMinLength"]);
                    $commentMaxLength = intval($this->options->content["commentTextMaxLength"]);
                    $contentLength    = function_exists("mb_strlen") ? mb_strlen($comment_content) : strlen($comment_content);
                    if ($commentMinLength > 0 && $contentLength < $commentMinLength) {
                        wp_send_json_error("wc_msg_input_min_length");
                    }
                    if ($commentMaxLength > 0 && $contentLength > $commentMaxLength) {
                        wp_send_json_error("wc_msg_input_max_length");
                    }

                    if ($name && $email) {
                        $wc_user_agent   = !empty($_SERVER["HTTP_USER_AGENT"]) ? $_SERVER["HTTP_USER_AGENT"] : "";
                        $new_commentdata = [
                            "user_id"              => $user_id,
                            "comment_post_ID"      => $inline_form->post_id,
                            "comment_parent"       => 0,
                            "comment_author"       => $name,
                            "comment_author_email" => $email,
                            "comment_author_url"   => "",
                            "comment_content"      => $comment_content,
                            "comment_agent"        => $wc_user_agent,
                            "comment_type"         => self::$DEFAULT_COMMENT_TYPE,
                        ];

                        $allow_empty_comment = apply_filters('allow_empty_comment', false, $new_commentdata);
                        if ('' === $comment_content && !$allow_empty_comment) {
                            wp_send_json_error("wc_msg_required_fields");
                        }

                        $this->helper->restrictCommentingPerUser($email, 0, $inline_form->post_id);
                        [$new_comment_id, $newComment] = $this->insertComment($new_commentdata);
                        add_comment_meta($new_comment_id, self::META_KEY_FEEDBACK_FORM_ID, $inline_form->id);
                        $args = [
                            "count"      => true,
                            "meta_query" => [
                                [
                                    "key"     => self::META_KEY_FEEDBACK_FORM_ID,
                                    "value"   => $inline_form->id,
                                    "compare" => "=",
                                ],
                            ],
                        ];
                        $this->sendRejectedCommentResponse($newComment, $new_commentdata);
                        if ($newComment->comment_approved === "1" && class_exists("WooCommerce") && get_post_type($inline_form->post_id) === "product") {
                            update_post_meta($inline_form->post_id, "_wc_review_count", get_comments([
                                "count"   => true,
                                "post_id" => $inline_form->post_id
                            ]));
                        }
                        if (apply_filters("wpdiscuz_enable_user_mentioning", $this->options->subscription["enableUserMentioning"]) && $this->options->subscription["sendMailToMentionedUsers"] && ($mentionedUsers = $this->helper->getMentionedUsers($newComment->comment_content))) {
                            $this->helperEmail->sendMailToMentionedUsers($mentionedUsers, $newComment);
                        }
                        $notifiyMe = absint(WpdiscuzHelper::sanitize(INPUT_POST, "wpd_inline_notify_me", FILTER_SANITIZE_NUMBER_INT, 0));
                        if (!$isAnonymous && $notifiyMe) {
                            $noNeedMemberConfirm = ($currentUser->ID && !$this->options->subscription["enableMemberConfirm"]);
                            $noNeedGuestsConfirm = (!$currentUser->ID && !$this->options->subscription["enableGuestsConfirm"]);
                            if ($noNeedMemberConfirm || $noNeedGuestsConfirm) {
                                $this->dbManager->addEmailNotification($new_comment_id, $inline_form->post_id, $email, self::SUBSCRIPTION_COMMENT, 1);
                            } else {
                                $confirmData = $this->dbManager->addEmailNotification($new_comment_id, $inline_form->post_id, $email, self::SUBSCRIPTION_COMMENT);
                                if ($confirmData) {
                                    $this->helperEmail->confirmEmailSender($confirmData["id"], $confirmData["activation_key"], $inline_form->post_id, $email);
                                }
                            }
                        }
                        $response                                      = [];
                        $commentListArgs                               = $this->getCommentListArgs($inline_form->post_id);
                        $response["message"]                           = wp_list_comments($commentListArgs, [$newComment]);
                        $response["newCount"]                          = esc_html(get_comments($args));
                        $response["new_comment_id"]                    = $new_comment_id;
                        $response["notification"]                      = esc_html($this->options->getPhrase("wc_feedback_comment_success"));
                        $response["allCommentsCountNew"]               = get_comments_number($inline_form->post_id);
                        $response["allCommentsCountBeforeThreadsHtml"] = "<span class='wpdtc' title='" . esc_attr($response["allCommentsCountNew"]) . "'>" . esc_html($this->helper->getNumber($response["allCommentsCountNew"])) . "</span> " . esc_html(apply_filters("wpdiscuz_comment_count_phrase", (1 == $response["allCommentsCountNew"] ? $this->form->getHeaderTextSingle() : $this->form->getHeaderTextPlural()), $response["allCommentsCountNew"]));
                        $response["allCommentsCountBubbleHtml"]        = "<span id='wpd-bubble-all-comments-count'" . ($response["allCommentsCountNew"] ? "" : " style='display:none;'") . " title='" . esc_attr($response["allCommentsCountNew"]) . "'>" . esc_html($this->helper->getNumber($response["allCommentsCountNew"])) . "</span>";
                        do_action("wpdiscuz_clean_post_cache", $inline_form->post_id, "inline_comment_posted");
                        do_action("wpdiscuz_clean_post_cache", $inline_form->post_id, "comment_posted");
                        do_action("wpdiscuz_reset_comments_cache", $inline_form->post_id);
                        wp_send_json_success($response);
                    } else {
                        wp_send_json_error("wc_invalid_field");
                    }
                }
            }
        }
        wp_send_json_error("wc_msg_required_fields");
    }

    public function validateRecaptcha($commentdata) {
        if (!current_user_can("moderate_comments")) {
            $postId = WpdiscuzHelper::sanitize(INPUT_POST, "postId", FILTER_SANITIZE_NUMBER_INT, "");
            if (!$postId) {
                global $post;
                if (!empty($post->ID)) {
                    $postId = $post->ID;
                } else if (!empty($commentdata["comment_post_ID"])) {
                    $postId = $commentdata["comment_post_ID"];
                }
            }
            if ($postId && ($post = get_post($postId))) {
                $form = $this->wpdiscuzForm->getForm($postId);
                if ($form->getFormID()) {
                    $currentUser = WpdiscuzHelper::getCurrentUser();
                    if (empty($currentUser->ID) || (!empty($currentUser->ID) && $currentUser->ID != $post->post_author)) {
                        $inlineVerified = wp_verify_nonce(WpdiscuzHelper::sanitize(INPUT_POST, "_wpd_inline_nonce", "FILTER_SANITIZE_STRING"), "wpd_inline_nonce_" . $postId);
                        if (!$inlineVerified) {
                            if (apply_filters("wpdiscuz_verify_recaptcha", true, $commentdata)) {
                                $typesExclude = ["pingback", "trackback"];
                                if (!empty($commentdata["comment_type"]) && in_array($commentdata["comment_type"], $typesExclude)) {
                                    return $commentdata;
                                }
                                $form->initFormFields();
                                $form->validateDefaultCaptcha($currentUser);
                            }
                        }
                    }
                }
            }
        }

        return $commentdata;
    }

    public function validateWebSite($commentdata) {
        $postId = $commentdata["comment_post_ID"];
        if (!$postId) {
            return $commentdata;
        }

        $form = $this->wpdiscuzForm->getForm($postId);
        if ($form->getFormID()) {
            $formFields = $form->getFormFields();
            if (isset($formFields["wc_website"]) && $formFields["wc_website"]["enable"] !== 1) {
                $commentdata["comment_author_url"] = "";
            }
        }

        return $commentdata;
    }

    /**
     * @param $admin_bar WP_Admin_Bar
     * @return void
     */
    public function addToolbarItems($admin_bar) {
        if ($this->isWpdiscuzLoaded && current_user_can("manage_options")) {
            $admin_bar->add_menu([
                "id"    => self::PAGE_WPDISCUZ,
                "title" => "wpDiscuz",
                "href"  => esc_url_raw(admin_url("admin.php?page=" . self::PAGE_WPDISCUZ)),
                "meta"  => [
                    "title"  => "wpDiscuz",
                    "target" => "_blank",
                ],
            ]);
            $admin_bar->add_menu([
                "id"     => self::PAGE_WPDISCUZ . "-child",
                "parent" => self::PAGE_WPDISCUZ,
                "title"  => esc_html__("Dashboard", "wpdiscuz"),
                "href"   => esc_url_raw(admin_url("admin.php?page=" . self::PAGE_WPDISCUZ)),
                "meta"   => [
                    "title"  => esc_html__("Dashboard", "wpdiscuz"),
                    "target" => "_blank",
                ],
            ]);
            $admin_bar->add_menu([
                "id"     => self::PAGE_SETTINGS,
                "parent" => self::PAGE_WPDISCUZ,
                "title"  => esc_html__("Settings", "wpdiscuz"),
                "href"   => esc_url_raw(admin_url("admin.php?page=" . self::PAGE_SETTINGS)),
                "meta"   => [
                    "title"  => esc_html__("Settings", "wpdiscuz"),
                    "target" => "_blank",
                ],
            ]);
            if (!$this->options->general["isUsePoMo"]) {
                $admin_bar->add_menu([
                    "id"     => self::PAGE_PHRASES,
                    "parent" => self::PAGE_WPDISCUZ,
                    "title"  => esc_html__("Phrases", "wpdiscuz"),
                    "href"   => esc_url_raw(admin_url("admin.php?page=" . self::PAGE_PHRASES)),
                    "meta"   => [
                        "title"  => esc_html__("Phrases", "wpdiscuz"),
                        "target" => "_blank",
                    ],
                ]);
            }
            $admin_bar->add_menu([
                "id"     => self::PAGE_TOOLS,
                "parent" => self::PAGE_WPDISCUZ,
                "title"  => esc_html__("Tools", "wpdiscuz"),
                "href"   => esc_url_raw(admin_url("admin.php?page=" . self::PAGE_TOOLS)),
                "meta"   => [
                    "title"  => esc_html__("Tools", "wpdiscuz"),
                    "target" => "_blank",
                ],
            ]);
            $admin_bar->add_menu([
                "id"     => self::PAGE_ADDONS,
                "parent" => self::PAGE_WPDISCUZ,
                "title"  => esc_html__("Addons", "wpdiscuz"),
                "href"   => esc_url_raw(admin_url("admin.php?page=" . self::PAGE_ADDONS)),
                "meta"   => [
                    "title"  => esc_html__("Addons", "wpdiscuz"),
                    "target" => "_blank",
                ],
            ]);
            if ($this->cache->isCacheUsable()) {
                $admin_bar->add_menu([
                    "id"     => "purgeAllCaches",
                    "parent" => self::PAGE_WPDISCUZ,
                    "title"  => esc_html__("Purge All Caches", "wpdiscuz"),
                    "href"   => esc_url_raw(wp_nonce_url(admin_url("admin-post.php?action=purgeAllCaches"), "purgeAllCaches")),
                    "meta"   => [
                        "title" => esc_html__("Purge All Caches", "wpdiscuz"),
                    ],
                ]);
                global $post;
                if (!empty($post->ID)) {
                    $admin_bar->add_menu([
                        "id"     => "purgePostCaches",
                        "parent" => self::PAGE_WPDISCUZ,
                        "title"  => esc_html__("Purge This Url Caches", "wpdiscuz"),
                        "href"   => esc_url_raw(wp_nonce_url(admin_url("admin-post.php?action=purgePostCaches&post_id=" . $post->ID), "purgePostCaches")),
                        "meta"   => [
                            "title" => esc_html__("Purge All Caches", "wpdiscuz"),
                        ],
                    ]);
                }
            }
        }
    }

    /**
     * @return WpdiscuzOptions
     */
    public function getOptions() {
        return $this->options;
    }

    public function wpdiscuzShortcode() {
        global $post;
        $html = "";
        $form = $this->wpdiscuzForm->getForm($post->ID);
        $form->initFormFields();
        if (apply_filters("is_load_wpdiscuz", $form->getFormID() && (comments_open($post) || $post->comment_count) && is_singular() && post_type_supports($post->post_type, "comments"), $post)) {
            ob_start();
            include WPDISCUZ_DIR_PATH . "/themes/default/comment-form.php";
            $html = ob_get_clean();
        } elseif (is_single() || is_page()) {
            if (comments_open() || get_comments_number()) {
                ob_start();
                add_filter('deprecated_file_trigger_error', '__return_false');
                comments_template();
                remove_filter('deprecated_file_trigger_error', '__return_false');
                $html = ob_get_clean();
            }
        }

        return $html;
    }

    public function preRenderCoreCommentsBlock($preRender, $parsedBlock, $block) {
        if ($parsedBlock['blockName'] !== 'core/comments') {
            return $preRender;
        }
        $context = isset($_GET['context']) ? $_GET['context'] : '';
        if ($context === 'edit' && current_user_can('edit_posts')) {
            WP_Block_Supports::$block_to_render = $parsedBlock;
            $result                             = $this->renderBlockWpdiscuz([], '', $block);
            WP_Block_Supports::$block_to_render = null;
            return $result;
        }
        global $post;
        $post_id = isset($block->context['postId']) ? $block->context['postId'] : 0;
        if (!$post_id && !empty($post->ID)) {
            $post_id = $post->ID;
        }
        if (!$post_id) {
            return $preRender;
        }
        $post = get_post($post_id);
        $form = $this->wpdiscuzForm->getForm($post_id);
        $form->initFormFields();
        if (!apply_filters("is_load_wpdiscuz", $form->getFormID() && (comments_open($post) || $post->comment_count) && is_singular() && post_type_supports($post->post_type, "comments"), $post)) {
            return $preRender;
        }
        WP_Block_Supports::$block_to_render = $parsedBlock;
        $result                             = $this->renderBlockWpdiscuz([], '', $block);
        WP_Block_Supports::$block_to_render = null;

        return $result;
    }

    public function wpdiscuzBlockInit() {
        register_block_type(WPDISCUZ_DIR_PATH . "/assets/block", ["render_callback" => [$this, "renderBlockWpdiscuz"]]);
    }

    public function renderBlockWpdiscuz($attributes, $content, $block) {
        global $post;
        $post_id = $block->context['postId'] ?? 0;
        $context = $_GET['context'] ?? '';
        if (!$post_id && !empty($post->ID)) {
            $post_id = $post->ID;
        }
        ob_start();
        if ($context === 'edit' && current_user_can('edit_posts')) {
            $editBlockNotice = wp_kses_post(__('This is just a demo of wpDiscuz comment section.<br>
            Further customization can be done in the Dashboard > wpDiscuz > Settings admin page.<br>
            The comment form layout can be customized in the Dashboard > wpDiscuz > Forms admin page.', 'wpdiscuz'));
            if ($post_id) {
                $post_before = $post;
                $post        = get_post($post_id);
                $form        = $this->wpdiscuzForm->getForm($post_id);
                $form->initFormFields();
                if (!apply_filters("is_load_wpdiscuz", $form->getFormID() && (comments_open($post) || $post->comment_count) && post_type_supports($post->post_type, "comments"), $post)) {
                    echo '<div class="wpdiscuz-edit-bloc-notice block-editor-warning">' . esc_html__('wpDiscuz is not loaded for the following reason.', 'wpdiscuz');
                    if (!post_type_supports($post->post_type, "comments")) {
                        echo '<br>' . esc_html__('The post type doesn\'t support comments.', 'wpdiscuz');
                    } else if (!comments_open($post)) {
                        echo '<br>' . esc_html__('The comments are closed for the post.', 'wpdiscuz');
                    } else {
                        echo '<br>' . esc_html__('The post type is not enabled in the "Display comment form for post types" section.', 'wpdiscuz');
                    }
                    echo '</div>';
                } else {
                    echo '<div class="wpdiscuz-edit-bloc-notice block-editor-warning">' . $editBlockNotice . '</div>';
                    include WPDISCUZ_DIR_PATH . "/themes/default/comment-form.php";
                }
                $post = $post_before;
            } else {
                echo '<div class="wpdiscuz-edit-bloc-notice block-editor-warning">' . $editBlockNotice . '</div>';
                include WPDISCUZ_DIR_PATH . "/themes/default/demo.php";
            }
        } else {
            if ($post_id) {
                $post_before = $post;
                $post        = get_post($post_id);
                setup_postdata($post);
                $form = $this->wpdiscuzForm->getForm($post_id);
                $form->initFormFields();
                if (apply_filters("is_load_wpdiscuz", $form->getFormID() && (comments_open($post) || $post->comment_count) && is_singular() && post_type_supports($post->post_type, "comments"), $post)) {
                    add_filter('deprecated_file_trigger_error', '__return_false');
                    comments_template();
                    remove_filter('deprecated_file_trigger_error', '__return_false');
                }
                $post = $post_before;
            }
        }
        $output            = ob_get_clean();
        $wrapperAttributes = get_block_wrapper_attributes();

        return sprintf('<div %1$s><div>%2$s</div></div>', $wrapperAttributes, $output);
    }

    public function blocksFiles() {
        // Dependencies come from the build manifest: a hard-coded wp-edit-post pulled in
        // wp-editor, which WordPress forbids together with the widgets editor.
        $assetFile = WPDISCUZ_DIR_PATH . '/gutenberg/build/index.asset.php';
        $asset     = file_exists($assetFile) ? include $assetFile : [];
        wp_enqueue_script(
            'wpdiscuz-inline-feedback-button-js',
            WPDISCUZ_DIR_URL . '/gutenberg/build/index.js',
            isset($asset['dependencies']) ? $asset['dependencies'] : ['wp-plugins', 'wp-data', 'wp-block-editor', 'wp-rich-text'],
            isset($asset['version']) ? $asset['version'] : $this->version,
            true
        );
    }

    public static function getVersion() {
        $pluginData = get_file_data(__FILE__, ["Version" => "Version"]);
        return isset($pluginData['Version']) ? $pluginData['Version'] : '7.0.0';
    }

}

require_once WPDISCUZ_DIR_PATH . "/admin/bootstrap.php";
$wpdiscuz = wpDiscuz();
