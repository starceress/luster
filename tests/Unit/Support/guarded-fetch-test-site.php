<?php

declare(strict_types=1);

/*
 A tiny site for GuardedFetchCurlTransferTest, run as the router script of PHP's
 built-in web server (with output_buffering=0, so flush() sends at once):

   /echo        says which user agent and If-None-Match it was sent, with an ETag
                and a Last-Modified of its own
   /stall       sends its first bytes, then stalls for 5 seconds before the rest
   /big         300 KB of text
   /gzip-small  a short text sent gzipped
   /gzip-big    300 KB of text sent gzipped (about 300 bytes on the wire)
   /redirect    a 302 with a Location, which must not be followed
*/

$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);

if ($path === '/echo') {
    header('ETag: "echo-1"');
    header('Last-Modified: Sat, 21 Nov 2026 10:02:00 GMT');
    echo 'UA=' . ($_SERVER['HTTP_USER_AGENT'] ?? '') . "\n";
    echo 'INM=' . ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') . "\n";
} elseif ($path === '/stall') {
    header('Content-Type: application/rss+xml');
    echo '<rss><channel><item>';
    flush();
    sleep(5);
    echo '</item></channel></rss>';
} elseif ($path === '/big') {
    echo str_repeat('a', 300000);
} elseif ($path === '/gzip-small') {
    header('Content-Encoding: gzip');
    echo gzencode('unpacked before it was read');
} elseif ($path === '/gzip-big') {
    header('Content-Encoding: gzip');
    echo gzencode(str_repeat('a', 300000));
} elseif ($path === '/redirect') {
    header('Location: /echo', true, 302);
    echo 'moved';
} else {
    http_response_code(404);
}
