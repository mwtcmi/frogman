<?php
namespace FreePBX\modules\Frogman\Tools;
require_once __DIR__ . '/AbstractTool.php';

// addMailbox writes voicemail.conf. That's only half of "enable VM on an
// extension" — the dialplan also needs users.voicemail set to the vm context
// (default 'novm' on a fresh extension means the macro-vm Gosub never engages).
// users.voicemail lives in Core's territory, so we go through the canonical
// delUser+addUser(editmode=true) path from feedback_freepbx_core_edit_pattern.
// Issue #36.
//
// addMailbox is ONLY for creating a box. It rewrites the whole voicemail.conf
// line (pwd,name,email,pager,options) from what it's handed, deletes the
// novmpw/novmstar AstDB flags unless told otherwise, and resets VmX. Calling it
// on a box that already exists wipes the box's email, options and VmX setup
// (PR #43, reported by Olivier). For an existing box we leave voicemail.conf
// alone, or, when a new PIN is supplied, change only the PIN via
// updateMailbox, which rewrites the conf line from getMailbox's own data and
// touches nothing else.
class EnableVoicemail extends AbstractTool {
	const DEFAULT_PIN = '1234';

	public function name() { return 'fm_enable_voicemail'; }
	public function description() { return 'Enable voicemail for an extension. Params: ext (required), password (optional digits-only PIN; default 1234 for a new mailbox, unchanged for an existing one), context (optional vmcontext for a new mailbox, default "default"). If the mailbox already exists its settings (email, options, VmX) are kept. Requires confirm:true.'; }

	public function validate($params) {
		if (empty($params['ext'])) return 'Parameter "ext" is required';
		if (!preg_match('/^\d+\z/', (string)$params['ext'])) return 'Parameter "ext" must be numeric';
		if (!empty($params['context']) && !preg_match('/^[a-zA-Z0-9_-]+\z/', (string)$params['context'])) {
			return 'Parameter "context" must be alphanumeric.';
		}
		// The PIN lands raw in a voicemail.conf line, and callers key it in on
		// a dial pad, so digits only.
		if (isset($params['password']) && !preg_match('/^\d{1,20}\z/', (string)$params['password'])) {
			return 'Parameter "password" must be 1-20 digits.';
		}
		return true;
	}

	public function requiredPermission() { return null; }
	public function permissionLevel() { return self::PERM_WRITE; }

	public function execute($params, $context) {
		$confirm = !empty($params['confirm']) && $params['confirm'] === true;
		$ext = (string)$params['ext'];
		$pinGiven = isset($params['password']);
		$reqCtx = !empty($params['context']) ? (string)$params['context'] : null;

		$user = $this->freepbx->Core->getUser($ext);
		if (empty($user)) throw new \Exception("Extension {$ext} not found");

		$box = $this->freepbx->Voicemail->getMailbox($ext, false);
		$isNew = !is_array($box) || empty($box['vmcontext']);

		if ($isNew) {
			$vmctx = $reqCtx ?? 'default';
		} else {
			$vmctx = (string)$box['vmcontext'];
			if ($reqCtx !== null && $reqCtx !== $vmctx) {
				throw new \Exception("Voicemail box {$ext} already exists in context `{$vmctx}`. Moving a mailbox to another context isn't supported here; leave context out to keep `{$vmctx}`.");
			}
		}

		$prevVm = $user['voicemail'] ?? 'novm';
		$pinChange = !$isNew && $pinGiven && (string)$params['password'] !== (string)($box['pwd'] ?? '');
		$wireUser = $prevVm !== $vmctx;

		if ($isNew) {
			$pinNote = $pinGiven ? 'with the PIN you supplied' : 'with the default PIN `' . self::DEFAULT_PIN . '` (change it)';
			$summary = "create voicemail box {$ext} in context `{$vmctx}` {$pinNote}";
		} else {
			$parts = [];
			if ($pinChange) $parts[] = 'change its PIN';
			if ($wireUser) $parts[] = "point extension {$ext} at it";
			$summary = "keep the existing voicemail box {$ext} (context `{$vmctx}`) and its settings"
				. ($parts ? ', and ' . implode(' and ', $parts) : '; nothing to change');
		}

		if (!$confirm) {
			return [
				'dry_run' => true,
				'message' => "Would {$summary}. Reply yes to confirm.",
				'ext' => $ext,
				'context' => $vmctx,
				'new_mailbox' => $isNew,
				'pin_change' => $isNew ? $pinGiven : $pinChange,
				'current_voicemail_field' => $prevVm,
			];
		}

		// Step 1: voicemail.conf.
		if ($isNew) {
			$this->freepbx->Voicemail->addMailbox($ext, [
				'vm' => 'enabled',
				'vmcontext' => $vmctx,
				'name' => $user['name'],
				'vmpwd' => $pinGiven ? (string)$params['password'] : self::DEFAULT_PIN,
				'email' => '',
				'attach' => 'attach=no',
				'envelope' => 'envelope=no',
				'vmdelete' => 'vmdelete=no',
				'saycid' => 'saycid=no',
			]);
		} elseif ($pinChange) {
			$box['pwd'] = (string)$params['password'];
			$this->freepbx->Voicemail->updateMailbox($ext, $box, false);
		}

		// Step 2: wire users.voicemail to the vm context via Core BMO. Without
		// this the dialplan keeps macro-exten-vm in the "novm" branch and the
		// mailbox is never reached. delUser+addUser(editmode=true) is Core's
		// canonical edit path; editmode preserves device→user link state.
		// Skipped when it already points at the right context.
		if ($wireUser) {
			$user['voicemail'] = $vmctx;
			$user['extension'] = $ext;
			$this->freepbx->Core->delUser($ext, true);
			$this->freepbx->Core->addUser($ext, $user, true);
		}

		$changed = $isNew || $pinChange || $wireUser;
		if ($isNew) {
			$message = "Voicemail box {$ext} created in context `{$vmctx}`"
				. ($pinGiven ? '.' : ' with the default PIN `' . self::DEFAULT_PIN . '`. Change it soon.');
		} elseif ($changed) {
			$done = [];
			if ($pinChange) $done[] = 'PIN changed';
			if ($wireUser) $done[] = "extension now uses context `{$vmctx}`";
			$message = "Voicemail enabled on extension {$ext}; existing mailbox settings kept (" . implode(', ', $done) . ').';
		} else {
			$message = "Voicemail is already enabled on extension {$ext} (context `{$vmctx}`). Nothing changed.";
		}

		return [
			'dry_run' => false,
			'message' => $message,
			'ext' => $ext,
			'context' => $vmctx,
			'new_mailbox' => $isNew,
			'pin_changed' => $isNew ? true : $pinChange,
			'previous_voicemail_field' => $prevVm,
			'applied_voicemail_field' => $vmctx,
			'needs_reload' => $changed,
		];
	}
}
