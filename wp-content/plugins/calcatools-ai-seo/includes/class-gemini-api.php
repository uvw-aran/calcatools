<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class CalcaTools_Gemini_API {

    /**
     * Gemini API keys. Requests auto-rotate across these; a key that returns a
     * rate-limit (HTTP 429 / RESOURCE_EXHAUSTED) is put into a short cooldown and
     * skipped on subsequent calls until the cooldown expires.
     */
    private $api_keys = [
        // 9 verified-working Gemini 2.5 Flash keys (auto-rotate; 429 -> cooldown).
        // The 2 previously-supplied keys ending 1S-8 and vPjc return HTTP 403
        // "project has been denied access" and were removed in Session 4 so they
        // no longer waste a request slot on every rotation. Add fresh keys here
        // when available to restore extra rate-limit headroom.
        "AIzaSyDtgrFxESERwtVFLhWWVPuxsnoupzN-ZLI",
        "AIzaSyD-ntceLsotT4Pz9Xwdn68N_cEBNNKSklc",
        "AIzaSyDIL0Rd7aOOrLsgxFIuHc1fHC6rFs3D9cU",
        "AIzaSyCnoYTN6vw-gFQwNRIZn-zuXQNIR8HAeGo",
        "AIzaSyCDTgu4VBGtbSTCVF2Kg2UjNkXU-kx6bSc",
        "AIzaSyB66tOo42ruQa_0obKyPn2y7c6PrOQRDM0",
        "AIzaSyAWV2c-QvbH1P_AmcYmXrxKwbEovHsBv5k",
        "AIzaSyDsvrRIkaAqjWffZ7sRQNipBgge-KUK-Ww",
        "AIzaSyBgdTQp7-QUtkYQRMwmAyQ_tlx9_Y1qi40"
    ];

    private $model = 'gemini-2.5-flash';
    private $api_version = 'v1beta';

    /** Seconds a key is skipped after a rate-limit (429) response. */
    private $cooldown_seconds = 60;

    /** Seconds a key is parked after a hard auth/permission failure (403). */
    private $denied_cooldown_seconds = 1800;

    private function key_label( $key ) {
        return "..." . substr( $key, -4 );
    }

    private function cooldown_transient( $key ) {
        return 'calca_gemini_cd_' . substr( md5( $key ), 0, 12 );
    }

    private function is_cooling_down( $key ) {
        return (bool) get_transient( $this->cooldown_transient( $key ) );
    }

    private function start_cooldown( $key, $seconds = null ) {
        $seconds = $seconds ? (int) $seconds : $this->cooldown_seconds;
        set_transient( $this->cooldown_transient( $key ), time(), $seconds );
    }

    /**
     * Build the ordered list of keys to attempt: round-robin start position
     * (persisted), keys currently on cooldown moved to the back as last resort.
     */
    private function ordered_keys() {
        $n = count( $this->api_keys );
        if ( $n === 0 ) {
            return [];
        }
        $start = (int) get_option( 'calca_gemini_rr_index', 0 ) % $n;
        // Advance the round-robin pointer for the next call so load spreads evenly.
        update_option( 'calca_gemini_rr_index', ( $start + 1 ) % $n, false );

        $rotated = [];
        for ( $i = 0; $i < $n; $i++ ) {
            $rotated[] = $this->api_keys[ ( $start + $i ) % $n ];
        }

        $available = [];
        $cooling   = [];
        foreach ( $rotated as $key ) {
            if ( $this->is_cooling_down( $key ) ) {
                $cooling[] = $key;
            } else {
                $available[] = $key;
            }
        }
        // Try fresh keys first, then cooling ones only if everything else failed.
        return array_merge( $available, $cooling );
    }

    public function generate_content( $system_instruction, $prompt ) {
        $keys_to_try = $this->ordered_keys();

        $full_prompt = "System Instruction:\n{$system_instruction}\n\nUser Request:\n{$prompt}";

        $body = [
            "contents" => [
                [
                    "parts" => [
                        ["text" => $full_prompt]
                    ]
                ]
            ],
            "generationConfig" => [
                "temperature"    => 0.7,
                "maxOutputTokens" => 8192,
                // Disable "thinking" so the full token budget is spent on the
                // answer (prevents empty responses when thinking eats the budget).
                "thinkingConfig" => [
                    "thinkingBudget" => 0
                ]
            ]
        ];

        $encoded_body = json_encode( $body );

        foreach ( $keys_to_try as $key ) {
            $masked_key = $this->key_label( $key );
            $log_msg = "Gemini: Requesting generation with model {$this->model} via {$this->api_version} (Key: {$masked_key})";
            calcatools_ai_seo_log( $log_msg );
            if ( defined( 'CALCATOOLS_TEST_MODE' ) ) {
                echo "[DEBUG] " . htmlspecialchars($log_msg) . "<br>";
            }

            $url = "https://generativelanguage.googleapis.com/{$this->api_version}/models/{$this->model}:generateContent?key={$key}";

            $response = wp_remote_post( $url, [
                'body'    => $encoded_body,
                'headers' => [ 'Content-Type' => 'application/json' ],
                'timeout' => 90
            ]);

            if ( is_wp_error( $response ) ) {
                $err = $response->get_error_message();
                $err_msg = "Gemini API Error with key {$masked_key}: {$err}. Retrying with next key...";
                calcatools_ai_seo_log( $err_msg );
                if ( defined( 'CALCATOOLS_TEST_MODE' ) ) {
                    echo "[DEBUG] " . htmlspecialchars($err_msg) . "<br>";
                }
                continue;
            }

            $code = wp_remote_retrieve_response_code( $response );
            $response_body = wp_remote_retrieve_body( $response );

            if ( defined( 'CALCATOOLS_TEST_MODE' ) ) {
                echo "[DEBUG] Key {$masked_key} returned status code: {$code}<br>";
                echo "[DEBUG] Response preview: " . htmlspecialchars( substr( $response_body, 0, 500 ) ) . "<br>";
            }

            if ( $code !== 200 ) {
                $err_data = json_decode( $response_body, true );
                $msg = isset( $err_data['error']['message'] ) ? $err_data['error']['message'] : 'Unknown error';
                $status = isset( $err_data['error']['status'] ) ? $err_data['error']['status'] : '';

                // Rate limit / quota exhaustion: cool this key down and rotate.
                if ( $code === 429 || $status === 'RESOURCE_EXHAUSTED' ) {
                    $this->start_cooldown( $key );
                    $err_msg = "Gemini RATE LIMIT ({$code} {$status}) on key {$masked_key}: {$msg}. Cooling down {$this->cooldown_seconds}s and rotating to next key...";
                } elseif ( $code === 403 || $status === 'PERMISSION_DENIED' ) {
                    // Hard key/project failure (denied access, bad key): park it
                    // for longer so it is not retried on every call, but still
                    // re-checked later in case access is restored.
                    $this->start_cooldown( $key, $this->denied_cooldown_seconds );
                    $err_msg = "Gemini ACCESS DENIED ({$code} {$status}) on key {$masked_key}: {$msg}. Parking key for {$this->denied_cooldown_seconds}s and rotating to next key...";
                } else {
                    $err_msg = "Gemini HTTP {$code} with key {$masked_key}: {$msg}. Retrying with next key...";
                }
                calcatools_ai_seo_log( $err_msg );
                if ( defined( 'CALCATOOLS_TEST_MODE' ) ) {
                    echo "[DEBUG] " . htmlspecialchars($err_msg) . "<br>";
                }
                continue;
            }

            $data = json_decode( $response_body, true );

            if ( isset( $data['candidates'][0]['content']['parts'][0]['text'] ) ) {
                $text = $data['candidates'][0]['content']['parts'][0]['text'];
                $succ_msg = "Gemini: Response successfully generated (" . strlen( $text ) . " characters)";
                calcatools_ai_seo_log( $succ_msg );
                if ( defined( 'CALCATOOLS_TEST_MODE' ) ) {
                    echo "[DEBUG] " . htmlspecialchars($succ_msg) . "<br>";
                }
                return $text;
            } else {
                $err_msg = "Gemini: Unexpected response structure with key {$masked_key}. Retrying with next key...";
                calcatools_ai_seo_log( $err_msg );
                if ( defined( 'CALCATOOLS_TEST_MODE' ) ) {
                    echo "[DEBUG] " . htmlspecialchars($err_msg) . "<br>";
                }
            }
        }

        $fail_msg = "Gemini: All keys exhausted or failed to generate content.";
        calcatools_ai_seo_log( $fail_msg );
        if ( defined( 'CALCATOOLS_TEST_MODE' ) ) {
            echo "[DEBUG] " . htmlspecialchars($fail_msg) . "<br>";
        }
        return false;
    }
}
