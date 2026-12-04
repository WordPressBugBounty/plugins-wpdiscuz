<?php

if (!defined("ABSPATH")) {
    exit();
}

class WpdiscuzHelperEmail implements WpDiscuzConstants {

    /**
     * @var WpdiscuzOptions
     */
    private $options;

    /**
     * @var WpdiscuzDBManager
     */
    private $dbManager;

    /**
     * @var WpdiscuzHelper
     */
    private $helper;

    public function __construct($options, $dbManager, $helper) {
        $this->options   = $options;
        $this->dbManager = $dbManager;
        $this->helper    = $helper;
        add_action("wpdiscuz_init", [$this, "addSubscriptionRewriteRule"]);
        add_action("wp_ajax_wpdAddSubscription", [$this, "addSubscription"]);
        add_action("wp_ajax_nopriv_wpdAddSubscription", [$this, "addSubscription"]);
        add_action("wp_ajax_wpdCheckNotificationType", [$this, "checkNotificationType"]);
        add_action("wp_ajax_nopriv_wpdCheckNotificationType", [$this, "checkNotificationType"]);
        add_action("wp_ajax_wpdiscuzDeleteDataWithEmail", [$this, "deleteDataWithEmail"]);
        add_action("wp_ajax_nopriv_wpdiscuzDeleteDataWithEmail", [$this, "deleteDataWithEmail"]);
        add_action("admin_post_nopriv_" . self::ACTION_REQUEST_GUEST_EMAIL, [$this, "requestGuestEmailVerification"]);
        add_action("admin_post_nopriv_" . self::ACTION_VERIFY_GUEST_EMAIL, [$this, "verifyGuestEmail"]);
        add_action("admin_post_nopriv_" . self::ACTION_FORGET_GUEST_DATA, [$this, "forgetGuestData"]);
        foreach ([self::ACTION_REQUEST_GUEST_EMAIL, self::ACTION_VERIFY_GUEST_EMAIL, self::ACTION_FORGET_GUEST_DATA] as $guestAction) {
            add_action("admin_post_" . $guestAction, [$this, "guestEmailActionWhileLoggedIn"]);
        }
        add_action("comment_post", [$this, "notificationFromDashboard"], 10, 2);
        add_action("template_redirect", [$this, "subscriptionRequestsActions"]);
        add_filter("query_vars", [$this, "addQueryVars"]);
    }

    public function requestGuestEmailVerification() {
        if (($_SERVER["REQUEST_METHOD"] ?? "") !== "POST") {
            wp_die(esc_html__("Submit the verification form to request a link.", "wpdiscuz"), "", ["response" => 405]);
        }
        check_admin_referer(self::ACTION_REQUEST_GUEST_EMAIL, "wpdiscuz_guest_email_nonce");
        $this->requireSameOriginPost();
        $email = isset($_POST["email"]) && is_string($_POST["email"]) ? trim(wp_unslash($_POST["email"])) : "";
        if (strlen($email) > 254 || !is_email($email)) {
            wp_die(esc_html__("Enter a valid email address.", "wpdiscuz"), "", ["response" => 400]);
        }
        $postId = isset($_POST["postId"]) && is_scalar($_POST["postId"]) ? absint($_POST["postId"]) : 0;
        if ($this->canSendGuestVerification($email)) {
            $token = bin2hex(random_bytes(32));
            $key   = $this->guestVerificationKey($token);
            if (set_transient($key, ["email" => $email, "post_id" => $postId], 15 * MINUTE_IN_SECONDS)) {
                $url = add_query_arg(["action" => self::ACTION_VERIFY_GUEST_EMAIL, "token" => $token], admin_url("admin-post.php"));
                $message = __("Open this link and confirm your email address to manage your guest subscriptions and other email-based settings. The link expires after 15 minutes.", "wpdiscuz");
                if (!wp_mail($email, __("Confirm your comment email address", "wpdiscuz"), $message . "\n\n" . esc_url_raw($url))) {
                    delete_transient($key);
                }
            }
        }

        $message = esc_html__("If a verification link can be sent, it will arrive by email shortly.", "wpdiscuz");
        $message .= " <a href='" . esc_url($this->guestVerificationReturnUrl($postId)) . "'>" . esc_html__("Return to the site", "wpdiscuz") . "</a>";
        wp_die($message, "", ["response" => 200]);
    }

    private function canSendGuestVerification($email) {
        $salt       = wp_salt("auth");
        $addressKey = "wpdiscuz_mailbox_address_" . hash_hmac("sha256", strtolower($email), $salt);
        $ipKey      = "wpdiscuz_mailbox_ip_" . hash_hmac("sha256", (string)WpdiscuzHelper::getRealIPAddr(), $salt);
        $attempts   = (int)get_transient($ipKey);
        if ($attempts >= 5 || get_transient($addressKey) !== false) {
            return false;
        }
        return set_transient($ipKey, $attempts + 1, 15 * MINUTE_IN_SECONDS)
            && set_transient($addressKey, 1, 5 * MINUTE_IN_SECONDS);
    }

    private function guestVerificationKey($token) {
        if (!is_string($token) || !preg_match('/\A[a-f0-9]{64}\z/', $token)) {
            return "";
        }
        return "wpdiscuz_mailbox_challenge_" . hash_hmac("sha256", $token, wp_salt("auth"));
    }

    public function verifyGuestEmail() {
        nocache_headers();
        header("Referrer-Policy: no-referrer");
        $method = $_SERVER["REQUEST_METHOD"] ?? "";
        $expired = esc_html__("This verification link is invalid or has expired. Request a new link from My Content and Settings.", "wpdiscuz");
        if ($method === "POST") {
            $token = $_POST["token"] ?? "";
            check_admin_referer(self::ACTION_VERIFY_GUEST_EMAIL . "_" . $this->guestVerificationKey($token), "wpdiscuz_guest_confirm_nonce");
            $this->requireSameOriginPost();
        } elseif ($method === "GET") {
            // Opening the link shows the form. Only a same-origin, nonce-checked POST can consume the link.
            $token = $_GET["token"] ?? ""; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The link contains a random, expiring token.
        } else {
            wp_die($expired, "", ["response" => 405]);
        }
        $key = $this->guestVerificationKey($token);
        $challenge = $key ? get_transient($key) : false;
        if (!is_array($challenge) || empty($challenge["email"])) {
            wp_die($expired, "", ["response" => 400]);
        }
        if ($method === "POST") {
            // Only the request that consumes the challenge may issue a session.
            if (!delete_transient($key) || !$this->helper->startGuestMailboxSession($challenge["email"])) {
                wp_die($expired, "", ["response" => 400]);
            }
            wp_safe_redirect($this->guestVerificationReturnUrl($challenge["post_id"]), 303);
            exit;
        }

        $form = "<p>" . sprintf(esc_html__("Confirm %s for guest settings in this browser.", "wpdiscuz"), esc_html($challenge["email"])) . "</p>";
        $form .= "<form method='post' action='" . esc_url(admin_url("admin-post.php")) . "'>";
        $form .= "<input type='hidden' name='action' value='" . esc_attr(self::ACTION_VERIFY_GUEST_EMAIL) . "'>";
        $form .= "<input type='hidden' name='token' value='" . esc_attr($token) . "'>";
        $form .= wp_nonce_field(self::ACTION_VERIFY_GUEST_EMAIL . "_" . $key, "wpdiscuz_guest_confirm_nonce", false, false);
        $form .= "<button type='submit'>" . esc_html__("Confirm email address", "wpdiscuz") . "</button></form>";
        wp_die($form, "", ["response" => 200]);
    }

