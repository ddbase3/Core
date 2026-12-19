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
 * Licensed under GPL-3.0
 * https://www.gnu.org/licenses/gpl-3.0.en.html
 *
 * https://base3.de
 * https://github.com/ddbase3/Base3Framework
 **********************************************************************/

namespace Base3\Core\Test\Migration;

use Base3\CoreFoundation\Database\Api\IDatabase;
use Base3\CoreFoundation\Migration\Api\IDatabaseMigration;

final class LifecycleMigrationFixture implements IDatabaseMigration {
	public function __construct(private readonly IDatabase $database) {}
	public static function getName(): string { return 'lifecyclemigrationfixture'; }
	public function getVersion(): string { return '001'; }
	public function getDescription(): string { return 'Fixture owned schema'; }
	public function up(): void {
		$this->database->nonQuery('CREATE TABLE IF NOT EXISTS base3_lifecycle_fixture (id INT NOT NULL PRIMARY KEY)');
	}
}
