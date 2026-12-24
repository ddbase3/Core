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

use Base3\CoreFoundation\Settings\FixedSettingsDefinitionAvailability;
use Base3\CoreFoundation\Api\IContainer;
use Base3\CoreFoundation\Api\IMvcView;
use Base3\CoreFoundation\Language\Api\ILanguage;
use Base3\CoreFoundation\Api\IPlugin;
use Base3\CoreFoundation\Database\Api\IDatabase;
use Base3\CoreFoundation\Tree\Api\INestedSetService;
use Base3\Core\Tree\Database\NestedSetService;
use Base3\CoreFoundation\Api\IClassMap;
use Base3\CoreFoundation\Settings\Api\ISettingsStore;
use Base3\CoreFoundation\Usermanager\Api\IAudienceCatalog;
use Base3\Core\Usermanager\AudienceCatalog;
use Base3\Core\Usermanager\UserCriterionEvaluator;

/**
 * BASE3 default core runtime module. Projects may override its defaults.
 */
final class CorePlugin implements IPlugin {

	public function __construct(private readonly IContainer $container) {}

	public static function getName(): string {
		return 'coreplugin';
	}

	public function init() {
		$this->container
			->set(INestedSetService::class, fn($c) => new NestedSetService($c->get(IDatabase::class)), IContainer::SHARED | IContainer::NOOVERWRITE)
			->set(IMvcView::class, fn($c) => new MvcView($c->get(ILanguage::class)), IContainer::NOOVERWRITE)
			->set('view', IMvcView::class, IContainer::ALIAS | IContainer::NOOVERWRITE)
			->set(UserCriterionEvaluator::class, fn($c) => new UserCriterionEvaluator(
				$c->get(IClassMap::class)
			), IContainer::SHARED | IContainer::NOOVERWRITE)
			->set(AudienceCatalog::class, fn($c) => new AudienceCatalog(
				$c->get(ISettingsStore::class),
				$c->get(IClassMap::class),
				$c->get(UserCriterionEvaluator::class)
			), IContainer::SHARED | IContainer::NOOVERWRITE)
			->set(IAudienceCatalog::class, AudienceCatalog::class, IContainer::ALIAS | IContainer::NOOVERWRITE)
			->set(FixedSettingsDefinitionAvailability::class, fn($c) => new FixedSettingsDefinitionAvailability(
				$c->has(FixedSettingsDefinitionAvailability::PARAMETER)
					? $c->get(FixedSettingsDefinitionAvailability::PARAMETER)
					: []
			), IContainer::SHARED | IContainer::NOOVERWRITE);
	}
}
