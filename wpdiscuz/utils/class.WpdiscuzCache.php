<?php

if (!defined("ABSPATH")) {
    exit();
}

class WpdiscuzCache implements WpDiscuzConstants {

    public $wpUploadsDir;
    private $options;
    private $helper;
    private $cacheKey;
    private static $protectionEnsured = [];

    const CACHE_CIPHER = "aes-256-cbc";

    public function __construct($options, $helper) {
        $this->options      = $options;
        $this->helper       = $helper;
        $this->wpUploadsDir = wp_upload_dir();
        add_action("admin_post_purgeAllCaches", [$this, "purgeAllCaches"]);
        add_action("admin_post_purgePostCaches", [$this, "purgePostCaches"]);
        add_action("wpdiscuz_reset_users_cache", [$this, "resetUsersCache"]);
        add_action("wpdiscuz_reset_comments_cache", [$this, "resetCommentsCache"]);
        add_action("wpdiscuz_reset_comments_extra_cache", [$this, "resetExtraCache"]);
        add_action("comment_post", [$this, "commentPost"], 248, 3);
        add_action("edit_comment", [$this, "editComment"], 249, 2);
    }

    public function purgeAllCaches() {
        if (current_user_can("manage_options") && isset($_GET["_wpnonce"]) && wp_verify_nonce(sanitize_text_field($_GET["_wpnonce"]), "purgeAllCaches")) {
            $this->resetCommentsCache();
            $this->resetUsersCache();
        }
        $referer = wp_get_referer();
        if ($referer && strpos($referer, "page=" . self::PAGE_SETTINGS) === false) {
            $redirect = $referer;
        } else {
            $redirect = admin_url("admin.php?page=" . self::PAGE_SETTINGS . "&wpd_tab=" . self::TAB_GENERAL);
        }
        wp_safe_redirect(esc_url_raw($redirect));
        exit();
    }

    public function purgePostCaches() {
        if (current_user_can("manage_options") && isset($_GET["_wpnonce"]) && !empty($_GET["post_id"]) && wp_verify_nonce(sanitize_text_field($_GET["_wpnonce"]), "purgePostCaches")) {
            $this->resetCommentsCache(sanitize_text_field($_GET["post_id"]));
            $this->resetUsersCache();
        }
        $redirect = wp_get_referer();
        if (!$redirect) {
            $redirect = admin_url("admin.php?page=" . self::PAGE_SETTINGS . "&wpd_tab=" . self::TAB_GENERAL);
        }
        wp_safe_redirect(esc_url_raw($redirect));
        exit();
    }

    public function deleteGravatarsFolder() {
        if (!class_exists("WP_Filesystem_Direct")) {
            require_once ABSPATH . "wp-admin/includes/class-wp-filesystem-base.php";
            require_once ABSPATH . "wp-admin/includes/class-wp-filesystem-direct.php";
        }
        $fs = new WP_Filesystem_Direct([]);
        $fs->rmdir($this->wpUploadsDir["basedir"] . "/wpdiscuz/cache/gravatars/", true);
    }

    /*
     * User and Comment Cache
     */

    public function getUserCache($userKey) {
        return $this->getCache($this->getUserCacheFileinfo($userKey));
    }

    public function getCommentsCache($commentsArgs) {
        return $this->getCache($this->getCommentsCacheFileinfo($commentsArgs));
    }

    public function getExtraCache($args) {
        return $this->getCache($this->getExtraCacheFileinfo($args));
    }

    public function setUserCache($userKey, $user) {
        unset($user["author_title"], $user["commentWrapRoleClass"]);
        // Security: never write the password hash or the activation key to disk.
        // The cached object is only read for ID, roles and display data.
        if (!empty($user["user"]) && $user["user"] instanceof WP_User) {
            $cachedUser = clone $user["user"];
            if (is_object($cachedUser->data)) {
                $cachedUser->data = clone $cachedUser->data;
                unset($cachedUser->data->user_pass, $cachedUser->data->user_activation_key);
            }
            $user["user"] = $cachedUser;
            if (isset($user["gravatarArgs"]["wpdiscuz_current_user"]) && $user["gravatarArgs"]["wpdiscuz_current_user"] instanceof WP_User) {
                $user["gravatarArgs"]["wpdiscuz_current_user"] = $cachedUser;
            }
        }
        return $this->setCache($this->getUserCacheFileinfo($userKey), $user);
    }

