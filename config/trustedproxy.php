<?php

return [

    /*
    | Comma-separated IPs / CIDR ranges of the load balancer or reverse proxy in
    | front of the app. Empty (default) trusts no proxy, so request()->ip() is
    | the TCP peer. When the app sits behind a proxy, set this to the proxy's
    | addresses so per-IP rate limits (Feeder, PayHere, Meta webhooks) key on the
    | real client instead of sharing one bucket. Never use "*" on a host that is
    | reachable directly from the internet: clients could then spoof
    | X-Forwarded-For to evade the limits.
    */
    'proxies' => env('TRUSTED_PROXIES', ''),

];
