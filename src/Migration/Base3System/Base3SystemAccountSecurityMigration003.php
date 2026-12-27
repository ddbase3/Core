<?php declare(strict_types=1);

namespace Base3\Core\Migration\Base3System;

use Base3\CoreFoundation\Database\Api\IDatabase;
use Base3\CoreFoundation\Migration\Api\IDatabaseMigration;
use Base3\CoreFoundation\Migration\Exception\MigrationException;

/** Add the one native factor record and normalize previously pending accounts. */
final class Base3SystemAccountSecurityMigration003 implements IDatabaseMigration {

	public function __construct(private readonly IDatabase $database) {}
	public static function getName(): string { return 'base3systemaccountsecuritymigration003'; }
	public function getVersion(): string { return '003'; }
	public function getDescription(): string { return 'Add native account factor state and normalize visitor registration'; }

	public function up(): void {
		$this->database->connect();
		$sql = "SELECT DATA_TYPE AS data_type, IS_NULLABLE AS nullable FROM information_schema.COLUMNS
			WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'base3system_sysuser' AND COLUMN_NAME = 'account_security'";
		$row = $this->database->singleQuery($sql);
		if ($this->database->isError()) throw new MigrationException('Account factor schema inspection failed.');
		if ($row === null) {
			$this->database->nonQuery("ALTER TABLE base3system_sysuser ADD COLUMN account_security TEXT NULL DEFAULT NULL");
			if ($this->database->isError()) throw new MigrationException('Account factor schema update failed.');
			$row = $this->database->singleQuery($sql);
		}
		if ($this->database->isError() || !$row || $row['data_type'] !== 'text' || $row['nullable'] !== 'YES')
			throw new MigrationException('Unexpected account factor schema.');
		$this->database->nonQuery("UPDATE base3system_sysuser SET mode = 0 WHERE id > 1 AND mode = 4");
		if ($this->database->isError()) throw new MigrationException('Visitor registration normalization failed.');
	}
}
