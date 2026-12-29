<?php declare(strict_types=1);

namespace Base3\Core\Migration\Base3System;

use Base3\CoreFoundation\Database\Api\IDatabase;
use Base3\CoreFoundation\Migration\Api\IDatabaseMigration;
use Base3\CoreFoundation\Migration\Exception\MigrationException;

/** Require replacement of administratively assigned initial credentials without altering existing accounts. */
final class Base3SystemInitialPasswordMigration004 implements IDatabaseMigration {

	public function __construct(private readonly IDatabase $database) {}
	public static function getName(): string { return 'base3systeminitialpasswordmigration004'; }
	public function getVersion(): string { return '004'; }
	public function getDescription(): string { return 'Add mandatory initial password replacement flag'; }

	public function up(): void {
		$this->database->connect();
		$sql = "SELECT DATA_TYPE AS data_type, IS_NULLABLE AS nullable, COLUMN_DEFAULT AS default_value FROM information_schema.COLUMNS
			WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'base3system_sysuser' AND COLUMN_NAME = 'password_change_required'";
		$row = $this->database->singleQuery($sql);
		if ($this->database->isError()) throw new MigrationException('Initial password schema inspection failed.');
		if ($row === null) {
			$this->database->nonQuery('ALTER TABLE base3system_sysuser ADD COLUMN password_change_required TINYINT UNSIGNED NOT NULL DEFAULT 0');
			if ($this->database->isError()) throw new MigrationException('Initial password schema update failed.');
			$row = $this->database->singleQuery($sql);
		}
		if ($this->database->isError() || !$row || $row['data_type'] !== 'tinyint' || $row['nullable'] !== 'NO'
			|| trim((string)$row['default_value'], "'") !== '0') throw new MigrationException('Unexpected initial password schema.');
	}
}
