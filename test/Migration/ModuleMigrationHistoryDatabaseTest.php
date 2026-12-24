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

namespace Base3\Core\Test\Migration;

use Base3\Core\Configuration\ArrayConfiguration;
use Base3\Core\Database\Mysql\MysqlDatabase;
use Base3\Core\Migration\Database\DatabaseMigrationRepository;
use Base3\Core\Migration\Database\DatabaseMigrationRunner;
use Base3\CoreFoundation\Api\IClassMap;
use Base3\CoreFoundation\Migration\Api\IDatabaseMigrationProvider;
use Base3\CoreFoundation\Migration\Exception\MigrationException;
use PHPUnit\Framework\TestCase;

/**
 * Run only against a fresh dedicated base3_test_* MySQL/MariaDB database.
 */
final class ModuleMigrationHistoryDatabaseTest extends TestCase {
	public function testOwnedSchemaCanBeReinstalledWithoutResettingUnrelatedProvider(): void {
		$name = getenv('BASE3_LIFECYCLE_TEST_DB');
		self::assertIsString($name, 'Configure a dedicated empty lifecycle test database.');
		self::assertStringStartsWith('base3_test_', $name);
		$db = new MysqlDatabase(new ArrayConfiguration(['database' => [
			'host' => getenv('BASE3_TEST_DB_HOST') ?: '127.0.0.1',
			'user' => getenv('BASE3_TEST_DB_USER') ?: 'base3test',
			'pass' => getenv('BASE3_TEST_DB_PASSWORD'),
			'name' => $name
		]]));
		$db->connect();
		self::assertTrue($db->connected());
		self::assertSame(0, (int)$db->scalarQuery('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()'));
		$repo = new DatabaseMigrationRepository($db);
		$owned = new LifecycleMigrationProviderFixture($db);
		$other = new LifecycleOtherProviderFixture();
		$map = $this->createMock(IClassMap::class);
		$map->method('getApps')->willReturn(['FixtureModule', 'OtherModule']);
		$map->method('getInstancesByAppInterface')->willReturnCallback(fn($module, $interface) =>
			$interface === IDatabaseMigrationProvider::class ? ($module === 'FixtureModule' ? [$owned] : [$other]) : []);
		$map->method('getInstancesByInterface')->willReturn([$owned, $other]);
		$runner = new DatabaseMigrationRunner($map, $db, $repo);
		try {
			$runner->migrateVerified();
			$repo->markApplied($other::getName(), 'othermigration', '001', str_repeat('a', 64), 1);
			self::assertNotNull($repo->getApplied($owned::getName(), LifecycleMigrationFixture::getName()));
			try {
				$runner->forgetRemovedProviders('FixtureModule', [$other::getName()]);
				self::fail('Cannot reset another module history.');
			} catch (MigrationException) {
				self::assertNotNull($repo->getApplied($other::getName(), 'othermigration'));
			}
			// Simulate verified owner removal, never a generic reverse migration.
			$db->nonQuery('DROP TABLE base3_lifecycle_fixture');
			$runner->forgetRemovedProviders('FixtureModule', [$owned::getName()]);
			$runner->forgetRemovedProviders('FixtureModule', [$owned::getName()]);
			self::assertNull($repo->getApplied($owned::getName(), LifecycleMigrationFixture::getName()));
			self::assertNotNull($repo->getApplied($other::getName(), 'othermigration'));
			$runner->migrateVerified();
			self::assertSame(1, (int)$db->scalarQuery("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='base3_lifecycle_fixture'"));
			self::assertNotNull($repo->getApplied($owned::getName(), LifecycleMigrationFixture::getName()));
			self::assertNotNull($repo->getApplied($other::getName(), 'othermigration'));
		} finally {
			$db->nonQuery('DROP TABLE IF EXISTS base3_lifecycle_fixture');
			$db->nonQuery('DROP TABLE IF EXISTS base3_migrations');
			$db->disconnect();
		}
	}
}
