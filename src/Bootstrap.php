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
		$configuration = new ConfigFile();
		$registry = new ModuleRegistry();
		$lifecycle = new ModuleLifecycle($registry, $this->historicalJournal($configuration));
		$selected = $lifecycle->runtimeModules();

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


		// hooks
		$hookManager = $container->get(IHookManager::class);
		$listeners = $container->get(IClassMap::class)->getInstancesByInterface(IHookListener::class);
		foreach ($listeners as $listener) $hookManager->addHookListener($listener);
		$hookManager->dispatch('bootstrap.init');

		// plugins
		$plugins = $container->get(IClassMap::class)->getInstancesByInterface(IPlugin::class);
		foreach ($plugins as $plugin) $plugin->init();
		$hookManager->dispatch('bootstrap.start');

		// migrations
		$container->get(IMigrationRunner::class)->migrate();
		$hookManager->dispatch('bootstrap.migrated');

		// go
		$serviceSelector = $container->get(IServiceSelector::class);
		echo $serviceSelector->go();
		$hookManager->dispatch('bootstrap.finish');
	}

	/** Locate existing private evidence for diagnostics only. No journal or lock is created. */
	private function historicalJournal(IConfiguration $configuration): ?ModuleLifecycleJournal {
		$data = $configuration->getString('directories', 'data');
		$directory = $data === '' ? false : realpath($data);
		if ($directory === false || !is_dir($directory)) return null;
		foreach ([DIR_ROOT, $_SERVER['DOCUMENT_ROOT'] ?? ''] as $public) {
			$public = $public === '' ? false : realpath($public);
			if ($public !== false && ($directory === $public
				|| str_starts_with($directory . DIRECTORY_SEPARATOR, rtrim($public, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR))) return null;
		}
		return new ModuleLifecycleJournal(rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'module-lifecycle.json');
	}
}
