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

use Base3\CoreFoundation\Diagnostics\Base\AbstractSourceDiagnosticCheck;
use Base3\CoreFoundation\Diagnostics\Dto\DiagnosticCheckResult;
use Base3\Core\Diagnostics\Scope\InstallationDiagnosticScope;
use Base3\CoreFoundation\Module\ModuleDependencyGraph;

/**
 * Validates the deployed module manifests and declared hard dependencies.
 */
final class ModuleManifestDiagnosticCheck extends AbstractSourceDiagnosticCheck {

	public static function getName(): string {
		return 'modulemanifestdiagnosticcheck';
	}

	public function getScope(): string {
		return InstallationDiagnosticScope::getName();
	}

	public function run(): DiagnosticCheckResult {
		$inventory = $this->inventory();
		$roots = $inventory->roots();
		$failures = $roots['errors'];
		$warnings = $roots['coverage'] ? [] : ['Only discoverable and standard module roots were inspected.'];
		$modules = [];
		$namespaces = [];
		foreach($roots['roots'] as $root) {
			$read = $inventory->manifest($root);
			array_push($failures, ...$read['errors']);
			if($read['errors'] || $read['manifest'] === null) continue;
			$manifest = $read['manifest'];
			$name = $manifest['name'];
			$namespace = strtolower($manifest['namespace']);
			if(isset($modules[$name])) {
				$failures[] = 'Duplicate module name ' . $name;
				continue;
			}
			if(isset($namespaces[$namespace])) {
				$failures[] = 'Duplicate namespace ' . $manifest['namespace'];
			}
			$namespaces[$namespace] = $name;
			$modules[$name] = $manifest;
		}

		array_push($failures, ...ModuleDependencyGraph::errors($modules));
		return $this->report($failures, $warnings, count($roots['roots']));
	}
}
