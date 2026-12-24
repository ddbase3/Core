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

use Base3\CoreFoundation\Api\IBootstrap;
use Base3\Core\Module\ModuleLifecycle;
use Base3\Core\Module\ModuleLifecycleJournal;
use Base3\CoreFoundation\Module\Api\IModuleLifecycleStatus;
use Base3\CoreFoundation\Module\Dto\ModuleOperation;
use RuntimeException;
use Base3\CoreFoundation\Api\IClassMap;
use Base3\CoreFoundation\Diagnostics\Api\IDiagnosticRunner;
use Base3\Core\Diagnostics\DiagnosticRunner;
use Base3\CoreFoundation\Api\IComponentResolver;
use Base3\CoreFoundation\Api\IContainer;
use Base3\CoreFoundation\Api\IModuleRegistry;
use Base3\CoreFoundation\Api\IPlugin;
use Base3\CoreFoundation\Api\IRequest;
use Base3\CoreFoundation\Api\ISystemService;
use Base3\CoreFoundation\Accesscontrol\Api\IAccesscontrol;
use Base3\CoreFoundation\Authorization\Api\IAuthorizationService;
use Base3\Core\Authorization\No\NoAuthorizationService;
use Base3\Core\Accesscontrol\No\NoAccesscontrol;
use Base3\Core\ComponentResolver;
use Base3\Core\Request;
use Base3\Core\ServiceLocator;
use Base3\Core\SystemService;
use Base3\Core\ModuleRegistry;
use Base3\Core\Configuration\ConfigFile\ConfigFile;
use Base3\CoreFoundation\Configuration\Api\IConfiguration;
use Base3\Core\PluginClassMap;
use Base3\CoreFoundation\Hook\Api\IHookManager;
use Base3\CoreFoundation\Hook\Api\IHookListener;
use Base3\Core\Hook\HookManager;
use Base3\CoreFoundation\Migration\Api\IMigrationRunner;
use Base3\Core\Migration\No\NoMigrationRunner;
use Base3\CoreFoundation\ServiceSelector\Api\IServiceSelector;
use Base3\Core\ServiceSelector\Standard\StandardServiceSelector;

class Bootstrap implements IBootstrap {

