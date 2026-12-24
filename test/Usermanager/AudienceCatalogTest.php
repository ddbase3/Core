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

namespace Base3\Core\Test\Usermanager;

use Base3\Core\CorePlugin;
use Base3\Core\ServiceLocator;
use Base3\Core\Usermanager\AudienceCatalog;
use Base3\Core\Usermanager\Criterion\Base3UserIdCriterion;
use Base3\Core\Usermanager\UserCriterionEvaluator;
use Base3\CoreFoundation\Api\IClassMap;
use Base3\CoreFoundation\Api\IContainer;
use Base3\CoreFoundation\Settings\Api\ISettingsStore;
use Base3\CoreFoundation\Usermanager\Api\IAudienceCatalog;
use Base3\CoreFoundation\Usermanager\Api\IGroup;
use Base3\CoreFoundation\Usermanager\Group;
use Base3\CoreFoundation\Usermanager\User;
use PHPUnit\Framework\TestCase;

final class AudienceCatalogTest extends TestCase {

	public function testCoreBindsOneCatalogWithoutBackendAndKeepsHostOverride(): void {
		$container = new ServiceLocator();
		$store = $this->createStub(ISettingsStore::class);
		$map = $this->createStub(IClassMap::class);
		$container->set(ISettingsStore::class, $store, IContainer::SHARED);
		$container->set(IClassMap::class, $map, IContainer::SHARED);
		(new CorePlugin($container))->init();

		self::assertInstanceOf(AudienceCatalog::class, $container->get(IAudienceCatalog::class));
		self::assertSame($container->get(AudienceCatalog::class), $container->get(IAudienceCatalog::class));

		$host = new AudienceCatalog($store, $map, new UserCriterionEvaluator($map), 'existing');
		$container->set(AudienceCatalog::class, $host, IContainer::SHARED);
		(new CorePlugin($container))->init();

		self::assertSame($host, $container->get(IAudienceCatalog::class));
	}

	public function testExplicitMembershipAndDefaultEligibilityRemainHostSpecific(): void {
		$settings = [
			'base3xrmwebsite' => ['authorization_groups' => ['default_group' => 'presentation']],
			'base3ilias' => ['groups' => ['default_group' => 'presentation']]
		];
		$store = $this->createMock(ISettingsStore::class);
		$store->method('get')->willReturnCallback(static function(string $group, string $key) use (&$settings): array {
			return $settings[$group][$key] ?? [];
		});
		$store->expects(self::never())->method('set');
		$store->expects(self::never())->method('save');

		$definition = $this->createStub(IGroup::class);
		$definition->method('getGroup')->willReturn(Group::fromArray(['name' => 'presentation']));
		$definition->method('isEditable')->willReturn(true);
		$definition->method('getCriteria')->willReturn([]);
		$map = $this->createStub(IClassMap::class);
		$map->method('getInstancesByInterface')->willReturn([$definition]);
		$map->method('getInstanceByInterfaceName')->willReturn(new Base3UserIdCriterion());

		$evaluator = new UserCriterionEvaluator($map);
		$xrm = new AudienceCatalog($store, $map, $evaluator, 'base3xrmwebsite');
		$ilias = new AudienceCatalog($store, $map, $evaluator, 'base3ilias', 'groups', 'base3_authorization_features', 'catalog', ['managed', 'code']);
		$user = User::fromArray(['id' => 24]);
		$rule = ['group' => 'presentation'];

		self::assertFalse($xrm->matchesAudience($user, $rule));
		self::assertTrue($ilias->matchesAudience($user, $rule));
		self::assertFalse($ilias->matchesAudience(null, $rule));

		$settings['base3ilias']['groups'] = [
			'criteria' => ['presentation' => ['criterion' => 'base3useridcriterion', 'config' => ['user_ids' => [24]]]]
		];
		self::assertTrue($ilias->matchesAudience($user, $rule));
		$settings['base3ilias']['groups']['criteria'] = [];
		self::assertFalse($ilias->matchesAudience($user, $rule));
	}

	public function testMalformedMembershipCannotBecomeDefaultGroupGrant(): void {
		$store = $this->createStub(ISettingsStore::class);
		$store->method('get')->willReturn([
			'default_group' => 'recipients',
			'groups' => [
				'recipients' => [
					'description' => 'Recipients',
					'criteria' => ['criterion' => 'missingcriterion']
				]
			]
		]);
		$map = $this->createStub(IClassMap::class);
		$map->method('getInstancesByInterface')->willReturn([]);
		$map->method('getInstanceByInterfaceName')->willReturn(null);
		$catalog = new AudienceCatalog($store, $map, new UserCriterionEvaluator($map));

		$this->expectException(\InvalidArgumentException::class);
		$catalog->matchesAudience(User::fromArray(['id' => 24]), ['group' => 'recipients']);
	}
}
