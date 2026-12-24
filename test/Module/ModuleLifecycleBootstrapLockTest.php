<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of BASE3 Framework.
 *
 * BASE3 Framework is a lightweight, modular PHP framework for scalable
 * and maintainable web applications. Built for extensibility,
 * performance, and modern development, it can run standalone or
 * integrate as a subsystem within a host system.
 *
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0-or-later
 * https://www.gnu.org/licenses/gpl-3.0.en.html
 *
 * https://base3.de
 * https://github.com/ddbase3/Base3Framework
 **********************************************************************/

namespace Base3\Core\Test\Module;

use Base3\Core\Bootstrap;
use Base3\Core\Module\ModuleLifecycleJournal;
use Base3\CoreFoundation\Api\IBootstrap;
use Base3\CoreFoundation\Module\Dto\ModuleStatus;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Standalone Bootstrap integration with real processes, one fixture and isolated files.
 */
final class ModuleLifecycleBootstrapLockTest extends TestCase {

	private string $directory;
	private string $autoloader;
	/**
	 * @var array<int,array{process:resource, stdout:resource, stderr:resource}>
	 */
	private array $children = [];

	protected function setUp(): void {
		$this->autoloader = dirname(__DIR__, 4) . '/bootstrap/Autoloader.php';
		self::assertFileExists($this->autoloader, 'Use the actual standalone launcher for this integration test.');
		self::assertTrue(function_exists('proc_open'), 'Process integration requires proc_open.');
		$this->directory = sys_get_temp_dir() . '/base3-bootstrap-lock-' . bin2hex(random_bytes(8));
		self::assertTrue(mkdir($this->directory, 0700));
		self::assertTrue(mkdir($this->directory . '/web/tmp', 0700, true));
		self::assertTrue(mkdir($this->directory . '/data', 0700));
		self::assertTrue(mkdir($this->directory . '/web/cnf', 0700));
		self::assertNotFalse(file_put_contents($this->directory . '/web/cnf/config.ini', '[directories]' . PHP_EOL . 'data = "' . $this->directory . '/data"' . PHP_EOL));
		self::assertTrue(mkdir($this->directory . '/web/plugin/LockFixture', 0700, true));
		$manifest = [
			'manifestVersion' => 1,
			'name' => 'LockFixture',
			'namespace' => 'Base3\\LockFixture',
			'version' => '1.0.0',
			'dependencies' => [],
			'lifecycle' => 'declarative'
		];
		self::assertNotFalse(file_put_contents($this->directory . '/web/plugin/LockFixture/base3.json', json_encode($manifest, JSON_THROW_ON_ERROR)));
	}

	protected function tearDown(): void {
		foreach ($this->children as $child) {
			proc_terminate($child['process']);
			fclose($child['stdout']);
			fclose($child['stderr']);
			proc_close($child['process']);
		}
		$this->children = [];
		if (!isset($this->directory) || !is_dir($this->directory)) return;
		$entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
		foreach ($entries as $entry) {
			if ($entry->isDir()) rmdir($entry->getPathname());
			else unlink($entry->getPathname());
		}
		rmdir($this->directory);
	}

