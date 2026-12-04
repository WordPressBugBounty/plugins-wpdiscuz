<?php

if (!defined("ABSPATH")) {
    exit();
}

use gVectors\License\Config;

class WpdiscuzLicenseConfig extends Config {

    public function get_proxy_server_url(): string {
        return defined("GVECTORS_PROXY_URL") && GVECTORS_PROXY_URL ? GVECTORS_PROXY_URL : parent::get_proxy_server_url();
    }

    public function get_proxy_checkout_base_url(): string {
        return defined("GVECTORS_PROXY_CHECKOUT_BASE_URL") && GVECTORS_PROXY_CHECKOUT_BASE_URL ? GVECTORS_PROXY_CHECKOUT_BASE_URL : parent::get_proxy_checkout_base_url();
    }

}
