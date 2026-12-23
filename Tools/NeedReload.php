<?php
namespace FreePBX\modules\Frogman\Tools;
require_once __DIR__ . '/AbstractTool.php';

class NeedReload extends AbstractTool {
	public function name() { return 'fm_need_reload'; }
	public function description() { return 'Check if FreePBX needs a reload to apply pending changes.'; }
	public function validate($params) { return true; }
	public function requiredPermission() { return null; }
	public function execute($params, $context) {
		// check_reload_needed() without an argument returns false unless the
		// request carries a FreePBX GUI session whose admin can Apply Config
		// (checkSection(99)). CLI, API and MCP calls have no such session, so
		// the default form always answered "no pending changes" there.
		// Frogman enforces its own permissions, so pass the implicit grant and
		// read the flag itself (DEVELRELOAD handling is unchanged).
		$needs = check_reload_needed(true);
		return [
			'needs_reload' => (bool)$needs,
			'details' => $needs
				? 'Pending changes are waiting to be applied (Apply Config).'
				: 'No pending changes',
		];
	}
}
