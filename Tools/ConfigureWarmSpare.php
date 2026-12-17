<?php
namespace FreePBX\modules\Frogman\Tools;
require_once __DIR__ . '/AbstractTool.php';

/**
 * Configure warm-spare (DR standby) auto-restore on an existing backup job.
 *
 * Writes only the warmspare_* fields via Backup->updateBackupSetting() (surgical,
 * per-field), NOT updateGQLBackup()/performBackup() which would re-run the module
 * selection and reschedule the job. JSON/MCP-oriented: too many fields for a clean
 * chat anchor, same as fm_update_extension.
 *
 * Security:
 *  - The spare GraphQL endpoint is concatenated raw into a mutation string inside
 *    the Backup module (triggerWarmSpareGqlAPI, no escaping), so we validate it as
 *    a strict http(s) URL and reject any character that could break out of the
 *    GraphQL string ("{}\ whitespace, control chars).
 *  - The API secret is never echoed back, in dry-run or result. We report only
 *    that it was set.
 *  - Admin-tier + confirm-gated: enabling changes what every scheduled backup does
 *    (auto-restore onto the spare, which overwrites the spare).
 */
class ConfigureWarmSpare extends AbstractTool {

	// warmspare_remoteapi_accesstoken* are intentionally NOT settable here: the token
	// is minted by the Backup module from client_id/secret/token_url at restore time.
	private static $TOGGLES = [
		'exclude_cert'   => 'warmspare_cert',
		'exclude_nat'    => 'warmspare_remotenat',
		'exclude_bind'   => 'warmspare_remotebind',
		'exclude_dns'    => 'warmspare_remotedns',
		'exclude_trunks' => 'warmspare_excludetrunks',
		'apply_remotely' => 'warmspare_remoteapply',
	];

	public function name() { return 'fm_configure_warm_spare'; }

	public function description() {
		return 'Configure warm-spare auto-restore on an existing backup job (API transport). Params: backup_id (required), enabled (yes/no, required). When enabling: gql (spare GraphQL endpoint URL), client_id, secret, token_url (OAuth token endpoint), filestore_id (remote storage, from fm_list_filestores) are all required. Optional restore flags (yes/no): exclude_cert, exclude_nat, exclude_bind, exclude_dns, exclude_trunks, apply_remotely. Requires confirm:true. The stored secret is never returned.';
	}

	public function requiredPermission() { return null; }

	public function permissionLevel() { return self::PERM_ADMIN; }

	public function validate($params) {
		if (empty($params['backup_id'])) {
			return 'Parameter "backup_id" is required';
		}
		if (empty($params['enabled']) || !in_array($params['enabled'], ['yes', 'no'], true)) {
			return 'Parameter "enabled" is required and must be "yes" or "no"';
		}

		// Toggles, when present, must be yes/no.
		foreach (self::$TOGGLES as $param => $_col) {
			if (isset($params[$param]) && !in_array($params[$param], ['yes', 'no'], true)) {
				return "Parameter \"{$param}\" must be \"yes\" or \"no\"";
			}
		}

		if ($params['enabled'] === 'yes') {
			foreach (['gql', 'client_id', 'secret', 'token_url', 'filestore_id'] as $req) {
				if (empty($params[$req])) {
					return "Parameter \"{$req}\" is required when enabling warm spare";
				}
			}
			foreach (['gql' => 'gql', 'token_url' => 'token_url'] as $p => $label) {
				$err = $this->validateEndpoint($params[$p], $label);
				if ($err !== true) return $err;
			}
			// client_id / secret: reject control chars (framework guard also does, but be explicit).
			foreach (['client_id', 'secret'] as $p) {
				if (preg_match('/[\r\n\0]/', (string)$params[$p])) {
					return "Parameter \"{$p}\" must not contain line breaks or null bytes";
				}
			}
		}
		return true;
	}

