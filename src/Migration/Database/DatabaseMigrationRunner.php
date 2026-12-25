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

namespace Base3\Core\Migration\Database;

use Base3\CoreFoundation\Api\IClassMap;
use Base3\CoreFoundation\Database\Api\IDatabase;
use Base3\CoreFoundation\Migration\Api\IDatabaseMigration;
use Base3\CoreFoundation\Migration\Api\IDatabaseMigrationProvider;
use Base3\CoreFoundation\Migration\Api\ILegacyDatabaseMigration;
use Base3\CoreFoundation\Migration\Api\IModuleMigrationRunner;
use Base3\CoreFoundation\Migration\Exception\MigrationException;
use ReflectionClass;
use Throwable;

/**
 * Runs database migrations provided by active migration providers.
 */
final class DatabaseMigrationRunner implements IModuleMigrationRunner {

	private const LOCK_NAME = 'database_migrations';

	private DatabaseMigrationRepository $repository;
	private DatabaseMigrationLock $lock;

	public function __construct(
		private readonly IClassMap $classMap,
		private readonly IDatabase $database,
		?DatabaseMigrationRepository $repository = null,
		?DatabaseMigrationLock $lock = null,
		private readonly bool $failIfLockBusy = false
	) {
		$this->repository = $repository ?? new DatabaseMigrationRepository($database);
		$this->lock = $lock ?? new DatabaseMigrationLock($database);
	}

	public function migrate(): void {
		$this->run($this->failIfLockBusy);
	}

	public function migrateVerified(): void {
		$this->run(true);
	}

	private function run(bool $failIfLockBusy): void {
		$this->database->withConnectionScope(function() use ($failIfLockBusy) {
			$this->repository->ensureReady();

			if (!$this->lock->acquire(self::LOCK_NAME)) {
				if ($failIfLockBusy) {
					throw new MigrationException('Database migrations are already running.');
				}

				return;
			}

			try {
				$this->runActiveProviders($failIfLockBusy);
			} finally {
				if ($failIfLockBusy) $this->forceReleaseLock();
				else $this->releaseLock();
			}
		});
	}

	public function forgetRemovedProviders(string $module, array $providers): void {
		if (!$providers) return;
		$this->database->withConnectionScope(function() use ($module, $providers) {
			$owned = [];
			foreach ($this->classMap->getInstancesByAppInterface($module, IDatabaseMigrationProvider::class, true) as $provider) {
				if (!$provider instanceof IDatabaseMigrationProvider) throw new MigrationException('Unresolvable migration provider.');
				$owned[] = $provider::getName();
			}
			$all = [];
			foreach ($this->classMap->getInstancesByInterface(IDatabaseMigrationProvider::class) as $provider) {
				if (!$provider instanceof IDatabaseMigrationProvider) throw new MigrationException('Unresolvable migration provider.');
				$all[] = $provider::getName();
			}
			foreach ($providers as $name) {
				if (!in_array($name, $owned, true) || count(array_keys($all, $name, true)) !== 1) {
					throw new MigrationException('Migration history is not uniquely owned by the selected module.');
				}
			}
			$this->repository->ensureReady();
			if (!$this->lock->acquire(self::LOCK_NAME)) throw new MigrationException('Database migrations are already running.');
			try {
				$this->repository->forgetProviders($providers);
			} finally {
				$this->forceReleaseLock();
			}
		});
	}

	private function forceReleaseLock(): void {
		$this->lock->release(self::LOCK_NAME);
	}

