<?php
/**
 * Smoke test for AbstractTool::describeDestination() (#27).
 *
 * describeDestination() turns a FreePBX dialplan destination string
 * ("ivr-8,s,1") into a friendly label. Three branches resolve the label
 * through a module BMO (Core, Ivr, Announcement); three keep a direct keyed
 * DB read because no efficient single-record BMO getter exists (ringgroup,
 * queue, timecondition). This test exercises every branch so that a future
 * BMO method rename or schema/column drift fails loudly here instead of
 * silently mislabelling destinations in production (the #15 failure mode).
 *
 * Dependency-free: no PHPUnit, no FreePBX bootstrap. Run with:
 *   php tests/DescribeDestinationTest.php
 * Exits non-zero on any failure.
 */

require_once __DIR__ . '/../Tools/AbstractTool.php';

use FreePBX\modules\Frogman\Tools\AbstractTool;

// ── stub BMOs (property access, matching the codebase: $this->freepbx->Core->…) ─
class StubCore {
	public $users = [];
	public function getUser($ext) { return $this->users[$ext] ?? false; }
}
class StubIvr {
	public $ivrs = [];
	public function getDetails($id) { return $this->ivrs[$id] ?? []; }
}
class StubAnnouncement {
	public $anns = [];
	public function getAnnouncementByID($id) { return $this->anns[$id] ?? false; }
}

// ── stub PDO: prepare()->execute()->fetchColumn(), keyed by table + first arg ──
class StubStmt {
	private $rows; private $arg = null;
	public function __construct($rows) { $this->rows = $rows; }
	public function execute($args) { $this->arg = $args[0] ?? null; return true; }
	public function fetchColumn() { return $this->rows[$this->arg] ?? false; }
}
class StubDb {
	public $ringgroups = [];     // grpnum => description
	public $queues = [];         // extension => descr
	public $timeconditions = []; // timeconditions_id => displayname
	public function prepare($sql) {
		if (strpos($sql, 'ringgroups') !== false)     return new StubStmt($this->ringgroups);
		if (strpos($sql, 'queues_config') !== false)  return new StubStmt($this->queues);
		if (strpos($sql, 'timeconditions') !== false) return new StubStmt($this->timeconditions);
		return new StubStmt([]);
	}
}

// ── concrete tool exposing the protected helper ───────────────────────────────
class ProbeTool extends AbstractTool {
	public function name() { return 'fm_probe'; }
	public function description() { return ''; }
	public function validate($params) { return true; }
	public function execute($params, $context) { return []; }
	public function describe($dest) { return $this->describeDestination($dest); }
}

// ── fixture ───────────────────────────────────────────────────────────────────
$core = new StubCore();
$core->users['101'] = ['extension' => '101', 'name' => 'Alice'];
$core->users['102'] = ['extension' => '102', 'name' => ''];   // user exists, no name
$ivr = new StubIvr();
$ivr->ivrs['9'] = ['id' => 9, 'name' => 'Main Menu'];
$ann = new StubAnnouncement();
$ann->anns['3'] = ['announcement_id' => 3, 'description' => 'Welcome'];
$db = new StubDb();
$db->ringgroups['600'] = 'Sales';
$db->queues['6001'] = 'Support';
$db->timeconditions['5'] = 'Office Hours';

$fp = (object)['Core' => $core, 'Ivr' => $ivr, 'Announcement' => $ann, 'Database' => $db];
$tool = new ProbeTool($fp, null);

// ── tiny harness ──────────────────────────────────────────────────────────────
$failures = 0; $passes = 0;
function check($cond, $label) {
	global $failures, $passes;
	if ($cond) { $passes++; return; }
	$failures++; fwrite(STDERR, "FAIL: {$label}\n");
}
function eq($tool, $dest, $field, $expected, $label) {
	$r = $tool->describe($dest);
	check(($r[$field] ?? '__MISSING__') === $expected, "{$label} (got {$field}=" . var_export($r[$field] ?? null, true) . ")");
}

// ── BMO-resolved branches (the ones #27 purified) ─────────────────────────────
eq($tool, 'from-did-direct,101,1', 'label', '101 (Alice)', 'extension via Core->getUser, named');
eq($tool, 'ext-local,101,1',       'label', '101 (Alice)', 'extension ext-local context');
eq($tool, 'from-did-direct,102,1', 'label', 'Ext 102',     'extension, user has blank name');
eq($tool, 'from-did-direct,999,1', 'label', 'Ext 999',     'extension, user not found');
eq($tool, 'ivr-9,s,1',             'label', 'IVR: Main Menu', 'ivr via Ivr->getDetails');
eq($tool, 'ivr-404,s,1',           'label', 'IVR 404',        'ivr not found');
eq($tool, 'app-announcement,3,1',  'label', 'Announcement: Welcome', 'announcement via Announcement->getAnnouncementByID');
eq($tool, 'app-announcement,77,1', 'label', 'Announcement 77',        'announcement not found');

// ── kept-DB-read branches (no efficient single-record BMO getter) ─────────────
eq($tool, 'ext-group,600,1',    'label', 'Ring Group 600: Sales', 'ringgroup via keyed DB read');
eq($tool, 'ext-queues,6001,1',  'label', 'Queue 6001: Support',   'queue via keyed DB read (descr column, #15)');
eq($tool, 'timeconditions,5,1', 'label', 'Time: Office Hours',    'timecondition via keyed DB read');

// ── no-lookup branches ────────────────────────────────────────────────────────
eq($tool, 'app-vmmain,101,1',    'label', 'Voicemail 101',      'voicemail (no lookup)');
eq($tool, 'from-internal,vmu200,1', 'label', 'Voicemail 200',   'voicemail vmu form');
eq($tool, 'app-blackhole,hangup,1', 'label', 'Hangup',          'terminate hangup');
eq($tool, 'app-blackhole,busy,1',   'label', 'Busy',            'terminate busy');
eq($tool, '',                    'label', '⚠️ Not Configured',  'empty dest');
eq($tool, 'something-weird,x,1', 'type',  'unknown',            'unknown context falls through');

// ── dedup keys (stable, type-prefixed) ────────────────────────────────────────
eq($tool, 'from-did-direct,101,1', 'key', 'ext:101',  'key: extension');
eq($tool, 'ext-group,600,1',       'key', 'rg:600',   'key: ringgroup');
eq($tool, 'ivr-9,s,1',             'key', 'ivr:9',    'key: ivr');

echo "\ndescribeDestination smoke test: {$passes} passed, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);