	public function run(): void {
		$arguments = PHP_SAPI === 'cli' ? ($_SERVER['argv'] ?? []) : [];
		$deployment = ($arguments[1] ?? null) === '--module-lifecycle' ? array_slice($arguments, 2) : null;
		// Status only reads lifecycle evidence. All other lifecycle commands
		// require exclusive access to composition, including the removal preview.
		$operation = $deployment !== null && $deployment !== ['status'] ? LOCK_EX : LOCK_SH;
		// Trusted deployment CLI waits for existing work; ordinary requests
		// retain their non-blocking maintenance exclusion.
		if ($deployment === null) $operation |= LOCK_NB;
		$configuration = new ConfigFile();
		$data = $configuration->getString('directories', 'data');
		$directory = $data === '' ? false : realpath($data);
		if ($directory === false || !is_dir($directory)) {
			throw new RuntimeException('Module lifecycle requires a valid data directory.');
		}
		foreach ([DIR_ROOT, $_SERVER['DOCUMENT_ROOT'] ?? ''] as $public) {
			$public = $public === '' ? false : realpath($public);
			if ($public !== false && ($directory === $public
				|| str_starts_with($directory . DIRECTORY_SEPARATOR, rtrim($public, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR))) {
				throw new RuntimeException('Module lifecycle data must be outside the web root.');
			}
		}
		$directory = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
		if (file_exists(DIR_TMP . 'module-lifecycle.json') || is_link(DIR_TMP . 'module-lifecycle.json')
			|| file_exists(DIR_CNF . 'module-lifecycle.json') || is_link(DIR_CNF . 'module-lifecycle.json')) {
			throw new RuntimeException('Relocate the existing module lifecycle journal to the data directory before starting BASE3.');
		}
		$lockFile = $directory . 'module-lifecycle.lock';
		if (is_link($lockFile)) throw new RuntimeException('Module lifecycle lock must not be a symbolic link.');
		$lock = fopen($lockFile, 'c+');
		if ($lock === false) throw new RuntimeException('Cannot open the module lifecycle lock.');
		try {
			$wouldBlock = 0;
			if (!flock($lock, $operation, $wouldBlock)) {
				if ($wouldBlock) throw new RuntimeException('Module lifecycle maintenance is in progress.');
				throw new RuntimeException('Cannot acquire the module lifecycle lock.');
			}
			$this->runComposition($deployment, $configuration, $directory);
		} finally {
			flock($lock, LOCK_UN);
			fclose($lock);
		}
	}

	/**
	 * @param list<string>|null $deployment Trusted CLI operation or ordinary runtime
	 */
	private function runComposition(?array $deployment, IConfiguration $configuration, string $directory): void {
		$registry = new ModuleRegistry();
		$lifecycle = new ModuleLifecycle($registry, new ModuleLifecycleJournal($directory . 'module-lifecycle.json'));
		if ($deployment !== null) {
			$command = $deployment[0] ?? '';
			if ($command === 'status' && count($deployment) === 1) {
				echo json_encode($lifecycle->getStatuses(), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
				return;
			}
			$operation = ModuleOperation::tryFrom($command);
			if ($operation === null || count($deployment) !== ($operation === ModuleOperation::UNINSTALL ? 3 : 2)) {
				throw new RuntimeException('Usage: php index.php --module-lifecycle status | <install|adopt|activate|update|deactivate|preview|uninstall> <module> [uninstall-plan-digest]');
			}
			$selected = $lifecycle->begin($operation, $deployment[1], $deployment[2] ?? null);
		} else {
			$selected = $lifecycle->runtimeModules();
		}

		// container
		$container = new ServiceLocator();
		ServiceLocator::useInstance($container);
		$container
			->set('servicelocator', $container, IContainer::SHARED)
			->set(ISystemService::class, fn() => new SystemService(), IContainer::SHARED)
			->set(IRequest::class, fn() => Request::fromGlobals(), IContainer::SHARED)
			->set(IModuleRegistry::class, $registry, IContainer::SHARED)
			->set(IModuleLifecycleStatus::class, $lifecycle, IContainer::SHARED)
			->set(IContainer::class, 'servicelocator', IContainer::ALIAS)
			->set(IHookManager::class, fn() => new HookManager(), IContainer::SHARED)
			->set('configuration', fn() => $configuration, IContainer::SHARED)
			->set(IConfiguration::class, 'configuration', IContainer::ALIAS)
			->set('classmap', fn($c) => new PluginClassMap($c->get(IContainer::class), $selected), IContainer::SHARED)
			->set(IClassMap::class, 'classmap', IContainer::ALIAS)
			->set(IDiagnosticRunner::class, fn($c) => new DiagnosticRunner($c->get(IClassMap::class)), IContainer::SHARED)
			->set(IComponentResolver::class, fn($c) => new ComponentResolver(
				$c->get(IContainer::class),
				$c->get(IClassMap::class)
			), IContainer::SHARED)
			->set(IMigrationRunner::class, fn() => new NoMigrationRunner(), IContainer::SHARED)
			->set(IAuthorizationService::class, fn() => new NoAuthorizationService(), IContainer::SHARED)
			->set('accesscontrol', fn($c) => new NoAccesscontrol(), IContainer::SHARED)
			->set(IAccesscontrol::class, 'accesscontrol', IContainer::ALIAS)
			->set(IServiceSelector::class, fn($c) => new StandardServiceSelector($c), IContainer::SHARED)
			->set('middlewares', [])
		;

		// Explicit deployment work always regenerates the same selected classmap.
		if ($deployment !== null) $container->get(IClassMap::class)->generate(true);

		// hooks
		$hookManager = $container->get(IHookManager::class);
		$listeners = $container->get(IClassMap::class)->getInstancesByInterface(IHookListener::class);
		foreach ($listeners as $listener) $hookManager->addHookListener($listener);
		$hookManager->dispatch('bootstrap.init');

		// plugins
		$plugins = $container->get(IClassMap::class)->getInstancesByInterface(IPlugin::class);
		foreach ($plugins as $plugin) $plugin->init();
		$hookManager->dispatch('bootstrap.start');

		if ($deployment !== null) {
			$plan = $lifecycle->complete($container->get(IClassMap::class), $container->get(IMigrationRunner::class));
			echo json_encode($plan === null ? ['status' => 'completed'] : ['plan' => $plan->toArray(), 'digest' => $plan->digest($deployment[1], $lifecycle->getStatuses()[$deployment[1]]->sourceVersion)], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
			return;
		}

		// migrations
		$container->get(IMigrationRunner::class)->migrate();
		$hookManager->dispatch('bootstrap.migrated');

		// go
		$serviceSelector = $container->get(IServiceSelector::class);
		echo $serviceSelector->go();
		$hookManager->dispatch('bootstrap.finish');
	}
}
