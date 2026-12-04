<?php
if (!defined("ABSPATH")) {
    exit();
}
$formUrl = admin_url("admin-post.php");
?>
<?php if ($currentUserEmail) { ?>
    <p><?php echo sprintf(esc_html__("Verified email: %s", "wpdiscuz"), esc_html($currentUserEmail)); ?></p>
<?php } else { ?>
    <form method="post" action="<?php echo esc_url($formUrl); ?>">
        <p><?php esc_html_e("Confirm your email address to see your subscriptions and manage your email-based settings.", "wpdiscuz"); ?></p>
        <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION_REQUEST_GUEST_EMAIL); ?>">
        <input type="hidden" name="postId" value="<?php echo esc_attr($postId); ?>">
        <?php wp_nonce_field(self::ACTION_REQUEST_GUEST_EMAIL, "wpdiscuz_guest_email_nonce", false); ?>
        <label for="wpdiscuz-guest-email"><?php esc_html_e("Email address", "wpdiscuz"); ?></label>
        <input id="wpdiscuz-guest-email" type="email" name="email" value="<?php echo esc_attr($prefillEmail); ?>" maxlength="254" autocomplete="email" required>
        <button type="submit"><?php esc_html_e("Send verification link", "wpdiscuz"); ?></button>
    </form>
<?php } ?>
<?php if ($hasGuestData) { ?>
    <form method="post" action="<?php echo esc_url($formUrl); ?>" class="wpd-user-settings-button-wrap">
        <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION_FORGET_GUEST_DATA); ?>">
        <input type="hidden" name="postId" value="<?php echo esc_attr($postId); ?>">
        <?php wp_nonce_field(self::ACTION_FORGET_GUEST_DATA, "wpdiscuz_forget_guest_nonce", false); ?>
        <button type="submit" class="wpd-user-settings-button"><?php echo esc_html($this->options->getPhrase("wc_user_settings_clear_cookie")); ?></button>
    </form>
<?php } ?>
