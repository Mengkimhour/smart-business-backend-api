<?php

/*
 * The servers in front of the application (nginx, a load balancer). Only these addresses may tell
 * the application the real address of a visitor and that the visitor uses HTTPS. Everybody else who
 * sends X-Forwarded-For is ignored, so nobody can hide from the rate limits.
 *
 * TRUSTED_PROXIES is a list of addresses or networks, for example "10.10.0.5,172.30.0.0/24".
 * "*" is refused on purpose. Empty means: no proxy.
 */
return [
    'proxies' => env('TRUSTED_PROXIES', ''),
];
