<?php
/** Stage 7.1 replacement for the absent upstream migration.
 * Entry point for the coordinated, guarded asset/fund/schema upgrade.
 * CLI only; default review. See docs/stage71-integration.md.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit(1); }
require_once __DIR__ . '/stage71_upgrade.php';
exit(stage71Main(array_slice($argv,1), dirname(__DIR__)));
