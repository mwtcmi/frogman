<?php
/**
 * Regression tests for fm_enable_voicemail (PR #43) and the config-line
 * validation on fm_enable_voicemail / fm_add_extension.
 *
 * Dependency-free: no PHPUnit, no FreePBX bootstrap. Run with:
 *   php tests/EnableVoicemailTest.php
 * Exits non-zero on any failure.
 *
 * StubVoicemail mirrors voicemail 17's BMO where it matters: addMailbox
 * rebuilds the whole conf line from what it's handed, clears novmpw/novmstar
 * unless told otherwise and blocks VmX; updateMailbox replaces the line with
 * the given getMailbox-shaped array and touches nothing else.
 */

require_once __DIR__ . '/../Tools/EnableVoicemail.php';
require_once __DIR__ . '/../Tools/AddExtension.php';

use FreePBX\modules\Frogman\Tools\EnableVoicemail;
use FreePBX\modules\Frogman\Tools\AddExtension;

class StubVoicemail {
	public $conf = [];      // [ctx][mailbox] => [pwd,name,email,pager,options[]]
	public $astdb = [];     // "ext/key" => value
	public $vmx = [];       // ext => state
	public $addCalls = 0;
	public $updateCalls = 0;

	public function getMailbox($mailbox, $cached = true) {
		foreach ($this->conf as $ctx => $boxes) {
			if (isset($boxes[$mailbox])) {
				$b = $boxes[$mailbox];
				return ['vmcontext' => $ctx, 'pwd' => $b['pwd'], 'name' => $b['name'], 'email' => $b['email'], 'pager' => $b['pager'], 'options' => $b['options']];
			}
		}
		return null;
	}
	public function addMailbox($mailbox, $s, $cached = true) {
		$this->addCalls++;
		$ctx = !empty($s['vmcontext']) ? $s['vmcontext'] : 'default';
		$opts = [];
		foreach (['attach' => 'attach', 'saycid' => 'saycid', 'envelope' => 'envelope', 'vmdelete' => 'delete'] as $k => $o) {
			if (isset($s[$k]) && $s[$k] !== 'no') $opts[$o] = explode('=', $s[$k])[1];
		}
		$this->conf[$ctx][$mailbox] = ['pwd' => $s['vmpwd'], 'name' => $s['name'] ?? '', 'email' => $s['email'] ?? '', 'pager' => $s['pager'] ?? '', 'options' => $opts];
		if (($s['passlogin'] ?? null) === 'no') $this->astdb["$mailbox/novmpw"] = 'yes'; else unset($this->astdb["$mailbox/novmpw"]);
		if (($s['novmstar'] ?? null) === 'novmstar=yes') $this->astdb["$mailbox/novmstar"] = 'yes'; else unset($this->astdb["$mailbox/novmstar"]);
		if (isset($this->vmx[$mailbox])) $this->vmx[$mailbox] = 'blocked';
		return true;
	}
	public function updateMailbox($mailbox, $s, $cached = true) {
		$this->updateCalls++;
		if (empty($s['vmcontext'])) throw new \Exception('There is no context!');
		$ctx = $s['vmcontext'];
		if (empty($this->conf[$ctx][$mailbox])) throw new \Exception('Mailbox did not previously exist.');
		unset($s['vmcontext']);
		$this->conf[$ctx][$mailbox] = $s;
		return true;
	}
}

class StubCore {
	public $users = [];
	public $delCalls = 0;
	public function getUser($ext) { return $this->users[$ext] ?? null; }
	public function delUser($ext, $editmode = false) { $this->delCalls++; unset($this->users[$ext]); }
	public function addUser($ext, $settings, $editmode = false) { $this->users[$ext] = $settings; }
}

// ── tiny harness ─────────────────────────────────────────────────────────────
$failures = 0; $passes = 0;
function check($cond, $label) {
	global $failures, $passes;
	if ($cond) { $passes++; return; }
	$failures++; fwrite(STDERR, "FAIL: {$label}\n");
}
function throwsLike(callable $fn, $needle, $label) {
	try { $fn(); check(false, "{$label} (no exception)"); }
	catch (\Exception $e) { check(strpos($e->getMessage(), $needle) !== false, "{$label} (got: {$e->getMessage()})"); }
}
const RICH = ['pwd' => '9933', 'name' => 'Test', 'email' => 'olivier@example.com', 'pager' => 'pg@example.com',
	'options' => ['attach' => 'yes', 'saycid' => 'no', 'envelope' => 'yes', 'delete' => 'no', 'imapuser' => 'iu', 'tz' => 'eastern']];
function fixture($withBox = true, $userVm = 'default', $ctx = 'default') {
	$vm = new StubVoicemail();
	$core = new StubCore();
	$core->users['9003'] = ['extension' => '9003', 'name' => 'Test', 'voicemail' => $userVm];
	if ($withBox) {
		$vm->conf[$ctx]['9003'] = RICH;
		$vm->astdb['9003/novmpw'] = 'yes';
		$vm->astdb['9003/novmstar'] = 'yes';
		$vm->vmx['9003'] = 'enabled';
	}
	$fp = (object)['Voicemail' => $vm, 'Core' => $core];
	return [new EnableVoicemail($fp, null), $vm, $core];
}
function run($tool, $params) {
	$v = $tool->validate($params);
	if ($v !== true) throw new \InvalidArgumentException($v);
	return $tool->execute($params, []);
}

