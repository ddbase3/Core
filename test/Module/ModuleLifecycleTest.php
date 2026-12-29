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

use Base3\Core\Module\ModuleLifecycle;
use Base3\Core\Module\ModuleLifecycleJournal;
use Base3\CoreFoundation\Api\IModuleRegistry;
use Base3\CoreFoundation\Module\Dto\ModuleStatus;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ModuleLifecycleTest extends TestCase {
	private string $directory;
	private array $roots = [];

	protected function setUp(): void {
		$this->directory = sys_get_temp_dir() . '/base3-lifecycle-' . bin2hex(random_bytes(8));
		mkdir($this->directory, 0700);
	}

	protected function tearDown(): void {
		foreach (glob($this->directory . '/*') ?: [] as $path) {
			if (is_dir($path)) {
				foreach (glob($path . '/*') ?: [] as $file) unlink($file);
				rmdir($path);
			} else unlink($path);
		}
		rmdir($this->directory);
	}

	private function writeModuleManifest(string $name, string $version = '1.0.0', ?string $lifecycle = 'declarative', array $dependencies = []): void {
		$path = $this->directory . '/' . $name;
		if (!is_dir($path)) mkdir($path);
		$manifest = ['manifestVersion' => 1, 'name' => $name, 'namespace' => 'Base3\\' . $name,
			'version' => $version, 'dependencies' => $dependencies];
		if ($lifecycle !== null) $manifest['lifecycle'] = $lifecycle;
		file_put_contents($path . '/base3.json', json_encode($manifest, JSON_THROW_ON_ERROR));
		$this->roots[$name] = $path;
	}

	private function lifecycleFixture(): ModuleLifecycle {
		$registry = $this->createStub(IModuleRegistry::class);
		$registry->method('getModuleNames')->willReturn(array_keys($this->roots));
		$registry->method('getModulePath')->willReturnCallback(fn(string $name) => $this->roots[$name] ?? null);
		$registry->method('requireModulePath')->willReturnCallback(fn(string $name) => $this->roots[$name]);
		return new ModuleLifecycle($registry, new ModuleLifecycleJournal($this->directory . '/journal.json'));
	}

	public function testNewAndUpdatedModulesLoadWithoutAnInstallationRecord(): void {
		$this->writeModuleManifest('Consumer', '1.0.0', 'managed', ['Provider' => '>=1.0.0']);
		$this->writeModuleManifest('Provider', '1.0.0', 'managed');
		self::assertSame(['Provider','Consumer'], $this->lifecycleFixture()->runtimeModules());
		$this->writeModuleManifest('Provider', '1.1.0', 'managed');
		$this->writeModuleManifest('NewModule');
		self::assertSame(['Provider','Consumer','NewModule'], $this->lifecycleFixture()->runtimeModules());
		self::assertFileDoesNotExist($this->directory . '/journal.json');
		self::assertSame(ModuleStatus::LEGACY, $this->lifecycleFixture()->getStatuses()['Provider']->state);
	}

	public function testHistoryCannotDisablePresentSourceAndIsNotRewritten(): void {
		$this->writeModuleManifest('Inactive');
		$this->writeModuleManifest('Updated', '2.0.0');
		$this->writeModuleManifest('Pending');
		$history = json_encode(['format'=>1,'modules'=>[
			'Inactive'=>['state'=>'inactive','version'=>'1.0.0','pending'=>null],
			'Updated'=>['state'=>'active','version'=>'1.0.0','pending'=>null],
			'Pending'=>['state'=>'inactive','version'=>'1.0.0','pending'=>'uninstall','targetVersion'=>'1.0.0'],
			'Missing'=>['state'=>'active','version'=>'1.0.0','pending'=>null,'retainedObligations'=>['Owner'=>'retained evidence']],
			'Removed'=>['state'=>'removed','version'=>'1.0.0','pending'=>null]
		]], JSON_THROW_ON_ERROR);
		$file = $this->directory . '/journal.json';
		file_put_contents($file, $history);
		$discovery = $this->lifecycleFixture();
		self::assertSame(['Inactive','Updated','Pending'], $discovery->runtimeModules());
		$status = $discovery->getStatuses();
		self::assertSame(ModuleStatus::LEGACY, $status['Inactive']->state);
		self::assertSame(ModuleStatus::LEGACY, $status['Updated']->state);
		self::assertSame(ModuleStatus::INTERRUPTED, $status['Pending']->state);
		self::assertSame(ModuleStatus::MISSING, $status['Missing']->state);
		self::assertSame(['Owner'=>'retained evidence'], $status['Missing']->retainedObligations);
		self::assertSame(ModuleStatus::REMOVED, $status['Removed']->state);
		self::assertSame($history, file_get_contents($file));
		self::assertFalse(method_exists($discovery,'begin'));
		self::assertFalse(method_exists($discovery,'complete'));
	}

	public function testUnreadableHistoryDoesNotGateRuntime(): void {
		$this->writeModuleManifest('Example');
		file_put_contents($this->directory . '/journal.json', '{invalid');
		self::assertSame(['Example'], $this->lifecycleFixture()->runtimeModules());
		$this->expectException(\JsonException::class);
		$this->lifecycleFixture()->getStatuses();
	}

	public function testRequiredDependencyCannotBeRemoved(): void {
		$this->writeModuleManifest('Consumer', '1.0.0', 'managed', ['Provider' => '>=1.0.0']);
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Consumer requires missing Provider');
		$this->lifecycleFixture()->runtimeModules();
	}
}
