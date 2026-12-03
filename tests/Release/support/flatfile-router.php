<?php

/*
 * Router for PHP's built-in server in the release smokes that serve a
 * flat-file install: files that exist under public/ are served as they are,
 * everything else goes to public/index.php. Paths come from KOMA_APP_ROOT on
 * every request, never from the server's working directory, so the site
 * keeps answering from the right folder after a one-click update swaps it.
 */

$public = rtrim((string) getenv('KOMA_APP_ROOT'), '/').'/public';
$path = urldecode((string) (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/'));

if ($path !== '/' && ! str_contains($path, '..') && is_file($public.$path)) {
    return false;
}

chdir($public);
require $public.'/index.php';
