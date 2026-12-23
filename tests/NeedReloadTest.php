<?php
/**
 * Regression tests for fm_need_reload.
 *
 * Dependency-free: no PHPUnit, no FreePBX bootstrap. Run with:
 *   php tests/NeedReloadTest.php
 * Exits non-zero on any failure.
 *
 * The stub mirrors FreePBX 17's check_reload_needed() in
 * admin/libraries/utility.functions.php, including the behaviour that
 * caused the bug: without $implicit_grant it returns false unless
 * $_SESSION['AMP_user'] is an admin allowed to Apply Config, so a CLI,
 * API or MCP call (no GUI session) always looked like "no pending changes".
 */

require_once __DIR__ . '/../Tools/NeedReload.php';

use FreePBX\modules\Frogman\Tools\NeedReload;

$GLOBALS['stub_need_reload'] = 'false';
$GLOBALS['stub_develreload'] = false;

function check_reload_needed($implicit_grant = false) {
	if (!$implicit_grant && empty($_SESSION['AMP_user'])) {
		return false;
	}
	return ($GLOBALS['stub_need_reload'] === 'true' || $GLOBALS['stub_develreload']);
}

$failures = 0;
function check($cond, $label) {
	global $failures;
	echo ($cond ? 'PASS ' : 'FAIL ') . $label . "\n";
	if (!$cond) $failures++;
}

$tool = new NeedReload(null, null);
unset($_SESSION);

$GLOBALS['stub_need_reload'] = 'true';
$r = $tool->execute([], []);
check($r['needs_reload'] === true, 'flag set, no GUI session: reports reload needed');
check(is_string($r['details']) && $r['details'] !== 'No pending changes', 'flag set: details describes pending changes');

$GLOBALS['stub_need_reload'] = 'false';
$r = $tool->execute([], []);
check($r['needs_reload'] === false, 'flag clear: no reload needed');
check($r['details'] === 'No pending changes', 'flag clear: details says no pending changes');

$GLOBALS['stub_develreload'] = true;
$r = $tool->execute([], []);
check($r['needs_reload'] === true, 'DEVELRELOAD still forces reload needed');

exit($failures ? 1 : 0);
