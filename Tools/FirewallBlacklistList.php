<?php
namespace FreePBX\modules\Frogman\Tools;
require_once __DIR__ . '/AbstractTool.php';

/**
 * List the hosts on the integrated firewall's manual blacklist
 * (Connectivity > Firewall > Blacklist). NETWORK firewall list, distinct
 * from the CallerID number blacklist (fm_list_blacklist).
 *
 * Scope honesty: these are hosts manually blacklisted at the firewall. The
 * list does NOT include fail2ban / Intrusion Detection bans (commercial
 * sysadmin module, out of this module's walls).
 */
class FirewallBlacklistList extends AbstractTool {
	public function name() { return 'fm_firewall_blacklist_list'; }
	public function description() {
		return 'List hosts on the manual firewall blacklist (IPs, CIDRs, hostnames blocked at the integrated firewall). '
			 . 'This does not include fail2ban/Intrusion Detection bans, and is not the CallerID number blacklist.';
	}
	public function validate($params) { return true; }
	public function requiredPermission() { return null; }
	public function execute($params, $context) {
		$raw = $this->freepbx->Firewall->getBlacklist();
		$entries = [];
		if (is_array($raw)) {
			foreach ($raw as $host => $resolved) {
				// getBlacklist() maps host => false (literal IP/CIDR) or a DNS
				// lookup result (for hostnames). Surface both plainly.
				$entries[] = [
					'host' => $host,
					'resolved' => ($resolved === false || $resolved === null) ? null : $resolved,
				];
			}
		}
		return [
			'count' => count($entries),
			'blacklist' => $entries,
			'note' => 'Manual firewall blacklist only. Does not include fail2ban/Intrusion Detection bans.',
		];
	}
}
