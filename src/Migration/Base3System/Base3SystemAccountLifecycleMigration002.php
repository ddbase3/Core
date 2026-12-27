<?php declare(strict_types=1);

namespace Base3\Core\Migration\Base3System;

use Base3\CoreFoundation\Database\Api\IDatabase;
use Base3\CoreFoundation\Migration\Api\IDatabaseMigration;
use Base3\CoreFoundation\Migration\Exception\MigrationException;

final class Base3SystemAccountLifecycleMigration002 implements IDatabaseMigration {

	public function __construct(private readonly IDatabase $database) {}
	public static function getName(): string { return 'base3systemaccountlifecyclemigration002'; }
	public function getVersion(): string { return '002'; }
	public function getDescription(): string { return 'Add native verified address and credential revision'; }

	public function up(): void {
		$this->database->connect();
		$this->ensure('email_verified_at', 'DATETIME NULL DEFAULT NULL', 'datetime', 'YES', null);
		$this->ensure('credential_revision', 'INT UNSIGNED NOT NULL DEFAULT 0', 'int', 'NO', '0');
	}

	private function ensure(string $name, string $ddl, string $type, string $nullable, ?string $default): void {
		$query = "SELECT DATA_TYPE AS data_type, COLUMN_TYPE AS column_type, IS_NULLABLE AS nullable, COLUMN_DEFAULT AS default_value FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'base3system_sysuser' AND COLUMN_NAME = '".$name."'";
		$row = $this->database->singleQuery($query);
		if ($this->database->isError()) throw new MigrationException('Native account schema inspection failed.');
		if ($row === null) {
			$this->database->nonQuery("ALTER TABLE base3system_sysuser ADD COLUMN `".$name."` ".$ddl);
			if ($this->database->isError()) throw new MigrationException('Native account schema update failed.');
			$row = $this->database->singleQuery($query);
		}
		$value = $row['default_value'] ?? null;
		if ($value === 'NULL') $value = null;
		if ($this->database->isError() || !$row || $row['data_type'] !== $type || $row['nullable'] !== $nullable
			|| ($value === null ? null : trim((string)$value, "'")) !== $default
			|| ($type === 'int' && !str_contains($row['column_type'], 'unsigned'))) {
			throw new MigrationException('Unexpected native account column: '.$name);
		}
	}
}
