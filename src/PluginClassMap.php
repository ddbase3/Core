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

namespace Base3\Core;

use Base3\CoreFoundation\Api\IPlugin;
use Base3\CoreFoundation\Api\IContainer;
use Base3\CoreFoundation\Base\AbstractClassMap;

class PluginClassMap extends AbstractClassMap {

	/**
	 * @var array<string,string>|null
	 */
	private ?array $modulePrefixes = null;

	/**
	 * @param list<string>|null $selectedModules Selected lifecycle composition; null for an externally composed host
	 */
	public function __construct(IContainer $container, private readonly ?array $selectedModules = null) {
		parent::__construct($container);
	}

	protected function getScanTargets(): array {
		return $this->getModuleScanTargets($this->selectedModules);
	}

	public function instantiateWith(string $class, array $arguments = []) {
		if ($this->selectedModules !== null) {
			$owner = null;
			$length = 0;
			if ($this->modulePrefixes === null) {
				$this->modulePrefixes = [];
				foreach ($this->getModuleScanTargets() as $target) {
					$this->modulePrefixes[strtolower($target['subns'] . '\\')] = $target['module'];
				}
			}
			foreach ($this->modulePrefixes as $prefix => $module) {
				if (strlen($prefix) > $length && str_starts_with(strtolower(ltrim($class, '\\')), $prefix)) {
					$owner = $module;
					$length = strlen($prefix);
				}
			}
			if ($owner !== null && !in_array($owner, $this->selectedModules, true)) return null;
		}
		return parent::instantiateWith($class, $arguments);
	}

	public function getPlugins(): array {
		$plugins = [];
		foreach ($this->getMap() as $app => $appdata) {
			if (!isset($appdata['interface'])) continue;
			if (!empty($appdata['interface'][IPlugin::class])) $plugins[] = $app;
		}
		return $plugins;
	}
}
