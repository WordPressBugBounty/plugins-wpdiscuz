<?php

if (!defined("ABSPATH")) {
    exit();
}

use gVectors\News\Config;

class WpdiscuzNewsConfig extends Config {

    public function get_proxy_server_url(): string {
        return defined("GVECTORS_PROXY_URL") && GVECTORS_PROXY_URL ? GVECTORS_PROXY_URL : parent::get_proxy_server_url();
    }

}