	/**
	 * A spare endpoint is concatenated unescaped into a GraphQL mutation string by the
	 * Backup module. Require a real http(s) URL and forbid anything that could break the
	 * surrounding double-quoted GraphQL string or inject fields.
	 */
	private function validateEndpoint($url, $label) {
		$url = (string)$url;
		if (!filter_var($url, FILTER_VALIDATE_URL)) {
			return "Parameter \"{$label}\" must be a valid URL";
		}
		$scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
		if (!in_array($scheme, ['http', 'https'], true)) {
			return "Parameter \"{$label}\" must be an http or https URL";
		}
		if (preg_match('/[\s"{}\\\\\x00-\x1F]/', $url)) {
			return "Parameter \"{$label}\" contains characters that are not allowed in an endpoint URL";
		}
		return true;
	}

	public function execute($params, $context) {
		$confirm = !empty($params['confirm']) && $params['confirm'] === true;
		$id = $params['backup_id'];
		$enabling = $params['enabled'] === 'yes';

		$job = $this->freepbx->Backup->getBackup($id);
		if (empty($job)) {
			return ['error' => "No backup job found with id '{$id}'. Use fm_list_backup_jobs to list jobs."];
		}
		$jobName = $job['backup_name'] ?? $id;

		// Build the surgical change set (config key => value).
		$changes = ['warmspareenabled' => $params['enabled']];

		if ($enabling) {
			// Verify the filestore exists so we don't point the spare at a dead target.
			$fsId = $params['filestore_id'];
			$locMap = $this->buildLocationMap();
			if (!isset($locMap[$fsId])) {
				$avail = implode(', ', array_keys($locMap)) ?: '(none configured)';
				return ['error' => "filestore_id '{$fsId}' not found. Available: {$avail}. Use fm_list_filestores."];
			}
			$changes['warmsparewayofrestore'] = 'API';
			$changes['warmspare_remoteapi_gql'] = $params['gql'];
			$changes['warmspare_remoteapi_clientid'] = $params['client_id'];
			$changes['warmspare_remoteapi_secret'] = $params['secret'];
			$changes['warmspare_remoteapi_accesstokenurl'] = $params['token_url'];
			$changes['warmspare_remoteapi_filestoreid'] = $fsId;
			foreach (self::$TOGGLES as $param => $col) {
				if (isset($params[$param])) $changes[$col] = $params[$param];
			}
		}

		// Preview with the secret masked. Never emit the secret value.
		$preview = $this->maskedPreview($changes, $locMap ?? []);

		if (!$confirm) {
			$verb = $enabling ? 'enable' : 'disable';
			return [
				'dry_run' => true,
				'message' => "Would {$verb} warm spare on backup job '{$jobName}' ({$id}). Reply yes to confirm.",
				'changes' => $preview,
			];
		}

		foreach ($changes as $col => $val) {
			$this->freepbx->Backup->updateBackupSetting($id, $col, $val);
		}

		return [
			'dry_run' => false,
			'message' => $enabling
				? "Warm spare enabled on backup job '{$jobName}' ({$id}). Takes effect on the next backup run; no reload needed."
				: "Warm spare disabled on backup job '{$jobName}' ({$id}). Stored credentials are left in place.",
			'changes' => $preview,
		];
	}

	private function maskedPreview(array $changes, array $locMap) {
		$out = [];
		foreach ($changes as $col => $val) {
			if ($col === 'warmspare_remoteapi_secret') {
				$out['secret'] = 'set (hidden)';
			} elseif ($col === 'warmspare_remoteapi_filestoreid') {
				$out['filestore'] = $locMap[$val]['name'] ?? $val;
			} else {
				$out[$col] = $val;
			}
		}
		return $out;
	}

	private function buildLocationMap() {
		$map = [];
		try {
			$resp = $this->freepbx->Filestore->listLocations() ?: [];
		} catch (\Throwable $e) {
			return $map;
		}
		$byDriver = $resp['locations'] ?? $resp;
		if (!is_array($byDriver)) return $map;
		foreach ($byDriver as $driver => $items) {
			if (!is_array($items)) continue;
			foreach ($items as $item) {
				$rawId = $item['id'] ?? null;
				if (!$rawId) continue;
				$key = is_string($driver) ? "{$driver}_{$rawId}" : $rawId;
				$map[$key] = [
					'id' => $key,
					'driver' => is_string($driver) ? $driver : '',
					'name' => $item['name'] ?? $item['description'] ?? $rawId,
				];
			}
		}
		return $map;
	}
}
