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

use Base3\CoreFoundation\Migration\Api\IDatabaseMigrationProvider;
use Base3\CoreFoundation\Database\Api\IDatabase;

final class LifecycleMigrationProviderFixture implements IDatabaseMigrationProvider {
	public function __construct(private readonly IDatabase $database) {}
	public static function getName(): string { return 'lifecyclemigrationproviderfixture'; }
	public function isActive(): bool { return true; }
	public function getMigrations(): array { return [new LifecycleMigrationFixture($this->database)]; }
}
