<?php

if (!defined("ABSPATH")) {
    exit();
}

$wpdrImgBase   = plugins_url("wpdiscuz") . "/options/pro-teasers/assets/img/reactions/";
$wpdrReactions = [
    ["key" => "like", "label" => "Like", "vote" => 1],
    ["key" => "love", "label" => "Love", "vote" => 1],
    ["key" => "haha", "label" => "Haha", "vote" => 1],
    ["key" => "wow", "label" => "Wow", "vote" => 1],
    ["key" => "sad", "label" => "Sad", "vote" => 1],
    ["key" => "angry", "label" => "Angry", "vote" => 1],
    ["key" => "dislike", "label" => "Dislike", "vote" => -1],
];
$wpdrPhrases   = [
    "wpdr_react"            => __("React", "wpdiscuz"),
    "wpdr_who_reacted"      => __("Reactions", "wpdiscuz"),
    "wpdr_all"              => __("All", "wpdiscuz"),
    /* translators: %s: number of guests */
    "wpdr_guests"           => __("and %s guests", "wpdiscuz"),
    "wpdr_guest"            => __("and 1 guest", "wpdiscuz"),
    "wpdr_load_more"        => __("Load more", "wpdiscuz"),
    "wpdr_close"            => __("Close", "wpdiscuz"),
    "wpdr_no_reactions"     => __("No reactions yet", "wpdiscuz"),
    "wpdr_invalid_reaction" => __("This reaction is not available", "wpdiscuz"),
    "wpdr_error"            => __("Something went wrong, please try again", "wpdiscuz"),
    /* translators: %s: name of the reaction */
    "wpdr_you_reacted"      => __("You reacted %s", "wpdiscuz"),
    "wpdr_reaction_removed" => __("Reaction removed", "wpdiscuz"),
];

