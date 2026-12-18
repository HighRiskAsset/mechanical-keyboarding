<?php
/**
 * Case-aware addresses.
 *
 * The server keeps capitals and small letters apart, so /Hydroform/ and /hydroform/ are two
 * names to it and only one of them is a page. A visitor who types an address, or follows a
 * link that an e-mail program or a phone keyboard has capitalised, should still arrive.
 *
 * This looks the requested address up folder by folder without regard to case. When exactly
 * one real folder or file answers to it, the visitor is sent to that one's address as it is
 * spelled on disk (a permanent redirect), so a page keeps a single address and a search
 * engine sees one page, not several. When nothing answers, the request is "not found" as
 * before.
 *
 * It only ever redirects. The real address is then served by the site's usual rules, so
 * nothing that is closed to visitors opens by being asked for in capitals. Names that start
 * with a dot are never looked up.
 *
 * Two ways in:
 * - a static site sends it every request that matches no file or folder (the site's
 *   .htaccess), and it answers the ones it cannot place with the nearest 404.html, as the
 *   server would have. That rule can name the 'lower' folders with
 *   E=CASE_AWARE_LOWER:name,name;
 * - a site whose "not found" page is PHP calls case_aware_redirect() at the top of that page
 *   and carries on with its own page when the call returns.
 *
 * Options of case_aware_redirect():
 *   'prefixes'  first parts of an address that are not folders, in small letters: the
 *               language codes of a site that serves /ru/page/ from the files of /page/;
 *   'private'   top-level names that are never looked up, in small letters;
 *   'lower'     top-level names whose addresses are made by rewrite rules and have no files
 *               to look up, in small letters: everything under them is spelled in small
 *               letters (the language switch at /set-lang/ru/page/).
 */

/** Small letters, for comparing names. */
function case_aware_lower(string $s): string {
    return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
}

/**
 * The address $uri should have been, or null when it is right as it stands or nothing
 * answers to it. $nearest is set to the deepest folder of the address that does exist.
 */
function case_aware_target(string $root, string $uri, array $opts = [], ?string &$nearest = null): ?string {
    $root    = rtrim($root, '/');
    $nearest = $root;
    $q       = strpos($uri, '?');
    $query   = $q === false ? '' : substr($uri, $q);
    $path    = rawurldecode($q === false ? $uri : substr($uri, 0, $q));
    if ($path === '' || $path[0] !== '/' || strlen($path) > 1024 || strpos($path, "\0") !== false) return null;

    $segs = array_values(array_filter(explode('/', $path), 'strlen'));
    if (count($segs) > 24) return null;

    $out = [];
    if ($segs && in_array(case_aware_lower($segs[0]), $opts['prefixes'] ?? [], true)) {
        $out[] = case_aware_lower(array_shift($segs));
    }
    if ($segs && in_array(case_aware_lower($segs[0]), $opts['private'] ?? [], true)) return null;
    if (!$out && $segs && in_array(case_aware_lower($segs[0]), $opts['lower'] ?? [], true)) {
        $canon = case_aware_lower($path);
        if ($canon === $path) return null;
        return implode('/', array_map('rawurlencode', explode('/', $canon))) . $query;
    }

    $dir   = $root;
    $isDir = true;
    foreach ($segs as $seg) {
        if (!$isDir || $seg[0] === '.') return null;
        $names = @scandir($dir) ?: [];
        if (in_array($seg, $names, true)) {
            $name = $seg;
        } else {
            $want = case_aware_lower($seg);
            $hits = [];
            foreach ($names as $n) {
                if ($n[0] !== '.' && case_aware_lower($n) === $want) $hits[] = $n;
            }
            if (count($hits) !== 1) return null;    // nothing by that name, or two that differ only by case
            $name = $hits[0];
        }
        $out[] = $name;
        $dir  .= '/' . $name;
        $isDir = is_dir($dir);
        if ($isDir) $nearest = $dir;
    }

    // A folder's address ends in a slash, a file's does not.
    $canon = '/' . implode('/', $out) . ($out && $isDir ? '/' : '');
    if ($canon === $path) return null;
    return '/' . implode('/', array_map('rawurlencode', $out)) . ($out && $isDir ? '/' : '') . $query;
}

/** Send the visitor to the address as it is spelled on disk, or return when there is none. */
function case_aware_redirect(string $root, array $opts = [], ?string &$nearest = null): void {
    $to = case_aware_target($root, (string)($_SERVER['REQUEST_URI'] ?? '/'), $opts, $nearest);
    if ($to === null) return;
    // 301 for a page view; 308 keeps the method and body of anything else.
    $view = in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true);
    header('Location: ' . $to, true, $view ? 301 : 308);
    exit;
}

// Asked for by the web server itself (a static site's .htaccess), not included by a page.
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    $nearest = __DIR__;
    $lower   = (string)($_SERVER['CASE_AWARE_LOWER'] ?? $_SERVER['REDIRECT_CASE_AWARE_LOWER'] ?? '');
    $opts    = ['lower' => array_values(array_filter(array_map('trim', explode(',', case_aware_lower($lower))), 'strlen'))];
    case_aware_redirect(__DIR__, $opts, $nearest);

    // Nothing answers: "not found", with the page the server would have shown, which is the
    // 404.html of the nearest folder that has one (a language edition has its own).
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-cache');
    header('X-Robots-Tag: noindex');
    for ($dir = $nearest; strncmp($dir, __DIR__, strlen(__DIR__)) === 0; $dir = dirname($dir)) {
        if (is_file($dir . '/404.html')) {
            readfile($dir . '/404.html');
            exit;
        }
        if ($dir === __DIR__) break;
    }
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
       . '<title>404 Not Found</title><h1>Not Found</h1><p>The requested address was not found on this server.</p></html>';
}
