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

namespace Base3\Core\Test\Tree\Fixture;

use Base3\CoreFoundation\Database\Api\IDatabase;
use RuntimeException;

/**
 * In-memory SQL fixture limited to the generic tree writer's statements.
 */
final class NestedSetFakeDatabase implements IDatabase {

	/**
	 * @var array<int,array{id:int,parent_id:?int,lft:int,rgt:int}>
	 */
	public array $rows = [];
	public array $labels = [];
	public int $lockReads = 0;
	public int $rollbacks = 0;
	private array $snapshot = [];
	private int $nextId = 0;
	private bool $transaction = false;
	public function withConnectionScope(callable $work): mixed { return $work(); }


	public function connect(): void {}
	public function connected(): bool { return true; }
	public function disconnect(): void {}
	public function beginTransaction(): void {
		if ($this->transaction) throw new RuntimeException('Unexpected nested transaction.');
		$this->transaction = true;
		$this->snapshot = [$this->rows, $this->labels, $this->nextId];
	}
	public function commit(): void {
		if (!$this->transaction) throw new RuntimeException('Commit without transaction.');
		$this->transaction = false;
	}
	public function rollback(): void {
		[$this->rows, $this->labels, $this->nextId] = $this->snapshot;
		$this->transaction = false;
		++$this->rollbacks;
	}
	public function nonQuery(string $sql): void {
		if (str_starts_with($sql, 'INSERT INTO `tree_test_nodes`')) {
			$id = ++$this->nextId;
			$this->rows[$id] = ['id' => $id, 'parent_id' => null, 'lft' => 0, 'rgt' => 0];
			return;
		}
		if (preg_match('/^UPDATE `tree_test_nodes` SET `parent_id` = (NULL|\d+), `lft` = (\d+), `rgt` = (\d+) WHERE `tree_id` = 7 AND `id` = (\d+)$/', $sql, $m) === 1) {
			$id = (int)$m[4];
			if (!isset($this->rows[$id])) throw new RuntimeException('Unknown node in update.');
			$this->rows[$id] = [
				'id' => $id,
				'parent_id' => $m[1] === 'NULL' ? null : (int)$m[1],
				'lft' => (int)$m[2],
				'rgt' => (int)$m[3]
			];
			return;
		}
		if (preg_match('/^DELETE FROM `tree_test_nodes` WHERE `tree_id` = 7 AND `id` IN \(([\d,]+)\)$/', $sql, $m) === 1) {
			foreach (explode(',', $m[1]) as $id) unset($this->rows[(int)$id]);
			return;
		}
		throw new RuntimeException('Unexpected tree SQL: ' . $sql);
	}
	public function scalarQuery(string $query): mixed { throw new RuntimeException('Unexpected scalar query.'); }
	public function singleQuery(string $query): ?array {
		if (str_contains($query, 'FROM `tree_test_scopes`') && str_contains($query, '= 7 FOR UPDATE')) {
			++$this->lockReads;
			return ['id' => 7];
		}
		throw new RuntimeException('Unexpected scope SQL: ' . $query);
	}
	public function &listQuery(string $query): array { $result = []; return $result; }
	public function &multiQuery(string $query): array {
		if (!str_contains($query, 'FROM `tree_test_nodes`') || !str_contains($query, '= 7') || !str_contains($query, 'FOR UPDATE')) {
			throw new RuntimeException('Unexpected node-lock SQL: ' . $query);
		}
		$result = array_values($this->rows);
		return $result;
	}
	public function affectedRows(): int { return 1; }
	public function insertId(): int|string { return $this->nextId; }
	public function escape(string $str): string { return addslashes($str); }
	public function isError(): bool { return false; }
	public function errorNumber(): int { return 0; }
	public function errorMessage(): string { return ''; }
}
