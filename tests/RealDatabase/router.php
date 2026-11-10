<?php

declare(strict_types=1);

/*
 PHP's built-in web server doesn't read .htaccess, so this does the same job as
 the rewrite rules in public/.htaccess while the check runs.
*/

$root = (string) $_SERVER['DOCUMENT_ROOT'];
$path = rawurldecode((string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH));

// Real files and folders are served as they are.
if (is_file($root . $path) || is_dir($root . $path)) {
    return false;
}

if (!str_starts_with($path, '/public/')) {
    http_response_code(404);
    return true;
}

$script = preg_match('#^/public/admin(/.*)?$#', $path) === 1 ? 'admin.php' : 'index.php';

// Luster works out its own address from these, the same way it does under Apache.
$_SERVER['SCRIPT_NAME']     = '/public/' . $script;
$_SERVER['PHP_SELF']        = '/public/' . $script;
$_SERVER['SCRIPT_FILENAME'] = $root . '/public/' . $script;

require $root . '/public/' . $script;
