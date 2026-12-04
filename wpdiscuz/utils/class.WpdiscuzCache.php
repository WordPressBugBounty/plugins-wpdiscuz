<?php

if (!defined("ABSPATH")) {
    exit();
}

class WpdiscuzCache implements WpDiscuzConstants {

    public $wpUploadsDir;
    private $options;
    private $helper;
    private $dbManager;
    private $cacheKey;
    private $legacyRemoved = 0;
    private $legacyCommentCacheNames;
    private $legacyEnumReason = "";
    private static $protectionEnsured = [];
    private static $remoteUploads;

    const CACHE_CIPHER = "aes-256-cbc";
    const LEGACY_CACHE_STALL_LIMIT = 10;
    const LEGACY_CACHE_USERS_WINDOW = 5000;
    // 7.6.75, the first version without plaintext caches, was released on 04.11.2026.
    const LEGACY_CACHE_LAST_PLAINTEXT_DATE = "2026-11-05 00:00:00";

    public function __construct($options, $helper, $dbManager = null) {
        $this->options      = $options;
        $this->helper       = $helper;
        $this->dbManager    = $dbManager instanceof WpdiscuzDBManager ? $dbManager : new WpdiscuzDBManager();
        $this->wpUploadsDir = wp_upload_dir();
        add_action("admin_post_purgeAllCaches", [$this, "purgeAllCaches"]);
        add_action("admin_post_purgePostCaches", [$this, "purgePostCaches"]);
        add_action("admin_post_wpdDismissLegacyCacheNotice", [$this, "dismissLegacyCacheNotice"]);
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
        if ($this->isCacheUsable() && file_exists($fileInfo["path"])) {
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
        if ($this->isCacheUsable() && $shouldSetCache) {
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
        // A remote object store cannot list or remove directories; nothing is cached there.
        if (self::isRemoteUploadsDir()) {
            return;
        }
        if (!class_exists("WP_Filesystem_Direct")) {
            require_once ABSPATH . "wp-admin/includes/class-wp-filesystem-base.php";
            require_once ABSPATH . "wp-admin/includes/class-wp-filesystem-direct.php";
        }
        $fs = new WP_Filesystem_Direct([]);
        $fs->rmdir($path, true);
    }

    /**
     * The file cache needs a local directory tree: a stream-wrapper uploads
     * directory (for example vip:// on WordPress VIP) cannot list or remove
     * folders, so cached files could never be invalidated and each read would
     * be a remote request.
     */
    public function isCacheUsable() {
        return !empty($this->options->general["isCacheEnabled"]) && !self::isRemoteUploadsDir();
    }

    public static function isRemoteUploadsDir() {
        if (self::$remoteUploads === null) {
            $uploads = wp_upload_dir(null, false);
            $scheme  = parse_url((string)$uploads["basedir"], PHP_URL_SCHEME);
            // A Windows drive letter parses as a one-character scheme.
            self::$remoteUploads = is_string($scheme) && strlen($scheme) > 1 && strtolower($scheme) !== "file" && in_array(strtolower($scheme), stream_get_wrappers(), true);
        }
        return self::$remoteUploads;
    }

    public static function getUploadsScheme() {
        $scheme = parse_url((string)wp_upload_dir(null, false)["basedir"], PHP_URL_SCHEME);
        return is_string($scheme) ? strtolower($scheme) : "";
    }

    private function canListDirectory($path) {
        $handle = @opendir($path);
        if ($handle === false) {
            return false;
        }
        closedir($handle);
        return true;
    }

    /**
     * Listing is unreliable where the file system reports a random directory
     * name as existing: an object store without directories, such as the VIP
     * File System, which also opens any directory as empty. The opendir()
     * check is a fallback for other hosts whose cache parent cannot be read.
     * A pass that is running or that was decided on an object store keeps the
     * mode without stat calls; one entered after an opendir() failure is
     * re-checked, so the listing-based cleanup resumes once the host can list.
     */
    private function needsLegacyCacheEnumeration($cacheBase) {
        $state = $this->getLegacyCacheEnumState();
        if ($this->isLegacyCacheEnumRunning($state)) {
            return true;
        }
        if (!in_array($state["stage"], ["", "pending"], true) && $state["reason"] !== "opendir") {
            return true;
        }
        if (self::isRemoteUploadsDir()) {
            // A remote wrapper that lists directories (for example an S3 one) keeps the listing-based cleanup.
            $root   = $this->legacyCacheRootId();
            $cached = get_transient(self::TRS_LEGACY_CACHE_PROBE);
            $probe  = is_array($cached) && ($cached["root"] ?? "") === $root ? ($cached["result"] ?? false) : false;
            if ($probe === false) {
                try {
                    $probe = file_exists($cacheBase . "wpd-probe-" . bin2hex(random_bytes(8))) ? "stat-unreliable" : "stat-ok";
                } catch (Exception $e) {
                    $probe = "stat-unreliable";
                }
                set_transient(self::TRS_LEGACY_CACHE_PROBE, ["root" => $root, "result" => $probe], HOUR_IN_SECONDS);
            }
            if ($probe === "stat-unreliable") {
                $this->legacyEnumReason = "probe";
                return true;
            }
        }
        if (is_dir($cacheBase) && !$this->canListDirectory($cacheBase)) {
            $this->legacyEnumReason = "opendir";
            return true;
        }
        return false;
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
        if ($this->needsLegacyCacheEnumeration($cacheBase)) {
            return $this->runLegacyCacheEnumeration();
        }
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
        // Jobs queued by an earlier version on a host without directory
        // listing are retired; enumeration by name replaces them.
        if ($this->needsLegacyCacheEnumeration($cacheBase)) {
            wp_clear_scheduled_hook(self::LEGACY_CACHE_CLEANUP_ACTION, [$directory]);
            return;
        }
        clearstatcache();
        if (!file_exists($path) && !is_link($path)) {
            return;
        }
        // Reschedule before touching the tree, so an interrupted batch retries.
        $this->scheduleLegacyCacheJob($directory);
        $isPredictable       = $directory === "comments" || $directory === "users";
        $this->legacyRemoved = 0;
        if ($isPredictable && $this->quarantineLegacyCache($directory)) {
            wp_clear_scheduled_hook(self::LEGACY_CACHE_CLEANUP_ACTION, [$directory]);
            return;
        }
        if ($isPredictable && !$this->ensureProtection($cacheBase)) {
            $this->trackLegacyCacheStall($directory);
            return;
        }
        $remaining = 250;
        if ($this->removeLegacyCacheEntries($path, $remaining, microtime(true) + 2)) {
            wp_clear_scheduled_hook(self::LEGACY_CACHE_CLEANUP_ACTION, [$directory]);
            delete_transient(self::TRS_LEGACY_CACHE_STALL . md5($directory));
            return;
        }
        $this->trackLegacyCacheStall($directory);
    }

    /**
     * A pass that removes nothing is not progress. After repeated such passes
     * the per-minute job stops; the hourly frontend check and the directory
     * scan keep the notice and queue a new job, so the retry becomes hourly.
     */
    private function trackLegacyCacheStall($directory) {
        $key = self::TRS_LEGACY_CACHE_STALL . md5($directory);
        if ($this->legacyRemoved > 0) {
            delete_transient($key);
            return;
        }
        $stalls = (int)get_transient($key) + 1;
        set_transient($key, $stalls, DAY_IN_SECONDS);
        if ($stalls >= self::LEGACY_CACHE_STALL_LIMIT) {
            wp_clear_scheduled_hook(self::LEGACY_CACHE_CLEANUP_ACTION, [$directory]);
        }
    }

    private function countLegacyRemoval($removed) {
        if ($removed) {
            $this->legacyRemoved++;
        }
        return $removed;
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
            return $this->countLegacyRemoval(@unlink($path) || @rmdir($path));
        }
        if (!is_dir($path)) {
            return $this->countLegacyRemoval(@unlink($path) || @rmdir($path));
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
            $this->legacyRemoved++;
        }
        return $this->countLegacyRemoval(@rmdir($path));
    }

    /*
     * Legacy cleanup by computed file names, for hosts whose uploads directory
     * cannot be listed. Runs once per site in background batches. It covers
     * the author cache of every commenter identity still present in the
     * comments table and the first-page comment and extra caches; files of
     * deleted or edited comments, of later pages and of other settings are not
     * covered, so the site owner is asked to have the host remove the folders.
     *
     * A small autoloaded option lets frontend requests decide whether to
     * schedule a job or show a notice. The worker reads its stage and cursors
     * from one non-autoloaded checkpoint.
     */

    const LEGACY_ENUM_FLAG_KEYS = ["stage", "dismissed", "reason", "root", "run_id", "retry_at"];
    const LEGACY_ENUM_PROGRESS_KEYS = ["stage", "root", "run_id", "cursor", "window_end", "name_index", "names", "deleted", "started", "failures", "retry_at"];

    private function legacyCacheRootId() {
        $basedir = $this->wpUploadsDir["basedir"];
        // Web requests and CLI can reach the same local folder through different paths.
        if ($basedir !== "" && !wp_is_stream($basedir)) {
            $localPath = @realpath($basedir);
            if ($localPath !== false) {
                $basedir = wp_normalize_path($localPath);
            }
        }

        // VIP environments of one application share the uploads path and the app id while
        // using different storage, so the environment name is part of the root as well.
        $application = defined("VIP_GO_APP_ID") ? (string)VIP_GO_APP_ID : "";
        $environment = defined("VIP_GO_APP_ENVIRONMENT") ? (string)VIP_GO_APP_ENVIRONMENT : "";
        return hash("sha256", serialize([$basedir, $application, $environment]));
    }

    private function getLegacyCacheEnumState($withProgress = false) {
        $defaults = ["stage" => "", "dismissed" => false, "reason" => "", "root" => "", "run_id" => "", "retry_at" => 0];
        $state    = $defaults;
        $flags    = get_option(self::OPTION_SLUG_LEGACY_CACHE_ENUM, []);
        if (is_array($flags)) {
            $state = array_merge($state, array_intersect_key($flags, array_flip(self::LEGACY_ENUM_FLAG_KEYS)));
        }
        if (!in_array($state["stage"], ["", "pending"], true) && ($state["root"] !== $this->legacyCacheRootId() || $state["run_id"] === "")) {
            // A previously required pass still warrants cleanup on new storage.
            $defaults["stage"] = $state["stage"] === "skipped" ? "" : "pending";
            update_option(self::OPTION_SLUG_LEGACY_CACHE_ENUM, $defaults, true);
            return $defaults;
        }
        if (!$withProgress || !$state["run_id"] || $state["stage"] === "skipped") {
            return $state;
        }
        $progress = get_option(self::OPTION_SLUG_LEGACY_CACHE_ENUM_PROGRESS, []);
        if ($this->isLegacyCacheEnumForRun($progress, $state) && isset($progress["cursor"], $progress["stage"])) {
            return array_merge($state, array_intersect_key($progress, array_flip(self::LEGACY_ENUM_PROGRESS_KEYS)));
        }
        return $this->isLegacyCacheEnumRunning($state) ? array_merge($state, $this->newLegacyCacheEnumProgress()) : $state;
    }

    private function isLegacyCacheEnumForRun($stored, $state) {
        return is_array($stored) && ($stored["root"] ?? "") === $state["root"] && ($stored["run_id"] ?? "") === $state["run_id"];
    }

    private function saveLegacyCacheEnumCheckpoint($state) {
        if (!$this->isLegacyCacheEnumForRun(get_option(self::OPTION_SLUG_LEGACY_CACHE_ENUM, []), $state)) {
            return false;
        }
        $progress = array_intersect_key($state, array_flip(self::LEGACY_ENUM_PROGRESS_KEYS));
        // An unchanged option is already durable. Any failed write leaves the retry queued.
        if ($progress !== get_option(self::OPTION_SLUG_LEGACY_CACHE_ENUM_PROGRESS, []) && !update_option(self::OPTION_SLUG_LEGACY_CACHE_ENUM_PROGRESS, $progress, false)) {
            return false;
        }
        $flags = get_option(self::OPTION_SLUG_LEGACY_CACHE_ENUM, []);
        if (!$this->isLegacyCacheEnumForRun($flags, $state)) {
            return false;
        }
        // Publish completion and retry timing after the matching checkpoint is saved.
        $updatedFlags = array_merge($flags, ["stage" => $state["stage"] === "done" ? "done" : "users", "retry_at" => $state["retry_at"]]);
        return $updatedFlags === $flags || update_option(self::OPTION_SLUG_LEGACY_CACHE_ENUM, $updatedFlags, true);
    }

    private function isLegacyCacheEnumRunning($state) {
        return in_array($state["stage"], ["users", "comments"], true);
    }

    private function scheduleLegacyCacheEnumJob($retryAt = 0) {
        $nextRun = wp_next_scheduled(self::LEGACY_CACHE_ENUM_ACTION);
        if ($nextRun) {
            if ($nextRun >= $retryAt) {
                return true;
            }
            wp_clear_scheduled_hook(self::LEGACY_CACHE_ENUM_ACTION);
        }
        return wp_schedule_single_event(max(time() + MINUTE_IN_SECONDS, $retryAt), self::LEGACY_CACHE_ENUM_ACTION);
    }

    private function newLegacyCacheEnumProgress() {
        return ["stage" => "users", "cursor" => 0, "window_end" => self::LEGACY_CACHE_USERS_WINDOW, "name_index" => 0, "names" => [], "deleted" => 0, "started" => time(), "failures" => 0, "retry_at" => 0];
    }

    /**
     * Return false while the pass runs and after it, until the administrator
     * dismisses the notice: the files it cannot find by name may remain, and
     * the host can be asked to remove the folders at any time.
     */
    private function runLegacyCacheEnumeration() {
        $state = $this->getLegacyCacheEnumState();
        if (in_array($state["stage"], ["", "pending"], true)) {
            $verdict = $state["stage"] === "pending" ? "legacy" : $this->legacyCacheVerdict();
            if ($verdict === "unknown") {
                // The form may not exist yet, or a read may have failed.
                return true;
            }
            $fresh = $verdict === "fresh";
            update_option(self::OPTION_SLUG_LEGACY_CACHE_ENUM, [
                "stage"     => $fresh ? "skipped" : "users",
                "dismissed" => $fresh,
                "reason"    => $this->legacyEnumReason,
                "root"      => $this->legacyCacheRootId(),
                "run_id"    => wp_generate_uuid4(),
                "retry_at"  => 0,
            ], true);
            $state = $this->getLegacyCacheEnumState();
        }
        if ($this->isLegacyCacheEnumRunning($state)) {
            // Retire the listing-based jobs an earlier version may have queued.
            wp_clear_scheduled_hook(self::LEGACY_CACHE_CLEANUP_ACTION, ["comments"]);
            wp_clear_scheduled_hook(self::LEGACY_CACHE_CLEANUP_ACTION, ["users"]);
            $this->scheduleLegacyCacheEnumJob((int)$state["retry_at"]);
        }
        return !empty($state["dismissed"]);
    }

    /**
     * "fresh": the site never ran a version with plaintext caches. Decided by
     * the earliest known version when it is recorded (from 7.7.1 on: the
     * installed version on a new site, otherwise the version updated from)
     * and that version is conclusive; otherwise every remaining signal must agree: no comment predates
     * the 7.6.75 release and the oldest comment form, created at
     * installation, postdates it. Forms can be recreated, so an old comment
     * alone makes the site "legacy". Without any form and without old
     * comments the installation date is "unknown" and the decision waits.
     */
    private function legacyCacheVerdict() {
        $firstVersion = (string)get_option(self::OPTION_SLUG_FIRST_VERSION, "");
        if ($firstVersion !== "") {
            // Recorded at installation from 7.7.1 on, or as the version an older site
            // updated from. 7.6.75 and 7.7.0 wrote no plaintext caches but may have
            // followed a version that did, so they leave the decision to the data.
            if (version_compare($firstVersion, "7.7.1", ">=")) {
                return "fresh";
            }
            if (version_compare($firstVersion, "7.6.75", "<")) {
                return "legacy";
            }
        }
        $hasOlderComments = $this->dbManager->hasCommentsBefore(self::LEGACY_CACHE_LAST_PLAINTEXT_DATE);
        if ($hasOlderComments === null) {
            return "unknown";
        }
        if ($hasOlderComments) {
            return "legacy";
        }
        $oldestForm = $this->dbManager->getOldestFormDateGmt();
        if ($oldestForm === "") {
            return "unknown";
        }
        return $oldestForm >= self::LEGACY_CACHE_LAST_PLAINTEXT_DATE ? "fresh" : "legacy";
    }

    /**
     * Called when the plugin is updated from a version that wrote plaintext
     * caches: the pass must run on a host without directory listing even if
     * the forms and comments look new. On other hosts the mark is inert.
     */
    public function markLegacyCacheUpgrade() {
        $state = $this->getLegacyCacheEnumState();
        if ($state["stage"] === "" || $state["stage"] === "skipped") {
            // A skipped state carries a dismissed notice; the pass must be visible again.
            update_option(self::OPTION_SLUG_LEGACY_CACHE_ENUM, ["stage" => "pending"], true);
        }
    }

    public function deleteLegacyCacheNames() {
        $state = $this->getLegacyCacheEnumState(true);
        if (!isset($state["cursor"])) {
            return;
        }
        if ($state["retry_at"] > time()) {
            $this->saveLegacyCacheEnumCheckpoint($state);
            $this->scheduleLegacyCacheEnumJob((int)$state["retry_at"]);
            return;
        }
        // Reschedule before working, so an interrupted batch resumes from the saved cursor.
        $this->scheduleLegacyCacheEnumJob();
        $state["retry_at"] = 0;
        $deadline  = microtime(true) + 2;
        $remaining = 250;
        while ($remaining > 0 && microtime(true) < $deadline && $this->isLegacyCacheEnumRunning($state)) {
            $state = $state["stage"] === "users" ? $this->deleteLegacyUserCacheNames($state, $remaining, $deadline) : $this->deleteLegacyCommentCacheNames($state, $remaining, $deadline);
        }
        if ($state["failures"] >= self::LEGACY_CACHE_STALL_LIMIT) {
            $state["retry_at"] = time() + HOUR_IN_SECONDS;
        }
        if (!$this->saveLegacyCacheEnumCheckpoint($state)) {
            return;
        }
        if (!$this->isLegacyCacheEnumRunning($state)) {
            wp_clear_scheduled_hook(self::LEGACY_CACHE_ENUM_ACTION);
        } elseif ($state["retry_at"]) {
            $this->scheduleLegacyCacheEnumJob((int)$state["retry_at"]);
        }
    }

    private function retryLegacyCacheQuery($state, &$remaining) {
        $remaining = 0;
        $state["failures"] = min(self::LEGACY_CACHE_STALL_LIMIT, $state["failures"] + 1);
        return $state;
    }

    /**
     * Identities are grouped within windows of LEGACY_CACHE_USERS_WINDOW
     * comment IDs, so each query is an index range scan; a commenter active
     * in several windows costs one repeated unlink() per window.
     */
    private function deleteLegacyUserCacheNames($state, &$remaining, $deadline) {
        $users = $this->wpUploadsDir["basedir"] . self::USERS_CACHE_DIR;
        $rows  = $this->dbManager->getLegacyCacheUserKeys((int)$state["cursor"], (int)$state["window_end"], $remaining);
        if ($rows === null) {
            return $this->retryLegacyCacheQuery($state, $remaining);
        }
        if (!$rows) {
            $lastCommentId = $this->dbManager->getMaxCommentId();
            if ($lastCommentId === null) {
                return $this->retryLegacyCacheQuery($state, $remaining);
            }
            if ((int)$state["window_end"] >= $lastCommentId) {
                // The name list is computed once here and carried in the progress option.
                $names = $this->getLegacyCommentCacheNames();
                if ($names === null) {
                    return $this->retryLegacyCacheQuery($state, $remaining);
                }
                $state["stage"]      = "comments";
                $state["cursor"]     = 0;
                $state["name_index"] = 0;
                $state["names"]      = $names;
                $state["failures"]   = 0;
                return $state;
            }
            $state["cursor"]     = (int)$state["window_end"];
            $state["window_end"] = (int)$state["window_end"] + self::LEGACY_CACHE_USERS_WINDOW;
            $state["failures"]   = 0;
            return $state;
        }
        $state["failures"] = 0;
        foreach ($rows as $row) {
            if ($remaining <= 0 || microtime(true) >= $deadline) {
                break;
            }
            $remaining--;
            // Same key as the walker: user_id . "_" . comment_author_email . "_" . comment_author
            if ($this->unlinkLegacyFile($users . md5($row["user_id"] . "_" . $row["comment_author_email"] . "_" . $row["comment_author"]))) {
                $state["deleted"]++;
            }
            $state["cursor"] = (int)$row["cursor"];
        }
        return $state;
    }

    private function deleteLegacyCommentCacheNames($state, &$remaining, $deadline) {
        $names = !empty($state["names"]) ? $state["names"] : $this->getLegacyCommentCacheNames();
        if ($names === null) {
            return $this->retryLegacyCacheQuery($state, $remaining);
        }
        $perPost = max(1, count($names) * 3);
        $postIds = $this->dbManager->getLegacyCachePostIds((int)$state["cursor"], max(1, (int)floor($remaining / $perPost)));
        if ($postIds === null) {
            return $this->retryLegacyCacheQuery($state, $remaining);
        }
        $state["failures"] = 0;
        if (!$postIds) {
            $state["stage"] = "done";
            $state["names"] = [];
            return $state;
        }
        foreach ($postIds as $postId) {
            if (!$this->deleteLegacyPostCacheNames($postId, $names, $state, $remaining, $deadline)) {
                // Budget spent inside this post; name_index resumes it in the next batch.
                return $state;
            }
            $state["cursor"]     = $postId;
            $state["name_index"] = 0;
        }
        return $state;
    }

    /**
     * Every unlink() may be a remote request, so the position inside a post is
     * kept: a post with many role sets can need more requests than one batch.
     */
    private function deleteLegacyPostCacheNames($postId, $names, &$state, &$remaining, $deadline) {
        $postDir = $this->wpUploadsDir["basedir"] . self::COMMENTS_CACHE_DIR . $postId . "/";
        $count   = count($names);
        for ($i = (int)$state["name_index"]; $i < $count; $i++) {
            if ($remaining <= 0 || microtime(true) >= $deadline) {
                $state["name_index"] = $i;
                return false;
            }
            // The extra cache was written with a doubled slash, which an
            // object store may keep in the key; try both spellings.
            foreach ([$postDir . $names[$i], $postDir . self::EXTRA_CACHE_DIR . $names[$i], $postDir . self::EXTRA_CACHE_DIR . "/" . $names[$i]] as $path) {
                $remaining--;
                if ($this->unlinkLegacyFile($path)) {
                    $state["deleted"]++;
                }
            }
        }
        return true;
    }

    /**
     * Most computed names do not exist, and a stream wrapper may raise a
     * warning for each missing file. The @ operator only hides the output:
     * error handlers such as a host's logger still receive the warning, so a
     * pass of hundreds of thousands of names would flood the site's log.
     * Route warnings raised by this one call nowhere.
     */
    private function unlinkLegacyFile($path) {
        set_error_handler(static function () {
            return true;
        }, E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE);
        try {
            return unlink($path);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * File names of first-page comment caches: every role set of the site's
     * users plus guests, both allowed sort columns and vote sorting in both
     * directions, no parent cursor. Same formula as getCommentsCacheFileinfo().
     */
    private function getLegacyCommentCacheNames() {
        if ($this->legacyCommentCacheNames === null) {
            $roleSets = $this->getLegacyRoleSets();
            if ($roleSets === null) {
                return null;
            }
            $pages = !empty($this->options->wp["isPaginate"]) ? [0, 1] : [1];
            $names = [];
            foreach ($roleSets as $roles) {
                foreach (["comment_ID", "comment_date_gmt", "by_vote"] as $orderby) {
                    $names = array_merge($names, $this->buildLegacyCommentCacheNames($roles, $orderby, $pages));
                }
            }
            $this->legacyCommentCacheNames = array_values(array_unique($names));
        }
        return $this->legacyCommentCacheNames;
    }

    private function buildLegacyCommentCacheNames($roles, $orderby, $pages) {
        $names = [];
        foreach (["asc", "desc"] as $order) {
            foreach ($pages as $page) {
                // wpdType "" and last_parent_id 0, as on the first page load
                $names[] = md5(implode(",", $roles) . "" . 0 . $page . $order . $orderby) . "_0";
            }
        }
        return $names;
    }

    private function getLegacyRoleSets() {
        $storedRoles = $this->dbManager->getDistinctUserRoleSets();
        if ($storedRoles === null) {
            return null;
        }
        $roleSets = [["guest"]];
        foreach ($storedRoles as $caps) {
            $caps = is_string($caps) ? @unserialize($caps, ["allowed_classes" => false]) : $caps;
            if (!is_array($caps)) {
                continue;
            }
            // WP_User::$roles keeps every capability key that names a role, in order.
            $roles = array_values(array_filter(array_keys($caps), [wp_roles(), "is_role"]));
            if ($roles && !in_array($roles, $roleSets, true)) {
                $roleSets[] = $roles;
            }
        }
        return $roleSets;
    }

    public function dismissLegacyCacheNotice() {
        if (current_user_can("manage_options") && isset($_GET["_wpnonce"]) && wp_verify_nonce(sanitize_text_field($_GET["_wpnonce"]), "wpdDismissLegacyCacheNotice")) {
            // Hides the notice only; a running pass continues in the background.
            $state              = $this->getLegacyCacheEnumState();
            $state["dismissed"] = true;
            update_option(self::OPTION_SLUG_LEGACY_CACHE_ENUM, $state, true);
        }
        $redirect = wp_get_referer();
        if (!$redirect) {
            $redirect = admin_url();
        }
        wp_safe_redirect(esc_url_raw($redirect));
        exit();
    }

    public function legacyCacheCleanupNotice() {
        if (!current_user_can("manage_options")) {
            return;
        }
        $state = $this->getLegacyCacheEnumState(true);
        $hostCleanup = __("Ask your hosting provider to remove the old wpdiscuz/cache/comments and wpdiscuz/cache/users folders from this site's uploads storage and purge any cached copies from its CDN.", "wpdiscuz");
        if (in_array($state["stage"], ["users", "comments", "done"], true)) {
            $dismissUrl = wp_nonce_url(admin_url("admin-post.php?action=wpdDismissLegacyCacheNotice"), "wpdDismissLegacyCacheNotice");
            $deleted    = number_format_i18n((int)($state["deleted"] ?? 0));
            if ($this->isLegacyCacheEnumRunning($state)) {
                /* translators: %s: number of successful deletion requests so far */
                $message = sprintf(__("wpDiscuz is checking old comment cache files in the background (%s successful deletion requests so far). This host cannot list folders, so some old files may still be publicly accessible.", "wpdiscuz"), $deleted);
            } else {
                /* translators: %s: number of successful deletion requests */
                $message = sprintf(__("wpDiscuz finished checking for old comment cache files (%s successful deletion requests). This host cannot list folders, so some old files may still be publicly accessible.", "wpdiscuz"), $deleted);
            }
            echo '<div class="notice notice-warning"><p>' . esc_html($message . " " . $hostCleanup);
            echo ' <a href="' . esc_url($dismissUrl) . '">' . esc_html__("Dismiss this notice", "wpdiscuz") . '</a>';
            echo '</p></div>';
            return;
        }
        echo '<div class="notice notice-error"><p>';
        esc_html_e("wpDiscuz could not remove old comment cache files. They may still be publicly accessible. wpDiscuz will retry automatically.", "wpdiscuz");
        echo ' ' . esc_html($hostCleanup) . '</p></div>';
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
