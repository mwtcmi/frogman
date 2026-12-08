<?php
namespace FreePBX\modules\Frogman\Tools;
require_once __DIR__ . '/AbstractTool.php';

class ResetPassword extends AbstractTool {
	public function name() { return 'fm_reset_password'; }
	public function description() { return 'Reset the password for a User Manager user, and for the matching FreePBX admin login if one exists. Reports which records changed. Params: username (required), password (optional, auto-generates if omitted). Requires confirm:true.'; }
	public function validate($params) {
		if (empty($params['username'])) return 'Parameter "username" is required';
		if (!empty($params['password'])) {
			$pw = $params['password'];
			if (strlen($pw) < 12) return 'Password must be at least 12 characters';
			if (!preg_match('/[A-Z]/', $pw)) return 'Password must contain at least one uppercase letter';
			if (!preg_match('/[a-z]/', $pw)) return 'Password must contain at least one lowercase letter';
			if (!preg_match('/[0-9]/', $pw)) return 'Password must contain at least one number';
			if (!preg_match('/[^a-zA-Z0-9]/', $pw)) return 'Password must contain at least one special character';
		}
		return true;
	}
	public function permissionLevel() { return self::PERM_ADMIN; }
	public function execute($params, $context) {
		$username = $params['username'];
		$confirm = !empty($params['confirm']) && $params['confirm'] === true;

		$user = $this->freepbx->Userman->getUserByUsername($username);
		if (empty($user)) throw new \Exception("User '{$username}' not found");

		if (empty($params['password'])) {
			$upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
			$lower = 'abcdefghjkmnpqrstuvwxyz';
			$digits = '23456789';
			$special = '!@#$%&*?';
			$all = $upper . $lower . $digits . $special;
			$pw = $upper[random_int(0, strlen($upper)-1)] . $lower[random_int(0, strlen($lower)-1)] . $digits[random_int(0, strlen($digits)-1)] . $special[random_int(0, strlen($special)-1)];
			for ($i = 4; $i < 16; $i++) $pw .= $all[random_int(0, strlen($all)-1)];
			// Fisher-Yates with random_int — str_shuffle uses mt_rand and is NOT
			// cryptographically secure, which would partially undo the entropy of
			// the random_int character picks above.
			$password = self::secureShuffle($pw);
		} else {
			$password = $params['password'];
		}

		$safeUser = $this->chatSafe($username);
		$ampUser = $this->findAmpUser($username);

		if (!$confirm) {
			$pwDisplay = empty($params['password']) ? 'auto-generated' : 'user-provided';
			$targets = $ampUser ? 'User Manager and the FreePBX admin login' : 'User Manager';
			return ['dry_run' => true, 'message' => "Would reset password for `{$safeUser}` in {$targets}. Password: {$pwDisplay}."];
		}

		// Userman signature (17.x):
		//   updateUser($uid, $prevUsername, $username, $default='none',
		//              $description=null, $extraData=[], $password=null, $nodisplay=false)
		// The password is the 7th argument. Before GHSA-pr6m-hqph-5f99 it was passed
		// 4th, which left the password unchanged and wrote it in plaintext into
		// default_extension. Pass the user's existing default extension and
		// description through unchanged (the directory driver overwrites both on
		// every call), and [] for extraData so updateUserData() is a no-op.
		$default = (isset($user['default_extension']) && $user['default_extension'] !== '') ? $user['default_extension'] : 'none';
		$description = $user['description'] ?? null;
		$res = $this->freepbx->Userman->updateUser($user['id'], $username, $username, $default, $description, [], $password);
		if (!is_array($res) || empty($res['status'])) {
			$why = is_array($res) && !empty($res['message']) ? $res['message'] : 'no status returned';
			$why = trim(preg_replace('/\s+/', ' ', strip_tags(str_replace('</li>', '; ', $why))), ' ;');
			throw new \Exception("Password NOT changed for `{$safeUser}`. User Manager refused the update: " . $this->chatSafe($why));
		}
		// Don't trust the status alone: prove the new password now authenticates.
		if (!$this->freepbx->Userman->checkCredentials($username, $password)) {
			throw new \Exception("Password NOT changed for `{$safeUser}`. User Manager reported success but the new password does not authenticate. The old password may still work.");
		}
		$changed = ['User Manager'];

		// GUI admin login record. Core->addAMPUser() is a REPLACE INTO, so every
		// column is re-supplied from the existing row; only the password changes.
		$warning = null;
		if ($ampUser) {
			$sections = ($ampUser['sections'] ?? '') === '' ? [] : explode(';', $ampUser['sections']);
			$this->freepbx->Core->addAMPUser(
				$ampUser['username'], $password,
				$ampUser['extension_low'] ?? '', $ampUser['extension_high'] ?? '',
				$ampUser['deptname'] ?? '', $sections,
				false, $ampUser['email'] ?? ''
			);
			$after = $this->findAmpUser($username);
			if ($after && isset($after['password_sha1']) && hash_equals((string)$after['password_sha1'], sha1($password))) {
				$changed[] = 'FreePBX admin login';
			} else {
				$warning = "The FreePBX admin login record for `{$safeUser}` was NOT updated. If this system uses database authentication for the admin GUI, the old admin password still works there.";
			}
		}

		$msg = "Password reset for `{$safeUser}`. Changed: " . implode(', ', $changed) . '.';
		if ($warning) $msg .= ' Warning: ' . $warning;

		$out = [
			'dry_run' => false,
			'message' => $msg,
			'username' => $username,
			'changed' => $changed,
			'password' => $password,
		];
		if ($warning) $out['warning'] = $warning;
		return $out;
	}

	/** Existing ampusers row for this username, via Core BMO (read-only). */
	private function findAmpUser($username) {
		$rows = $this->freepbx->Core->listAMPUsers('assoc', true);
		foreach ((array)$rows as $row) {
			if (isset($row['username']) && $row['username'] === $username) return $row;
		}
		return null;
	}

	private function chatSafe($value) {
		return $this->frogman ? $this->frogman->sanitizeForChat($value) : (string)$value;
	}
}
