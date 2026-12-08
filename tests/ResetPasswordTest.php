<?php
/**
 * Regression tests for fm_reset_password (GHSA-pr6m-hqph-5f99).
 *
 * Dependency-free: no PHPUnit, no FreePBX bootstrap. Run with:
 *   php tests/ResetPasswordTest.php
 * Exits non-zero on any failure.
 *
 * The stubs below mirror the parts of userman 17's FreePBX directory driver
 * and Core's ampusers handling that matter here, including the behaviour that
 * caused the bug: the driver writes $default into default_extension and
 * $description into description on EVERY updateUser call, and only touches
 * the password when the 7th argument is set.
 */

require_once __DIR__ . '/../Tools/ResetPassword.php';

use FreePBX\modules\Frogman\Tools\ResetPassword;

class StubUserman {
	public $users = [];
	public $calls = [];
	public $forceStatus = null;      // array to return instead of doing the update
	public $credentialsWork = true;  // false = pretend the password didn't stick

	public function getUserByUsername($username) {
		foreach ($this->users as $u) if ($u['username'] === $username) return $u;
		return false;
	}
	public function updateUser($uid, $prevUsername, $username, $default = 'none', $description = null, $extraData = [], $password = null, $nodisplay = false) {
		$this->calls[] = func_get_args();
		if ($this->forceStatus !== null) return $this->forceStatus;
		$description = !empty($description) ? $description : null;
		foreach ($this->users as &$u) {
			if ($u['id'] != $uid) continue;
			if (isset($password)) $u['password_hash'] = password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
			$u['username'] = $username;
			$u['description'] = $description;
			$u['default_extension'] = $default;
		}
		return ['status' => true, 'type' => 'success', 'message' => 'Updated User', 'id' => $uid];
	}
	public function checkCredentials($username, $password) {
		if (!$this->credentialsWork) return false;
		$u = $this->getUserByUsername($username);
		return ($u && isset($u['password_hash']) && password_verify($password, $u['password_hash'])) ? $u['id'] : false;
	}
}

class StubCore {
	public $amp = [];
	public $addCalls = [];
	public $addSucceeds = true;
	public function listAMPUsers($datatype = '', $full = false) { return array_values($this->amp); }
	public function addAMPUser($username, $password, $extension_low, $extension_high, $deptname, $sections, $skipSHA1 = false, $email = '') {
		$this->addCalls[] = func_get_args();
		if (!$this->addSucceeds) return false;
		$sha = ($skipSHA1 || (strlen($password) == 40 && ctype_xdigit($password))) ? $password : sha1($password);
		$this->amp[$username] = [
			'username' => $username, 'password_sha1' => $sha, 'email' => $email,
			'extension_low' => $extension_low, 'extension_high' => $extension_high,
			'deptname' => $deptname, 'sections' => implode(';', $sections),
		];
		return true;
	}
}

