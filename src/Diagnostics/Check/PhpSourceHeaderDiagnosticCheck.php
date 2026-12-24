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

use Base3\CoreFoundation\Api\IModuleRegistry;
use Base3\CoreFoundation\Diagnostics\Base\AbstractSourceDiagnosticCheck;
use Base3\CoreFoundation\Diagnostics\Dto\DiagnosticCheckResult;
use Base3\CoreFoundation\Diagnostics\Inspection\ModuleSourceInventory;
use Base3\Core\Diagnostics\Scope\InstallationDiagnosticScope;

/**
 * Checks module-specific headers of every first-party PHP file including scripts, templates and tests.
 */
final class PhpSourceHeaderDiagnosticCheck extends AbstractSourceDiagnosticCheck {

	private readonly ?string $projectRoot;
	private readonly ?string $testRoot;

	public function __construct(
		IModuleRegistry $modules,
		?string $frameworkRoot = null,
		?string $pluginsRoot = null,
		?string $testRoot = null
	) {
		parent::__construct($modules, $frameworkRoot, $pluginsRoot);
		$this->projectRoot = $frameworkRoot ?? (defined('DIR_ROOT') ? (string)DIR_ROOT : null);
		$this->testRoot = $testRoot ?? (defined('DIR_TEST') ? (string)DIR_TEST : null);
	}

	public static function getName(): string {
		return 'phpsourceheaderdiagnosticcheck';
	}

	public function getScope(): string {
		return InstallationDiagnosticScope::getName();
	}

	public function run(): DiagnosticCheckResult {
		$inventory = $this->inventory();
		$roots = $inventory->roots();
		$failures = $roots['errors'];
		$warnings = $roots['coverage'] ? [] : ['Module discovery is incomplete.'];
		$inspected = 0;
		$descriptions = [];

		foreach($roots['roots'] as $root) {
			$read = $inventory->manifest($root);
			if($read['errors'] || $read['manifest'] === null) {
				$failures[] = basename($root) . ': cannot inspect PHP headers without a valid base3.json';
				continue;
			}
			$name = $read['manifest']['name'];
			foreach($this->phpFiles($root, $failures, $warnings, $roots['roots']) as $file) {
				$inspected++;
				$this->checkFile($file, $name, ModuleSourceInventory::relativeFile($root, $file), $failures, $descriptions, $read['manifest']['license'] ?? null);
			}
		}

		// These are first-party framework sources but are not inside a module.
		if($this->projectRoot !== null && is_dir($this->projectRoot)) {
			$project = rtrim((string)realpath($this->projectRoot), '/\\');
			foreach(['index.php', 'bootstrap/Autoloader.php'] as $relative) {
				$file = $project . '/' . $relative;
				if(!is_file($file) || in_array($project, $roots['roots'], true)) continue;
				$inspected++;
				$this->checkFile($file, 'Base3Framework', $relative, $failures, $descriptions, 'GPL-3.0-or-later');
			}
		}
		if($this->testRoot !== null && is_dir($this->testRoot)) {
			$testRoot = rtrim((string)realpath($this->testRoot), '/\\');
			$covered = false;
			foreach($roots['roots'] as $moduleRoot) {
				if($testRoot === $moduleRoot || str_starts_with($testRoot, $moduleRoot . DIRECTORY_SEPARATOR)) $covered = true;
			}
			foreach($covered ? [] : $this->phpFiles($testRoot, $failures, $warnings, $roots['roots']) as $file) {
				$inspected++;
				$relative = ltrim(substr($file, strlen($testRoot)), '/\\');
				$this->checkFile($file, 'Base3Framework', 'test/' . $relative, $failures, $descriptions, 'GPL-3.0-or-later');
			}
		}

		foreach($descriptions as $module => $groups) {
			if(count($groups) < 2) continue;
			foreach($groups as $locations) {
				foreach($locations as $location) {
					$failures[] = $location . ': inconsistent module description in ' . $module;
				}
			}
		}

		return $this->report($failures, $warnings, $inspected);
	}

	/* Private methods */

	private function checkFile(string $file, string $module, string $location, array &$failures, array &$descriptions, mixed $license): void {
		$text = file_get_contents($file);
		if($text === false) {
			$failures[] = $location . ': cannot read PHP header';
			return;
		}
		$text = str_replace("\r\n", "\n", $text);
		if(!preg_match('~\A<\?php\s+(?:declare\s*\(\s*strict_types\s*=\s*1\s*\)\s*;\s*)?/\*{6,}\n((?: \*(?: [^\n]+)?\n)+) \*{6,}/~', $text, $match)) {
			$failures[] = $location . ': missing or malformed BASE3 file header';
			return;
		}
		$lines = explode("\n", rtrim($match[1], "\n"));
		$paragraphs = explode("\n\n", implode("\n", array_map(static fn(string $line): string => substr($line, 3), $lines)));
		if(count($paragraphs) !== 4) {
			$failures[] = $location . ': BASE3 header must contain four paragraphs';
			return;
		}
		$framework = in_array($module, ['Core', 'Base3Framework'], true);
		$owner = $framework ? 'This file is part of BASE3 Framework.' : 'This file is part of ' . $module . ' for BASE3 Framework.';
		if($paragraphs[0] !== $owner) {
			$failures[] = $location . ': header does not belong to ' . $module;
		}
		$description = preg_replace('/\s+/', ' ', trim($paragraphs[1]));
		if($description === '' || preg_match_all('/[\p{L}\p{N}]+/u', $description) < 3) {
			$failures[] = $location . ': missing module description';
		} else {
			$descriptions[$module][$description][] = $location;
		}
		$terms = explode("\n", $paragraphs[2]);
		$valid = false;
		if($license === 'LicenseRef-Proprietary') {
			$valid = $terms === ['Developed by Daniel Dahme', 'Licensed under LicenseRef-Proprietary'];
		} elseif(in_array($license, ['GPL-3.0', 'GPL-3.0-only', 'GPL-3.0-or-later'], true)) {
			$valid = count($terms) === 3 && $terms[0] === 'Developed by Daniel Dahme'
				&& in_array($terms[1], ['Licensed under GPL-3.0', 'Licensed under ' . $license], true)
				&& $terms[2] === 'https://www.gnu.org/licenses/gpl-3.0.en.html';
		}
		if(!$valid) {
			$failures[] = $location . ': invalid developer attribution or license paragraph';
		}
		$links = $framework
			? "https://base3.de\nhttps://github.com/ddbase3/Base3Framework"
			: 'https://base3.de/v/' . strtolower($module) . "\nhttps://github.com/ddbase3/" . $module;
		if($paragraphs[3] !== $links) {
			$failures[] = $location . ': invalid BASE3 or GitHub links';
		}
	}
}
