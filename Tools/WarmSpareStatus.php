<?php
namespace FreePBX\modules\Frogman\Tools;
require_once __DIR__ . '/AbstractTool.php';

/**
 * Reports warm-spare (disaster-recovery standby) posture across backup jobs.
 * Read-only. Never emits the stored API secret or access token: it reports
 * only whether they are set, not their values.
 */
class WarmSpareStatus extends AbstractTool {

	public function name() { return 'fm_warm_spare_status'; }

	public function description() {
		return 'Report warm-spare (DR standby) configuration across backup jobs: which jobs auto-restore to a spare, the restore transport, the spare GraphQL endpoint and storage location, and whether API credentials are set. Secrets are never returned, only whether they are present. Read-only.';
	}

	public function validate($params) { return true; }

	public function requiredPermission() { return null; }

	// DR topology + remote endpoints are operationally sensitive.
	public function permissionLevel() { return self::PERM_ADMIN; }

	public function execute($params, $context) {
		$index = $this->freepbx->Backup->listBackups() ?: [];
		$locMap = $this->buildLocationMap();

		$jobs = [];
		$enabledCount = 0;
		foreach ($index as $row) {
			$id = $row['id'] ?? null;
			if (!$id) continue;
			$cfg = $this->freepbx->Backup->getBackup($id) ?: [];

			$enabled = $this->boolish($cfg['warmspareenabled'] ?? false);
			if ($enabled) $enabledCount++;

			$transport = ($cfg['warmsparewayofrestore'] ?? 'API') === 'SSH' ? 'SSH' : 'API';
			$fsId = $cfg['warmspare_remoteapi_filestoreid'] ?? '';

			$jobs[] = [
				'id' => $id,
				'name' => $cfg['backup_name'] ?? $row['name'] ?? 'unnamed',
				'warm_spare_enabled' => $enabled,
				'transport' => $transport,
				'spare_graphql_endpoint' => $cfg['warmspare_remoteapi_gql'] ?? '',
				'spare_token_url' => $cfg['warmspare_remoteapi_accesstokenurl'] ?? '',
				'spare_client_id' => $cfg['warmspare_remoteapi_clientid'] ?? '',
				'spare_storage' => $fsId !== '' ? ($locMap[$fsId]['name'] ?? $fsId) : '',
				'api_secret_set' => !empty($cfg['warmspare_remoteapi_secret']),
				'access_token_present' => !empty($cfg['warmspare_remoteapi_accesstoken']),
				'restore_options' => [
					'exclude_cert' => $this->boolish($cfg['warmspare_cert'] ?? false),
					'exclude_nat' => $this->boolish($cfg['warmspare_remotenat'] ?? false),
					'exclude_bind' => $this->boolish($cfg['warmspare_remotebind'] ?? false),
					'exclude_dns' => $this->boolish($cfg['warmspare_remotedns'] ?? false),
					'exclude_trunks' => $this->boolish($cfg['warmspare_excludetrunks'] ?? false),
					'apply_remotely' => $this->boolish($cfg['warmspare_remoteapply'] ?? false),
				],
			];
		}

		return [
			'total_jobs' => count($jobs),
			'warm_spare_enabled_jobs' => $enabledCount,
			'jobs' => $jobs,
		];
	}

	// Filestore ids on a job are stored prefixed "{Driver}_{id}"; map them to names.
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

	private function boolish($v) {
		if (is_bool($v)) return $v;
		if (is_numeric($v)) return ((int)$v) === 1;
		$s = strtolower(trim((string)$v));
		return $s === 'true' || $s === 'yes' || $s === 'on' || $s === '1';
	}
}
