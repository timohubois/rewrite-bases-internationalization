<?php

/**
 * Run with PHP against a disposable, loopback-only WordPress installation.
 * Usage: php tests/rewrite-routing.php /path/to/wp-load.php
 */

if (PHP_SAPI !== 'cli' || !isset($argv[1]) || basename($argv[1]) !== 'wp-load.php' || !is_file($argv[1])) {
    echo "Pass the path to wp-load.php in a disposable WordPress installation.\n";
    exit(1);
}

// Set request state before booting Core.
$_SERVER['HTTP_HOST'] = '127.0.0.1';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['PHP_SELF'] = '/index.php';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
$_SERVER['REQUEST_METHOD'] = 'GET';
require $argv[1];

$localizer = \RewriteBasesI18n\Features\RewriteBaseLocalizer::getInstance();
$home = wp_parse_url(home_url('/'));
if (!in_array($home['host'] ?? '', ['localhost', '127.0.0.1', '[::1]'], true) || !$wp_rewrite->using_permalinks()) {
    echo "Use a disposable loopback site with pretty permalinks.\n";
    exit(1);
}

function expectRouting(bool $condition, string $message): void
{
    if (!$condition) {
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed CLI assertion text.
        throw new RuntimeException($message);
    }
}

function matchesAuthor(string $url): bool
{
    $_SERVER['REQUEST_URI'] = wp_parse_url($url, PHP_URL_PATH);
    $request = new WP();
    return $request->parse_request() && ($request->query_vars['author_name'] ?? '') === 'qa-author';
}

$prefix = 'rewrite-bases-internationalization_';
$authorOption = $prefix . 'rewrite_bases_author_base';
$pageOption = $prefix . 'rewrite_bases_page_base';
$fingerprintOption = $prefix . 'runtime_bases_fingerprint';
$missing = new stdClass();
$saved = [];
foreach ([$authorOption, $pageOption, $fingerprintOption, 'rewrite_rules', 'WPLANG'] as $option) {
    $saved[$option] = get_option($option, $missing);
}

try {
    update_option('WPLANG', '');
    update_option($authorOption, 'people');
    $localizer->updateRewriteBases();
    $previous = get_author_posts_url(123, 'qa-author');
    expectRouting(matchesAuthor($previous), 'The initial author link must route.');
    $oldRules = get_option('rewrite_rules');

    update_option($authorOption, sanitize_title('作者'));
    $localizer->updateRewriteBases();
    expectRouting(get_option('rewrite_rules', $missing) === $missing, 'A changed base must invalidate saved rules.');
    $link = get_author_posts_url(123, 'qa-author');
    $encoded = str_replace('作者', rawurlencode('作者'), $link);
    expectRouting(str_contains(rawurldecode($link), '/作者/'), 'Core must generate the configured base.');
    expectRouting(matchesAuthor($encoded), 'An uppercase percent-encoded author link must route.');
    expectRouting(matchesAuthor(strtolower($encoded)), 'A lowercase percent-encoded author link must route.');
    expectRouting(!matchesAuthor($previous), 'The old author link must no longer use the author rule.');
    $newRules = get_option('rewrite_rules');
    expectRouting(is_array($newRules) && $newRules !== $oldRules, 'Core must persist the refreshed rule set.');

    $localizer->updateRewriteBases();
    expectRouting(get_option('rewrite_rules') === $newRules, 'An unchanged base must keep the persisted rules.');

    // If Core has no rules to delete, keep the refresh pending until it can be confirmed.
    $fingerprint = get_option($fingerprintOption);
    delete_option('rewrite_rules');
    update_option($authorOption, 'writers');
    $localizer->updateRewriteBases();
    expectRouting(get_option($fingerprintOption) === $fingerprint, 'Missing rules must leave the refresh pending.');
    $link = get_author_posts_url(123, 'qa-author');
    expectRouting(matchesAuthor($link), 'Core must build the missing rules using the current base.');
    $localizer->updateRewriteBases();
    expectRouting(get_option($fingerprintOption) !== $fingerprint, 'The retry must record the new fingerprint.');
    expectRouting(matchesAuthor($link), 'The link must still route after the retry.');

    // Published versions treated a stored zero as the default, not as a custom base.
    update_option($pageOption, '0');
    $localizer->updateRewriteBases();
    expectRouting($wp_rewrite->pagination_base === 'page', 'Legacy zero must use the native pagination base.');
    expectRouting(str_ends_with(get_pagenum_link(2, false), '/page/2/'), 'Core must generate native pagination.');
} finally {
    foreach ($saved as $option => $value) {
        if ($value === $missing) {
            delete_option($option);
        } else {
            update_option($option, $value);
        }
    }
}

echo "Rewrite routing, rule refresh and legacy zero checks passed.\n";