    public function forgetGuestData() {
        if (($_SERVER["REQUEST_METHOD"] ?? "") !== "POST") {
            wp_die(esc_html__("Submit the guest settings form to clear your cookies.", "wpdiscuz"), "", ["response" => 405]);
        }
        check_admin_referer(self::ACTION_FORGET_GUEST_DATA, "wpdiscuz_forget_guest_nonce");
        $this->requireSameOriginPost();
        $this->helper->forgetGuestData();
        $postId = isset($_POST["postId"]) && is_scalar($_POST["postId"]) ? absint($_POST["postId"]) : 0;
        wp_safe_redirect($this->guestVerificationReturnUrl($postId), 303);
        exit;
    }

    /**
     * Logged-out nonces are the same for every visitor, so the guest forms are also bound to the
     * site: a form posted from another site carries a foreign Origin or Referer and is refused,
     * and so is a post that carries neither header.
     */
    private function requireSameOriginPost() {
        $siteHosts = array_filter([
            strtolower((string)parse_url(home_url(), PHP_URL_HOST)),
            strtolower((string)parse_url(site_url(), PHP_URL_HOST)),
        ]);
        foreach (["HTTP_ORIGIN", "HTTP_REFERER"] as $header) {
            if (empty($_SERVER[$header]) || !is_string($_SERVER[$header])) {
                continue;
            }
            $host = strtolower((string)parse_url($_SERVER[$header], PHP_URL_HOST));
            if ($host !== "" && in_array($host, $siteHosts, true)) {
                return;
            }
            break;
        }
        wp_die(esc_html__("The request did not come from this site.", "wpdiscuz"), "", ["response" => 403]);
    }

    public function guestEmailActionWhileLoggedIn() {
        $message = esc_html__("You are logged in. Guest email settings apply only to visitors without an account; log out to use this link.", "wpdiscuz");
        $message .= " <a href='" . esc_url(home_url("/")) . "'>" . esc_html__("Return to the site", "wpdiscuz") . "</a>";
        wp_die($message, "", ["response" => 403]);
    }

    private function guestVerificationReturnUrl($postId) {
        $post = $postId ? get_post($postId) : null;
        return $post && is_post_publicly_viewable($post) ? get_permalink($post) : home_url("/");
    }

    public function addSubscriptionRewriteRule() {

        $rules = get_option("rewrite_rules", []);
        $regex = "wpdiscuzsubscription/([a-z0-9-]+)[/]?$";
        add_rewrite_rule($regex, 'index.php?wpdiscuzsubscription=$matches[1]', "top");

        if (!isset($rules[$regex])) {
            flush_rewrite_rules();
        }
    }

    public function addQueryVars($query_vars) {

        if (!in_array("wpdiscuzsubscription", $query_vars)) {
            $query_vars[] = "wpdiscuzsubscription";
        }

        return $query_vars;
    }

    /**
     * Handles the /wpdiscuzsubscription/ links, most of them sent by email.
     * A nonce cannot be sent by email, so confirming or cancelling a
     * subscription or a follow is verified by the record ID and its activation
     * key instead, and a delete link only opens a page whose own request
     * checks the nonce. Do not add a nonce check here, it would break them.
     *
     * Runs on `template_redirect` and renders the page itself instead of
     * filtering `template_include`. The request has no post, so the main query
     * is `is_home()`, and page builders that hook `template_include` later
     * (Elementor Pro Theme Builder, priority 11) replaced the template returned
     * from that filter with their blog/archive template: the visitor landed on
     * the blog page and the delete/confirm action was never offered.
     */
    public function subscriptionRequestsActions() {
        global $wpDiscuzSubscriptionMessage, $wpDiscuzSubscriptionKey, $wpDiscuzSubscriptionAction;
        $allowedActions              = [
            "confirm",
            "unsubscribe",
            "follow",
            "bulkmanagement"
        ];
        $allowedDeleteActions        = ["deletecomments", "deletesubscriptions", "deletefollows"];
        $wpDiscuzSubscriptionMessage = "";
        $wpDiscuzSubscriptionKey     = "";
        $wpDiscuzSubscriptionAction  = "";
        $wpDiscuzSubscriptionAction  = get_query_var("wpdiscuzsubscription");

        if (!(in_array($wpDiscuzSubscriptionAction, $allowedActions) || in_array($wpDiscuzSubscriptionAction, $allowedDeleteActions))) {
            return;
        }

        if (isset($_GET["key"]) && in_array($wpDiscuzSubscriptionAction, $allowedDeleteActions)) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Emailed link, verified by its key instead of a nonce.
            $wpDiscuzSubscriptionKey = sanitize_text_field(trim(wp_unslash($_GET["key"]))); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Emailed link, verified by its key instead of a nonce.
        }


        $rateLimitResult = $this->helper->checkRateLimit('subscription_requests', 20, MINUTE_IN_SECONDS);
        if (is_wp_error($rateLimitResult)) {
            $wpDiscuzSubscriptionKey     = "";
            $wpDiscuzSubscriptionMessage = $rateLimitResult->get_error_message();
            $this->loadSubscriptionTemplate();
        }

        if ($wpDiscuzSubscriptionAction === "confirm" && isset($_GET["wpdiscuzConfirmID"]) && isset($_GET["wpdiscuzConfirmKey"]) && isset($_GET["wpDiscuzComfirm"])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Emailed link, verified by its key instead of a nonce.
            $this->dbManager->notificationConfirm(sanitize_text_field(wp_unslash($_GET["wpdiscuzConfirmID"])), sanitize_text_field(wp_unslash($_GET["wpdiscuzConfirmKey"]))); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Emailed link, verified by its key instead of a nonce.
            $wpDiscuzSubscriptionMessage = $this->options->getPhrase("wc_comfirm_success_message");
        } else if ($wpDiscuzSubscriptionAction === "unsubscribe" && isset($_GET["wpdiscuzSubscribeID"]) && isset($_GET["key"])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Emailed link, verified by its key instead of a nonce.
            $this->dbManager->unsubscribe(sanitize_text_field(wp_unslash($_GET["wpdiscuzSubscribeID"])), sanitize_text_field(wp_unslash($_GET["key"]))); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Emailed link, verified by its key instead of a nonce.
            $wpDiscuzSubscriptionMessage = $this->options->getPhrase("wc_unsubscribe_message");
        } else if ($wpDiscuzSubscriptionAction === "deletecomments" && $wpDiscuzSubscriptionKey) {
            $wpDiscuzSubscriptionMessage = __("comments", "wpdiscuz");
        } else if ($wpDiscuzSubscriptionAction === "deletesubscriptions" && $wpDiscuzSubscriptionKey) {
            $wpDiscuzSubscriptionMessage = __("subscriptions", "wpdiscuz");
        } else if ($wpDiscuzSubscriptionAction === "deletefollows" && $wpDiscuzSubscriptionKey) {
            $wpDiscuzSubscriptionMessage = __("follows", "wpdiscuz");
        } else if ($wpDiscuzSubscriptionAction === "follow") {
            if (isset($_GET["wpdiscuzFollowID"]) && isset($_GET["wpdiscuzFollowKey"]) && isset($_GET["wpDiscuzComfirm"])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Emailed link, verified by its key instead of a nonce.
                $wpDiscuzConfirm = (bool) sanitize_text_field(wp_unslash($_GET["wpDiscuzComfirm"])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Emailed link, verified by its key instead of a nonce.
                if ($wpDiscuzConfirm) {
                    $this->dbManager->confirmFollow(sanitize_text_field(wp_unslash($_GET["wpdiscuzFollowID"])), sanitize_text_field(wp_unslash($_GET["wpdiscuzFollowKey"]))); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Emailed link, verified by its key instead of a nonce.
                    $wpDiscuzSubscriptionMessage = $this->options->getPhrase("wc_follow_confirm_success");
                } else {
                    $this->dbManager->cancelFollow(sanitize_text_field(wp_unslash($_GET["wpdiscuzFollowID"])), sanitize_text_field(wp_unslash($_GET["wpdiscuzFollowKey"]))); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Emailed link, verified by its key instead of a nonce.
                    $wpDiscuzSubscriptionMessage = $this->options->getPhrase("wc_follow_cancel_success");
                }
            }
        } else if ($wpDiscuzSubscriptionAction === "bulkmanagement") {
            $wpDiscuzSubscriptionMessage = esc_html__("Something is wrong.", "wpdiscuz");
            if ($this->emailDeleteLinks()) {
                $wpDiscuzSubscriptionMessage = esc_html__("Email sent successfully.", "wpdiscuz");
            }
        } else {
            return;
        }

        $this->loadSubscriptionTemplate();
    }

