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

use Base3\CoreFoundation\Api\IModuleRegistry;
use Base3\CoreFoundation\Diagnostics\Inspection\ModuleSourceInventory;
use Base3\CoreFoundation\Module\Api\IModuleLifecycleStatus;
use Base3\CoreFoundation\Module\Dto\ModuleOperation;
use Base3\CoreFoundation\Module\Dto\ModuleRemovalPlan;
use Base3\CoreFoundation\Module\Dto\ModuleStatus;
use Base3\CoreFoundation\Module\ModuleDependencyGraph;
use RuntimeException;

/**
 * Discovers source modules in dependency order and reads historical deployment evidence.
 */
final class ModuleLifecycle implements IModuleLifecycleStatus {

	public function __construct(
		private readonly IModuleRegistry $registry,
		private readonly ?ModuleLifecycleJournal $journal = null
	) {}

	public function getStatuses(): array {
		return $this->statuses($this->manifests(), $this->journal?->read() ?? []);
	}

	/** @return list<string> Every present, valid module in dependency order. */
	public function runtimeModules(): array {
		return $this->ordered($this->manifests());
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
			$pending = isset($record['pending']) ? ModuleOperation::from($record['pending']) : null;
			$installed = $record['version'] ?? null;
			// Historic transitions never disable present source or certify a new version.
			$state = ModuleStatus::LEGACY;
			if ($source === null) $state = ($record['state'] ?? null) === ModuleStatus::REMOVED && $pending === null
				? ModuleStatus::REMOVED : ModuleStatus::MISSING;
			elseif ($pending !== null) $state = ModuleStatus::INTERRUPTED;
			elseif (($record['state'] ?? null) === ModuleStatus::ACTIVE && $source === $installed) $state = ModuleStatus::ACTIVE;
			$statuses[$name] = new ModuleStatus($name, $state, $source, $installed, $pending, $record['retainedObligations'] ?? [],
				isset($record['removalPlan'], $record['targetVersion']) ? (new ModuleRemovalPlan(...$record['removalPlan']))->digest($name, $record['targetVersion']) : null);
		}
		return $statuses;
	}

	private function ordered(array $manifests): array {
		$errors = ModuleDependencyGraph::errors($manifests);
		if ($errors) throw new RuntimeException(implode('; ', $errors));
		return ModuleDependencyGraph::order($manifests);
	}
}
