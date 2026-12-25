<?php declare(strict_types=1);

/** CLI integration smoke using independent PHP processes and temporary files. */
use Base3\Core\Session\PhpSession\PhpSession;

if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only.');
function checkSessionLifecycle(bool $ok, string $message): void {
	if (!$ok) throw new RuntimeException($message);
}
function configureSession(string $path): void {
	ini_set('session.save_handler', 'files');
	ini_set('session.save_path', $path);
	ini_set('session.use_cookies', '0');
	ini_set('session.cache_limiter', '');
	ini_set('session.use_strict_mode', '1');
}
if (($argv[1] ?? '') === 'child') {
	configureSession($argv[2]);
	session_id($argv[3]);
	checkSessionLifecycle(session_start() && session_id() === $argv[3], 'Child could not open session.');
	if ($argv[4] === 'logout') unset($_SESSION['authentication']);
	else $_SESSION['counter']++;
	checkSessionLifecycle(session_write_close(), 'Child save failed.');
	exit(0);
}
function childSession(string $dir, string $id, string $mode): void {
	$p = proc_open([PHP_BINARY, __FILE__, 'child', $dir, $id, $mode], [1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
	if (!is_resource($p)) throw new RuntimeException('Cannot start child.');
	$deadline = microtime(true) + 10;
	do {
		$status = proc_get_status($p);
		if (!$status['running']) break;
		usleep(50000);
	} while (microtime(true) < $deadline);
	if ($status['running']) proc_terminate($p, 9);
	$errors = stream_get_contents($pipes[2]);
	foreach ($pipes as $pipe) fclose($pipe);
	proc_close($p);
	checkSessionLifecycle(!$status['running'] && $status['exitcode'] === 0, 'Parallel request failed or remained blocked: ' . $errors);
}
$root = dirname(__DIR__, 4);
define('DIR_PLUGIN', $root . '/plugin/');
require $root . '/bootstrap/Autoloader.php';
\Base3\Bootstrap\Autoloader::register();
$dir = sys_get_temp_dir() . '/base3-session-' . bin2hex(random_bytes(12));
if (!mkdir($dir, 0700)) throw new RuntimeException('Cannot create temporary session path.');
try {
	configureSession($dir);
	ini_set('session.use_cookies', '1');
	ini_set('session.cache_limiter', 'nocache');
	ini_set('session.use_strict_mode', '0');
	checkSessionLifecycle(session_start(), 'Could not start initial native session.');
	$session = new PhpSession();
	checkSessionLifecycle($session->start(), 'Could not adopt active session.');
	$id = $session->getId();
	$session->set('authentication', ['userid' => 'smoke', 'native_id' => '123']);
	$session->set('counter', 1);
	checkSessionLifecycle($session->release(), 'Release failed.');
	checkSessionLifecycle(!$session->started() && $session->getId() === $id, 'Released identity changed.');
	echo "Initial session saved; response output started.\n";
	flush();
	childSession($dir, $id, 'increment');
	$session->withSession(function() use ($session): void {
		checkSessionLifecycle($session->get('counter') === 2, 'Fresh state was not loaded.');
		$session->withSession(function() use ($session): void {
			$session->set('counter', 3);
		});
		checkSessionLifecycle($session->started(), 'Nested scope released outer lock.');
	});
	checkSessionLifecycle(!$session->started(), 'Scope left lock held.');
	try {
		$session->withSession(function() use ($session): void {
			$session->set('counter', 4);
			throw new LogicException('Expected callback failure.');
		});
		throw new RuntimeException('Callback exception swallowed.');
	} catch (LogicException) {}
	checkSessionLifecycle(!$session->started(), 'Exception left lock held.');
	childSession($dir, $id, 'increment');
	checkSessionLifecycle($session->withSession(fn() => $session->get('counter')) === 5, 'Updates lost.');
	childSession($dir, $id, 'logout');
	$called = false;
	try {
		$session->withSession(function() use (&$called): void { $called = true; });
		throw new LogicException('Revoked session accepted.');
	} catch (RuntimeException) {}
	checkSessionLifecycle(!$called && !$session->started() && $session->getId() === '', 'Changed identity accepted.');
	echo "Native session lifecycle OK\n";
} finally {
	if (session_status() === PHP_SESSION_ACTIVE) session_abort();
	foreach (glob($dir . '/sess_*') ?: [] as $file) unlink($file);
	rmdir($dir);
}