?>
<div class="wpd-pro-teaser-wrap">

    <div class="wpd-pro-teaser-header">
        <span class="wpd-pro-teaser-title">
            <span class="dashicons dashicons-heart"></span>
            <?php esc_html_e("Reactions Addon Settings", "wpdiscuz"); ?>
            <span class="wpd-pro-badge"><?php esc_html_e("PRO", "wpdiscuz"); ?></span>
        </span>
        <span class="wpd-pro-teaser-header-right">
            <span class="wpd-pro-toggle-icon">&#9650;</span>
        </span>
    </div>

    <div class="wpd-pro-teaser-body">

        <!-- Intro -->
        <div class="wpd-opt-row">
            <div class="wpd-opt-intro">
                <?php esc_html_e("Replaces the like and dislike buttons with one reaction button: a click sets the default reaction, and hovering or a long press opens the reaction picker. Each comment shows its top reactions with a total, and a popup lists who reacted. Every reaction still counts as a like or dislike vote, so sorting, ratings and integrations keep working, and existing likes and dislikes show up as reactions right away.", "wpdiscuz"); ?>
            </div>
        </div>

        <!-- Option start: reactions -->
        <div class="wpd-opt-row" data-wpd-opt="reactions">
            <div class="wpd-opt-input" style="width: calc(100% - 40px);">
                <h2 style="margin-bottom: 0; font-size: 15px; color: #555;"><?php esc_html_e("Reactions", "wpdiscuz"); ?></h2>
                <p class="wpd-desc"><?php esc_html_e("Drag to reorder: the first enabled reaction is set by a simple click/tap on the button. Likes and dislikes made before this addon was installed always show as the reactions with the keys \"like\" and \"dislike\" (rename them freely; delete them and those votes leave the counters). Disabled reactions are hidden from the picker but existing reactions of that type keep showing. Deleting a reaction converts its existing reactions to the first one. A reaction marked \"Counts as -1\" is a dislike for wpDiscuz: sorting, ratings and integrations see a -1 vote.", "wpdiscuz"); ?></p>
                <hr/>
                <table class="wp-list-table widefat striped">
                    <thead>
                        <tr>
                            <th scope="col"><?php esc_html_e("Image", "wpdiscuz"); ?></th>
                            <th scope="col"><?php esc_html_e("Key", "wpdiscuz"); ?></th>
                            <th scope="col"><?php esc_html_e("Label", "wpdiscuz"); ?></th>
                            <th scope="col"><?php esc_html_e("Enabled", "wpdiscuz"); ?></th>
                            <th scope="col"><?php esc_html_e("Counts as -1", "wpdiscuz"); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($wpdrReactions as $wpdrReaction) : ?>
                        <tr>
                            <td><img src="<?php echo esc_url($wpdrImgBase . $wpdrReaction["key"] . ".svg"); ?>" alt="" width="32" height="32"/></td>
                            <td><input type="text" disabled value="<?php echo esc_attr($wpdrReaction["key"]); ?>" class="wpd-teaser-input"/></td>
                            <td><input type="text" disabled value="<?php echo esc_attr($wpdrReaction["label"]); ?>" class="wpd-teaser-input"/></td>
                            <td><input type="checkbox" disabled value="1" checked/></td>
                            <td><input type="checkbox" disabled value="-1"<?php echo $wpdrReaction["vote"] === -1 ? " checked" : ""; ?>/></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <p><button type="button" class="button" disabled><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span><?php esc_html_e("Add reaction", "wpdiscuz"); ?></button></p>
            </div>
        </div>
        <!-- Option end -->

        <!-- Option start: popupPerPage -->
        <div class="wpd-opt-row" data-wpd-opt="popupPerPage">
            <div class="wpd-opt-name">
                <label for="wpdr-pro-popupPerPage"><?php esc_html_e("Users per page in the \"who reacted\" popup", "wpdiscuz"); ?></label>
            </div>
            <div class="wpd-opt-input">
                <input type="number" disabled value="20" min="1" id="wpdr-pro-popupPerPage" class="wpd-num-input-sm"/>
            </div>
        </div>
        <!-- Option end -->

        <!-- Option start: popupAvatars -->
        <div class="wpd-opt-row" data-wpd-opt="popupAvatars">
            <div class="wpd-opt-name">
                <label for="wpdr-pro-popupAvatars"><?php esc_html_e("Show avatars in the \"who reacted\" popup", "wpdiscuz"); ?></label>
            </div>
            <div class="wpd-opt-input">
                <div class="wpd-switcher">
                    <input type="checkbox" disabled value="1" id="wpdr-pro-popupAvatars" checked/>
                    <label for="wpdr-pro-popupAvatars"></label>
                </div>
            </div>
        </div>
        <!-- Option end -->

        <!-- Option start: disableCoreVoteEndpoint -->
        <div class="wpd-opt-row" data-wpd-opt="disableCoreVoteEndpoint">
            <div class="wpd-opt-name">
                <label for="wpdr-pro-disableCoreVoteEndpoint"><?php esc_html_e("Disable the core like/dislike endpoint", "wpdiscuz"); ?></label>
                <p class="wpd-desc"><?php esc_html_e("Recommended. Blocks direct like/dislike requests that bypass the reactions UI while reactions are active.", "wpdiscuz"); ?></p>
            </div>
            <div class="wpd-opt-input">
                <div class="wpd-switcher">
                    <input type="checkbox" disabled value="1" id="wpdr-pro-disableCoreVoteEndpoint" checked/>
                    <label for="wpdr-pro-disableCoreVoteEndpoint"></label>
                </div>
            </div>
        </div>
        <!-- Option end -->

        <!-- Option start: showFilterButtons -->
        <div class="wpd-opt-row" data-wpd-opt="showFilterButtons">
            <div class="wpd-opt-name">
                <label for="wpdr-pro-showFilterButtons"><?php esc_html_e("Reaction filters in the comment thread", "wpdiscuz"); ?></label>
                <p class="wpd-desc"><?php esc_html_e("Adds a reactions button next to the wpDiscuz filter buttons; it opens the list of enabled reactions, and picking one lists the threads whose top-level comment has that reaction, most reacted first. Like the built-in filters, it looks at top-level comments only: a reply with the reaction shows up only inside a listed thread.", "wpdiscuz"); ?></p>
            </div>
            <div class="wpd-opt-input">
                <div class="wpd-switcher">
                    <input type="checkbox" disabled value="1" id="wpdr-pro-showFilterButtons" checked/>
                    <label for="wpdr-pro-showFilterButtons"></label>
                </div>
            </div>
        </div>
        <!-- Option end -->

        <!-- Option start: deleteDataOnUninstall -->
        <div class="wpd-opt-row" data-wpd-opt="deleteDataOnUninstall">
            <div class="wpd-opt-name">
                <label for="wpdr-pro-deleteDataOnUninstall"><?php esc_html_e("Delete all reaction data on uninstall", "wpdiscuz"); ?></label>
                <p class="wpd-desc"><?php esc_html_e("Core wpDiscuz votes are never deleted: every reaction stays a like or dislike vote.", "wpdiscuz"); ?></p>
            </div>
            <div class="wpd-opt-input">
                <div class="wpd-switcher">
                    <input type="checkbox" disabled value="1" id="wpdr-pro-deleteDataOnUninstall"/>
                    <label for="wpdr-pro-deleteDataOnUninstall"></label>
                </div>
            </div>
        </div>
        <!-- Option end -->

        <!-- Subtitle: Phrases -->
        <div class="wpd-subtitle"><?php esc_html_e("Phrases", "wpdiscuz"); ?></div>

        <?php foreach ($wpdrPhrases as $wpdrPhraseKey => $wpdrPhrase) : ?>
        <!-- Option start: <?php echo esc_html($wpdrPhraseKey); ?> -->
        <div class="wpd-opt-row" data-wpd-opt="<?php echo esc_attr($wpdrPhraseKey); ?>">
            <div class="wpd-opt-name">
                <label for="wpdr-pro-<?php echo esc_attr($wpdrPhraseKey); ?>"><?php echo esc_html($wpdrPhrase); ?></label>
            </div>
            <div class="wpd-opt-input">
                <input type="text" disabled value="<?php echo esc_attr($wpdrPhrase); ?>" id="wpdr-pro-<?php echo esc_attr($wpdrPhraseKey); ?>" class="wpd-teaser-input"/>
            </div>
        </div>
        <!-- Option end -->
        <?php endforeach; ?>

        <!-- Option start: convert -->
        <div class="wpd-opt-row" data-wpd-opt="convert">
            <div class="wpd-opt-name">
                <label for="wpdr-pro-convert-from"><?php esc_html_e("Convert reactions", "wpdiscuz"); ?></label>
                <p class="wpd-desc"><?php esc_html_e("Turns every reaction of one kind into another, in the background, comment by comment. Use it to give likes and dislikes made before the addon a reaction of your choice, or to merge two reactions. When the target counts differently (+1 / -1) the wpDiscuz votes and vote counters follow. Cannot be undone.", "wpdiscuz"); ?></p>
            </div>
            <div class="wpd-opt-input">
                <select disabled id="wpdr-pro-convert-from" aria-label="<?php esc_attr_e("Convert from", "wpdiscuz"); ?>">
                    <option>Like</option>
                </select>
                <span class="dashicons dashicons-arrow-right-alt" aria-hidden="true"></span>
                <select disabled aria-label="<?php esc_attr_e("Convert to", "wpdiscuz"); ?>">
                    <option>Love</option>
                </select>
                <button type="button" class="button" disabled><?php esc_html_e("Convert", "wpdiscuz"); ?></button>
            </div>
        </div>
        <!-- Option end -->

        <!-- Option start: recount -->
        <div class="wpd-opt-row wpd-opt-row-no-border" data-wpd-opt="recount">
            <div class="wpd-opt-name">
                <label><?php esc_html_e("Rebuild reaction counters", "wpdiscuz"); ?></label>
                <p class="wpd-desc"><?php esc_html_e("Recalculates the per-comment reaction counters from the vote table. Runs automatically in the background after you delete a reaction; use the button after wpDiscuz \"Regenerate Vote Data\" or if counters look wrong.", "wpdiscuz"); ?></p>
            </div>
            <div class="wpd-opt-input">
                <button type="button" class="button" disabled><?php esc_html_e("Rebuild reaction counters", "wpdiscuz"); ?></button>
            </div>
        </div>
        <!-- Option end -->

    </div><!-- /.wpd-pro-teaser-body -->

    <div class="wpd-pro-teaser-cta">
        <a href="https://gvectors.com/product/wpdiscuz-reactions/" target="_blank" rel="noopener noreferrer" class="button button-primary">
            <?php esc_html_e("Get Reactions Addon", "wpdiscuz"); ?> &rarr;
        </a>
    </div>

</div><!-- /.wpd-pro-teaser-wrap -->