	/**
	 * @param list<string> $arguments
	 */
	private function launchBootstrapLockProcess(array $arguments): int {
		$program = <<<'PHP_CHILD'
[$script, $directory, $autoloader, $core, $foundation] = $argv;
define('DIR_ROOT', $directory . '/web/');
putenv('CONFIG_FILE=' . DIR_ROOT . 'cnf/config.ini');
define('DIR_TMP', DIR_ROOT . 'tmp' . DIRECTORY_SEPARATOR);
define('DIR_PLUGIN', DIR_ROOT . 'plugin' . DIRECTORY_SEPARATOR);
define('DIR_CNF', DIR_ROOT . 'cnf' . DIRECTORY_SEPARATOR);
define('DIR_LOCAL', DIR_ROOT . 'local' . DIRECTORY_SEPARATOR);
define('DIR_TEST', DIR_ROOT . 'test' . DIRECTORY_SEPARATOR);
define('DIR_TPL', DIR_ROOT . 'tpl' . DIRECTORY_SEPARATOR);
define('DIR_USERFILES', DIR_ROOT . 'userfiles' . DIRECTORY_SEPARATOR);
require $autoloader;
\Base3\Bootstrap\Autoloader::register();
\Base3\Bootstrap\Autoloader::registerPlugin('Base3\\Core', $core);
\Base3\Bootstrap\Autoloader::registerPlugin('Base3\\CoreFoundation', $foundation);
$_SERVER['argv'] = array_merge(['index.php'], array_slice($argv, 5));
fwrite(STDERR, "ready\n");
fflush(STDERR);
try {
	(new \Base3\Core\Bootstrap())->run();
} catch (\Throwable $error) {
	fwrite(STDERR, $error->getMessage() . PHP_EOL);
	exit(1);
}
PHP_CHILD;
		$core = dirname((new ReflectionClass(Bootstrap::class))->getFileName());
		$foundation = dirname((new ReflectionClass(IBootstrap::class))->getFileName(), 2);
		$process = proc_open([PHP_BINARY, '-r', $program, '--', $this->directory, $this->autoloader, $core, $foundation, ...$arguments],
			[0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
		self::assertIsResource($process);
		fclose($pipes[0]);
		$id = (int)$process;
		$this->children[$id] = ['process'=>$process, 'stdout'=>$pipes[1], 'stderr'=>$pipes[2]];
		stream_set_timeout($pipes[2], 5);
		self::assertSame("ready\n", fgets($pipes[2]), 'Child did not reach Bootstrap.');
		return $id;
	}

	/**
	 * @return array{exit:int,stdout:string,stderr:string}
	 */
	private function collectBootstrapLockProcess(int $id): array {
		$child = $this->children[$id];
		$deadline = microtime(true) + 10;
		do {
			$status = proc_get_status($child['process']);
			if (!$status['running']) break;
			usleep(10000);
		} while (microtime(true) < $deadline);
		self::assertFalse($status['running'], 'Child did not finish within the test deadline.');
		$stdout = stream_get_contents($child['stdout']);
		$stderr = stream_get_contents($child['stderr']);
		fclose($child['stdout']);
		fclose($child['stderr']);
		$closed = proc_close($child['process']);
		unset($this->children[$id]);
		return ['exit'=>$status['exitcode'] >= 0 ? $status['exitcode'] : $closed, 'stdout'=>$stdout, 'stderr'=>$stderr];
	}

	public function testStatusSharesRegularLockAndConcurrentInstallationsWaitAndSerialize(): void {
		$lock = fopen($this->directory . '/data/module-lifecycle.lock', 'c+');
		self::assertIsResource($lock);
		try {
			self::assertTrue(flock($lock, LOCK_SH | LOCK_NB));
			$status = $this->collectBootstrapLockProcess($this->launchBootstrapLockProcess(['--module-lifecycle','status']));
			self::assertSame(0, $status['exit'], $status['stderr']);
			self::assertSame(ModuleStatus::AVAILABLE, json_decode($status['stdout'], true, 512, JSON_THROW_ON_ERROR)['LockFixture']['state']);

			$first = $this->launchBootstrapLockProcess(['--module-lifecycle','install','LockFixture']);
			$second = $this->launchBootstrapLockProcess(['--module-lifecycle','install','LockFixture']);
			// Give both initialized processes the opportunity to enter flock().
			usleep(200000);
			self::assertTrue(proc_get_status($this->children[$first]['process'])['running']);
			self::assertTrue(proc_get_status($this->children[$second]['process'])['running']);
			self::assertFileDoesNotExist($this->directory . '/data/module-lifecycle.json');
			self::assertTrue(flock($lock, LOCK_UN));

			$results = [$this->collectBootstrapLockProcess($first), $this->collectBootstrapLockProcess($second)];
			usort($results, static fn(array $a, array $b): int => $a['exit'] <=> $b['exit']);
			self::assertSame(0, $results[0]['exit'], $results[0]['stderr']);
			self::assertSame('completed', json_decode($results[0]['stdout'], true, 512, JSON_THROW_ON_ERROR)['status']);
			self::assertSame(1, $results[1]['exit']);
			self::assertStringContainsString('Invalid lifecycle transition: inactive', $results[1]['stderr']);
			$journal = new ModuleLifecycleJournal($this->directory . '/data/module-lifecycle.json');
			self::assertSame(ModuleStatus::INACTIVE, $journal->read()['LockFixture']['state']);
			self::assertNull($journal->read()['LockFixture']['pending']);
		} finally {
			flock($lock, LOCK_UN);
			fclose($lock);
		}
	}

	public function testStatusWaitsDuringExclusiveMaintenanceButOrdinaryBootstrapFailsFast(): void {
		$lock = fopen($this->directory . '/data/module-lifecycle.lock', 'c+');
		self::assertIsResource($lock);
		try {
			self::assertTrue(flock($lock, LOCK_EX | LOCK_NB));
			$status = $this->launchBootstrapLockProcess(['--module-lifecycle','status']);
			usleep(200000);
			self::assertTrue(proc_get_status($this->children[$status]['process'])['running']);
			$ordinary = $this->collectBootstrapLockProcess($this->launchBootstrapLockProcess([]));
			self::assertSame(1, $ordinary['exit']);
			self::assertStringContainsString('Module lifecycle maintenance is in progress.', $ordinary['stderr']);
			self::assertTrue(flock($lock, LOCK_UN));
			$result = $this->collectBootstrapLockProcess($status);
			self::assertSame(0, $result['exit'], $result['stderr']);
			self::assertSame(ModuleStatus::AVAILABLE, json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR)['LockFixture']['state']);
			self::assertFileDoesNotExist($this->directory . '/data/module-lifecycle.json');
		} finally {
			flock($lock, LOCK_UN);
			fclose($lock);
		}
	}

	public function testCacheRemovalPreservesActiveModule(): void {
		foreach (['install', 'activate'] as $operation) {
			$result = $this->collectBootstrapLockProcess($this->launchBootstrapLockProcess(['--module-lifecycle', $operation, 'LockFixture']));
			self::assertSame(0, $result['exit'], $result['stderr']);
		}
		foreach (glob($this->directory . '/web/tmp/*') as $file) {
			self::assertTrue(unlink($file));
		}
		$result = $this->collectBootstrapLockProcess($this->launchBootstrapLockProcess(['--module-lifecycle', 'status']));
		self::assertSame(0, $result['exit'], $result['stderr']);
		self::assertSame(ModuleStatus::ACTIVE, json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR)['LockFixture']['state']);
		self::assertFileExists($this->directory . '/data/module-lifecycle.json');
	}

}
