<?php
if (!defined("ABSPATH")) {
    exit();
}

$action        = isset($_POST["action"]) ? sanitize_text_field(wp_unslash($_POST["action"])) : ""; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Included by getActivityPage() after validateNonce().
$currentUser   = self::getCurrentUser();
$currentUserId = (int)$currentUser->ID;
$args          = $this->getActivityCommentScope($currentUserId);

if ($action && $args) {
    $page         = isset($_POST["page"]) ? max(0, (int)$_POST["page"]) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Included by getActivityPage() after validateNonce().
    $lrItemsCount = 3;
    $perPage      = apply_filters("wpdiscuz_content_per_page", 3);
    $args        += ["number" => $perPage, "status" => "all", "offset" => $page * $perPage];
    $items        = get_comments($args);
    if ($items && is_array($items)) {
        $args["number"] = null;
        $args["offset"] = 0;
        $args["count"]  = true;
        $allComments    = get_comments($args);
        $pCount         = (int)($allComments / $perPage);
        $pageCount      = ($allComments % $perPage == 0) ? $pCount : $pCount + 1;
        foreach ($items as $k => $item) {
            include WPDISCUZ_DIR_PATH . "/utils/layouts/activity/item.php";
        }
        include WPDISCUZ_DIR_PATH . "/utils/layouts/pagination.php";
        ?>
        <input type="hidden" class="wpd-page-number" value="<?php echo esc_attr($page); ?>"/>
    <?php } else { ?>
        <div class='wpd-item'><?php echo esc_html($this->options->getPhrase("wc_user_settings_no_data")); ?></div>
        <?php
    }
} else {
    ?>
    <div class='wpd-item'><?php echo esc_html($this->options->getPhrase("wc_user_settings_no_data")); ?></div>
    <?php
}

