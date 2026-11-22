<?php

declare(strict_types=1);

/*
 A tiny site for LinkCheckerCurlTransferTest, run as the router script of PHP's
 built-in web server (with output_buffering=0, so flush() sends at once):

   /whole  a whole page with a backlink
   /stall  sends its first bytes, then stalls for 5 seconds before the backlink
   /big    300 KB of text, more than LinkChecker reads
*/

$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);

if ($path === '/whole') {
    echo '<p>All here.</p><a href="https://owner.test/">Owner</a>';
} elseif ($path === '/stall') {
    header('Content-Type: text/html');
    echo '<p>Our affiliates:</p>';
    flush();
    sleep(5);
    echo '<a href="https://owner.test/">Owner</a>';
} elseif ($path === '/big') {
    echo str_repeat('a', 300000);
} else {
    http_response_code(404);
}