    /**
     * Includes the subscription page template and stops WordPress from
     * rendering anything else for this request.
     */
    private function loadSubscriptionTemplate() {
        global $wpDiscuzSubscriptionMessage, $wpDiscuzSubscriptionKey, $wpDiscuzSubscriptionAction;
        $template = apply_filters("wpdiscuz_subscription_template_path", WPDISCUZ_DIR_PATH . "/themes/unsubscription.php", $wpDiscuzSubscriptionMessage, $wpDiscuzSubscriptionKey, $wpDiscuzSubscriptionAction);
        if (!$template || !file_exists($template)) {
            return;
        }
        include $template;
        exit;
    }

    public function deleteDataWithEmail() {
        $this->helper->validateNonce();
        $action  = WpdiscuzHelper::sanitize(INPUT_POST, "unsubscription_action", "FILTER_SANITIZE_STRING");
        $key     = WpdiscuzHelper::sanitize(INPUT_POST, "unsubscription_key", "FILTER_SANITIZE_STRING");
        $message = __("Invalid Key or Action.", "wpdiscuz");
        if (!$key || !$action) {
            wp_send_json_error(['message' => $message]);
        }
        $decodedEmail = get_transient(self::TRS_USER_HASH . trim($key));
        if (!$decodedEmail || filter_var($decodedEmail, FILTER_VALIDATE_EMAIL) === false) {
            wp_send_json_error(['message' => $message]);
        }
        if ($action === "deletecomments") {
            $comments = get_comments(["author_email" => $decodedEmail, "status" => "all", "fields" => "ids"]);
            if ($comments) {
                foreach ($comments as $cid) {
                    wp_delete_comment($cid);
                }
            }
            $message = $this->options->getPhrase("wc_comments_are_deleted");
        } else if ($action === "deletesubscriptions") {
            $this->dbManager->unsubscribeByEmail($decodedEmail);
            $message = $this->options->getPhrase("wc_cancel_subs_success");
        } else if ($action === "deletefollows") {
            $this->dbManager->unfollowByEmail($decodedEmail);
            $message = $this->options->getPhrase("wc_cancel_follows_success");
        }
        wp_send_json_success(['message' => $message]);
    }

    private function sendBulkManagementEmail() {
        $this->helper->validateNonce();
        $currentUser = WpdiscuzHelper::getCurrentUser();
        if ($currentUser->exists()) {
            $currentUserEmail = $currentUser->user_email;

            if ($currentUserEmail) {
                $siteUrl           = home_url();
                $blogTitle         = html_entity_decode(get_option("blogname"), ENT_QUOTES);
                $hashValue         = $this->generateUserActionHash($currentUserEmail);
                $deleteCommentsUrl = $siteUrl . "/wpdiscuzsubscription/deletecomments/?key=$hashValue";
                $unsubscribeUrl    = $siteUrl . "/wpdiscuzsubscription/deletesubscriptions/?key=$hashValue";
                $unfollowUrl       = $siteUrl . "/wpdiscuzsubscription/deletefollows/?key=$hashValue";

                $subject = $this->options->getPhrase("wc_user_settings_delete_links");

                $message = str_replace(["[SITE_URL]", "[BLOG_TITLE]", "[DELETE_COMMENTS_URL]"], [
                    $siteUrl,
                    $blogTitle,
                    $deleteCommentsUrl
                ], $this->options->getPhrase("wc_user_settings_delete_all_comments_message"));

                $message .= $this->options->getPhrase("wc_user_settings_delete_all_subscriptions_message");

                if (strpos($message, "[DELETE_SUBSCRIPTIONS_URL]") !== false) {
                    $message = str_replace("[DELETE_SUBSCRIPTIONS_URL]", $unsubscribeUrl, $message);
                }

                $message .= $this->options->getPhrase("wc_user_settings_delete_all_follows_message");

                if (strpos($message, "[DELETE_FOLLOWS_URL]") !== false) {
                    $message = str_replace("[DELETE_FOLLOWS_URL]", $unfollowUrl, $message);
                }

                $this->userActionMail($currentUserEmail, $subject, $message);
            }
        }
    }

    public function emailDeleteLinksAction() {
        $this->emailDeleteLinks();
        wp_die();
    }

    private function emailDeleteLinks() {
        $urlNonce = isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This is the nonce; validateNonce() checks it on the next line.
        $this->helper->validateNonce($urlNonce);
        $currentUser      = WpdiscuzHelper::getCurrentUser();
        $currentUserEmail = "";
        $isGuest          = true;

        if ($currentUser->exists()) {
            $currentUserEmail = $currentUser->user_email;
            $isGuest          = false;
        } else {
            $currentUserEmail = $this->helper->getVerifiedGuestEmail();
        }


        if ($currentUserEmail) {
            $siteUrl           = home_url();
            $blogTitle         = html_entity_decode(get_option("blogname"), ENT_QUOTES);
            $hashValue         = $this->generateUserActionHash($currentUserEmail);
            $deleteCommentsUrl = $siteUrl . "/wpdiscuzsubscription/deletecomments/?key=$hashValue";
            $unsubscribeUrl    = $siteUrl . "/wpdiscuzsubscription/deletesubscriptions/?key=$hashValue";
            $unfollowUrl       = $siteUrl . "/wpdiscuzsubscription/deletefollows/?key=$hashValue";

            $subject = $this->options->getPhrase("wc_user_settings_delete_links");

            $message = str_replace(["[SITE_URL]", "[BLOG_TITLE]", "[DELETE_COMMENTS_URL]"], [
                $siteUrl,
                $blogTitle,
                $deleteCommentsUrl
            ], $this->options->getPhrase("wc_user_settings_delete_all_comments_message"));

            $message .= $this->options->getPhrase("wc_user_settings_delete_all_subscriptions_message");

            if (strpos($message, "[DELETE_SUBSCRIPTIONS_URL]") !== false) {
                $message = str_replace("[DELETE_SUBSCRIPTIONS_URL]", $unsubscribeUrl, $message);
            }

            if (!$isGuest) {
                $message .= $this->options->getPhrase("wc_user_settings_delete_all_follows_message");
            }

            if (strpos($message, "[DELETE_FOLLOWS_URL]") !== false) {
                $message = str_replace("[DELETE_FOLLOWS_URL]", $unfollowUrl, $message);
            }

            return $this->userActionMail($currentUserEmail, $subject, $message);
        }

        return false;
    }

