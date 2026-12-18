<?php
namespace FreePBX\modules\Frogman\Tools;
require_once __DIR__ . '/AbstractTool.php';

/**
 * Add a host/IP/CIDR to the integrated firewall's manual blacklist
 * (Connectivity > Firewall > Blacklist). This is the NETWORK firewall block
 * list, distinct from the CallerID number blacklist (fm_add_blacklist).
 *
 * Scope honesty: this blocks a host at the firewall. It is NOT the
 * fail2ban / Intrusion Detection ban list (those bans are managed by the
 * commercial sysadmin module and are out of this module's walls). A host
 * added here stays blocked until explicitly removed.
 */
class FirewallBlacklistAdd extends AbstractTool {
	public function name() { return 'fm_firewall_blacklist_add'; }
	public function description() {
		return 'Block a host at the integrated firewall by adding it to the manual firewall blacklist. '
			 . 'Params: host (required: IP, CIDR like 1.2.3.0/24, or a resolvable hostname), description (optional, for your reference only). '
			 . 'Requires confirm:true. This is the network firewall blacklist, not the CallerID number blacklist and not the fail2ban ban list.';
	}
	public function validate($params) {
		if (empty($params['host']) || !is_string($params['host'])) return 'Parameter "host" is required (an IP, CIDR, or resolvable hostname)';
		if (trim($params['host']) === '') return 'Parameter "host" cannot be blank';
		if (preg_match('/\s/', $params['host'])) return 'Parameter "host" must not contain spaces';
		return true;
	}
	public function requiredPermission() { return null; }
	public function permissionLevel() { return self::PERM_ADMIN; }
	public function execute($params, $context) {
		$confirm = !empty($params['confirm']) && $params['confirm'] === true;
		$host = trim($params['host']);
		if (!$confirm) {
			return ['dry_run' => true, 'message' => "Would block {$host} at the firewall (manual blacklist). Reply yes to confirm."];
		}
		// Already present? Report cleanly rather than re-adding.
		$current = $this->freepbx->Firewall->getBlacklist();
		if (is_array($current) && array_key_exists($host, $current)) {
			return ['dry_run' => false, 'already_blacklisted' => true, 'message' => "{$host} is already on the firewall blacklist."];
		}
		try {
			// BMO validates the host (IP / CIDR / DNS-resolvable) and throws on failure.
			$this->freepbx->Firewall->addToBlacklist($host);
		} catch (\Throwable $e) {
			return ['dry_run' => false, 'error' => true, 'message' => "Could not blacklist {$host}: " . $e->getMessage()];
		}
		return ['dry_run' => false, 'message' => "{$host} added to the firewall blacklist. The firewall applies the block automatically."];
	}
}