	private function runActiveProviders(bool $strict): void {
		$providers = [];
		if (!$strict) {
			$providers = $this->classMap->getInstancesByInterface(IDatabaseMigrationProvider::class);
			usort($providers, fn($a, $b) => strcmp($a::getName(), $b::getName()));
		} else foreach ($this->classMap->getApps() as $module) {
			$owned = $this->classMap->getInstancesByAppInterface($module, IDatabaseMigrationProvider::class, true);
			foreach ($owned as $provider) {
				if (!$provider instanceof IDatabaseMigrationProvider && $strict) throw new MigrationException('Unresolvable migration provider in ' . $module);
			}
			$owned = array_values(array_filter($owned, fn($provider) => $provider instanceof IDatabaseMigrationProvider));
			usort($owned, fn($a, $b) => strcmp($a::getName(), $b::getName()));
			array_push($providers, ...$owned);
		}
		$names = [];
		foreach ($providers as $provider) {
			$name = $provider::getName();
			if (isset($names[$name])) throw new MigrationException('Duplicate migration provider ID: ' . $name);
			$names[$name] = true;
		}

		foreach ($providers as $provider) {
			if (!$provider instanceof IDatabaseMigrationProvider) {
				continue;
			}

			if (!$provider->isActive()) {
				continue;
			}

			$this->runProvider($provider);
		}
	}

	private function runProvider(IDatabaseMigrationProvider $provider): void {
		$providerName = $provider::getName();
		$migrations = $this->normalizeMigrations($provider->getMigrations());

		usort($migrations, function(IDatabaseMigration $a, IDatabaseMigration $b): int {
			$versionCompare = strnatcmp($a->getVersion(), $b->getVersion());
			if ($versionCompare !== 0) {
				return $versionCompare;
			}

			return strcmp($a::getName(), $b::getName());
		});

		foreach ($migrations as $migration) {
			$this->runMigration($providerName, $migration);
		}
	}

	/**
	 * @param array<int, IDatabaseMigration|string> $items
	 * @return array<int, IDatabaseMigration>
	 */
	private function normalizeMigrations(array $items): array {
		$migrations = [];

		foreach ($items as $item) {
			if ($item instanceof IDatabaseMigration) {
				$migrations[] = $item;
				continue;
			}

			if (!is_string($item) || trim($item) === '') {
				throw new MigrationException('Migration providers must return migration instances or class names.');
			}

			$instance = $this->classMap->instantiate($item);
			if (!$instance instanceof IDatabaseMigration) {
				throw new MigrationException('Migration class does not implement IDatabaseMigration: ' . $item);
			}

			$migrations[] = $instance;
		}

		return $migrations;
	}

	private function runMigration(string $providerName, IDatabaseMigration $migration): void {
		$migrationName = $migration::getName();
		$applied = $this->repository->getApplied($providerName, $migrationName);

		if ($applied !== null) {
			if (!($migration instanceof ILegacyDatabaseMigration)) {
				$this->assertChecksumMatches($providerName, $migration, $applied, $this->createChecksum($migration));
			}
			return;
		}

		$checksum = $this->createChecksum($migration);
		$start = microtime(true);

		$migration->up();

		if ($this->database->isError()) {
			throw new MigrationException(
				'Migration failed: ' . $providerName . ' / ' . $migrationName . ' - ' . $this->database->errorMessage()
			);
		}

		$executionMs = (int) round((microtime(true) - $start) * 1000);
		$this->repository->markApplied(
			$providerName,
			$migrationName,
			$migration->getVersion(),
			$checksum,
			$executionMs
		);
	}

	private function assertChecksumMatches(string $providerName, IDatabaseMigration $migration, array $applied, string $checksum): void {
		$storedChecksum = (string) ($applied['checksum'] ?? '');
		if ($storedChecksum === $checksum) {
			return;
		}

		throw new MigrationException(
			'Migration checksum mismatch: ' . $providerName . ' / ' . $migration::getName()
		);
	}

	private function createChecksum(IDatabaseMigration $migration): string {
		$reflection = new ReflectionClass($migration);
		$file = $reflection->getFileName();

		if (is_string($file) && is_file($file)) {
			return hash_file('sha256', $file);
		}

		return hash(
			'sha256',
			get_class($migration) . '|' . $migration::getName() . '|' . $migration->getVersion() . '|' . $migration->getDescription()
		);
	}

	private function releaseLock(): void {
		try {
			$this->lock->release(self::LOCK_NAME);
		} catch (Throwable) {
			// TTL-based locks are eventually released by expiry.
		}
	}
}