    public function userActionMail($email, $subject, $message) {
        $siteUrl   = get_site_url();
        $blogTitle = get_option("blogname");
        $fromName  = html_entity_decode($blogTitle, ENT_QUOTES);
        $parsedUrl = parse_url($siteUrl);
        $domain    = isset($parsedUrl["host"]) ? WpdiscuzHelper::fixEmailFrom($parsedUrl["host"]) : "";
        $fromEmail = "no-reply@" . $domain;
        $headers[] = "Content-Type: text/html; charset=UTF-8";
        $headers[] = "From: " . $fromName . " <" . $fromEmail . "> \r\n";
        $subject   = html_entity_decode($subject, ENT_QUOTES);
        $message   = html_entity_decode($message, ENT_QUOTES);

        return wp_mail($email, $subject, $message, $headers);
    }

    public function generateUserActionHash($email) {
        $hashedEmail = hash_hmac("sha256", $email, get_option(self::OPTION_SLUG_HASH_KEY));
        $hashKey     = self::TRS_USER_HASH . $hashedEmail;
        $hashExpire  = apply_filters("wpdiscuz_delete_all_content", 3 * DAY_IN_SECONDS);
        set_transient($hashKey, $email, $hashExpire);

        return $hashedEmail;
    }

    /**
     * Handle AJAX add subscription action
     *
     * @security Rate limiting applied to prevent IDOR abuse (max 10 requests/minute)
     * @security-fix CVE-2025-68997 - Added rate limiting before nonce validation
     * @return void Sends JSON response
     * @since 7.6.44
     *
     */
    public function addSubscription() {
        // @security-fix CVE-2025-68997: Rate limiting FIRST - runs regardless of nonce filter settings
        $rateLimitResult = $this->helper->checkRateLimit('subscribe', 10, MINUTE_IN_SECONDS);
        if (is_wp_error($rateLimitResult)) {
            wp_send_json_error($rateLimitResult->get_error_code());
        }

        $this->helper->validateNonce();

        $success            = 0;
        $currentUser        = WpdiscuzHelper::getCurrentUser();
        $subscribeFormNonce = WpdiscuzHelper::sanitize(INPUT_POST, "wpdiscuz_subscribe_form_nonce", "FILTER_SANITIZE_STRING");
        $subscriptionType   = WpdiscuzHelper::sanitize(INPUT_POST, "wpdiscuzSubscriptionType", "FILTER_SANITIZE_STRING");
        $postId             = WpdiscuzHelper::sanitize(INPUT_POST, "postId", FILTER_SANITIZE_NUMBER_INT);
        $post               = get_post($postId);
        WpdiscuzHelper::validatePostAccess($post);
        $showSubscriptionBarAgreement = WpdiscuzHelper::sanitize(INPUT_POST, "show_subscription_agreement", FILTER_SANITIZE_NUMBER_INT);
        $form                         = wpDiscuz()->wpdiscuzForm->getForm($postId);
        if ($currentUser && $currentUser->ID) {
            $email = $currentUser->user_email;
        } else {
            // An apostrophe is valid in an email local part and WordPress
            // slashes $_POST, so "it's@example.com" arrives with a backslash
            // before the quote and the FILTER_VALIDATE_EMAIL check below rejects
            // it. Unslash here: the address is only validated and then handed to
            // $wpdb, which does not unslash for us.
            $email = wp_unslash(WpdiscuzHelper::sanitize(INPUT_POST, "wpdiscuzSubscriptionEmail", "FILTER_SANITIZE_STRING"));
        }
        if (!$currentUser->exists() && $form->isShowSubscriptionBarAgreement() && !$showSubscriptionBarAgreement && ($subscriptionType === WpdiscuzCore::SUBSCRIPTION_POST || $subscriptionType === WpdiscuzCore::SUBSCRIPTION_ALL_COMMENT)) {
            $email = "";
        }
        $addSubscription = apply_filters("wpdiscuz_before_subscription_added", true);
        if ($addSubscription && wp_verify_nonce($subscribeFormNonce, "wpdiscuz_subscribe_form_nonce_action") && $email && filter_var($email, FILTER_VALIDATE_EMAIL) !== false && in_array($subscriptionType, [
                self::SUBSCRIPTION_POST,
                self::SUBSCRIPTION_ALL_COMMENT
            ]) && $postId) {
            $noNeedMemberConfirm = ($currentUser->ID && !$this->options->subscription["enableMemberConfirm"]);
            $noNeedGuestsConfirm = (!$currentUser->ID && !$this->options->subscription["enableGuestsConfirm"]);
            if ($noNeedMemberConfirm || $noNeedGuestsConfirm) {
                $confirmData = $this->dbManager->addEmailNotification($postId, $postId, $email, $subscriptionType, 1);
                if ($confirmData) {
                    $success = 1;
                }
            } else {
                $confirmData = $this->dbManager->hasSubscription($postId, $email);
                if ($confirmData && !intval($confirmData["confirm"])) {
                    $success = $this->confirmEmailSender($confirmData["id"], $confirmData["activation_key"], $postId, $email) ? 1 : -1;
                } else {
                    $confirmData = $this->dbManager->addEmailNotification($postId, $postId, $email, $subscriptionType, 0);
                    if ($confirmData) {
                        $success = $this->confirmEmailSender($confirmData["id"], $confirmData["activation_key"], $postId, $email) ? 1 : -1;
                        if ($success < 0) {
                            $this->dbManager->unsubscribe($confirmData["id"], $confirmData["activation_key"]);
                        }
                    }
                }
            }
        }
        if ($success == -1) {
            wp_send_json_error(esc_html($this->options->getPhrase("wc_unable_sent_email")));
        } else if ($success == 0) {
            wp_send_json_error(esc_html($this->options->getPhrase("wc_subscription_fault")));
        } else {
            $noNeedMemberConfirm = ($currentUser->ID && !$this->options->subscription["enableMemberConfirm"]);
            $noNeedGuestsConfirm = (!$currentUser->ID && !$this->options->subscription["enableGuestsConfirm"]);
            if ($noNeedMemberConfirm || $noNeedGuestsConfirm) {
                wp_send_json_success(esc_html($this->options->getPhrase("wc_subscribe_message")));
            } else {
                wp_send_json_success(esc_html($this->options->getPhrase("wc_confirm_email")));
            }
        }
    }

