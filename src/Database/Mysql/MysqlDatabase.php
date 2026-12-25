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

namespace Base3\Core\Database\Mysql;

use Base3\Core\Configuration\ArrayConfiguration;
use Base3\Core\ServiceLocator;
use Base3\CoreFoundation\Database\Base\AbstractDatabase;
use Base3\CoreFoundation\Api\ICheck;
use Base3\CoreFoundation\Configuration\Api\IConfiguration;

class MysqlDatabase extends AbstractDatabase implements ICheck {

	private static $servicelocator;

	private ?\mysqli $connection = null;
	private bool $connected = false;
	private bool $transactionActive = false;
	private float $lastActivity = 0.0;
	private int $lastAffectedRows = 0;
	private int|string $lastInsertId = 0;
	private int $lastErrorNumber = 0;
	private string $lastErrorMessage = '';

	private const LOST_CONNECTION_CODES = [2006, 2013, 2055, 4031];
	private const PROBE_IDLE_SECONDS = 1.0;

	private ?string $host;
	private ?string $user;
	private ?string $pass;
	private ?string $name;

	public function __construct(IConfiguration $config) {
		$cnf = $config->get('database');
		$this->host = $cnf['host'] ?? null;
		$this->user = $cnf['user'] ?? null;
		$this->pass = $cnf['pass'] ?? null;
		$this->name = $cnf['name'] ?? null;
	}

	public static function getInstance($cnf = null): self {
		if ($cnf === null) {
			if (!self::$servicelocator) self::$servicelocator = ServiceLocator::getInstance();
			$configuration = self::$servicelocator->get('configuration');
			if ($configuration !== null) {
				return new self($configuration);
			}
		}

		$data = [];
		if (is_array($cnf)) {
			$data = isset($cnf['database']) && is_array($cnf['database'])
				? $cnf
				: ['database' => $cnf];
		}

		return new self(new ArrayConfiguration($data));
	}

	/** @inheritDoc */
	public function connect(): void {
		if ($this->connection !== null && $this->connected) {
			if ($this->transactionActive || $this->connectionScopeDepth > 0) return;
			if (hrtime(true) / 1e9 - $this->lastActivity < self::PROBE_IDLE_SECONDS) return;
			if ($this->probeConnection()) return;
		}
		if ($this->transactionActive || $this->connectionScopeDepth > 0) {
			throw new \RuntimeException('Pinned MySQL connection was lost.');
		}
		if (empty($this->host) || empty($this->user) || empty($this->pass) || empty($this->name)) return;

		$connection = new \mysqli($this->host, $this->user, $this->pass, $this->name);
		if ($connection->connect_errno) return;
		try {
			if (!$connection->set_charset('utf8mb4')) throw new \RuntimeException('MySQL charset setup failed.');
		} catch (\Throwable $e) {
			$connection->close();
			throw $e;
		}
		$this->connection = $connection;
		$this->connected = true;
		$this->lastActivity = hrtime(true) / 1e9;
	}

	public function connected(): bool {
		return $this->connected && $this->connection !== null;
	}

	public function disconnect(): void {
		if ($this->connectionScopeDepth > 0) throw new \RuntimeException('Cannot close a scoped MySQL connection.');
		$this->invalidateConnection();
		$this->transactionActive = false;
	}

	public function withConnectionScope(callable $work): mixed {
		return $this->runConnectionScope($work);
	}

	/** A probe is never an application query; it does not replace query metadata. */
	private function probeConnection(): bool {
		try {
			$result = $this->connection->query('SELECT 1');
			if ($result instanceof \mysqli_result) {
				$result->free();
				$this->lastActivity = hrtime(true) / 1e9;
				return true;
			}
			$code = $this->connection->errno;
			if (!in_array($code, self::LOST_CONNECTION_CODES, true)) {
				throw new \RuntimeException('MySQL connection probe failed: ' . $code);
			}
		} catch (\mysqli_sql_exception $e) {
			if (!in_array($e->getCode(), self::LOST_CONNECTION_CODES, true)) throw $e;
		}
		$this->invalidateConnection();
		return false;
	}

	private function invalidateConnection(): void {
		$connection = $this->connection;
		$this->connection = null;
		$this->connected = false;
		if ($connection !== null) $connection->close();
	}

	private function requireConnection(): \mysqli {
		$this->connect();
		if (!$this->connected()) throw new \RuntimeException('MySQL connection not available.');
		return $this->connection;
	}