    public function setCommentsCache($commentsArgs, $commentList, $commentData) {
        if (!$this->helper->isUnapprovedInTree($commentList)) {
            $data = ["commentList" => $commentList, "commentData" => $commentData];
            return $this->setCache($this->getCommentsCacheFileinfo($commentsArgs), $data);
        }
        return false;
    }

    public function setExtraCache($commentsArgs, $extraData) {
        return $this->setCache($this->getExtraCacheFileinfo($commentsArgs), $extraData);
    }

    public function resetUsersCache($userKey = "") {
        if ($userKey) {
            $dirs = $this->getUserCacheFileinfo($userKey);
            $path = $dirs["path"];
        } else {
            $dirs = $this->getCacheDirectories();
            $path = $dirs["users"];
        }
        $this->resetCache($path);
    }

    public function resetCommentsCache($postId = 0) {
        $dirs = $this->getCacheDirectories();
        $path = $dirs["comments"] . ($postId ? ($postId . "/") : "");
        $this->resetCache($path);
    }

    public function resetExtraCache($postId) {
        $dirs = $this->getCacheDirectories();
        $path = $dirs["comments"] . $postId . "/" . $dirs["extra"];
        $this->resetCache($path);
    }

    private function getCache($fileInfo) {
        // removing stat caches to avoid unexpected results
        clearstatcache();
        if ($this->options->general["isCacheEnabled"] && file_exists($fileInfo["path"])) {
            /**
             * delete old cached file
             * !!!IMPORTANT
             * do not use current_time here as it returns WP time
             */
            if (is_file($fileInfo["path"]) && time() > @filemtime($fileInfo["path"]) + ($this->options->general["cacheTimeout"] * DAY_IN_SECONDS)) {
                @unlink($fileInfo["path"]);
                return [];
            }
            if (is_readable($fileInfo["path"]) && ($cache = $this->decode(file_get_contents($fileInfo["path"]))) && is_array($cache)) {
                return $cache;
            }
        }
        return [];
    }

    private function setCache($fileInfo, $data) {
        $shouldSetCache = (bool)apply_filters("wpdiscuz_set_cache", true, $fileInfo, $data);
        if ($this->options->general["isCacheEnabled"] && $shouldSetCache) {
            // removing stat caches to avoid unexpected results
            clearstatcache();
            if (!is_dir($fileInfo["dir"])) {
                wp_mkdir_p($fileInfo["dir"]);
            }

            $this->ensureProtection();

            if (is_writable($fileInfo["dir"]) && ($data = $this->encode($data))) {
                return file_put_contents($fileInfo["path"], $data);
            }
        }
        return false;
    }

    private function resetCache($path) {
        if (!class_exists("WP_Filesystem_Direct")) {
            require_once ABSPATH . "wp-admin/includes/class-wp-filesystem-base.php";
            require_once ABSPATH . "wp-admin/includes/class-wp-filesystem-direct.php";
        }
        $fs = new WP_Filesystem_Direct([]);
        $fs->rmdir($path, true);
    }

    private function getUserCacheFileinfo($userKey) {
        $dirs     = $this->getCacheDirectories();
        $fileName = md5($userKey);
        return [
            "basedir" => $this->getCacheRoot(),
            "dir"     => $dirs["users"],
            "name"    => $fileName,
            "path"    => $dirs["users"] . $fileName,
        ];
    }

    private function getCommentsCacheFileinfo($commentsArgs) {
        $dirs     = $this->getCacheDirectories();
        $fileDir  = $dirs["comments"] . $commentsArgs["post_id"] . "/";
        $fileName = md5(implode(",", $commentsArgs["user_roles"]) . $commentsArgs["wpdType"] . $commentsArgs["last_parent_id"] . $commentsArgs["page"] . $commentsArgs["order"] . $commentsArgs["orderby"]) . "_" . $commentsArgs["last_parent_id"];
        return [
            "basedir" => $this->getCacheRoot(),
            "name"    => $fileName,
            "path"    => $fileDir . $fileName,
            "dir"     => $fileDir,
        ];
    }

