<?php
namespace FreePBX\modules\Frogman\Tools;
require_once __DIR__ . '/AbstractTool.php';

/**
 * Mark an API token protected (or clear the flag). A protected token cannot be
 * revoked or deleted from the GUI / any remote caller — only from the local CLI
 * (see RevokeApiToken / DeleteApiToken). Protecting and unprotecting are
 * themselves CLI-only: if the GUI could clear the flag it could then revoke, so
 * the whole flag is meaningless unless setting it is also CLI-gated.
 *
 * Use it to pin a service/system token (e.g. an automation account's token) so a
 * stray click in the Tokens sidebar can't take down a running integration.
 */
class ProtectApiToken extends AbstractTool {
	public function name() { return 'fm_protect_api_token'; }
	public function description() {
		return 'Protect an API token so it cannot be revoked or deleted from the GUI (CLI-only after that). '
			 . 'Params: either id (numeric) or username; protected (optional bool, default true; pass false to clear the flag). Requires confirm:true. '
			 . 'This command itself only works from the server CLI.';
	}
	public function validate($params) {
		if (empty($params['id']) && empty($params['username'])) return 'Parameter "id" or "username" is required';
		return true;
	}
	public function requiredPermission() { return null; }
	public function permissionLevel() { return self::PERM_ADMIN; }
	public function execute($params, $context) {
		// CLI-only. Setting or clearing the protect flag is the control that makes
		// "GUI cannot revoke" meaningful, so it must not be reachable from the GUI
		// or any remote/HTTP/MCP caller.
		if (!$this->tokenCallerContext()['isCli']) {
			throw new \Exception('Protecting or unprotecting a token is a CLI-only action. Run it from the server shell: '
				. "fwconsole frogman:tool fm_protect_api_token '{\"id\":<id>,\"confirm\":true}'");
		}

		$protect = array_key_exists('protected', $params) ? (bool)$params['protected'] : true;
		$confirm = !empty($params['confirm']) && $params['confirm'] === true;
		$db = $this->freepbx->Database;

		// Resolve username -> id. Protection applies to a specific row, so an
		// ambiguous username must error rather than guess (same contract as
		// revoke/delete). Consider active + revoked rows.
		$id = $params['id'] ?? null;
		if (empty($id)) {
			$sth = $db->prepare("SELECT id, active FROM oc_api_tokens WHERE username = ?");
			$sth->execute([$params['username']]);
			$rows = $sth->fetchAll(\PDO::FETCH_ASSOC);
			$userSan = $this->frogman->sanitizeForChat($params['username']);
			if (empty($rows)) throw new \Exception("No token found for username `{$userSan}`");
			if (count($rows) > 1) {
				$labels = array_map(function ($r) { return $r['id'] . ($r['active'] ? '' : ' (revoked)'); }, $rows);
				throw new \Exception("Multiple tokens for `{$userSan}`: " . implode(', ', $labels) . ". Specify by id.");
			}
			$id = (int)$rows[0]['id'];
		}

		$sth = $db->prepare("SELECT username, description, protected FROM oc_api_tokens WHERE id = ?");
		$sth->execute([$id]);
		$token = $sth->fetch(\PDO::FETCH_ASSOC);
		if (!$token) throw new \Exception("Token {$id} not found");

		$userSan = $this->frogman->sanitizeForChat($token['username']);
		$descSan = $this->frogman->sanitizeForChat($token['description'] ?? '');
		$label = "token #{$id} (`{$userSan}`" . (!empty($token['description']) ? ", \"{$descSan}\"" : '') . ")";
		$already = !empty($token['protected']);

		if ($protect === $already) {
			return ['dry_run' => false, 'noop' => true,
				'message' => "{$label} is already " . ($protect ? 'protected' : 'not protected') . ". No change."];
		}

		if (!$confirm) {
			return ['dry_run' => true,
				'message' => ($protect ? "Would protect {$label} (GUI can no longer revoke/delete it)."
								        : "Would remove protection from {$label} (GUI can revoke/delete it again).") . " Reply yes to confirm."];
		}

		$sth = $db->prepare("UPDATE oc_api_tokens SET protected = ? WHERE id = ?");
		$sth->execute([$protect ? 1 : 0, $id]);

		return ['dry_run' => false,
			'message' => $protect ? "{$label} is now protected. It can only be revoked or deleted from the CLI."
								   : "{$label} is no longer protected. It can be revoked or deleted from the GUI again."];
	}
}