	/** Execute exactly once; a transport failure makes the outcome uncertain. */
	private function executeQuery(string $query): \mysqli_result|bool {
		$connection = $this->requireConnection();
		try {
			$result = $connection->query($query);
			$this->captureQueryState($connection);
			if ($result === false && in_array($this->lastErrorNumber, self::LOST_CONNECTION_CODES, true)) {
				$this->invalidateConnection();
				throw new \RuntimeException($this->lastErrorMessage, $this->lastErrorNumber);
			}
			return $result;
		} catch (\mysqli_sql_exception $e) {
			$this->lastErrorNumber = $e->getCode();
			$this->lastErrorMessage = $e->getMessage();
			$this->lastAffectedRows = -1;
			$this->lastInsertId = 0;
			if (in_array($e->getCode(), self::LOST_CONNECTION_CODES, true)) $this->invalidateConnection();
			throw $e;
		}
	}

	private function captureQueryState(\mysqli $connection): void {
		$this->lastActivity = hrtime(true) / 1e9;
		$this->lastAffectedRows = (int)$connection->affected_rows;
		$this->lastInsertId = $connection->insert_id;
		$this->lastErrorNumber = $connection->errno;
		$this->lastErrorMessage = $connection->error;
	}

	public function beginTransaction(): void {
		$connection = $this->requireConnection();
		$this->transactionOperation($connection, 'begin_transaction');
		$this->transactionActive = true;
	}

	public function commit(): void {
		if (!$this->connected()) throw new \RuntimeException('Original MySQL transaction connection is unavailable.');
		$this->transactionOperation($this->connection, 'commit');
		$this->transactionActive = false;
	}

	public function rollback(): void {
		try {
			if (!$this->connected()) throw new \RuntimeException('Original MySQL transaction connection is unavailable.');
			$this->transactionOperation($this->connection, 'rollback');
		} catch (\Throwable $e) {
			// A failed rollback must never let a potentially open transaction escape.
			$this->invalidateConnection();
			throw $e;
		} finally {
			$this->transactionActive = false;
		}
	}

	private function transactionOperation(\mysqli $connection, string $operation): void {
		try {
			$success = $connection->$operation();
			$this->captureQueryState($connection);
			if (!$success) {
				if (in_array($this->lastErrorNumber, self::LOST_CONNECTION_CODES, true)) $this->invalidateConnection();
				throw new \RuntimeException('MySQL transaction operation failed: ' . $operation, $this->lastErrorNumber);
			}
		} catch (\mysqli_sql_exception $e) {
			$this->lastErrorNumber = $e->getCode();
			$this->lastErrorMessage = $e->getMessage();
			if (in_array($e->getCode(), self::LOST_CONNECTION_CODES, true)) $this->invalidateConnection();
			throw $e;
		}
	}

	public function nonQuery(string $query): void {
		$this->executeQuery($query);
	}

	public function scalarQuery(string $query): mixed {
		$result = $this->executeQuery($query);
		if (!$result || !$result->num_rows) return null;
		if ($row = $result->fetch_array(MYSQLI_NUM)) {
			$result->free();
			return $row[0];
		}
		return null;
	}

	public function singleQuery(string $query): ?array {
		$result = $this->executeQuery($query);
		if (!$result || !$result->num_rows) return null;
		if ($row = $result->fetch_assoc()) {
			$result->free();
			return $row;
		}
		return null;
	}

	public function &listQuery(string $query): array {
		$list = [];
		$result = $this->executeQuery($query);
		if (!$result || !$result->num_rows) return $list;
		while ($row = $result->fetch_array(MYSQLI_NUM)) $list[] = $row[0];
		$result->free();
		return $list;
	}

	public function &multiQuery(string $query): array {
		$rows = [];
		$result = $this->executeQuery($query);
		if (!$result || !$result->num_rows) return $rows;
		while ($row = $result->fetch_assoc()) $rows[] = $row;
		$result->free();
		return $rows;
	}

	public function affectedRows(): int {
		return $this->lastAffectedRows;
	}

	public function insertId(): int|string {
		return $this->lastInsertId;
	}

	public function escape(string $str): string {
		return $this->requireConnection()->real_escape_string($str);
	}

	public function isError(): bool {
		return $this->lastErrorNumber !== 0;
	}

	public function errorNumber(): int {
		return $this->lastErrorNumber;
	}

	public function errorMessage(): string {
		return $this->lastErrorMessage;
	}

	public function checkDependencies() {
		$this->connect();
		return ["mysql_connected" => $this->connected() ? "Ok" : "Not connected"];
	}
}
