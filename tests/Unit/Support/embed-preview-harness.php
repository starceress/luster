<?php

declare(strict_types=1);

/*
 Runs member-save-harness.php with LUSTER_BASE at a temp copy of Luster's embeds.
 Admin pages that run real embeds (the Embed Codes preview, the Compat Test) find
 them under LUSTER_BASE, and an embed boots from the bootstrap.php beside it. Here
 that bootstrap hands back the harness's own Application, so nothing reaches the
 live config/app.php or its database.

 Usage: the same as member-save-harness.php.
*/

$root = dirname(__DIR__, 3);
$tree = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_preview_' . uniqid('', true);
mkdir($tree . '/public/embed', 0777, true);
mkdir($tree . '/vendor');
mkdir($tree . '/config');
file_put_contents($tree . '/vendor/autoload.php', "<?php\n");
file_put_contents($tree . '/config/app.php', "<?php\nreturn [];\n");
file_put_contents($tree . '/bootstrap.php', "<?php\nreturn \$GLOBALS['lusterHarnessApp'];\n");
foreach (glob($root . '/public/embed/*.php') ?: [] as $file) {
    copy($file, $tree . '/public/embed/' . basename($file));
}

define('LUSTER_BASE', $tree);

register_shutdown_function(static function () use ($tree): void {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tree, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $path) {
        $path->isDir() ? rmdir((string) $path) : unlink((string) $path);
    }
    rmdir($tree);
});

require __DIR__ . '/member-save-harness.php';
