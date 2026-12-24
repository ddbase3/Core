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

namespace Base3\Core\Module;

use Base3\CoreFoundation\Api\IClassMap;
use Base3\CoreFoundation\Api\IModuleRegistry;
use Base3\CoreFoundation\Diagnostics\Inspection\ModuleSourceInventory;
use Base3\CoreFoundation\Migration\Api\IDatabaseMigrationProvider;
use Base3\CoreFoundation\Migration\Api\IMigrationRunner;
use Base3\CoreFoundation\Migration\Api\IModuleMigrationRunner;
use Base3\CoreFoundation\Module\Api\IModuleLifecycle;
use Base3\CoreFoundation\Module\Api\IModuleLifecycleGuard;
use Base3\CoreFoundation\Module\Api\IModuleLifecycleParticipant;
use Base3\CoreFoundation\Module\Dto\ModuleOperation;
use Base3\CoreFoundation\Module\Dto\ModuleRemovalPlan;
use Base3\CoreFoundation\Module\Dto\ModuleStatus;
use Base3\CoreFoundation\Module\ModuleDependencyGraph;
use RuntimeException;

/**
 * Coordinates the existing composition and migration owners at deployment time.
 */
final class ModuleLifecycle implements IModuleLifecycle {
	private ?array $operation = null;

	public function __construct(
		private readonly IModuleRegistry $registry,
		private readonly ModuleLifecycleJournal $journal
	) {}

	public function getStatuses(): array {
		return $this->statuses($this->manifests(), $this->journal->read());
	}

	public function runtimeModules(): array {
		$manifests = $this->manifests();
		$records = $this->journal->read();
		return $this->ordered($this->active($manifests, $records));
	}

	public function begin(ModuleOperation $operation, string $module, ?string $confirmation = null): array {
		if ($this->operation !== null) throw new RuntimeException('A lifecycle operation is already in progress.');
		$manifests = $this->manifests();
		$records = $this->journal->read();
		if (!isset($manifests[$module])) throw new RuntimeException('Module source is not available: ' . $module);
		if (in_array($module, ['Core', 'CoreFoundation', 'Base3Framework'], true)) {
			throw new RuntimeException('The executing framework must be maintained through its deployment package.');
		}
		$manifest = $manifests[$module];
		$version = $manifest['version'];
		$existing = $records[$module] ?? [
			'state' => isset($manifest['lifecycle']) ? ModuleStatus::AVAILABLE : ModuleStatus::LEGACY,
			'version' => null, 'pending' => null
		];
		$pending = $existing['pending'];
		if ($pending !== null && ($pending !== $operation->value || $existing['targetVersion'] !== $version)) {
			throw new RuntimeException('Resume the interrupted operation with the same source version.');
		}
		$state = $existing['state'];
		$allowed = match ($operation) {
			ModuleOperation::INSTALL => [ModuleStatus::AVAILABLE, ModuleStatus::REMOVED],
			ModuleOperation::ADOPT => [ModuleStatus::LEGACY, ModuleStatus::AVAILABLE],
			ModuleOperation::ACTIVATE => [ModuleStatus::INACTIVE],
			ModuleOperation::UPDATE => [ModuleStatus::ACTIVE, ModuleStatus::INACTIVE],
			ModuleOperation::DEACTIVATE => [ModuleStatus::ACTIVE],
			ModuleOperation::PREVIEW, ModuleOperation::UNINSTALL => [ModuleStatus::INACTIVE]
		};
		if ($operation === ModuleOperation::ADOPT && ($manifest['lifecycle'] ?? null) === 'declarative') {
			throw new RuntimeException('Use install for a declared resource-free module.');
		}
		if (!in_array($state, $allowed, true)) throw new RuntimeException('Invalid lifecycle transition: ' . $state);
		if (in_array($operation, [ModuleOperation::ACTIVATE, ModuleOperation::DEACTIVATE, ModuleOperation::PREVIEW, ModuleOperation::UNINSTALL], true)
			&& $existing['version'] !== $version) throw new RuntimeException('Restore or update the installed source version first.');
		if ($operation === ModuleOperation::UPDATE && version_compare($version, $existing['version'], '<')) {
			throw new RuntimeException('A downgrade is not a module update.');
		}
		if ($operation === ModuleOperation::UNINSTALL && !preg_match('/^[a-f0-9]{64}$/D', $confirmation ?? '')) {
			throw new RuntimeException('Uninstall requires the digest of the explicitly approved removal plan.');
		}

		$active = $this->active($manifests, $records);
		if (in_array($operation, [ModuleOperation::DEACTIVATE, ModuleOperation::UNINSTALL], true)) {
			unset($active[$module]);
			$this->ordered($active);
			foreach ($records as $name => $record) {
				if ($name !== $module && isset($record['retainedObligations'][$module])) {
					throw new RuntimeException('Module owns outstanding retained obligations: ' . $module);
				}
			}
		}
		// The same composition machinery includes the selected owner for deployment work only.
		$active[$module] = $manifest;
		$selected = $this->ordered($active);
		$this->operation = [
			'operation' => $operation, 'module' => $module, 'manifest' => $manifest,
			'existing' => $existing, 'confirmation' => $confirmation, 'records' => $records
		];

		return $selected;
	}