    public function confirmEmailSender($id, $activationKey, $postId, $email) {
        $confirm_url     = $this->dbManager->confirmLink($id, $activationKey, $postId);
        $unsubscribe_url = $this->dbManager->unsubscribeLink($postId, $email);
        $siteUrl         = get_site_url();
        $blogTitle       = get_option("blogname");
        $postTitle       = get_the_title($postId);

        $search  = ["[SITE_URL]", "[POST_URL]", "[BLOG_TITLE]", "[POST_TITLE]"];
        $replace = [$siteUrl, get_permalink($postId), $blogTitle, $postTitle];

        $subject = $this->options->subscription["emailSubjectSubscriptionConfirmation"];
        $message = wpautop($this->options->subscription["emailContentSubscriptionConfirmation"]);

        $subject = apply_filters("wpdiscuz_confirm_email_subject_pre_replace", $subject, $postId, $email);
        $message = apply_filters("wpdiscuz_confirm_email_content_pre_replace", $message, $postId, $email);

        $subject = str_replace(["[BLOG_TITLE]", "[POST_TITLE]"], [$blogTitle, $postTitle], $subject);
        $message = str_replace($search, $replace, $message);

        if (strpos($message, "[CONFIRM_URL]") === false) {
            $message .= "<br/><br/><a href='$confirm_url'>" . $this->options->getPhrase("wc_confirm_email") . "</a>";
        } else {
            $message = str_replace("[CONFIRM_URL]", $confirm_url, $message);
        }

        if (strpos($message, "[CANCEL_URL]") === false) {
            $message .= "<br/><br/><a href='$unsubscribe_url'>" . $this->options->getPhrase("wc_ignore_subscription") . "</a>";
        } else {
            $message = str_replace("[CANCEL_URL]", $unsubscribe_url, $message);
        }

        $subject = apply_filters("wpdiscuz_confirm_email_subject", $subject, $postId, $email);
        $message = apply_filters("wpdiscuz_confirm_email_content", $message, $postId, $email);

        $headers   = [];
        $fromName  = html_entity_decode($blogTitle, ENT_QUOTES);
        $parsedUrl = parse_url($siteUrl);
        $domain    = isset($parsedUrl["host"]) ? WpdiscuzHelper::fixEmailFrom($parsedUrl["host"]) : "";
        $fromEmail = "no-reply@" . $domain;
        $headers[] = "Content-Type: text/html; charset=UTF-8";
        $headers[] = "From: " . $fromName . " <" . $fromEmail . "> \r\n";
        $subject   = html_entity_decode($subject, ENT_QUOTES);
        $message   = html_entity_decode($message, ENT_QUOTES);

        return wp_mail($email, $subject, $message, $headers);
    }

    /**
     * send email
     */
    public function emailSender($emailData, $commentId, $subject, $message, $subscriptionType) {
        global $wp_rewrite;
        $comment    = get_comment($commentId);
        if (!$comment || !WpdiscuzHelper::isCommentTypeShown($comment)) {
            return;
        }
        $postId     = $comment->comment_post_ID;
        $post       = get_post($postId);
        $postAuthor = get_userdata($post->post_author);

        if (!apply_filters("wpdiscuz_email_notification", true, $emailData, $comment, $subscriptionType)) {
            return;
        }

        if ($emailData["email"] === $postAuthor->user_email && ((get_option("moderation_notify") && $comment->comment_approved !== "1") || (get_option("comments_notify") && $comment->comment_approved === "1"))) {
            return;
        }

        $email = $emailData["email"];

        $unsubscribeUrl = site_url('/wpdiscuzsubscription/unsubscribe/');
        $unsubscribeUrl .= "?wpdiscuzSubscribeID=" . $emailData["id"] . "&key=" . $emailData["activation_key"];

        $siteUrl   = get_site_url();
        $blogTitle = get_option("blogname");
        $postTitle = get_the_title($comment->comment_post_ID);
        if ($subscriptionType === self::SUBSCRIPTION_COMMENT) {
            $parentComment = get_comment($comment->comment_parent);
            $subscriber    = $parentComment && $parentComment->comment_author ? $parentComment->comment_author : $this->options->getPhrase("wc_anonymous");
        } else {
            $user       = get_user_by("email", $email);
            $subscriber = $user && $user->display_name ? $user->display_name : "";
        }

        $subject = apply_filters("wpdiscuz_email_subject_pre_replace", $subject, $comment, $emailData);
        $message = apply_filters("wpdiscuz_email_content_pre_replace", $message, $comment, $emailData);

        $commentAuthor = $comment->comment_author ? $comment->comment_author : $this->options->getPhrase("wc_anonymous");
        $search        = [
            "[SITE_URL]",
            "[POST_URL]",
            "[BLOG_TITLE]",
            "[POST_TITLE]",
            "[SUBSCRIBER_NAME]",
            "[COMMENT_URL]",
            "[COMMENT_AUTHOR]",
            "[COMMENT_CONTENT]"
        ];
        $replace       = [
            $siteUrl,
            urldecode_deep(get_permalink($comment->comment_post_ID)),
            $blogTitle,
            $postTitle,
            $subscriber,
            urldecode_deep(get_comment_link($commentId)),
            $commentAuthor,
            wpautop(strip_shortcodes($comment->comment_content))
        ];

        $subject = str_replace(["[BLOG_TITLE]", "[POST_TITLE]", "[COMMENT_AUTHOR]"], [
            $blogTitle,
            $postTitle,
            $commentAuthor
        ], $subject);
        $message = str_replace($search, $replace, $message);


        if (strpos($message, "[UNSUBSCRIBE_URL]") === false) {
            $message .= "<br/><br/><a href='$unsubscribeUrl'>" . $this->options->getPhrase("wc_unsubscribe") . "</a>";
        } else {
            $message = str_replace("[UNSUBSCRIBE_URL]", $unsubscribeUrl, $message);
        }

        $subject     = apply_filters("wpdiscuz_email_subject", $subject, $comment, $emailData);
        $message     = apply_filters("wpdiscuz_email_content", $message, $comment, $emailData);
        $attachments = apply_filters("wpdiscuz_email_attachments", [], $comment, $postId, $email);

        $headers   = [];
        $fromName  = html_entity_decode($blogTitle, ENT_QUOTES);
        $parsedUrl = parse_url($siteUrl);
        $domain    = isset($parsedUrl["host"]) ? WpdiscuzHelper::fixEmailFrom($parsedUrl["host"]) : "";
        $fromEmail = "no-reply@" . $domain;
        $headers[] = "Content-Type: text/html; charset=UTF-8";
        $headers[] = "From: " . $fromName . " <" . $fromEmail . "> \r\n";
        $subject   = html_entity_decode($subject, ENT_QUOTES);
        $message   = html_entity_decode($message, ENT_QUOTES);
        wp_mail($email, $subject, $message, $headers, $attachments);
    }

