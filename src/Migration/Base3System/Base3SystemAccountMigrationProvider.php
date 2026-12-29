<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of BASE3 Framework.
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0-or-later
 **********************************************************************/

namespace Base3\Core\Migration\Base3System;

use Base3\Core\Usermanager\Base3System\Base3SystemUsermanager;
use Base3\CoreFoundation\Api\IContainer;
use Base3\CoreFoundation\Database\Api\IDatabase;
use Base3\CoreFoundation\Migration\Api\IDatabaseMigrationProvider;
use Base3\CoreFoundation\Usermanager\Api\IUsermanager;

/** Owns versioned changes to native BASE3 System account authentication. */
final class Base3SystemAccountMigrationProvider implements IDatabaseMigrationProvider {

	public function __construct(private readonly IContainer $container) {}

	public static function getName(): string { return 'base3systemaccountmigrationprovider'; }

	public function isActive(): bool {
		return $this->container->get(IUsermanager::class) instanceof Base3SystemUsermanager;
	}

	public function getMigrations(): array {
		if (!$this->isActive()) return [];
		$database = $this->container->get(IDatabase::class);
		if (!$database instanceof IDatabase) throw new \RuntimeException('Native BASE3 account database is unavailable.');
		return [new Base3SystemPasswordAlgorithmMigration001($database), new Base3SystemAccountLifecycleMigration002($database), new Base3SystemAccountSecurityMigration003($database), new Base3SystemInitialPasswordMigration004($database)];
	}
}
