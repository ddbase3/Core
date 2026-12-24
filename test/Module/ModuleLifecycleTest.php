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
use Base3\Core\Migration\No\NoMigrationRunner;
use Base3\CoreFoundation\Api\IClassMap;
use Base3\CoreFoundation\Api\IModuleRegistry;
use Base3\CoreFoundation\Module\Api\IModuleLifecycleParticipant;
use Base3\CoreFoundation\Module\Api\IModuleLifecycleGuard;
use Base3\CoreFoundation\Module\Dto\ModuleOperation;
use Base3\CoreFoundation\Module\Dto\ModuleRemovalPlan;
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
		$registry = $this->createMock(IModuleRegistry::class);
		$registry->method('getModuleNames')->willReturn(array_keys($this->roots));
		$registry->method('getModulePath')->willReturnCallback(fn(string $name) => $this->roots[$name] ?? null);
		$registry->method('requireModulePath')->willReturnCallback(fn(string $name) => $this->roots[$name]);
		return new ModuleLifecycle($registry, new ModuleLifecycleJournal($this->directory . '/journal.json'));
	}

	private function lifecycleMapFixture(?IModuleLifecycleParticipant $owner = null): IClassMap {
		$map = $this->createMock(IClassMap::class);
		$map->method('getInstancesByInterface')->willReturn([]);
		$map->method('getInstancesByAppInterface')->willReturnCallback(
			fn($app, $interface) => $interface === IModuleLifecycleParticipant::class && $owner !== null ? [$owner] : []
		);
		return $map;
	}

	private function applyLifecycleOperation(ModuleOperation $operation, string $module, ?string $digest = null): ?ModuleRemovalPlan {
		$lifecycle = $this->lifecycleFixture();
		$lifecycle->begin($operation, $module, $digest);
		return $lifecycle->complete($this->lifecycleMapFixture(), new NoMigrationRunner());
	}

	public function testObligationGuardPreventsDeactivationBeforeJournalMutation(): void {
		$this->writeModuleManifest('Example');
		$this->applyLifecycleOperation(ModuleOperation::INSTALL,'Example');
		$this->applyLifecycleOperation(ModuleOperation::ACTIVATE,'Example');
		$guard = $this->createMock(IModuleLifecycleGuard::class);
		$guard->expects(self::once())->method('assertCanRemove')->with('Example',ModuleOperation::DEACTIVATE)
			->willThrowException(new RuntimeException('Outstanding request.'));
		$map = $this->createMock(IClassMap::class);
		$map->method('getInstancesByInterface')->willReturn([$guard]);
		$lifecycle = $this->lifecycleFixture();
		$lifecycle->begin(ModuleOperation::DEACTIVATE,'Example');
		try {
			$lifecycle->complete($map,new NoMigrationRunner());
			self::fail('Outstanding workflow must block deactivation.');
		} catch (RuntimeException) {
			self::assertSame(ModuleStatus::ACTIVE,$this->lifecycleFixture()->getStatuses()['Example']->state);
		}
	}
	public function testDatabaseFreeInstallActivateUpdateDeactivateUninstallAndReinstall(): void {
		$this->writeModuleManifest('Example');
		self::assertSame(ModuleStatus::AVAILABLE, $this->lifecycleFixture()->getStatuses()['Example']->state);
		self::assertSame([], $this->lifecycleFixture()->runtimeModules());

		$this->applyLifecycleOperation(ModuleOperation::INSTALL, 'Example');
		self::assertSame(ModuleStatus::INACTIVE, $this->lifecycleFixture()->getStatuses()['Example']->state);
		$this->applyLifecycleOperation(ModuleOperation::ACTIVATE, 'Example');
		self::assertSame(['Example'], $this->lifecycleFixture()->runtimeModules());

		$this->writeModuleManifest('Example', '1.1.0');
		self::assertSame(ModuleStatus::CHANGED, $this->lifecycleFixture()->getStatuses()['Example']->state);
		self::assertSame([], $this->lifecycleFixture()->runtimeModules());
		$this->applyLifecycleOperation(ModuleOperation::UPDATE, 'Example');
		self::assertSame('1.1.0', $this->lifecycleFixture()->getStatuses()['Example']->installedVersion);
		$this->applyLifecycleOperation(ModuleOperation::DEACTIVATE, 'Example');
		self::assertSame([], $this->lifecycleFixture()->runtimeModules());

		$plan = $this->applyLifecycleOperation(ModuleOperation::PREVIEW, 'Example');
		self::assertInstanceOf(ModuleRemovalPlan::class, $plan);
		try {
			$this->applyLifecycleOperation(ModuleOperation::UNINSTALL, 'Example', str_repeat('0', 64));
			self::fail('Unconfirmed uninstall must fail.');
		} catch (RuntimeException) {
			self::assertSame(ModuleStatus::INACTIVE, $this->lifecycleFixture()->getStatuses()['Example']->state);
		}
		$this->applyLifecycleOperation(ModuleOperation::UNINSTALL, 'Example', $plan->digest('Example', '1.1.0'));
		self::assertSame(ModuleStatus::REMOVED, $this->lifecycleFixture()->getStatuses()['Example']->state);
		self::assertSame([], $this->lifecycleFixture()->runtimeModules());
		unset($this->roots['Example']);
		self::assertSame(ModuleStatus::REMOVED, $this->lifecycleFixture()->getStatuses()['Example']->state);
		$this->writeModuleManifest('Example', '1.1.0');
		$this->applyLifecycleOperation(ModuleOperation::INSTALL, 'Example');
		$this->applyLifecycleOperation(ModuleOperation::ACTIVATE, 'Example');
		self::assertSame(['Example'], $this->lifecycleFixture()->runtimeModules());
	}

	public function testHardDependencyPreventsDeactivationAndMissingSourceIsNotRemoval(): void {
		$this->writeModuleManifest('RequiredModule');
		$this->applyLifecycleOperation(ModuleOperation::INSTALL, 'RequiredModule');
		$this->applyLifecycleOperation(ModuleOperation::ACTIVATE, 'RequiredModule');
		$this->writeModuleManifest('LegacyConsumer', '1.0.0', null, ['RequiredModule' => '>=1.0.0']);
		self::assertSame(['RequiredModule', 'LegacyConsumer'], $this->lifecycleFixture()->runtimeModules());
		try {
			$this->applyLifecycleOperation(ModuleOperation::DEACTIVATE, 'RequiredModule');
			self::fail('An active dependent requires its dependency.');
		} catch (RuntimeException) {
			self::assertSame(ModuleStatus::ACTIVE, $this->lifecycleFixture()->getStatuses()['RequiredModule']->state);
		}
		unset($this->roots['RequiredModule']);
		self::assertSame(ModuleStatus::MISSING, $this->lifecycleFixture()->getStatuses()['RequiredModule']->state);
		$this->expectException(RuntimeException::class);
		$this->lifecycleFixture()->runtimeModules();
	}

	public function testInterruptedInstallIsExcludedAndCanResume(): void {
		$this->writeModuleManifest('ManagedExample', '1.0.0', 'managed');
		$owner = $this->createMock(IModuleLifecycleParticipant::class);
		$owner->expects(self::once())->method('transition')->willThrowException(new RuntimeException('fixture failure'));
		$service = $this->lifecycleFixture();
		$service->begin(ModuleOperation::INSTALL, 'ManagedExample');
		try {
			$service->complete($this->lifecycleMapFixture($owner), new NoMigrationRunner());
			self::fail('A failed owner cannot certify installation.');
		} catch (RuntimeException) {
			self::assertSame(ModuleStatus::INTERRUPTED, $this->lifecycleFixture()->getStatuses()['ManagedExample']->state);
			self::assertSame([], $this->lifecycleFixture()->runtimeModules());
		}
		$owner = $this->createMock(IModuleLifecycleParticipant::class);
		$owner->expects(self::once())->method('transition')->with(ModuleOperation::INSTALL, null, '1.0.0');
		$service = $this->lifecycleFixture();
		$service->begin(ModuleOperation::INSTALL, 'ManagedExample');
		$service->complete($this->lifecycleMapFixture($owner), new NoMigrationRunner());
		self::assertSame(ModuleStatus::INACTIVE, $this->lifecycleFixture()->getStatuses()['ManagedExample']->state);
	}

	public function testLegacyAdoptionRequiresOwnerAndDoesNotMutateOnFailedVerification(): void {
		$this->writeModuleManifest('LegacyExample', '1.0.0', null);
		self::assertSame(['LegacyExample'], $this->lifecycleFixture()->runtimeModules());
		try {
			$this->applyLifecycleOperation(ModuleOperation::ADOPT, 'LegacyExample');
			self::fail('Missing owner cannot verify adoption.');
		} catch (RuntimeException) {
			self::assertSame(ModuleStatus::LEGACY, $this->lifecycleFixture()->getStatuses()['LegacyExample']->state);
			self::assertSame(['LegacyExample'], $this->lifecycleFixture()->runtimeModules());
			self::assertFileDoesNotExist($this->directory . '/journal.json');
		}
		$owner = $this->createMock(IModuleLifecycleParticipant::class);
		$owner->expects(self::once())->method('transition')->with(ModuleOperation::ADOPT, null, '1.0.0');
		$service = $this->lifecycleFixture();
		$service->begin(ModuleOperation::ADOPT, 'LegacyExample');
		$service->complete($this->lifecycleMapFixture($owner), new NoMigrationRunner());
		self::assertSame(ModuleStatus::ACTIVE, $this->lifecycleFixture()->getStatuses()['LegacyExample']->state);
	}

	public function testInterruptedRemovalUsesOriginalPlanAndNeverReRunsPreparation(): void {
		$this->writeModuleManifest('ManagedExample', '1.0.0', 'managed');
		$owner = $this->createMock(IModuleLifecycleParticipant::class);
		$owner->expects(self::exactly(3))->method('transition');
		foreach ([ModuleOperation::INSTALL, ModuleOperation::ACTIVATE, ModuleOperation::DEACTIVATE] as $operation) {
			$service = $this->lifecycleFixture();
			$service->begin($operation, 'ManagedExample');
			$service->complete($this->lifecycleMapFixture($owner), new NoMigrationRunner());
		}
		$plan = new ModuleRemovalPlan(['Fixture records']);
		$digest = $plan->digest('ManagedExample', '1.0.0');
		$owner = $this->createMock(IModuleLifecycleParticipant::class);
		$owner->method('planRemoval')->willReturn($plan);
		$owner->expects(self::once())->method('remove')->willThrowException(new RuntimeException('fixture interruption'));
		$service = $this->lifecycleFixture();
		$service->begin(ModuleOperation::UNINSTALL, 'ManagedExample', $digest);
		try {
			$service->complete($this->lifecycleMapFixture($owner), new NoMigrationRunner());
			self::fail('Incomplete uninstall cannot be marked removed.');
		} catch (RuntimeException) {
			$status = $this->lifecycleFixture()->getStatuses()['ManagedExample'];
			self::assertSame(ModuleStatus::INTERRUPTED, $status->state);
			self::assertSame($digest, $status->removalDigest);
			self::assertSame([], $this->lifecycleFixture()->runtimeModules());
		}
		$owner = $this->createMock(IModuleLifecycleParticipant::class);
		$owner->expects(self::never())->method('planRemoval');
		$owner->expects(self::never())->method('transition');
		$owner->expects(self::once())->method('remove')->with(self::equalTo($plan));
		$service = $this->lifecycleFixture();
		$service->begin(ModuleOperation::UNINSTALL, 'ManagedExample', $digest);
		$service->complete($this->lifecycleMapFixture($owner), new NoMigrationRunner());
		self::assertSame(ModuleStatus::REMOVED, $this->lifecycleFixture()->getStatuses()['ManagedExample']->state);
	}
}