	public function complete(IClassMap $classMap, IMigrationRunner $migrations): ?ModuleRemovalPlan {
		if ($this->operation === null) throw new RuntimeException('No lifecycle operation has been started.');
		$context = $this->operation;
		$module = $context['module'];
		$operation = $context['operation'];
		$manifest = $context['manifest'];
		$existing = $context['existing'];
		$records = $context['records'];
		if (in_array($operation, [ModuleOperation::DEACTIVATE, ModuleOperation::PREVIEW, ModuleOperation::UNINSTALL], true)) {
			foreach ($classMap->getInstancesByInterface(IModuleLifecycleGuard::class) as $guard) {
				if (!$guard instanceof IModuleLifecycleGuard) throw new RuntimeException('Unresolvable lifecycle obligation guard.');
				$guard->assertCanRemove($module, $operation);
			}
		}
		$participants = $classMap->getInstancesByAppInterface($module, IModuleLifecycleParticipant::class, true);
		$providers = $classMap->getInstancesByAppInterface($module, IDatabaseMigrationProvider::class, true);
		$providerIds = [];
		foreach ($providers as $provider) {
			if (!$provider instanceof IDatabaseMigrationProvider) throw new RuntimeException('Unresolvable migration provider.');
			$providerIds[] = $provider::getName();
		}
		if (count($providerIds) !== count(array_unique($providerIds)) || array_diff($existing['providers'] ?? [], $providerIds)) {
			throw new RuntimeException('Previously verified migration providers must remain identifiable.');
		}
		foreach ($records as $recordModule => $record) {
			if ($recordModule !== $module && array_intersect($providerIds, $record['providers'] ?? [])) {
				throw new RuntimeException('Migration provider belongs to another recorded module.');
			}
		}
		$declarative = ($manifest['lifecycle'] ?? null) === 'declarative';
		if ($declarative) {
			if ($participants || $providers) throw new RuntimeException('A declarative module cannot own lifecycle work or migration providers.');
			$owner = null;
		} else {
			if (count($participants) !== 1 || !$participants[0] instanceof IModuleLifecycleParticipant) {
				throw new RuntimeException('Exactly one loadable module lifecycle participant is required: ' . $module);
			}
			$owner = $participants[0];
		}

		if ($operation === ModuleOperation::PREVIEW || $operation === ModuleOperation::UNINSTALL) {
			$plan = isset($existing['removalPlan'])
				? new ModuleRemovalPlan(...$existing['removalPlan'])
				: ($owner === null ? new ModuleRemovalPlan(['Declarative module: no owned resources.']) : $owner->planRemoval());
			$this->validateRemoval($module, $plan, $providers, $classMap, $migrations);
			if ($operation === ModuleOperation::PREVIEW) {
				$this->operation = null;
				return $plan;
			}
			if (!hash_equals($plan->digest($module, $manifest['version']), $context['confirmation'])) throw new RuntimeException('The removal plan changed or was not confirmed.');
			$records[$module] = $this->pendingRecord($existing, $operation, $manifest['version']);
			$records[$module]['removalPlan'] = $plan->toArray();
			$this->journal->write($records);
			$owner?->remove($plan);
			if ($plan->removedProviders) {
				// validateRemoval has already required the existing migration owner.
				$migrations->forgetRemovedProviders($module, $plan->removedProviders);
			}
			$records[$module] = [
				'state' => ModuleStatus::REMOVED, 'version' => $manifest['version'], 'pending' => null,
				'retainedObligations' => $plan->retainedObligations, 'providers' => $plan->retainedProviders
			];
		} else {
			if (in_array($operation, [ModuleOperation::INSTALL, ModuleOperation::UPDATE, ModuleOperation::ACTIVATE], true)) {
				if (!$migrations instanceof IModuleMigrationRunner) throw new RuntimeException('The composed migration runner does not verify lifecycle completion.');
				foreach ($providers as $provider) {
					if (!$provider instanceof IDatabaseMigrationProvider) throw new RuntimeException('Unresolvable migration provider.');
					if ($provider->isActive() && $migrations instanceof \Base3\Core\Migration\No\NoMigrationRunner) {
						throw new RuntimeException('Active migration provider in database-free composition.');
					}
				}
			}
			if ($operation !== ModuleOperation::ADOPT) {
				$records[$module] = $this->pendingRecord($existing, $operation, $manifest['version']);
				$this->journal->write($records);
			}
			if (in_array($operation, [ModuleOperation::INSTALL, ModuleOperation::UPDATE, ModuleOperation::ACTIVATE], true)) {
				$migrations->migrateVerified();
			}
			$owner?->transition($operation, $existing['version'], $manifest['version']);
			$state = match ($operation) {
				ModuleOperation::ADOPT, ModuleOperation::ACTIVATE => ModuleStatus::ACTIVE,
				ModuleOperation::UPDATE => $existing['state'],
				default => ModuleStatus::INACTIVE
			};
			$records[$module] = [
				'state' => $state, 'version' => $manifest['version'], 'pending' => null,
				'retainedObligations' => $existing['retainedObligations'] ?? [], 'providers' => $providerIds
			];
		}
		$this->journal->write($records);
		$this->operation = null;
		return null;
	}