class StubFrogman {
	public function sanitizeForChat($v) { return str_replace(['`', '{{', '['], ["'", '{ {', '('], (string)$v); }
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
function fixture($withAmp = true) {
	$um = new StubUserman();
	$um->users[] = ['id' => 7, 'username' => 'alice', 'default_extension' => '1005', 'description' => 'Front desk', 'password_hash' => password_hash('OldPassw0rd!xx', PASSWORD_BCRYPT, ['cost' => 4])];
	$core = new StubCore();
	if ($withAmp) $core->amp['alice'] = ['username' => 'alice', 'password_sha1' => sha1('OldPassw0rd!xx'), 'email' => 'a@example.com', 'extension_low' => '1000', 'extension_high' => '1999', 'deptname' => 'Ops', 'sections' => 'did;extensions;queues'];
	$fp = (object)['Userman' => $um, 'Core' => $core];
	return [new ResetPassword($fp, new StubFrogman()), $um, $core];
}
function allStrings($data) {
	$out = [];
	array_walk_recursive($data, function ($v) use (&$out) { if (is_scalar($v)) $out[] = (string)$v; });
	return $out;
}
$NEW = 'N3w-Passw0rd!long';

// 1. Argument order pinned against userman's signature.
[$tool, $um, $core] = fixture();
$tool->execute(['username' => 'alice', 'password' => $NEW, 'confirm' => true], []);
check(count($um->calls) === 1, 'updateUser called exactly once');
$a = $um->calls[0];
check($a[0] == 7 && $a[1] === 'alice' && $a[2] === 'alice', 'uid / prevUsername / username');
check($a[3] === '1005', 'arg 4 ($default) is the existing default extension, not the password');
check($a[4] === 'Front desk', 'arg 5 ($description) is the existing description');
check($a[5] === [], 'arg 6 ($extraData) is empty so updateUserData is a no-op');
check(($a[6] ?? null) === $NEW, 'arg 7 ($password) carries the new password');

// 2. Where the password ends up (userman).
$u = $um->getUserByUsername('alice');
check(password_verify($NEW, $u['password_hash']), 'new password authenticates in userman');
check(!password_verify('OldPassw0rd!xx', $u['password_hash']), 'old password no longer authenticates');
check($u['default_extension'] === '1005', 'default_extension unchanged');
check($u['description'] === 'Front desk', 'description unchanged');
check(!in_array($NEW, allStrings(array_diff_key($u, ['password_hash' => 1])), true), 'plaintext password stored in no userman field');

// 3. ampusers re-saved with every other column intact; plaintext not stored.
check(count($core->addCalls) === 1, 'addAMPUser called once');
$row = $core->amp['alice'];
check($row['password_sha1'] === sha1($NEW), 'ampusers password_sha1 = sha1(new)');
check($row['extension_low'] === '1000' && $row['extension_high'] === '1999', 'ampusers extension range preserved');
check($row['deptname'] === 'Ops' && $row['email'] === 'a@example.com', 'ampusers dept + email preserved');
check($row['sections'] === 'did;extensions;queues', 'ampusers sections preserved');
check(!in_array($NEW, allStrings($row), true), 'plaintext password stored in no ampusers field');
check($core->addCalls[0][6] === false, 'addAMPUser skipSHA1 is false');

// 4. Result reports exactly what changed.
[$tool] = fixture();
$r = $tool->execute(['username' => 'alice', 'password' => $NEW, 'confirm' => true], []);
check($r['changed'] === ['User Manager', 'FreePBX admin login'], 'changed lists both records');
check(empty($r['warning']), 'no warning on full success');
check(strpos($r['message'], $NEW) === false, 'password never embedded in message (audit redactor is key-based)');

// 5. No ampusers row → only userman touched.
[$tool, $um, $core] = fixture(false);
$r = $tool->execute(['username' => 'alice', 'password' => $NEW, 'confirm' => true], []);
check($r['changed'] === ['User Manager'], 'changed lists only User Manager when no ampusers row');
check(count($core->addCalls) === 0, 'addAMPUser not called when no ampusers row');

// 6. Userman refuses → exception, nothing reported as success, ampusers untouched.
[$tool, $um, $core] = fixture();
$um->forceStatus = ['status' => false, 'message' => '<div><li> Password did not match the password polices</li></div>'];
throwsLike(fn() => $tool->execute(['username' => 'alice', 'password' => $NEW, 'confirm' => true], []), 'Password NOT changed', 'userman status:false throws');
check(count($core->addCalls) === 0, 'ampusers untouched when userman refused');
[$tool, $um] = fixture();
$um->forceStatus = 'garbage';
throwsLike(fn() => $tool->execute(['username' => 'alice', 'password' => $NEW, 'confirm' => true], []), 'Password NOT changed', 'non-array userman return throws');

// 7. Userman says success but credentials don't verify → exception.
[$tool, $um, $core] = fixture();
$um->credentialsWork = false;
throwsLike(fn() => $tool->execute(['username' => 'alice', 'password' => $NEW, 'confirm' => true], []), 'does not authenticate', 'unverified userman change throws');
check(count($core->addCalls) === 0, 'ampusers untouched when userman change unverified');

// 8. ampusers write fails → userman change reported, explicit warning.
[$tool, $um, $core] = fixture();
$core->addSucceeds = false;
$r = $tool->execute(['username' => 'alice', 'password' => $NEW, 'confirm' => true], []);
check($r['changed'] === ['User Manager'], 'partial: only User Manager listed');
check(!empty($r['warning']) && strpos($r['message'], 'NOT updated') !== false, 'partial: warning surfaced in message');

// 9. Dry run changes nothing.
[$tool, $um, $core] = fixture();
$r = $tool->execute(['username' => 'alice', 'password' => $NEW], []);
check(!empty($r['dry_run']) && count($um->calls) === 0 && count($core->addCalls) === 0, 'dry run makes no writes');
check(strpos($r['message'], 'FreePBX admin login') !== false, 'dry run names both targets');

// 10. Generated passwords can never trip addAMPUser's "40-hex = already hashed" path.
[$tool] = fixture(false);
for ($i = 0; $i < 500; $i++) {
	$r = $tool->execute(['username' => 'alice', 'confirm' => true], []);
	$p = $r['password'];
	if (strlen($p) === 40 && ctype_xdigit($p)) { check(false, 'generated password is 40-hex'); break; }
}
check($tool->validate(['username' => 'alice', 'password' => str_repeat('a1', 20)]) !== true, 'user-supplied 40-hex password rejected by validate()');

echo "{$passes} passed, {$failures} failed\n";
exit($failures ? 1 : 0);