    /**
     * Check notification type and send email to post new comments subscribers
     */
    public function checkNotificationType() {
        $this->helper->validateNonce();
        $postId = (int)WpdiscuzHelper::sanitize(INPUT_POST, "postId", FILTER_SANITIZE_NUMBER_INT, 0);;
        $commentId   = (int)WpdiscuzHelper::sanitize(INPUT_POST, "comment_id", FILTER_SANITIZE_NUMBER_INT, 0);
        $email       = isset($_POST["email"]) ? sanitize_email(trim(wp_unslash($_POST["email"]))) : ""; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked by validateNonce() before this runs.
        $isParent    = WpdiscuzHelper::sanitize(INPUT_POST, "isParent", "FILTER_SANITIZE_STRING");
        $currentUser = WpdiscuzHelper::getCurrentUser();
        if ($currentUser && $currentUser->user_email) {
            $email = $currentUser->user_email;
        }

        // ----- POST VALIDATION -----
        $post = get_post($postId);

        if (!($post instanceof WP_Post)) {
            wp_send_json([
                "success" => false,
                "message" => __("Post does not exist", "wpdiscuz"),
                "code"    => "wc_msg_post_not_found",
            ]);
        }

        if (!WpdiscuzHelper::canCurrentUserAccessPost($post)) {
            wp_send_json([
                "success" => false,
                "message" => __("You do not have access to this post", "wpdiscuz"),
                "code"    => "wc_msg_post_no_access"
            ]);
        }

        // ----- COMMENT VALIDATION -----
        $comment   = get_comment($commentId);
        $commentIp = WpdiscuzHelper::getRealIPAddr();

        if (!($comment instanceof WP_Comment) || !WpdiscuzHelper::isCommentTypeShown($comment)) {
            wp_send_json([
                "success" => false,
                "message" => __("The comment does not exist", "wpdiscuz"),
                "code"    => "wc_msg_comment_not_found"
            ]);
        }

        if ((int)$comment->comment_post_ID !== $postId) {
            wp_send_json([
                "success" => false,
                "message" => __("The comment does not belong to this post", "wpdiscuz"),
                "code"    => "wc_msg_comment_wrong_post"
            ]);
        }

        if ($comment->comment_approved !== "1") {
            wp_send_json([
                "success" => false,
                "message" => __("The comment is not publicly accessible", "wpdiscuz"),
                "code"    => "wc_msg_comment_is_not_accessible"
            ]);
        }

        if ($comment->comment_author_email !== $email) {
            wp_send_json([
                "success" => false,
                "message" => __("Email does not match comment author", "wpdiscuz"),
                "code"    => "wc_msg_email_mismatch"
            ]);
        }

        if ($comment->comment_author_IP !== $commentIp) {
            wp_send_json([
                "success" => false,
                "message" => __("IP does not match comment author", "wpdiscuz"),
                "code"    => "wc_msg_ip_mismatch"
            ]);
        }

        if (apply_filters("wpdiscuz_enable_user_mentioning", $this->options->subscription["enableUserMentioning"]) && $this->options->subscription["sendMailToMentionedUsers"] && ($mentionedUsers = $this->helper->getMentionedUsers($comment->comment_content))) {
            $this->sendMailToMentionedUsers($mentionedUsers, $comment);
        }
        do_action("wpdiscuz_before_sending_emails", $commentId, $comment);
        $this->notifyPostSubscribers($postId, $commentId, $email);
        $this->notifyFollowers($postId, $commentId, $email);
        if (!$isParent) {
            $parentCommentId    = $comment->comment_parent;
            $parentComment      = get_comment($parentCommentId);
            $parentCommentEmail = $parentComment->comment_author_email;
            $this->notifyAllCommentSubscribers($postId, $commentId, $email);
            if ($parentCommentEmail !== $email) {
                $this->notifyCommentSubscribers($parentCommentId, $comment->comment_ID, $email);
            }
        }

        wp_die();
    }

    /**
     * Send notifications for new comments on the post (including replies)
     *
     * @param $postId      int
     * @param $commentId   int
     * @param $email       string
     */
    public function notifyPostSubscribers($postId, $commentId, $email) {
        $emailsArray = $this->dbManager->getPostNewCommentNotification($postId, $email);
        $subject     = $this->options->subscription["emailSubjectPostComment"];
        $message     = wpautop($this->options->subscription["emailContentPostComment"]);

        if (!$emailsArray || !is_array($emailsArray)) {
            return;
        }

        foreach ($emailsArray as $k => $eRow) {
            $subscriberUserId = $eRow["id"];
            $subscriberEmail  = $eRow["email"];
            $this->emailSender($eRow, $commentId, $subject, $message, self::SUBSCRIPTION_POST);
            do_action("wpdiscuz_notify_post_subscribers", $postId, $commentId, $subscriberUserId, $subscriberEmail);
        }
    }

    /**
     * Send notifications for new comments on the post (including replies)
     *
     * @param $postId           int
     * @param $newCommentId     int
     * @param $email            string
     */
    public function notifyAllCommentSubscribers($postId, $newCommentId, $email) {
        $emailsArray = $this->dbManager->getAllNewCommentNotification($postId, $email);
        $subject     = $this->options->subscription["emailSubjectAllCommentReply"];
        $message     = wpautop($this->options->subscription["emailContentAllCommentReply"]);

        if (!$emailsArray || !is_array($emailsArray)) {
            return;
        }

        $helperOptimization = wpDiscuzHelperOptimization();

        foreach ($emailsArray as $k => $eRow) {
            $subscriberUserId = $eRow["id"];
            $subscriberEmail  = $eRow["email"];

            $args = [
                "post_id"      => $postId,
                "status"       => "approve",
                "author_email" => $subscriberEmail,
                "fields"       => "ids",
            ];

            /**
             * @var $subscriberComments WP_Comment[]
             */
            $subscriberComments = get_comments($args);

            if (!$subscriberComments || !is_array($subscriberComments)) {
                continue;
            }

            $tree       = [];
            $tree       = $helperOptimization->getCommentParentsTree($newCommentId, $tree);
            $tree       = array_diff($tree, [$newCommentId]);
            $hasReplies = array_intersect($subscriberComments, $tree);

            if (empty($hasReplies)) {
                continue;
            }

            $this->emailSender($eRow, $newCommentId, $subject, $message, self::SUBSCRIPTION_ALL_COMMENT);
            do_action("wpdiscuz_notify_all_comment_subscribers", $postId, $newCommentId, $subscriberUserId, $subscriberEmail);
        }
    }

    /**
     * Send notifications for new replies to an individual comment
     * (includes all replies)
     *
     * @param $parentCommentId    int
     * @param $newCommentId       int
     * @param $email              string  email address to exclude (the comment author email)
     */
    public function notifyCommentSubscribers($parentCommentId, $newCommentId, $email) {
        $emailsArray = $this->dbManager->getNewReplyNotification($parentCommentId, $email);
        $subject     = $this->options->subscription["emailSubjectCommentReply"];
        $message     = wpautop($this->options->subscription["emailContentCommentReply"]);

        if (!$emailsArray || !is_array($emailsArray)) {
            return;
        }

        foreach ($emailsArray as $k => $eRow) {
            $subscriberUserId = $eRow["id"];
            $subscriberEmail  = $eRow["email"];
            $this->emailSender($eRow, $newCommentId, $subject, $message, self::SUBSCRIPTION_COMMENT);
            do_action("wpdiscuz_notify_comment_subscribers", $parentCommentId, $newCommentId, $subscriberUserId, $subscriberEmail);
        }
    }

