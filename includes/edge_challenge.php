<?php

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Edge_Challenge
{
    const SIGNATURE = '#challenges\.cloudflare\.com|__cf_chl|Just a moment#i';

    public static function detect($resp)
    {
        if (is_wp_error($resp)) {
            return false;
        }

        if (wp_remote_retrieve_header($resp, 'cf-mitigated') !== '') {
            return true;
        }

        $status = (int) wp_remote_retrieve_response_code($resp);
        if ($status !== 403 && $status !== 503) {
            return false;
        }

        $body = (string) wp_remote_retrieve_body($resp);

        return (bool) preg_match(self::SIGNATURE, $body);
    }
}
