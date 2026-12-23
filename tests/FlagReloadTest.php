<?php
/**
 * Regression tests for AbstractTool::flagReloadIfNeeded(), which runTool()
 * calls after every successful tool execution.
 *
 * Dependency-free: no PHPUnit, no FreePBX bootstrap. Run with:
 *   php tests/FlagReloadTest.php
 * Exits non-zero on any failure.
 *
 * The bug: write tools returned needs_reload:true but FreePBX's need_reload
 * flag was never set, because the BMO methods they call (Core::addUser,
 * addDevice, ...) leave that to the GUI page handlers, which call
 * needreload(). The stub below counts calls to FreePBX's needreload().
 */

require_once __DIR__ . '/../Tools/AbstractTool.php';

use FreePBX\modules\Frogman\Tools\AbstractTool;

$GLOBALS['needreload_calls'] = 0;
function needreload() { $GLOBALS['needreload_calls']++; }

$failures = 0;
function check($cond, $label) {
	global $failures;
	echo ($cond ? 'PASS ' : 'FAIL ') . $label . "\n";
	if (!$cond) $failures++;
}
function calls_for($result) {
	$GLOBALS['needreload_calls'] = 0;
	$ret = AbstractTool::flagReloadIfNeeded($result);
	return [$ret, $GLOBALS['needreload_calls']];
}

[$ret, $n] = calls_for(['dry_run' => false, 'message' => 'Extension 1000 updated', 'needs_reload' => true]);
check($ret === true && $n === 1, 'write with needs_reload:true sets the FreePBX flag');

[$ret, $n] = calls_for(['message' => 'Done', 'needs_reload' => true]);
check($ret === true && $n === 1, 'needs_reload:true without a dry_run key sets the flag');

[$ret, $n] = calls_for(['dry_run' => true, 'message' => 'Would update', 'needs_reload' => true]);
check($ret === false && $n === 0, 'dry run never sets the flag');

[$ret, $n] = calls_for(['dry_run' => false, 'message' => 'Nothing changed', 'needs_reload' => false]);
check($ret === false && $n === 0, 'needs_reload:false leaves the flag alone');

[$ret, $n] = calls_for(['extensions' => []]);
check($ret === false && $n === 0, 'read result without needs_reload leaves the flag alone');

[$ret, $n] = calls_for('plain string result');
check($ret === false && $n === 0, 'non-array result leaves the flag alone');

exit($failures ? 1 : 0);
