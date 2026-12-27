<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of BASE3 Framework.
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0-or-later
 **********************************************************************/

namespace Base3\Core\Migration\Base3System;

use Base3\CoreFoundation\Database\Api\IDatabase;
use Base3\CoreFoundation\Migration\Api\IDatabaseMigration;
use Base3\CoreFoundation\Migration\Exception\MigrationException;

/** Introduces the native account's explicit, single password algorithm. */
final class Base3SystemPasswordAlgorithmMigration001 implements IDatabaseMigration {

	public function __construct(private readonly IDatabase $database) {}

	public static function getName(): string { return 'base3systempasswordalgorithmmigration001'; }
	public function getVersion(): string { return '001'; }
	public function getDescription(): string { return 'Add explicit native BASE3 password algorithm'; }

	/**
	 * Mark existing credentials as MD5 without replacing any hash. The existing
	 * VARCHAR(255) allows modern encoded hashes. A verified pre-existing column
	 * is valid recovery evidence if DDL succeeded before history was committed.
	 * @throws MigrationException Unexpected native schema or unconfirmed DDL.
	 */
	public function up(): void {
		$this->database->connect();
		$password = $this->column('password');
		if ($password === null || strtolower((string)($password['data_type'] ?? '')) !== 'varchar'
			|| (int)($password['maximum_length'] ?? 0) < 255 || ($password['nullable'] ?? null) !== 'NO') {
			throw new MigrationException('Native password column must be non-null VARCHAR(255) or wider.');
		}
		$algorithm = $this->column('password_algorithm');
		if ($algorithm === null) {
			$this->database->nonQuery("ALTER TABLE `base3system_sysuser`
				ADD COLUMN `password_algorithm` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'md5' AFTER `password`");
			if ($this->database->isError()) throw new MigrationException('Native password algorithm column could not be added.');
			$algorithm = $this->column('password_algorithm');
		}
		if (!$this->matches($algorithm)) throw new MigrationException('Native password algorithm column does not match the migration.');
	}

	private function column(string $column): ?array {
		$row = $this->database->singleQuery("SELECT DATA_TYPE AS data_type, CHARACTER_MAXIMUM_LENGTH AS maximum_length,
			IS_NULLABLE AS nullable, COLLATION_NAME AS collation_name, COLUMN_DEFAULT AS default_value
			FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
			AND TABLE_NAME = 'base3system_sysuser' AND COLUMN_NAME = '" . $this->database->escape($column) . "' LIMIT 1");
		if ($this->database->isError()) throw new MigrationException('Native account schema inspection failed.');
		return $row;
	}

	private function matches(?array $column): bool {
		return $column !== null && strtolower((string)($column['data_type'] ?? '')) === 'varchar'
			&& (int)($column['maximum_length'] ?? 0) === 32 && ($column['nullable'] ?? null) === 'NO'
			&& ($column['collation_name'] ?? null) === 'ascii_bin'
			&& in_array($column['default_value'] ?? null, ['md5', "'md5'"], true);
	}
}