    /**
     * When a comment is approved from the admin comments.php or posts.php... notify the subscribers
     *
     * @param $commentId       int
     * @param $approved        bool
     */
    public function notificationFromDashboard($commentId, $approved) {
        $wpdiscuz         = wpDiscuz();
        $referer          = isset($_SERVER["HTTP_REFERER"]) ? esc_url_raw(wp_unslash($_SERVER["HTTP_REFERER"])) : "";
        $comment          = get_comment($commentId);
        $commentsPage     = strpos($referer, "edit-comments.php") !== false;
        $postCommentsPage = (strpos($referer, "post.php") !== false) && (strpos($referer, "action=edit") !== false);
        $isLoadWpdiscuz   = false;
        $post             = get_post($comment->comment_post_ID);
        if ($post && is_object($post)) {
            $form           = $wpdiscuz->wpdiscuzForm->getForm($post->ID);
            $isLoadWpdiscuz = $form->getFormID() && (comments_open($post) || $post->comment_count) && post_type_supports($post->post_type, "comments");
        }
        if ($approved == 1 && ($commentsPage || $postCommentsPage) && $comment && $isLoadWpdiscuz) {
            $postId        = $comment->comment_post_ID;
            $email         = $comment->comment_author_email;
            $parentComment = $comment->comment_parent ? get_comment($comment->comment_parent) : 0;
            if (apply_filters("wpdiscuz_enable_user_mentioning", $this->options->subscription["enableUserMentioning"]) && $this->options->subscription["sendMailToMentionedUsers"] && ($mentionedUsers = $this->helper->getMentionedUsers($comment->comment_content))) {
                $this->sendMailToMentionedUsers($mentionedUsers, $comment);
            }
            do_action("wpdiscuz_before_sending_emails", $commentId, $comment);
            $this->notifyPostSubscribers($postId, $commentId, $email);
            if ($parentComment) {
                $parentCommentEmail = $parentComment->comment_author_email;
                $this->notifyAllCommentSubscribers($postId, $commentId, $email);
                if ($parentCommentEmail !== $email) {
                    $this->notifyCommentSubscribers($parentComment->comment_ID, $commentId, $email);
                }
            }
        }
    }

    /**
     * When a comment is approved (after being held for moderation)... notify the author
     *
     * @param $comment  WP_Comment
     */
    public function notifyOnApproving($comment) {
        if ($comment && WpdiscuzHelper::isCommentTypeShown($comment)) {
            $wpdiscuz       = wpDiscuz();
            $isLoadWpdiscuz = false;
            $post           = get_post($comment->comment_post_ID);
            $postId         = $comment->comment_post_ID;
            if ($post && is_object($post)) {
                $postId         = $post->ID;
                $form           = $wpdiscuz->wpdiscuzForm->getForm($post->ID);
                $isLoadWpdiscuz = $form->getFormID() && (comments_open($post) || $post->comment_count) && post_type_supports($post->post_type, "comments");
            }
            if ($isLoadWpdiscuz) {
                $user = $comment->user_id ? get_userdata($comment->user_id) : null;
                if ($user) {
                    $email = $user->user_email;
                } else {
                    $email = $comment->comment_author_email;
                }
                if (apply_filters("wpdiscuz_send_email_on_approving", true, $email, $comment)) {

                    $siteUrl   = get_site_url();
                    $blogTitle = get_option("blogname");
                    $postTitle = get_the_title($comment->comment_post_ID);
                    $search    = [
                        "[SITE_URL]",
                        "[POST_URL]",
                        "[BLOG_TITLE]",
                        "[POST_TITLE]",
                        "[COMMENT_URL]",
                        "[COMMENT_AUTHOR]",
                        "[COMMENT_CONTENT]"
                    ];
                    $replace   = [
                        $siteUrl,
                        urldecode_deep(get_permalink($comment->comment_post_ID)),
                        $blogTitle,
                        $postTitle,
                        urldecode_deep(get_comment_link($comment->comment_ID)),
                        $comment->comment_author,
                        wpautop(strip_shortcodes($comment->comment_content))
                    ];

                    $subject = $this->options->subscription["emailSubjectCommentApproved"];
                    $message = wpautop($this->options->subscription["emailContentCommentApproved"]);

                    $subject = apply_filters("wpdiscuz_comment_approved_email_subject_pre_replace", $subject, $postId, $email);
                    $message = apply_filters("wpdiscuz_comment_approved_email_content_pre_replace", $message, $postId, $email);

                    $subject = str_replace(["[BLOG_TITLE]", "[POST_TITLE]", "[COMMENT_AUTHOR]"], [
                        $blogTitle,
                        $postTitle,
                        $comment->comment_author
                    ], $subject);
                    $message = str_replace($search, $replace, $message);

                    $subject     = apply_filters("wpdiscuz_comment_approved_email_subject", $subject, $postId, $email);
                    $message     = apply_filters("wpdiscuz_comment_approved_email_content", $message, $postId, $email);
                    $attachments = apply_filters("wpdiscuz_approved_email_attachments", [], $comment, $postId, $email);

                    $headers   = [];
                    $fromName  = html_entity_decode($blogTitle, ENT_QUOTES);
                    $parsedUrl = parse_url($siteUrl);
                    $domain    = isset($parsedUrl["host"]) ? WpdiscuzHelper::fixEmailFrom($parsedUrl["host"]) : "";
                    $fromEmail = "no-reply@" . $domain;
                    $headers[] = "Content-Type: text/html; charset=UTF-8";
                    $headers[] = "From: " . $fromName . " <" . $fromEmail . "> \r\n";
                    $subject   = html_entity_decode($subject, ENT_QUOTES);
                    $message   = html_entity_decode($message, ENT_QUOTES);
                    wp_mail($email, $subject, $message, $headers, $attachments);
                }
            }
        }
    }

    public function followConfirmEmail($postId, $id, $key, $email) {
        $confirmUrl = $this->dbManager->followConfirmLink($id, $key);
        $cancelUrl  = $this->dbManager->followCancelLink($id, $key);
        $siteUrl    = get_site_url();
        $blogTitle  = get_option("blogname");
        $postTitle  = get_the_title($postId);
        $search     = ["[SITE_URL]", "[POST_URL]", "[BLOG_TITLE]", "[POST_TITLE]"];
        $replace    = [$siteUrl, urldecode_deep(get_permalink($postId)), $blogTitle, $postTitle];

        $subject = $this->options->subscription["emailSubjectFollowConfirmation"];
        $message = wpautop($this->options->subscription["emailContentFollowConfirmation"]);

        $subject = apply_filters("wpdiscuz_follow_confirm_email_subject_pre_replace", $subject, $postId, $email);
        $message = apply_filters("wpdiscuz_follow_confirm_email_content_pre_replace", $message, $postId, $email);

        $subject = str_replace(["[BLOG_TITLE]", "[POST_TITLE]"], [$blogTitle, $postTitle], $subject);
        $message = str_replace($search, $replace, $message);

        if (strpos($message, "[CONFIRM_URL]") === false) {
            $message .= "<br/><br/><a href='$confirmUrl'>" . $this->options->getPhrase("wc_follow_confirm") . "</a>";
        } else {
            $message = str_replace("[CONFIRM_URL]", $confirmUrl, $message);
        }

        if (strpos($message, "[CANCEL_URL]") === false) {
            $message .= "<br/><br/><a href='$cancelUrl'>" . $this->options->getPhrase("wc_follow_cancel") . "</a>";
        } else {
            $message = str_replace("[CANCEL_URL]", $cancelUrl, $message);
        }

        $subject = apply_filters("wpdiscuz_follow_confirm_email_subject", $subject, $postId, $email);
        $message = apply_filters("wpdiscuz_follow_confirm_email_content", $message, $postId, $email);

        $headers   = [];
        $fromName  = html_entity_decode($blogTitle, ENT_QUOTES);
        $parsedUrl = parse_url($siteUrl);
        $domain    = isset($parsedUrl["host"]) ? WpdiscuzHelper::fixEmailFrom($parsedUrl["host"]) : "";
        $fromEmail = "no-reply@" . $domain;
        $headers[] = "Content-Type: text/html; charset=UTF-8";
        $headers[] = "From: " . $fromName . " <" . $fromEmail . "> \r\n";
        $subject   = html_entity_decode($subject, ENT_QUOTES);
        $message   = html_entity_decode($message, ENT_QUOTES);

        return wp_mail($email, $subject, $message, $headers);
    }