    private function getExtraCacheFileinfo($commentsArgs) {
        $dirs     = $this->getCacheDirectories();
        $fileDir  = $dirs["comments"] . $commentsArgs["post_id"] . "/" . $dirs["extra"] . "/";
        $fileName = md5(implode(",", $commentsArgs["user_roles"]) . $commentsArgs["wpdType"] . $commentsArgs["last_parent_id"] . $commentsArgs["page"] . $commentsArgs["order"] . $commentsArgs["orderby"]) . "_" . $commentsArgs["last_parent_id"];
        return [
            "basedir" => $this->getCacheRoot(),
            "name"    => $fileName,
            "path"    => $fileDir . $fileName,
            "dir"     => $fileDir,
        ];
    }

    private function getCacheDirectories() {
        $root = $this->getCacheRoot();
        return [
            "comments" => $root . self::COMMENTS_CACHE_SUBDIR,
            "users"    => $root . self::USERS_CACHE_SUBDIR,
            "extra"    => self::EXTRA_CACHE_DIR,
        ];
    }

    /**
     * Security: cache files are kept under a directory whose name cannot be
     * guessed, so they stay unreachable on servers that ignore .htaccess
     * (nginx, LiteSpeed without .htaccess support). The key is derived from the
     * site's auth salt, so it needs no option and changes when the salts rotate.
     */
    private function getCacheKey() {
        if ($this->cacheKey === null) {
            $this->cacheKey = substr(hash_hmac("sha256", "wpdiscuz_cache_dir", wp_salt("auth")), 0, 32);
        }
        return $this->cacheKey;
    }

    private function getCacheRoot() {
        return $this->wpUploadsDir["basedir"] . self::WPDISCUZ_CACHE_DIR . $this->getCacheKey() . "/";
    }

    /**
     * Security: cache files are stored encrypted (AES-256-CBC, random IV,
     * HMAC-SHA256 over IV and ciphertext). A file fetched over the web, from an
     * uploads-only backup or an offloaded uploads bucket is useless without
     * the site's salts. The key is derived from the directory name's salt, so
     * both change together when the salts rotate.
     */
    private function getEncryptionKey() {
        return hash_hmac("sha256", "wpdiscuz_cache_data", wp_salt("auth"), true);
    }

    private function encode($data) {
        if (!function_exists("openssl_encrypt")) {
            return false;
        }
        $key   = $this->getEncryptionKey();
        $ivLen = openssl_cipher_iv_length(self::CACHE_CIPHER);
        $iv    = random_bytes($ivLen);
        $raw   = openssl_encrypt(serialize($data), self::CACHE_CIPHER, $key, OPENSSL_RAW_DATA, $iv);
        if ($raw === false) {
            return false;
        }
        $mac = hash_hmac("sha256", $iv . $raw, $key, true);
        return $iv . $mac . $raw;
    }

    private function decode($contents) {
        if (!function_exists("openssl_decrypt") || !is_string($contents)) {
            return false;
        }
        $key   = $this->getEncryptionKey();
        $ivLen = openssl_cipher_iv_length(self::CACHE_CIPHER);
        if (strlen($contents) <= $ivLen + 32) {
            return false;
        }
        $iv  = substr($contents, 0, $ivLen);
        $mac = substr($contents, $ivLen, 32);
        $raw = substr($contents, $ivLen + 32);
        // verify before unserialize(): a tampered or foreign file is a cache miss
        if (!hash_equals(hash_hmac("sha256", $iv . $raw, $key, true), $mac)) {
            return false;
        }
        $plain = openssl_decrypt($raw, self::CACHE_CIPHER, $key, OPENSSL_RAW_DATA, $iv);
        return $plain === false ? false : maybe_unserialize($plain);
    }

    /**
     * Deny web access where Apache permits these rules. Index files suppress
     * listings where index.html is configured as a directory index.
     * Return false if the parent access rule cannot be established.
     */
    private function ensureProtection($cacheRoot = null) {
        $cacheBase = $this->wpUploadsDir["basedir"] . self::WPDISCUZ_CACHE_DIR;
        // Cleanup passes the existing parent only: a root-owned WP-CLI run
        // must not create the live key directory before the web server does.
        $cacheRoot = $cacheRoot === null ? $this->getCacheRoot() : $cacheRoot;
        if (isset(self::$protectionEnsured[$cacheRoot])) {
            return true;
        }
        if (!is_dir($cacheRoot) && !wp_mkdir_p($cacheRoot)) {
            return false;
        }

        foreach ([$cacheBase, $cacheRoot] as $dir) {
            if (is_dir($dir) && !file_exists($dir . "index.html")) {
                @file_put_contents($dir . "index.html", "");
            }
        }
        $htaccess = "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n";
        // Permission failures are handled as a failed cleanup, not output on
        // the public page. In-place cleanup at a predictable path must verify
        // this parent rule before deleting any files.
        if (@file_get_contents($cacheBase . ".htaccess") !== $htaccess) {
            if (@file_put_contents($cacheBase . ".htaccess", $htaccess) !== strlen($htaccess) || @file_get_contents($cacheBase . ".htaccess") !== $htaccess) {
                return false;
            }
        }
        self::$protectionEnsured[$cacheRoot] = true;
        return true;
    }

