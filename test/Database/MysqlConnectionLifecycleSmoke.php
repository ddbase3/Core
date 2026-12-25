<?php declare(strict_types=1);

/**
 * CLI integration smoke. Uses only transient connection state and a unique
 * advisory lock; no persistent application tables are modified.
 */
use Base3\Core\Configuration\ConfigFile\ConfigFile;
use Base3\Core\Database\Mysql\MysqlDatabase;

if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only.');
$root = dirname(__DIR__, 4);
define('DIR_CNF', $root . '/cnf/');
define('DIR_PLUGIN', $root . '/plugin/');
require $root . '/bootstrap/Autoloader.php';
\Base3\Bootstrap\Autoloader::register();
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function checkLifecycle(bool $ok, string $message): void {
	if (!$ok) throw new RuntimeException($message);
}
function failsLifecycle(callable $work, string $message): void {
	try { $work(); } catch (Throwable) { return; }
	throw new RuntimeException($message);
}

$config = new ConfigFile();
$db = new MysqlDatabase($config);
$other = new MysqlDatabase($config);
$lock = 'base3.test.' . bin2hex(random_bytes(12));
try {
	$db->connect();
	$id = (string)$db->scalarQuery('SELECT CONNECTION_ID()');
	$db->connect();
	checkLifecycle((string)$db->scalarQuery('SELECT CONNECTION_ID()') === $id, 'Healthy connection replaced.');
	$db->nonQuery('SET SESSION wait_timeout = 2');
	sleep(3);
	$db->connect();
	checkLifecycle((int)$db->scalarQuery('SELECT 1') === 1, 'Idle recovery failed.');
	checkLifecycle((string)$db->scalarQuery('SELECT CONNECTION_ID()') !== $id, 'Expected a new connection.');

	$db->withConnectionScope(function() use ($db, $other, $lock): void {
		$id = (string)$db->scalarQuery('SELECT CONNECTION_ID()');
		checkLifecycle((int)$db->scalarQuery("SELECT GET_LOCK('$lock', 0)") === 1, 'Lock not acquired.');
		try {
			checkLifecycle((int)$other->scalarQuery("SELECT GET_LOCK('$lock', 0)") === 0, 'Lock was not exclusive.');
			checkLifecycle($db->withConnectionScope(fn() => (string)$db->scalarQuery('SELECT CONNECTION_ID()')) === $id, 'Nested scope changed connection.');
			failsLifecycle(fn() => $db->disconnect(), 'Scoped disconnect allowed.');
		} finally {
			checkLifecycle((int)$db->scalarQuery("SELECT RELEASE_LOCK('$lock')") === 1, 'Lock release failed.');
		}
	});

	failsLifecycle(function() use ($db, $other, $lock): void {
		$db->withConnectionScope(function() use ($db, $other, $lock): void {
			$db->nonQuery('SET SESSION wait_timeout = 2');
			checkLifecycle((int)$db->scalarQuery("SELECT GET_LOCK('$lock', 0)") === 1, 'Lock not acquired.');
			sleep(3);
			checkLifecycle((int)$other->scalarQuery("SELECT GET_LOCK('$lock', 0)") === 1, 'Expired lock still held.');
			try {
				$db->scalarQuery('SELECT 1');
			} finally {
				$other->scalarQuery("SELECT RELEASE_LOCK('$lock')");
			}
		});
	}, 'Lost scoped connection was silently replaced.');
	checkLifecycle(!$db->connected(), 'Lost scoped connection still marked active.');
	checkLifecycle((int)$db->scalarQuery('SELECT 1') === 1, 'Recovery outside scope failed.');

	$db->nonQuery('SET SESSION wait_timeout = 2');
	$db->beginTransaction();
	sleep(3);
	failsLifecycle(fn() => $db->commit(), 'Commit on lost transaction did not fail.');
	checkLifecycle(!$db->connected(), 'Lost transaction connection still marked active.');
	failsLifecycle(fn() => $db->rollback(), 'Rollback pretended to succeed on another connection.');
	checkLifecycle((int)$db->scalarQuery('SELECT 1') === 1, 'Recovery after failed rollback failed.');

	// Real rollback on the original connection, without persistent data.
	$db->withConnectionScope(function() use ($db): void {
		$db->nonQuery('CREATE TEMPORARY TABLE base3_lifecycle_smoke (id INT) ENGINE=InnoDB');
		try {
			$db->beginTransaction();
			$db->nonQuery('INSERT INTO base3_lifecycle_smoke VALUES (1)');
			$db->rollback();
			checkLifecycle((int)$db->scalarQuery('SELECT COUNT(*) FROM base3_lifecycle_smoke') === 0, 'Rollback did not undo insert.');
		} finally {
			$db->nonQuery('DROP TEMPORARY TABLE base3_lifecycle_smoke');
		}
	});
	echo "MySQL connection lifecycle OK\n";
} finally {
	$db->disconnect();
	$other->disconnect();
}
