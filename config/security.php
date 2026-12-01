<?php

return [
    /*
    | Strict-Transport-Security max-age in seconds, sent on HTTPS responses only. 0 turns it off. Subdomains are deliberately not included
    | (no includeSubDomains, no preload): the other Dot platforms sit on neighbouring subdomains and set their own.
    */
    'hsts_seconds' => (int) env('SECURITY_HSTS_SECONDS', 15552000),   // 180 days

    /*
    | The Content-Security-Policy is ENFORCED and nonce-based. SECURITY_CSP_REPORT_ONLY=true is the kill-switch back to report-only without a
    | deploy: the browser then reports what the policy would have blocked (to /csp-report) and blocks nothing.
    */
    'csp_report_only' => (bool) env('SECURITY_CSP_REPORT_ONLY', false),

    /*
    | Where the browser may connect (connect-src) besides this host: the public Reverb websocket for the live board, built from the same
    | REVERB_HOST/PORT/SCHEME the front end is compiled with (EA-1, S-11). Null when realtime is not configured.
    */
    'realtime_origin' => filled(env('REVERB_HOST'))
        ? (env('REVERB_SCHEME', 'https') === 'https' ? 'wss' : 'ws').'://'.env('REVERB_HOST').':'.(int) env('REVERB_PORT', env('REVERB_SCHEME', 'https') === 'https' ? 443 : 80)
        : null,

];
