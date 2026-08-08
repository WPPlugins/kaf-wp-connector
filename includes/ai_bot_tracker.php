<?php

if (!defined('ABSPATH')) { exit; }

class KAF_AI_Bot_Tracker {
    private $main;
    private $pending = array();

    const API_BASE       = 'https://kaf.simur.org';
    const RETRY_OPTION   = 'kaf_ai_bot_retry';
    const PATTERNS_TRANSIENT = 'kaf_ai_bot_patterns';
    const CRON_HOOK      = 'kaf_ai_bot_flush_retry';
    const MAX_RETRY_BUFFER = 500;
    const MAX_BATCH      = 500;

    private static $fallback_patterns = array(
        'GPTBot', 'OAI-SearchBot', 'ChatGPT-User', 'ClaudeBot', 'anthropic-ai', 'Claude-Web',
        'PerplexityBot', 'Perplexity-User', 'Google-Extended', 'GoogleOther', 'Meta-ExternalAgent',
        'Meta-ExternalFetcher', 'Bytespider', 'Amazonbot', 'Applebot-Extended', 'CCBot',
        'cohere-ai', 'DuckAssistBot', 'YouBot',
    );

    public function __construct($main) {
        $this->main = $main;

        add_action('wp', array($this, 'maybe_track'), 5);
        add_action('shutdown', array($this, 'flush_pending'), 999);
        add_action('wp_head', array($this, 'inject_pixel'), 20);
        add_action('wp_head', array($this, 'inject_site_events'), 21);

        add_action(self::CRON_HOOK, array($this, 'flush_retry'));
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + 300, 'hourly', self::CRON_HOOK);
        }
    }

    private function api_key() {
        $key = get_option($this->main->option_name);
        return (is_string($key) && $key !== '') ? $key : '';
    }

    public function maybe_track() {
        if (is_admin() || wp_doing_ajax() || wp_doing_cron()) return;
        if (defined('REST_REQUEST') && REST_REQUEST) return;
        if (defined('WP_CLI') && WP_CLI) return;
        if (empty($_SERVER['HTTP_USER_AGENT'])) return;
        if ($this->api_key() === '') return;

        $ua = (string) $_SERVER['HTTP_USER_AGENT'];
        if (!$this->matches($ua)) return;

        $uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
        $this->pending[] = array(
            'url' => substr($uri, 0, 512),
            'ua'  => substr($ua, 0, 512),
            'ip'  => $this->client_ip(),
            'ts'  => round(microtime(true) * 1000),
        );
    }

    private function client_ip() {
        foreach (array('HTTP_CF_CONNECTING_IP', 'REMOTE_ADDR') as $k) {
            if (!empty($_SERVER[$k])) {
                $ip = trim((string) $_SERVER[$k]);
                if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
            }
        }
        return '';
    }

    private function matches($ua) {
        $hay = strtolower($ua);
        $cfg = $this->get_config();
        foreach ($cfg['patterns'] as $p) {
            if ($p !== '' && strpos($hay, strtolower($p)) !== false) return true;
        }
        return false;
    }

    private function get_config() {
        $cached = get_transient(self::PATTERNS_TRANSIENT);
        if (is_array($cached) && !empty($cached['patterns'])) return $cached;

        $config = array(
            'patterns' => self::$fallback_patterns,
            'pixel' => array('enabled' => false, 'token' => ''),
            'site_events' => array('enabled' => false, 'token' => '', 'src' => '', 'api' => ''),
        );
        $key = $this->api_key();
        if ($key !== '') {
            $resp = wp_remote_get(self::API_BASE . '/api/geo/bot-patterns', array(
                'headers' => array('X-KAF-Auth' => $key),
                'timeout' => 5,
            ));
            if (!is_wp_error($resp) && wp_remote_retrieve_response_code($resp) === 200) {
                $body = json_decode(wp_remote_retrieve_body($resp), true);
                if (!empty($body['data']['patterns']) && is_array($body['data']['patterns'])) {
                    $config['patterns'] = $body['data']['patterns'];
                }
                if (!empty($body['data']['pixel']) && is_array($body['data']['pixel'])) {
                    $config['pixel'] = array(
                        'enabled' => !empty($body['data']['pixel']['enabled']),
                        'token'   => isset($body['data']['pixel']['token']) ? (string) $body['data']['pixel']['token'] : '',
                    );
                }
                if (!empty($body['data']['siteEvents']) && is_array($body['data']['siteEvents'])) {
                    $se = $body['data']['siteEvents'];
                    $config['site_events'] = array(
                        'enabled' => !empty($se['enabled']),
                        'token'   => isset($se['token']) ? (string) $se['token'] : '',
                        'src'     => isset($se['src']) ? (string) $se['src'] : '',
                        'api'     => isset($se['apiUrl']) ? (string) $se['apiUrl'] : '',
                    );
                }
            }
        }
        set_transient(self::PATTERNS_TRANSIENT, $config, 12 * HOUR_IN_SECONDS);
        return $config;
    }

    public function inject_pixel() {
        if (is_admin()) return;
        $cfg = $this->get_config();
        if (empty($cfg['pixel']['enabled']) || empty($cfg['pixel']['token'])) return;
        $src = self::API_BASE . '/api/geo/pixel?p=' . rawurlencode($cfg['pixel']['token']);
        echo "\n<!-- KAF GEO Pixel -->\n";
        echo "<script>(function(){try{var i=new Image(1,1);i.referrerPolicy='no-referrer-when-downgrade';i.src='" . esc_js($src) . "&u='+encodeURIComponent(location.href)+'&t='+(new Date().getTime());}catch(e){}})();</script>\n";
        echo '<noscript><img src="' . esc_url($src) . '" width="1" height="1" alt="" style="position:absolute;left:-9999px" /></noscript>' . "\n";
    }

    public function inject_site_events() {
        if (is_admin()) return;
        $cfg = $this->get_config();
        $se = isset($cfg['site_events']) ? $cfg['site_events'] : null;
        if (empty($se['enabled']) || empty($se['token']) || empty($se['src']) || empty($se['api'])) return;
        echo "\n<!-- KAF Interaction Tracking -->\n";
        echo '<script src="' . esc_url($se['src']) . '" data-kaf-events="' . esc_attr($se['token'])
            . '" data-api-url="' . esc_attr($se['api'])
            . '" data-no-optimize="1" data-cfasync="false" nowprocket nitro-exclude defer></script>' . "\n";
    }

    public function flush_pending() {
        if (empty($this->pending)) return;
        $hits = $this->pending;
        $this->pending = array();

        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        }

        if (!$this->send($hits)) {
            $this->stash_retry($hits);
        }
    }

    public function flush_retry() {
        $buf = get_option(self::RETRY_OPTION, array());
        if (!is_array($buf) || empty($buf)) return;
        $batch = array_slice($buf, 0, self::MAX_BATCH);
        if ($this->send($batch)) {
            $rest = array_slice($buf, count($batch));
            if (empty($rest)) {
                delete_option(self::RETRY_OPTION);
            } else {
                update_option(self::RETRY_OPTION, $rest, false);
            }
        }
    }

    private function send($hits) {
        $key = $this->api_key();
        if ($key === '' || empty($hits)) return true;
        $resp = wp_remote_post(self::API_BASE . '/api/geo/bot-visits/ingest', array(
            'headers' => array(
                'X-KAF-Auth'   => $key,
                'Content-Type' => 'application/json',
            ),
            'body'    => wp_json_encode(array(
                'channel' => 'wp_plugin',
                'hits'    => array_slice($hits, 0, self::MAX_BATCH),
            )),
            'timeout' => 8,
        ));
        return (!is_wp_error($resp) && wp_remote_retrieve_response_code($resp) === 200);
    }

    private function stash_retry($hits) {
        $buf = get_option(self::RETRY_OPTION, array());
        if (!is_array($buf)) $buf = array();
        $buf = array_merge($buf, $hits);
        if (count($buf) > self::MAX_RETRY_BUFFER) {
            $buf = array_slice($buf, count($buf) - self::MAX_RETRY_BUFFER);
        }
        update_option(self::RETRY_OPTION, $buf, false);
    }

    public static function clear_cron() {
        $ts = wp_next_scheduled(self::CRON_HOOK);
        if ($ts) wp_unschedule_event($ts, self::CRON_HOOK);
    }
}