    public function notifyFollowers($postId, $commentId, $email) {
        $comment          = get_comment($commentId);
        if (!$comment || !WpdiscuzHelper::isCommentTypeShown($comment)) {
            return;
        }
        $followersData    = $this->dbManager->getUserFollowers($email);
        $post             = get_post($comment->comment_post_ID);
        $postAuthor       = get_userdata($post->post_author);
        $moderationNotify = get_option("moderation_notify");
        $commentsNotify   = get_option("comments_notify");

        $siteUrl    = get_site_url();
        $blogTitle  = get_option("blogname");
        $postTitle  = get_the_title($post);
        $postUrl    = urldecode_deep(get_permalink($post));
        $commentUrl = urldecode_deep(get_comment_link($comment));

        $subject = $this->options->subscription["emailSubjectFollowComment"];
        $message = wpautop($this->options->subscription["emailContentFollowComment"]);

        $subject = apply_filters("wpdiscuz_follow_email_subject_pre_replace", $subject, $postId, $email);
        $message = apply_filters("wpdiscuz_follow_email_content_pre_replace", $message, $postId, $email);

        $search  = ["[SITE_URL]", "[POST_URL]", "[BLOG_TITLE]", "[POST_TITLE]", "[COMMENT_URL]", "[COMMENT_CONTENT]"];
        $replace = [$siteUrl, $postUrl, $blogTitle, $postTitle, $commentUrl, wpautop($comment->comment_content)];

        $subject = str_replace(["[BLOG_TITLE]", "[POST_TITLE]"], [$blogTitle, $postTitle], $subject);
        $message = str_replace($search, $replace, $message);

        $subject     = apply_filters("wpdiscuz_follow_email_subject", $subject, $postId, $email);
        $message     = apply_filters("wpdiscuz_follow_email_content", $message, $postId, $email);
        $attachments = apply_filters("wpdiscuz_follow_email_attachments", [], $comment, $postId, $email);

        $fromName  = html_entity_decode($blogTitle, ENT_QUOTES);
        $parsedUrl = parse_url($siteUrl);
        $domain    = isset($parsedUrl["host"]) ? WpdiscuzHelper::fixEmailFrom($parsedUrl["host"]) : "";
        $fromEmail = "no-reply@" . $domain;
        $data      = [
            "site_url"     => $siteUrl,
            "blog_title"   => $blogTitle,
            "from_name"    => $fromName,
            "from_email"   => $fromEmail,
            "content_type" => "text/html",
        ];

        foreach ($followersData as $k => $followerData) {
            if (($followerData["follower_email"] === $postAuthor->user_email) && (($moderationNotify && $comment->comment_approved === "0") || ($commentsNotify && $comment->comment_approved === "1"))) {
                return;
            }
            $subject = str_replace(["[COMMENT_AUTHOR]"], [$followerData["user_name"]], $subject);
            $body    = str_replace(["[COMMENT_AUTHOR]", "[FOLLOWER_NAME]"], [
                $followerData["user_name"],
                $followerData["follower_name"]
            ], $message);
            $this->emailToFollower($followerData, $comment, $subject, $body, $data, $attachments);
            do_action("wpdiscuz_notify_followers", $comment, $followerData);
        }
    }

    private function emailToFollower($followerData, $comment, $subject, $message, $data, $attachments) {

        if (!apply_filters("wpdiscuz_follow_email_notification", true, $followerData, $comment)) {
            return;
        }

        $cancelLink = home_url("/wpdiscuzsubscription/follow/") . "?wpdiscuzFollowID={$followerData["id"]}&wpdiscuzFollowKey={$followerData["activation_key"]}&wpDiscuzComfirm=0";
        if (strpos($message, "[CANCEL_URL]") === false) {
            $message .= "<br/><br/><a href='$cancelLink'>" . esc_html__("Unfollow", "wpdiscuz") . "</a>";
        } else {
            $message = str_replace("[CANCEL_URL]", $cancelLink, $message);
        }
        $headers         = [];
        $mailContentType = $data["content_type"];
        $headers[]       = "Content-Type:  $mailContentType; charset=UTF-8";
        $headers[]       = "From: " . $data["from_name"] . " <" . $data["from_email"] . "> \r\n";
        $subject         = html_entity_decode($subject, ENT_QUOTES);
        $message         = html_entity_decode($message, ENT_QUOTES);
        wp_mail($followerData["follower_email"], $subject, $message, $headers, $attachments);

    }

    public function sendMailToMentionedUsers($users, $comment) {
        $post   = get_post($comment->comment_post_ID);
        $postId = $post->ID;

        $parsedUrl = parse_url(get_site_url());
        $domain    = isset($parsedUrl["host"]) ? WpdiscuzHelper::fixEmailFrom($parsedUrl["host"]) : "";
        $fromEmail = "no-reply@" . $domain;
        $fromName  = html_entity_decode(get_option("blogname"), ENT_QUOTES);
        $headers[] = "Content-Type: text/html; charset=UTF-8";
        $headers[] = "From: " . $fromName . " <" . $fromEmail . "> \r\n";

        $siteUrl       = get_site_url();
        $blogTitle     = get_option("blogname");
        $postTitle     = get_the_title($post);
        $postUrl       = urldecode_deep(get_permalink($post));
        $commentUrl    = urldecode_deep(get_comment_link($comment));
        $commentAuthor = $comment->comment_author;

        $subject = $this->options->subscription["emailSubjectUserMentioned"];
        $message = wpautop($this->options->subscription["emailContentUserMentioned"]);

        $subject = apply_filters("wpdiscuz_mentioned_user_email_subject_pre_replace", $subject, $postId);
        $message = apply_filters("wpdiscuz_mentioned_user_email_content_pre_replace", $message, $postId);

        $subject = str_replace(["[BLOG_TITLE]", "[POST_TITLE]"], [$blogTitle, $postTitle], $subject);
//$message = wpautop($this->options->subscription["emailContentUserMentioned"]);

        $search  = [
            "[SITE_URL]",
            "[POST_URL]",
            "[BLOG_TITLE]",
            "[POST_TITLE]",
            "[MENTIONED_USER_NAME]",
            "[COMMENT_URL]",
            "[COMMENT_AUTHOR]"
        ];
        $replace = [$siteUrl, $postUrl, $blogTitle, $postTitle, "", $commentUrl, $commentAuthor];

        foreach ($users as $k => $user) {
            if ($user["email"] !== $comment->comment_author_email) {
                if (apply_filters("wpducm_mail_to_mentioned_user", true, $user, $comment)) {
                    $email      = $user["email"];
                    $replace[4] = $user["name"];
                    $message    = str_replace($search, $replace, $message);

                    $subject = apply_filters("wpdiscuz_mentioned_user_mail_subject", $subject, $user, $comment);
                    $message = apply_filters("wpdiscuz_mentioned_user_mail_body", $message, $user, $comment);

                    $subject     = apply_filters("wpdiscuz_mentioned_user_email_subject", $subject, $postId);
                    $message     = apply_filters("wpdiscuz_mentioned_user_email_content", $message, $postId);
                    $attachments = apply_filters("wpdiscuz_mentioned_email_attachments", [], $comment, $postId, $email);

                    if ($subject && $message) {
                        wp_mail($email, $subject, $message, $headers, $attachments);
                    }
                }
            }
        }
    }

}
