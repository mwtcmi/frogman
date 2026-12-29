<?php
if (!defined('FREEPBX_IS_AUTH')) { die('No direct script access allowed'); }
// Schema teardown is handled by the framework based on module.xml <database> blocks.

// v2.11.3: CSV exports live under the Asterisk spool directory (see
// Frogman::exportDir()). Remove them so call records do not outlive the module.
$frogmanSpool = \FreePBX::Config()->get('ASTSPOOLDIR') ?: '/var/spool/asterisk';
$frogmanExportDir = rtrim($frogmanSpool, '/') . '/frogman/exports';
if (is_dir($frogmanExportDir)) {
	foreach (glob($frogmanExportDir . '/frogman-*.csv') ?: [] as $frogmanStale) {
		@unlink($frogmanStale);
	}
	@rmdir($frogmanExportDir);
	@rmdir(dirname($frogmanExportDir));
}