    /**
     * Move predictable plaintext caches off their old URLs without walking
     * their contents in a visitor's request. Background jobs delete the moved
     * trees in bounded batches. Failed moves retry at most once per hour.
     */
    public function deleteLegacyCacheDirs() {
        $comments  = $this->wpUploadsDir["basedir"] . self::COMMENTS_CACHE_DIR;
        $users     = $this->wpUploadsDir["basedir"] . self::USERS_CACHE_DIR;
        $cacheBase = $this->wpUploadsDir["basedir"] . self::WPDISCUZ_CACHE_DIR;
        $this->recoverLegacyCacheJobs($cacheBase);
        clearstatcache();
        if (!file_exists($comments) && !file_exists($users)) {
            return true;
        }
        if (get_transient(self::TRS_LEGACY_CACHE_CLEANUP)) {
            return false;
        }
        set_transient(self::TRS_LEGACY_CACHE_CLEANUP, 1, HOUR_IN_SECONDS);
        // A rename retains the tree's own access rules and does not depend on
        // the parent rule being writable (for example on an nginx site).
        $this->ensureProtection($cacheBase);
        foreach (["comments", "users"] as $directory) {
            if (file_exists($cacheBase . $directory) && !$this->quarantineLegacyCache($directory)) {
                // Do not fall back to a full recursive walk on the frontend.
                $this->scheduleLegacyCacheJob($directory);
            }
        }
        clearstatcache();
        if (file_exists($comments) || file_exists($users)) {
            return false;
        }
        delete_transient(self::TRS_LEGACY_CACHE_CLEANUP);
        return true;
    }

    private function scheduleLegacyCacheJob($directory) {
        $args = [$directory];
        return wp_next_scheduled(self::LEGACY_CACHE_CLEANUP_ACTION, $args) || wp_schedule_single_event(time() + MINUTE_IN_SECONDS, self::LEGACY_CACHE_CLEANUP_ACTION, $args);
    }

    private function quarantineLegacyCache($directory) {
        $cacheBase = $this->wpUploadsDir["basedir"] . self::WPDISCUZ_CACHE_DIR;
        try {
            $quarantine = "legacy-" . $directory . "-" . bin2hex(random_bytes(16));
        } catch (Exception $e) {
            return false;
        }
        // Queue before moving, so an interrupted request cannot leave a moved
        // tree without a cleanup job. The job uses only a validated basename.
        if (!$this->scheduleLegacyCacheJob($quarantine)) {
            return false;
        }
        if (@rename($cacheBase . $directory, $cacheBase . $quarantine)) {
            return true;
        }
        wp_clear_scheduled_hook(self::LEGACY_CACHE_CLEANUP_ACTION, [$quarantine]);
        clearstatcache();
        return !file_exists($cacheBase . $directory);
    }

    private function recoverLegacyCacheJobs($cacheBase) {
        if (!is_dir($cacheBase) || (int)get_option(self::OPTION_SLUG_LEGACY_CACHE_SCAN, 0) > time()) {
            return;
        }
        // Only inspect names in the parent, never the cache contents. Recover
        // jobs lost during deactivation or after a backup restores moved trees.
        // Autoload this small timestamp: an expiring transient would add an
        // options query to every request without a persistent object cache.
        update_option(self::OPTION_SLUG_LEGACY_CACHE_SCAN, time() + HOUR_IN_SECONDS, true);
        foreach ((array)glob($cacheBase . "legacy-*", GLOB_ONLYDIR | GLOB_NOSORT) as $path) {
            $directory = basename($path);
            if (preg_match('/^legacy-(comments|users)-[a-f0-9]{32}$/D', $directory) && !is_link($path)) {
                $this->scheduleLegacyCacheJob($directory);
            }
        }
    }

