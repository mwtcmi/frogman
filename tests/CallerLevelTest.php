<?php
/**
 * Regression tests for AbstractTool::resolveCallerLevel(), the permission
 * level runTool() enforces (GHSA-rg23-4fqp-2jj6).
 *
 * Dependency-free: no PHPUnit, no FreePBX bootstrap. Run with:
 *   php tests/CallerLevelTest.php
 * Exits non-zero on any failure.
 *
 * The bug: for FreePBX GUI sessions the level was looked up from a username
 * parsed out of the caller-supplied session ID, and when none could be
 * parsed the check was skipped. The resolver takes no session ID at all;
 * these tests pin down that it fails closed.
 */

require_once __DIR__ . '/../Tools/AbstractTool.php';

use FreePBX\modules\Frogman\Tools\AbstractTool;

$failures = 0;
function check($cond, $label) {
	global $failures;
	echo ($cond ? 'PASS ' : 'FAIL ') . $label . "\n";
	if (!$cond) $failures++;
}

// Stub for oc_permissions + FreePBX sections lookup.
$levels = ['fulladmin' => 'admin', 'writer' => 'write', 'restricted' => 'read', 'weird' => 'superuser'];
$lookedUp = [];
$lookup = function ($u) use ($levels, &$lookedUp) { $lookedUp[] = $u; return $levels[$u] ?? 'read'; };
$r = function ($ctx, $sapi = 'apache2handler') use ($lookup) { return AbstractTool::resolveCallerLevel($ctx, $sapi, $lookup); };

// API tokens and localhost carry their own level.
check($r(['user' => 'tok', 'level' => 'write']) === 'write', 'API token level is used as-is');
check($r(['user' => 'localhost', 'level' => 'admin']) === 'admin', 'localhost level is used as-is');
check($r(['user' => 'tok', 'level' => 'root']) === 'read', 'unknown token level fails closed to read');

// GUI sessions: level comes from the authenticated username only.
check($r(['user' => 'restricted', 'level' => null]) === 'read', 'restricted GUI user resolves to read');
check($r(['user' => 'writer', 'level' => null]) === 'write', 'GUI user with write tier resolves to write');
check($r(['user' => 'fulladmin', 'level' => null]) === 'admin', 'GUI user with admin tier resolves to admin');
check($r(['user' => 'weird', 'level' => null]) === 'read', 'unrecognised stored level fails closed to read');
$lookedUp = [];
$r(['user' => 'restricted', 'level' => null]);
check($lookedUp === ['restricted'], 'lookup is called with the authenticated username, nothing else');

// No identity: CLI is admin by runtime mode, anything else fails closed.
check($r(null, 'cli') === 'admin', 'CLI (no auth context) is admin');
check($r(null, 'apache2handler') === 'read', 'web request with no auth context fails closed to read');
check($r(null, 'fpm-fcgi') === 'read', 'FPM request with no auth context fails closed to read');
check($r(['user' => '', 'level' => null]) === 'read', 'empty GUI username fails closed to read');
check($r(['user' => 'restricted', 'level' => null], 'cli') === 'read', 'auth context wins over CLI mode');

// The resolver must not accept a session ID: a spoofed "adminuser-xxxxxxxxxx"
// can no longer influence anything because there is no parameter for it.
$m = new ReflectionMethod(AbstractTool::class, 'resolveCallerLevel');
$names = array_map(function ($p) { return $p->getName(); }, $m->getParameters());
check($names === ['authContext', 'sapi', 'lookup'], 'resolver has no session ID input');

exit($failures ? 1 : 0);
