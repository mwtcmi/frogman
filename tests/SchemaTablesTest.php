<?php
/**
 * Every oc_* table the code reads or writes must be created on install,
 * either by module.xml's <database> block or by install.php.
 *
 * Dependency-free. Run with:  php tests/SchemaTablesTest.php
 * Exits non-zero on any failure.
 *
 * Regression for oc_permissions, which the code used from v1.0.0 but which
 * was never declared, so it only existed on installs where it was created
 * by hand.
 */

$root = dirname(__DIR__);
$failures = 0;
function check($cond, $label) {
	global $failures;
	echo ($cond ? 'PASS ' : 'FAIL ') . $label . "\n";
	if (!$cond) $failures++;
}

$declared = [];
$xml = simplexml_load_file("$root/module.xml");
foreach ($xml->database->table as $t) $declared[(string)$t['name']] = 'module.xml';
if (preg_match_all('/CREATE TABLE IF NOT EXISTS\s+`?(oc_\w+)`?/i', file_get_contents("$root/install.php"), $m)) {
	foreach ($m[1] as $t) $declared[$t] = $declared[$t] ?? 'install.php';
}

$files = array_merge([$root . '/Frogman.class.php', $root . '/mcp-server.php'],
	glob("$root/Tools/*.php"), glob("$root/Console/*.php"), glob("$root/Api/Gql/*.php"));
$used = [];
foreach ($files as $f) {
	if (!is_file($f)) continue;
	$src = file_get_contents($f);
	if (preg_match_all('/\b(?:FROM|INTO|UPDATE|JOIN|TABLE)\s+`?(oc_[a-z_]+)`?/i', $src, $m)) {
		foreach ($m[1] as $t) $used[$t][] = basename($f);
	}
}
ksort($used);
check(count($used) > 0, 'found oc_* table references in the code');
foreach ($used as $t => $where) {
	check(isset($declared[$t]), "$t is created on install (used in " . implode(', ', array_unique($where)) . ")");
}
check(isset($declared['oc_permissions']) && $declared['oc_permissions'] === 'module.xml', 'oc_permissions is declared in module.xml');

exit($failures ? 1 : 0);
