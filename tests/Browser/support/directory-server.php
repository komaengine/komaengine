<?php

// Release smokes only (browser QA, core update staging): answers as
// komaengine.com on a smoke's private network with the run's throwaway
// certificate, serving the signed documents and packages in /site. GET /path
// serves /site/path with its length; anything else is a 404. One connection
// at a time.
$context = stream_context_create(['ssl' => ['local_cert' => '/ca/site.pem', 'local_pk' => '/ca/site.key']]);
$server = stream_socket_server('tls://0.0.0.0:443', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context)
    or exit("listen failed: {$error}\n");
fwrite(STDOUT, "listening\n");
while (true) {
    $client = @stream_socket_accept($server, -1);
    if ($client === false) {
        continue;
    }
    $line = (string) fgets($client);
    while (($header = fgets($client)) !== false && trim($header) !== '') {
    }
    $path = preg_match('#\AGET (/[A-Za-z0-9._/-]*) HTTP/1\.[01]#', $line, $m) === 1 && ! str_contains($m[1], '..') ? '/site'.$m[1] : null;
    $body = $path !== null && is_file($path) ? (string) file_get_contents($path) : null;
    fwrite($client, $body === null
        ? "HTTP/1.1 404 Not Found\r\nContent-Length: 0\r\nConnection: close\r\n\r\n"
        : "HTTP/1.1 200 OK\r\nContent-Type: application/octet-stream\r\nContent-Length: ".strlen($body)."\r\nConnection: close\r\n\r\n".$body);
    fwrite(STDOUT, trim($line).' -> '.($body === null ? 404 : 200)."\n");
    fclose($client);
}
