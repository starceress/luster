<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Proves the compatibility bridge files are safe on old PHP.

 The files in public/compat/ go into old fanlisting folders, and a folder can
 still run PHP older than Luster's 8.1. There, every include has to show one
 short line ("This part of the page needs PHP 8.1 or newer...") instead of an
 error, and none of Luster may load, because Luster's own code needs 8.1.

 How to run it:

     php tests/OldPhp/run.php

 GitHub runs it on PHP 5.6, 7.4 and 8.0 (the old-php job in
 .github/workflows/tests.yml). Most machines have no old PHP, so on PHP 8.1 or
 newer it checks the bridges' other early stop instead: a LUSTER_PATH that
 doesn't point at a Luster folder. That one has to show its own short line,
 also before anything from Luster loads. It exits with 1 when anything fails.

 What it does:
  1. Lints every .php file in public/compat/ with this PHP (php -l). The output
     has to be exactly "No syntax errors detected", so a warning while reading
     the file (like PHP 5.6's "Unsupported declare 'strict_types'") fails too.
  2. Copies each set's folder to a temporary folder and fills in LUSTER_PATH the
     way the admin download does: the real Luster folder on old PHP (so Luster
     could load, and mustn't), a folder that isn't there on PHP 8.1+.
  3. Runs every wrapper twice from a small host page, with every error shown
     (display_errors=1, error_reporting=-1). The page has to show exactly the
     expected line, twice: no notice, no warning, no server path.
  4. Checks which files the host page loaded (get_included_files()): only the
     host page, the wrapper and luster-bridge.php. So no Luster file ran.

 A few files don't load the bridge (CompatBridgeTest::WITHOUT_BRIDGE).
 Fanatically's whatis prints TFL's own text, and Fanatically's extended stats,
 Listing Admin's lyrics and quotes and Enthusiast's credits only leave a
 comment. They have to show exactly that and load nothing but themselves.

 Fanatically's head goes in the page's <head>, where nothing may show, so its
 line is the same words in a comment instead. Its $fan_* values have to be
 there too (empty), so the page's own <head> code has no warnings.

 This file has to run on PHP 5.6 too, so unlike Luster's other PHP files it has
 no declare(strict_types=1) (PHP 5.6 warns about it), no type declarations and
 no ?? operator.
*/

error_reporting(-1);
ini_set('display_errors', '1');

$root     = dirname(dirname(__DIR__));
$compat   = $root . '/public/compat';
$isOldPhp = PHP_VERSION_ID < 80100;

// The variable each set's pages use to pick their listing, set the way an old page would.
$ownVariable = array(
    'fanatically'   => '$fanatically_listing_id = 1;',
    'listing-admin' => '$fKey = 1;',
    'enthusiast'    => '$listing = 1;',
    'codesort'      => '$listing = 1;',
);

// Files that don't load the bridge (CompatBridgeTest::WITHOUT_BRIDGE): what each one
// shows, or null for "only its own comment".
$withoutBridge = array(
    'fanatically/show-fanatically-whatis.php' => '<div class="fl-whatis"><p>A fanlisting is simply an online list of '
        . 'fans of a subject, such as a TV show, actor, or musician, that is created by an individual and open for fans '
        . 'from around the world to join. There are no costs, and the only requirements to join a fanlisting are your '
        . 'name and country. Fanlistings do not have to be large sites (although some are), they are just a place where '
        . 'you can sign up with other fans.</p></div>',
    'fanatically/show-fanatically-stats-extended.php' => null,
    'listing-admin/show-lyrics.php'                   => null,
    'listing-admin/show-quotes.php'                   => null,
    'enthusiast/show_credits.php'                     => null,
);

// Files for the page's <head>: their line is a comment, and the host page then uses
// the values they set.
$quiet = array(
    'fanatically/show-fanatically-head.php' => 'echo $fan_title . $fan_subject . $fan_description . $fan_url . $fan_image_url'
        . " . implode('', \$fan_listing);",
);

if ($isOldPhp) {
    $why          = 'This part of the page needs PHP 8.1 or newer. '
        . 'Your host&#039;s control panel can switch this folder&#039;s PHP version.';
    $expectedLine = '<p class="fl-errors">' . $why . '</p>';
} else {
    $why          = 'LUSTER_PATH in luster-bridge.php does not point at a Luster folder. '
        . 'Download the bridge again from Admin, Collective, Migration & Bridges.';
    $expectedLine = '<p class="fl-errors">Luster embed error: this part of the page couldn&#039;t be shown.</p>'
        . '<!-- Luster compat: ' . $why . ' -->';
}
$expectedQuiet = '<!-- Luster compat: ' . $why . ' -->';

$failures = array();
$checked  = 0;

echo 'Bridge files on PHP ' . PHP_VERSION . ($isOldPhp
    ? ": every include has to say it needs PHP 8.1.\n"
    : ": PHP 8.1 or newer, so this checks a LUSTER_PATH that isn't Luster instead.\n");

$sets = array_keys($ownVariable);
foreach (scandir($compat) as $entry) {
    if ($entry !== '.' && $entry !== '..' && is_dir($compat . '/' . $entry) && !in_array($entry, $sets, true)) {
        $failures[] = "public/compat/{$entry} is a set this check doesn't know. Add its variable to \$ownVariable.";
    }
}

$temp = sys_get_temp_dir() . '/luster_oldphp_' . str_replace('.', '', uniqid('', true));
if (!mkdir($temp, 0777, true)) {
    echo "Couldn't make a temporary folder in " . sys_get_temp_dir() . "\n";
    exit(1);
}

foreach ($sets as $set) {
    $source = $compat . '/' . $set;
    $folder = $temp . '/' . $set;
    mkdir($folder);

    $files = glob($source . '/*.php');
    if ($files === false || $files === array()) {
        $failures[] = "public/compat/{$set} has no PHP files.";
        continue;
    }

    // 1. Lint, and copy into the temporary folder the way the download does.
    $wrappers = array();
    foreach ($files as $file) {
        $name = $set . '/' . basename($file);

        $lint = runPhp(array('-d', 'display_errors=1', '-d', 'error_reporting=-1', '-d', 'log_errors=0', '-l', $file));
        if (trim($lint['output']) !== 'No syntax errors detected in ' . $file || $lint['code'] !== 0) {
            $failures[] = "{$name} doesn't lint cleanly:\n" . $lint['output'];
        }
        $checked++;

        $code = file_get_contents($file);
        if (basename($file) === 'luster-bridge.php') {
            $path = $isOldPhp ? str_replace('\\', '/', $root) : str_replace('\\', '/', $temp) . '/no-luster-here';
            $code = str_replace("'%%LUSTER_PATH%%'", var_export($path, true), $code, $filledIn);
            if ($filledIn !== 1) {
                $failures[] = "{$name} has no '%%LUSTER_PATH%%' line to fill in.";
            }
        } else {
            $wrappers[] = basename($file);
        }
        file_put_contents($folder . '/' . basename($file), $code);
    }

    if (!is_file($folder . '/luster-bridge.php')) {
        $failures[] = "public/compat/{$set} has no luster-bridge.php.";
        continue;
    }

    // 2. Run each wrapper twice from a host page.
    foreach ($wrappers as $wrapper) {
        $name = $set . '/' . $wrapper;
        $host = $folder . '/host-' . $wrapper;
        file_put_contents($host, "<?php\n"
            . $ownVariable[$set] . "\n"
            . "include __DIR__ . '/{$wrapper}';\n"
            . "include __DIR__ . '/{$wrapper}';\n"
            . (isset($quiet[$name]) ? $quiet[$name] . "\n" : '')
            . "echo \"\\n[LOADED]\\n\" . implode(\"\\n\", get_included_files());\n");

        $run   = runPhp(array(
            '-d', 'display_errors=1', '-d', 'display_startup_errors=1', '-d', 'error_reporting=-1',
            '-d', 'html_errors=0', '-d', 'log_errors=0', '-d', 'output_buffering=0', $host,
        ));
        $parts = explode("\n[LOADED]\n", $run['output'], 2);
        $page  = $parts[0];
        $isStub = array_key_exists($name, $withoutBridge);

        if ($run['code'] !== 0 || count($parts) !== 2) {
            $failures[] = "{$name} stopped the page (exit code {$run['code']}):\n" . $run['output'];
            continue;
        }

        if ($isStub && $withoutBridge[$name] === null) {
            // Two comments and nothing else: neither may have a --> inside it.
            if (preg_match('/^(<!-- Luster compat: (?:(?!-->)[^\n])* -->){2}$/', $page) !== 1) {
                $failures[] = "{$name} should show only its own comment, twice. It showed:\n" . $page;
            }
        } else {
            $once = $isStub ? $withoutBridge[$name] : (isset($quiet[$name]) ? $expectedQuiet : $expectedLine);
            if ($page !== $once . $once) {
                $failures[] = "{$name} should show exactly this, twice:\n{$once}\nIt showed:\n" . $page;
            }
        }

        $paths = array($root, $temp);
        foreach (array($root, $temp) as $path) {
            $paths[] = str_replace('\\', '/', $path);
            $paths[] = str_replace('/', '\\', $path);
        }
        foreach ($paths as $path) {
            if (strpos($page, $path) !== false) {
                $failures[] = "{$name} shows a server path on the page:\n" . $page;
                break;
            }
        }

        // 3. Nothing but the host page, the wrapper and the bridge was loaded.
        $expected = array(realpath($host), realpath($folder . '/' . $wrapper));
        if (!$isStub) {
            $expected[] = realpath($folder . '/luster-bridge.php');
        }
        $loaded = array();
        foreach (explode("\n", $parts[1]) as $line) {
            $real     = realpath($line);
            $loaded[] = $real === false ? $line : $real;
        }
        sort($expected);
        sort($loaded);
        if ($loaded !== $expected) {
            $failures[] = "{$name} loaded other files:\n" . implode("\n", $loaded);
        }

        $checked++;
    }
}

removeFolder($temp);

if ($failures !== array()) {
    echo "\n" . implode("\n\n", $failures) . "\n\n" . count($failures) . " problem(s).\n";
    exit(1);
}

echo "All {$checked} checks passed.\n";
exit(0);

/**
 * Runs this same PHP with the given arguments and returns its exit code and
 * everything it printed (errors included), with Windows line endings evened out
 * and the blank lines at the end left off.
 */
function runPhp($arguments)
{
    $command = escapeshellarg(PHP_BINARY);
    foreach ($arguments as $argument) {
        $command .= ' ' . escapeshellarg($argument);
    }

    $lines = array();
    $code  = 0;
    exec($command . ' 2>&1', $lines, $code);

    return array('code' => $code, 'output' => rtrim(str_replace("\r", '', implode("\n", $lines))));
}

function removeFolder($folder)
{
    foreach (scandir($folder) as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $folder . '/' . $entry;
        if (is_dir($path)) {
            removeFolder($path);
        } else {
            unlink($path);
        }
    }
    rmdir($folder);
}