	private function validateRemoval(string $module, ModuleRemovalPlan $plan, array $providers, IClassMap $classMap, IMigrationRunner $migrations): void {
		$ids = [];
		foreach ($providers as $provider) {
			if (!$provider instanceof IDatabaseMigrationProvider) throw new RuntimeException('Unresolvable migration provider.');
			$ids[] = $provider::getName();
		}
		$planned = array_merge($plan->removedProviders, $plan->retainedProviders);
		sort($ids);
		sort($planned);
		if ($ids !== $planned || count($ids) !== count(array_unique($ids))) throw new RuntimeException('Removal plan must cover every owned migration provider exactly once.');
		if ($plan->removedProviders) {
			$all = [];
			foreach ($classMap->getInstancesByInterface(IDatabaseMigrationProvider::class) as $provider) {
				if (!$provider instanceof IDatabaseMigrationProvider) throw new RuntimeException('Unresolvable migration provider.');
				$all[] = $provider::getName();
			}
			foreach ($plan->removedProviders as $provider) {
				if (count(array_keys($all, $provider, true)) !== 1) throw new RuntimeException('Ambiguous migration provider ownership.');
			}
		}
		if ($plan->removedProviders && !$migrations instanceof IModuleMigrationRunner) throw new RuntimeException('No compatible migration-history owner.');
		if ($plan->removedProviders && $migrations instanceof \Base3\Core\Migration\No\NoMigrationRunner) throw new RuntimeException('Cannot verify removal of database migration history without its database.');
		foreach ($plan->retainedObligations as $owner => $description) {
			$status = $this->getStatuses()[$owner] ?? null;
			if ($owner === $module || $status === null || $status->state !== ModuleStatus::ACTIVE) throw new RuntimeException('No verified surviving owner for retained resources.');
			$survivors = $classMap->getInstancesByAppInterface($owner, IModuleLifecycleParticipant::class, true);
			if (count($survivors) !== 1 || !$survivors[0] instanceof IModuleLifecycleParticipant) throw new RuntimeException('No loadable surviving owner.');
			$survivors[0]->verifyRetainedObligation($module, $description);
		}
	}

	private function pendingRecord(array $existing, ModuleOperation $operation, string $version): array {
		$existing['pending'] = $operation->value;
		$existing['targetVersion'] = $version;
		return $existing;
	}

	private function manifests(): array {
		$inventory = new ModuleSourceInventory($this->registry);
		$manifests = [];
		foreach ($this->registry->getModuleNames() as $name) {
			$read = $inventory->manifest($this->registry->requireModulePath($name));
			if ($read['errors'] || $read['manifest'] === null || $read['manifest']['name'] !== $name) {
				throw new RuntimeException('Invalid module manifest: ' . $name);
			}
			$manifests[$name] = $read['manifest'];
		}
		return $manifests;
	}

	private function statuses(array $manifests, array $records): array {
		$statuses = [];
		foreach (array_unique(array_merge(array_keys($manifests), array_keys($records))) as $name) {
			$source = $manifests[$name]['version'] ?? null;
			$record = $records[$name] ?? null;
			$state = $record['state'] ?? (isset($manifests[$name]['lifecycle']) ? ModuleStatus::AVAILABLE : ModuleStatus::LEGACY);
			$pending = isset($record['pending']) ? ModuleOperation::from($record['pending']) : null;
			$installed = $record['version'] ?? null;
			if ($source === null && $state !== ModuleStatus::REMOVED) $state = ModuleStatus::MISSING;
			elseif ($pending !== null) $state = ModuleStatus::INTERRUPTED;
			elseif (in_array($state, [ModuleStatus::ACTIVE, ModuleStatus::INACTIVE], true) && $source !== $installed) $state = ModuleStatus::CHANGED;
			$statuses[$name] = new ModuleStatus($name, $state, $source, $installed, $pending, $record['retainedObligations'] ?? [],
				isset($record['removalPlan'], $record['targetVersion']) ? (new ModuleRemovalPlan(...$record['removalPlan']))->digest($name, $record['targetVersion']) : null);
		}
		return $statuses;
	}

	private function active(array $manifests, array $records): array {
		return array_intersect_key($manifests, array_filter(
			$this->statuses($manifests, $records),
			static fn(ModuleStatus $status): bool => in_array($status->state, [ModuleStatus::ACTIVE, ModuleStatus::LEGACY], true)
		));
	}

	private function ordered(array $manifests): array {
		$errors = ModuleDependencyGraph::errors($manifests);
		if ($errors) throw new RuntimeException(implode('; ', $errors));
		return ModuleDependencyGraph::order($manifests);
	}
}