// 1. The PR #43 bug: re-running enable on an existing box changes nothing.
[$tool, $vm, $core] = fixture();
$r = run($tool, ['ext' => '9003', 'confirm' => true]);
check($vm->conf['default']['9003'] === RICH, 'existing box: conf line untouched (email, pager, options, imap, tz)');
check($vm->addCalls === 0 && $vm->updateCalls === 0, 'existing box: no addMailbox / updateMailbox');
check(isset($vm->astdb['9003/novmpw'], $vm->astdb['9003/novmstar']), 'existing box: novmpw / novmstar kept');
check($vm->vmx['9003'] === 'enabled', 'existing box: VmX not blocked');
check($core->delCalls === 0, 'existing box, users.voicemail already right: Core not touched');
check($r['needs_reload'] === false, 'nothing changed: no reload needed');
check(strpos($r['message'], 'Nothing changed') !== false, 'message says nothing changed');

// 2. Existing box but extension still points at novm: wire it, keep the box.
[$tool, $vm, $core] = fixture(true, 'novm');
$r = run($tool, ['ext' => '9003', 'confirm' => true]);
check($vm->conf['default']['9003'] === RICH, 'novm + existing box: conf line untouched');
check($core->users['9003']['voicemail'] === 'default', 'users.voicemail set to the box context');
check($r['needs_reload'] === true, 'wiring change needs reload');

// 3. New PIN on an existing box: only pwd changes.
[$tool, $vm] = fixture();
$r = run($tool, ['ext' => '9003', 'password' => '4455', 'confirm' => true]);
$expect = RICH; $expect['pwd'] = '4455';
check($vm->conf['default']['9003'] === $expect, 'PIN change: only pwd differs');
check($vm->updateCalls === 1 && $vm->addCalls === 0, 'PIN change goes through updateMailbox');
check(isset($vm->astdb['9003/novmpw']) && $vm->vmx['9003'] === 'enabled', 'PIN change: AstDB + VmX untouched');
check(strpos(json_encode($r), '4455') === false, 'PIN not echoed in result');

// 4. Existing PIN never shown in the dry-run preview.
[$tool] = fixture();
$r = run($tool, ['ext' => '9003']);
check($r['dry_run'] === true && strpos(json_encode($r), '9933') === false, 'dry run does not leak the existing PIN');

// 5. Box in a non-default context: kept there, not duplicated into default.
[$tool, $vm, $core] = fixture(true, 'novm', 'sales');
run($tool, ['ext' => '9003', 'confirm' => true]);
check(!isset($vm->conf['default']['9003']), 'non-default box: not duplicated into [default]');
check($core->users['9003']['voicemail'] === 'sales', 'non-default box: users.voicemail = its context');

// 6. Asking to move an existing box is refused, nothing written.
[$tool, $vm] = fixture();
throwsLike(function () use ($tool) { run($tool, ['ext' => '9003', 'context' => 'sales', 'confirm' => true]); }, 'already exists in context', 'context move refused');
check($vm->conf['default']['9003'] === RICH && !isset($vm->conf['sales']), 'context move refused: nothing written');

// 7. New box: created with defaults, as before.
[$tool, $vm, $core] = fixture(false, 'novm');
$r = run($tool, ['ext' => '9003', 'confirm' => true]);
check($vm->addCalls === 1 && $vm->conf['default']['9003']['pwd'] === '1234', 'new box: addMailbox with default PIN');
check($core->users['9003']['voicemail'] === 'default', 'new box: users.voicemail wired');
check($r['new_mailbox'] === true && strpos($r['message'], 'Change it') !== false, 'new box: default-PIN warning');
[$tool, $vm] = fixture(false, 'novm');
run($tool, ['ext' => '9003', 'password' => '7788', 'context' => 'sales', 'confirm' => true]);
check($vm->conf['sales']['9003']['pwd'] === '7788', 'new box: supplied PIN + context honoured');

// 8. Validation: PIN / context / ext can't carry config framing.
[$tool] = fixture();
foreach (["1234\n[general]", "12;34", "abcd", "", "1234\r", "1234\n"] as $bad) {
	check($tool->validate(['ext' => '9003', 'password' => $bad]) !== true, 'enable: rejects password ' . json_encode($bad));
}
check($tool->validate(['ext' => "9003\n"]) !== true, 'enable: rejects non-numeric ext');
check($tool->validate(['ext' => '9003', 'context' => "x\ny"]) !== true, 'enable: rejects context with newline');
check($tool->validate(['ext' => '9003', 'password' => '0042']) === true, 'enable: accepts digit PIN with leading zeros');

// 9. fm_add_extension validation.
$add = new AddExtension((object)[], null);
$ok = ['ext' => '9004', 'name' => 'Jane Doe', 'vm' => 'yes', 'vmpwd' => '1234', 'email' => 'jane@example.com', 'secret' => 'S3cret-x!'];
check($add->validate($ok) === true, 'add: accepts a normal extension');
check($add->validate(array_merge($ok, ['ext' => "9004\n"])) !== true, 'add: rejects ext with trailing newline');
check($add->validate(['ext' => '9004', 'name' => 'Jane']) === true, 'add: optional fields can be omitted');
check($add->validate(['ext' => '9004', 'name' => 'Jane', 'vmpwd' => '', 'email' => '']) === true, 'add: empty vmpwd / email allowed');
$bads = [
	'name newline' => ['name' => "Jane\n[general]"],
	'name semicolon' => ['name' => 'Jane;x'],
	'secret newline' => ['secret' => "abc\ndef"],
	'vmpwd newline' => ['vmpwd' => "1234\n9999=1,x"],
	'vmpwd letters' => ['vmpwd' => 'abcd'],
	'email newline' => ['email' => "a@b.com\n[general]"],
	'email junk' => ['email' => 'not-an-email'],
	'vm enum' => ['vm' => 'maybe'],
];
foreach ($bads as $label => $over) {
	check($add->validate(array_merge($ok, $over)) !== true, "add: rejects {$label}");
}

echo "{$passes} passed, {$failures} failed\n";
exit($failures ? 1 : 0);
