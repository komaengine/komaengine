<?php

/*
| The reverse proxies and CDNs in front of this site, as addresses or CIDR
| ranges with commas between them: TRUSTED_PROXIES in the server environment
| (docs/install/reverse-proxy.md). Laravel reads `proxies` on every request.
| `refused` holds the entries that are not used; koma:doctor and System health
| show them. Empty: nobody is trusted, and forwarded headers are ignored.
*/
return App\Support\TrustedProxies::parse(env('TRUSTED_PROXIES'));