    public function deleteLegacyCacheBatch($directory) {
        // Cron arguments must never select live caches or paths outside this
        // site's cache parent. Symlinks inside a retired tree are not followed.
        if (!is_string($directory) || !preg_match('/^(comments|users|legacy-(comments|users)-[a-f0-9]{32})$/D', $directory)) {
            return;
        }
        $cacheBase = $this->wpUploadsDir["basedir"] . self::WPDISCUZ_CACHE_DIR;
        $path = $cacheBase . $directory;
        clearstatcache();
        if (!file_exists($path) && !is_link($path)) {
            return;
        }
        // Reschedule before touching the tree, so an interrupted batch retries.
        $this->scheduleLegacyCacheJob($directory);
        $isPredictable = $directory === "comments" || $directory === "users";
        if ($isPredictable && $this->quarantineLegacyCache($directory)) {
            wp_clear_scheduled_hook(self::LEGACY_CACHE_CLEANUP_ACTION, [$directory]);
            return;
        }
        if ($isPredictable && !$this->ensureProtection($cacheBase)) {
            return;
        }
        $remaining = 250;
        if ($this->removeLegacyCacheEntries($path, $remaining, microtime(true) + 2)) {
            wp_clear_scheduled_hook(self::LEGACY_CACHE_CLEANUP_ACTION, [$directory]);
        }
    }

    private function removeLegacyCacheEntries($path, &$remaining, $deadline) {
        if ($remaining <= 0 || microtime(true) >= $deadline) {
            return false;
        }
        $remaining--;
        // PHP does not classify every Windows junction with is_link(). Compare
        // canonical paths; readlink() can expand subst drives inconsistently.
        $isLink = is_link($path);
        if (!$isLink && DIRECTORY_SEPARATOR === "\\") {
            $target = realpath($path);
            $entryPath = realpath(dirname($path)) . DIRECTORY_SEPARATOR . basename($path);
            $isLink = $target !== false && strcasecmp(str_replace("\\", "/", $target), str_replace("\\", "/", $entryPath)) !== 0;
        }
        if ($isLink) {
            // Directory junctions need rmdir(); neither operation follows the
            // link or removes anything from its target.
            return @unlink($path) || @rmdir($path);
        }
        if (!is_dir($path)) {
            return @unlink($path) || @rmdir($path);
        }
        try {
            $entries = new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS);
            $allRemoved = true;
            foreach ($entries as $entry) {
                if ($remaining <= 0 || microtime(true) >= $deadline) {
                    return false;
                }
                // Retain the tree's own access rule across partial batches,
                // including when the parent's rule cannot be written.
                if ($entry->getFilename() === ".htaccess") {
                    continue;
                }
                if (!$this->removeLegacyCacheEntries($entry->getPathname(), $remaining, $deadline)) {
                    $allRemoved = false;
                }
            }
            unset($entries);
        } catch (UnexpectedValueException $e) {
            return false;
        }
        if (!$allRemoved || $remaining <= 0 || microtime(true) >= $deadline) {
            return false;
        }
        $htaccess = $path . DIRECTORY_SEPARATOR . ".htaccess";
        if (file_exists($htaccess) || is_link($htaccess)) {
            $remaining--;
            if (!@unlink($htaccess)) {
                return false;
            }
        }
        return @rmdir($path);
    }

    public function legacyCacheCleanupNotice() {
        if (current_user_can("manage_options")) {
            echo '<div class="notice notice-error"><p>';
            esc_html_e("wpDiscuz could not remove old comment cache files. They may still be publicly accessible. Ask your hosting provider to remove the old wpdiscuz/cache/comments and wpdiscuz/cache/users folders from this site's uploads directory. wpDiscuz will retry automatically.", "wpdiscuz");
            echo '</p></div>';
        }
    }

    public function commentPost($comment_ID, $approved, $commentdata) {
        if (!empty($commentdata['comment_post_ID'])) {
            $this->resetCommentsCache($commentdata['comment_post_ID']);
            $this->resetUsersCache();
        }
    }

    public function editComment($comment_ID, $commentdata) {
        if (!empty($commentdata['comment_post_ID'])) {
            $this->resetCommentsCache($commentdata['comment_post_ID']);
            $this->resetUsersCache();
        }
    }

}
