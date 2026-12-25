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

namespace Base3\Core\Database\Postgres;

use Base3\CoreFoundation\Api\ICheck;
use Base3\Core\Configuration\ArrayConfiguration;
use Base3\CoreFoundation\Configuration\Api\IConfiguration;
use Base3\Core\ServiceLocator;
use Base3\CoreFoundation\Database\Base\AbstractDatabase;

class PostgresDatabase extends AbstractDatabase implements ICheck {

	private static $servicelocator;

	/**
	 * pg_connect returns a PgSql\Connection object in newer PHP versions,
	 * but historically it was a resource. Keep it broad.
	 */
	private mixed $connection = null;
	private bool $connected = false;
	private bool $transactionActive = false;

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

	public function connect(): void {
		// PHP's optional pg_query auto-reset can replay an uncertain statement.
		// Reject this deployment setting rather than changing it process-wide.
		if ((int)ini_get('pgsql.auto_reset_persistent') !== 0) {
			throw new \RuntimeException('PostgreSQL automatic connection reset must be disabled.');
		}
		if ($this->connected()) return;
		if ($this->transactionActive || $this->connectionScopeDepth > 0) throw new \RuntimeException('Pinned PostgreSQL connection was lost.');
		if ($this->connection) $this->disconnect();
		if (empty($this->host) || empty($this->user) || empty($this->pass) || empty($this->name)) return;

		$dsn = "host={$this->host} dbname={$this->name} user={$this->user} password={$this->pass}";
		$this->connection = pg_connect($dsn, PGSQL_CONNECT_FORCE_NEW);

		if ($this->connection === false) {
			$this->connection = null;
			return;
		}

		$this->connected = true;
	}

	public function connected(): bool {
		return $this->connected && $this->connection !== null && pg_connection_status($this->connection) === PGSQL_CONNECTION_OK;
	}

	public function disconnect(): void {
		if ($this->connectionScopeDepth > 0) throw new \RuntimeException('Cannot close a scoped PostgreSQL connection.');
		$this->transactionActive = false;
		$this->invalidateConnection();
	}

	private function invalidateConnection(): void {
		if ($this->connection) {
			@pg_close($this->connection);
		}
		$this->connection = null;
		$this->connected = false;
	}

	public function withConnectionScope(callable $work): mixed {
		return $this->runConnectionScope($work);
	}

	public function beginTransaction(): void {
		$this->connect();
		if (!$this->connection) throw new \RuntimeException("PostgreSQL connection not available.");

		$result = $this->queryOnce("BEGIN");
		if ($result === false) {
			throw new \RuntimeException("Failed to begin transaction: " . (string)pg_last_error($this->connection));
		}
		pg_free_result($result);
		$this->transactionActive = true;
	}

	public function commit(): void {
		if (!$this->connected()) throw new \RuntimeException("PostgreSQL connection not available.");

		$result = $this->queryOnce("COMMIT");
		if ($result === false) {
			throw new \RuntimeException("Failed to commit transaction: " . (string)pg_last_error($this->connection));
		}
		pg_free_result($result);
		$this->transactionActive = false;
	}

	public function rollback(): void {
		try {
			if (!$this->connected()) throw new \RuntimeException("PostgreSQL connection not available.");
			$result = $this->queryOnce("ROLLBACK");
			if ($result === false) {
				throw new \RuntimeException("Failed to rollback transaction: " . (string)pg_last_error($this->connection));
			}
			pg_free_result($result);
		} catch (\Throwable $e) {
			$this->invalidateConnection();
			throw $e;
		} finally {
			$this->transactionActive = false;
		}
	}

	/** Dispatch without automatic replay, including for pinned transactions. */
	private function queryOnce(string $query): mixed {
		if ((int)ini_get('pgsql.auto_reset_persistent') !== 0) {
			throw new \RuntimeException('PostgreSQL automatic connection reset must be disabled.');
		}
		return pg_query($this->connection, $query);
	}

