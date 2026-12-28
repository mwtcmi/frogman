<?php
/**
 * Regression tests for AbstractTool::crossSiteRefusal(), the CSRF guard on
 * requests authenticated by a FreePBX GUI session cookie
 * (GHSA-v585-c3vv-x76j).
 *
 * Dependency-free: no PHPUnit, no FreePBX bootstrap. Run with:
 *   php tests/CrossSiteTest.php
 * Exits non-zero on any failure.
 */

require_once __DIR__ . '/../Tools/AbstractTool.php';

use FreePBX\modules\Frogman\Tools\AbstractTool;

$failures = 0;
function check($cond, $label) {
	global $failures;
	echo ($cond ? 'PASS ' : 'FAIL ') . $label . "\n";
	if (!$cond) $failures++;
}
function req(array $extra) {
	return array_merge(['HTTP_HOST' => 'pbx.example.com', 'REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/json'], $extra);
}
$ok = function ($s) { return AbstractTool::crossSiteRefusal($s) === null; };

// What the Frogman GUI page sends.
check($ok(req(['HTTP_ORIGIN' => 'https://pbx.example.com'])), 'GUI chat/tool POST (same Origin, JSON) is allowed');
check($ok(req(['HTTP_ORIGIN' => 'https://pbx.example.com', 'CONTENT_TYPE' => 'application/json; charset=UTF-8'])), 'JSON with charset is allowed');
check($ok(req(['HTTP_ORIGIN' => 'https://PBX.example.com:443'])), 'default port and case differences are normalised');
check($ok(['HTTP_HOST' => 'pbx.example.com:6443', 'REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/json', 'HTTP_ORIGIN' => 'https://pbx.example.com:6443']), 'non-default port matches when both carry it');
check($ok(['HTTP_HOST' => 'pbx.example.com', 'REQUEST_METHOD' => 'GET', 'HTTP_REFERER' => 'https://pbx.example.com/admin/config.php?display=frogman']), 'GUI download/stream GET with same-site Referer is allowed');
check($ok(req(['HTTP_HOST' => '10.0.0.5', 'HTTP_X_FORWARDED_HOST' => 'pbx.example.com', 'HTTP_ORIGIN' => 'https://pbx.example.com'])), 'reverse proxy: Origin matching X-Forwarded-Host is allowed');

// What a cross-site page can make a browser send.
check(!$ok(req(['HTTP_ORIGIN' => 'https://evil.example', 'CONTENT_TYPE' => 'text/plain'])), 'cross-site text/plain form POST is refused');
check(!$ok(req(['HTTP_ORIGIN' => 'https://evil.example'])), 'cross-site Origin is refused even with JSON');
check(!$ok(req(['HTTP_ORIGIN' => 'https://pbx.example.com.evil.example'])), 'look-alike host suffix is refused');
check(!$ok(req(['HTTP_ORIGIN' => 'https://evil.example', 'HTTP_REFERER' => 'https://pbx.example.com/admin/'])), 'Origin wins over a matching Referer');
check(!$ok(req(['HTTP_ORIGIN' => 'null'])), 'opaque Origin (sandboxed iframe, data: URL) is refused');
check(!$ok(req([])), 'no Origin and no Referer is refused');
check(!$ok(req(['HTTP_ORIGIN' => 'https://pbx.example.com', 'CONTENT_TYPE' => 'text/plain'])), 'same-origin POST with text/plain is refused');
check(!$ok(req(['HTTP_ORIGIN' => 'https://pbx.example.com', 'CONTENT_TYPE' => 'application/x-www-form-urlencoded'])), 'same-origin form-encoded POST is refused');
check(!$ok(['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/json', 'HTTP_ORIGIN' => 'https://pbx.example.com']), 'missing Host header is refused');
check(!$ok(['HTTP_HOST' => 'pbx.example.com', 'REQUEST_METHOD' => 'GET', 'HTTP_REFERER' => 'https://evil.example/page']), 'cross-site GET via Referer is refused');

exit($failures ? 1 : 0);
