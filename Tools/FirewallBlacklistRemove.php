<?php
namespace FreePBX\modules\Frogman\Tools;
require_once __DIR__ . '/AbstractTool.php';

/**
 * Remove a host from the integrated firewall's manual blacklist
 * (Connectivity > Firewall > Blacklist), i.e. unblock a host that was
 * manually blacklisted. This is the NETWORK firewall list.
 *
 * Scope honesty: this only unblocks hosts on the MANUAL firewall blacklist.
 * It does NOT unban an IP banned by fail2ban / Intrusion Detection (those
 * are managed by the commercial sysadmin module, out of this module's walls),
 * and it is not the CallerID number blacklist (fm_remove_blacklist).
 */
class FirewallBlacklistRemove extends AbstractTool {
	public function name() { return 'fm_firewall_blacklist_remove'; }
	public function description() {
		return 'Unblock a host by removing it from the manual firewall blacklist. '
			 . 'Params: host (required: the exact IP, CIDR, or hostname as listed by fm_firewall_blacklist_list). '
			 . 'Requires confirm:true. Only removes manual firewall blacklist entries; it does not unban fail2ban/Intrusion Detection bans and is not the CallerID number blacklist.';
	}
	public function validate($params) {
		if (empty($params['host']) || !is_string($params['host'])) return 'Parameter "host" is required (the exact entry to remove)';
		if (trim($params['host']) === '') return 'Parameter "host" cannot be blank';
		return true;
	}
	public function requiredPermission() { return null; }
	public function permissionLevel() { return self::PERM_ADMIN; }
	public function execute($params, $context) {
		$confirm = !empty($params['confirm']) && $params['confirm'] === true;
		$host = trim($params['host']);
		// Confirm membership so we can tell the caller the truth (removeFromBlacklist
		// is a silent config unset and would no-op on an unknown host).
		$current = $this->freepbx->Firewall->getBlacklist();
		$present = is_array($current) && array_key_exists($host, $current);
		if (!$present) {
			return ['dry_run' => false, 'not_blacklisted' => true,
				'message' => "{$host} is not on the firewall blacklist. Nothing to remove. (If an IP is still blocked, it may be a fail2ban/Intrusion Detection ban, which this tool cannot clear.)"];
		}
		if (!$confirm) {
			return ['dry_run' => true, 'message' => "Would unblock {$host} (remove from firewall blacklist). Reply yes to confirm."];
		}
		try {
			$this->freepbx->Firewall->removeFromBlacklist($host);
		} catch (\Throwable $e) {
			return ['dry_run' => false, 'error' => true, 'message' => "Could not remove {$host}: " . $e->getMessage()];
		}
		return ['dry_run' => false, 'message' => "{$host} removed from the firewall blacklist. The firewall applies the change automatically."];
	}
}
