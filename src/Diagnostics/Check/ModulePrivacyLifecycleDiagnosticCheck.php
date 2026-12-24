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

namespace Base3\Core\Diagnostics\Check;

use Base3\CoreFoundation\Api\IContainer;
use Base3\CoreFoundation\Api\IModuleRegistry;
use Base3\CoreFoundation\Diagnostics\Base\AbstractSourceDiagnosticCheck;
use Base3\CoreFoundation\Diagnostics\Dto\DiagnosticCheckResult;
use Base3\CoreFoundation\Diagnostics\Inspection\PhpSourceInspector;
use Base3\CoreFoundation\Module\Api\IModuleLifecycleStatus;
use Base3\CoreFoundation\Module\Api\IModuleLifecycleParticipant;
use Base3\CoreFoundation\Module\Base\AbstractModuleLifecycleParticipant;
use Base3\CoreFoundation\Module\Dto\ModuleStatus;
use Base3\CoreFoundation\Privacy\Api\IPrivacyProvider;
use Base3\CoreFoundation\Privacy\Base\AbstractPrivacyProvider;
use Base3\Core\Diagnostics\Scope\PrivacyDiagnosticScope;

/**
 * Read-only coverage evidence, not proof of provider behavior or legal compliance.
 */
final class ModulePrivacyLifecycleDiagnosticCheck extends AbstractSourceDiagnosticCheck {
	public function __construct(private readonly IContainer $container, IModuleRegistry $modules) {
		parent::__construct($modules);
	}

	public static function getName(): string {
		return 'moduleprivacylifecyclediagnosticcheck';
	}

	public function getScope(): string {
		return PrivacyDiagnosticScope::getName();
	}

	public function run(): DiagnosticCheckResult {
		if (!$this->container->has(IModuleLifecycleStatus::class)) {
			return new DiagnosticCheckResult(DiagnosticCheckResult::ERROR, 'error');
		}
		$status = $this->container->get(IModuleLifecycleStatus::class);
		if (!$status instanceof IModuleLifecycleStatus) return new DiagnosticCheckResult(DiagnosticCheckResult::ERROR, 'error');
		$statuses = $status->getStatuses();
		$inventory = $this->inventory();
		$roots = $inventory->roots();
		$failures = $roots['errors'];
		$warnings = $roots['coverage'] ? [] : ['module_discovery_incomplete'];
		$inspector = new PhpSourceInspector();
		foreach ($statuses as $name => $record) {
			if (in_array($record->state, [ModuleStatus::MISSING, ModuleStatus::INTERRUPTED, ModuleStatus::CHANGED], true)) $failures[] = $name . ': ' . $record->state;
			if (in_array($record->state, [ModuleStatus::LEGACY, ModuleStatus::INACTIVE, ModuleStatus::AVAILABLE], true)) $warnings[] = $name . ': ' . $record->state;
			if ($record->retainedObligations) $warnings[] = $name . ': retained_obligations';
		}
		foreach ($roots['roots'] as $root) {
			$read = $inventory->manifest($root);
			if ($read['errors']) {
				array_push($failures, ...$read['errors']);
				continue;
			}
			$name = $read['manifest']['name'];
			$record = $statuses[$name] ?? null;
			if ($record === null) {
				$warnings[] = $name . ': lifecycle_source_not_covered';
				continue;
			}
			if ($record->state === ModuleStatus::REMOVED) continue;
			$privacy = 0;
			$lifecycle = 0;
			foreach ($inventory->sourceFiles($root) as $file) {
				$source = $inspector->inspect($file);
				if ($source['error'] !== null) {
					$failures[] = $name . ': source_unparseable';
					continue;
				}
				if (!$source['classType'] || $source['abstractType']) continue;
				if (in_array(IPrivacyProvider::class, $source['interfaces'], true) || $source['parent'] === AbstractPrivacyProvider::class) $privacy++;
				if (in_array(IModuleLifecycleParticipant::class, $source['interfaces'], true) || $source['parent'] === AbstractModuleLifecycleParticipant::class) $lifecycle++;
			}
			$declaration = $read['manifest']['lifecycle'] ?? null;
			if ($declaration === 'managed' && $lifecycle !== 1) $warnings[] = $name . ': lifecycle_participant_unverified';
			if ($declaration === 'declarative' && $lifecycle) $failures[] = $name . ': conflicting_lifecycle_declaration';
			if ($declaration !== 'declarative' && $privacy === 0) $warnings[] = $name . ': privacy_provider_unverified';
		}
		return $this->report($failures, $warnings, count($statuses));
	}
}