	public function nonQuery(string $query): void {
		$this->connect();
		if (!$this->connection) throw new \RuntimeException("PostgreSQL connection not available.");

		$result = $this->queryOnce($query);
		if ($result === false) {
			throw new \RuntimeException("PostgreSQL nonQuery failed: " . (string)pg_last_error($this->connection));
		}
		pg_free_result($result);
	}

	public function scalarQuery(string $query): mixed {
		$this->connect();
		if (!$this->connection) throw new \RuntimeException("PostgreSQL connection not available.");

		$result = $this->queryOnce($query);
		if ($result === false) {
			throw new \RuntimeException("PostgreSQL scalarQuery failed: " . (string)pg_last_error($this->connection));
		}

		if (pg_num_rows($result) === 0) {
			pg_free_result($result);
			return null;
		}

		$row = pg_fetch_row($result);
		pg_free_result($result);

		return $row[0] ?? null;
	}

	public function singleQuery(string $query): ?array {
		$this->connect();
		if (!$this->connection) throw new \RuntimeException("PostgreSQL connection not available.");

		$result = $this->queryOnce($query);
		if ($result === false) {
			throw new \RuntimeException("PostgreSQL singleQuery failed: " . (string)pg_last_error($this->connection));
		}

		if (pg_num_rows($result) === 0) {
			pg_free_result($result);
			return null;
		}

		$row = pg_fetch_assoc($result);
		pg_free_result($result);

		return $row ?: null;
	}

	public function &listQuery(string $query): array {
		$this->connect();
		if (!$this->connection) throw new \RuntimeException("PostgreSQL connection not available.");

		$list = [];
		$result = $this->queryOnce($query);

		if ($result === false) {
			throw new \RuntimeException("PostgreSQL listQuery failed: " . (string)pg_last_error($this->connection));
		}

		while ($row = pg_fetch_row($result)) {
			$list[] = $row[0];
		}

		pg_free_result($result);
		return $list;
	}

	public function &multiQuery(string $query): array {
		$this->connect();
		if (!$this->connection) throw new \RuntimeException("PostgreSQL connection not available.");

		$rows = [];
		$result = $this->queryOnce($query);

		if ($result === false) {
			throw new \RuntimeException("PostgreSQL multiQuery failed: " . (string)pg_last_error($this->connection));
		}

		while ($row = pg_fetch_assoc($result)) {
			$rows[] = $row;
		}

		pg_free_result($result);
		return $rows;
	}

	public function affectedRows(): int {
		// pg_affected_rows expects a result resource; this legacy API can't provide "last affected rows" reliably.
		// We keep a safe, deterministic behavior.
		return 0;
	}

	public function insertId(): int|string {
		if (!$this->connected()) throw new \RuntimeException("PostgreSQL connection not available.");

		// LASTVAL() works only if a sequence was used in this session.
		$result = $this->queryOnce("SELECT LASTVAL()");
		if ($result === false) {
			return 0;
		}

		$row = pg_fetch_row($result);
		pg_free_result($result);

		$val = $row[0] ?? 0;
		if (is_string($val) && ctype_digit($val)) return (int)$val;
		return $val;
	}

	public function escape(string $str): string {
		$this->connect();
		if (!$this->connection) throw new \RuntimeException("PostgreSQL connection not available.");

		return pg_escape_string($this->connection, $str);
	}

	public function isError(): bool {
		if (!$this->connection) return true;
		return pg_last_error($this->connection) !== "";
	}

	public function errorNumber(): int {
		// Not available via pg_* in this implementation.
		return 0;
	}

	public function errorMessage(): string {
		if (!$this->connection) return "Not connected";
		return (string)pg_last_error($this->connection);
	}

	public function checkDependencies() {
		if (!self::$servicelocator) self::$servicelocator = ServiceLocator::getInstance();

		// Don't call connect() here (it returns void). Just check current state / last error.
		$msg = "Not connected";
		if ($this->connection) {
			$msg = pg_last_error($this->connection) ?: "Ok";
		}

		return [
			"depending_services" => self::$servicelocator->get('configuration') == null ? "Fail" : "Ok",
			"postgres_connected" => $msg
		];
	}
}
