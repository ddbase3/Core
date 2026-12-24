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

namespace Base3\Core\Tree\Database;

use Base3\CoreFoundation\Database\Api\IDatabase;
use Base3\CoreFoundation\Tree\Api\INestedSetService;
use Base3\CoreFoundation\Tree\Dto\NestedSetDefinition;
use RuntimeException;
use Throwable;

/**
 * Serialized transactional writer for generic nested-set tables.
 */
final class NestedSetService implements INestedSetService {

	public function __construct(private readonly IDatabase $database) {}

	public function insert(NestedSetDefinition $definition, int $scopeId, array $values, ?int $parentId = null, ?int $beforeId = null, ?callable $initialize = null): int {
		$reserved = [$definition->idColumn, $definition->scopeColumn, $definition->parentColumn, $definition->leftColumn, $definition->rightColumn];
		foreach ($values as $column => $value) {
			if (!is_string($column) || preg_match('/^[a-z][a-z0-9_]*$/', $column) !== 1 || in_array($column, $reserved, true)) {
				throw new \InvalidArgumentException('Invalid or reserved nested-set insert column.');
			}
			if (!is_string($value) && !is_int($value) && !is_bool($value) && $value !== null) {
				throw new \InvalidArgumentException('Unsupported nested-set insert value.');
			}
		}
		return $this->transaction($definition, $scopeId, function(array $rows) use ($definition, $scopeId, $values, $parentId, $beforeId, $initialize): int {
			$columns = [$definition->scopeColumn, $definition->parentColumn, $definition->leftColumn, $definition->rightColumn];
			$data = [(string)$scopeId, 'NULL', '0', '0'];
			foreach ($values as $column => $value) {
				$columns[] = $column;
				$data[] = $value === null ? 'NULL' : (is_bool($value) ? ($value ? '1' : '0') : (is_int($value) ? (string)$value : "'" . $this->database->escape($value) . "'"));
			}
			$this->database->nonQuery('INSERT INTO `' . $definition->table . '` (' . implode(', ', array_map(static fn(string $column): string => '`' . $column . '`', $columns)) . ') VALUES (' . implode(', ', $data) . ')');
			$this->check();
			$id = (int)$this->database->insertId();
			if ($id <= 0) throw new RuntimeException('Nested-set insert returned no valid ID.');
			$rows[] = ['id' => $id, 'parent_id' => null, 'lft' => 0, 'rgt' => 0];
			$this->write($definition, $scopeId, NestedSetPlanner::plan($rows, $id, $parentId, $beforeId));
			if ($initialize !== null) $initialize($id);
			return $id;
		});
	}

	public function move(NestedSetDefinition $definition, int $scopeId, int $nodeId, ?int $parentId = null, ?int $beforeId = null): void {
		$this->transaction($definition, $scopeId, function(array $rows) use ($definition, $scopeId, $nodeId, $parentId, $beforeId): void {
			$this->write($definition, $scopeId, NestedSetPlanner::plan($rows, $nodeId, $parentId, $beforeId));
		});
	}

	public function deleteSubtree(NestedSetDefinition $definition, int $scopeId, int $nodeId): void {
		$this->transaction($definition, $scopeId, function(array $rows) use ($definition, $scopeId, $nodeId): void {
			$ids = NestedSetPlanner::subtreeIds($rows, $nodeId);
			$idList = implode(',', $ids);
			$this->database->nonQuery('DELETE FROM `' . $definition->table . '` WHERE `' . $definition->scopeColumn . '` = ' . $scopeId . ' AND `' . $definition->idColumn . '` IN (' . $idList . ')');
			$this->check();
			$remaining = array_values(array_filter($rows, static fn(array $row): bool => !in_array((int)$row['id'], $ids, true)));
			$this->write($definition, $scopeId, NestedSetPlanner::plan($remaining));
		});
	}

	public function rebuild(NestedSetDefinition $definition, int $scopeId): void {
		$this->transaction($definition, $scopeId, function(array $rows) use ($definition, $scopeId): void {
			$this->write($definition, $scopeId, NestedSetPlanner::plan($rows));
		});
	}

	private function transaction(NestedSetDefinition $definition, int $scopeId, callable $callback): mixed {
		if ($scopeId <= 0) throw new \InvalidArgumentException('Scope must be positive.');
		$this->database->connect();
		$this->database->beginTransaction();
		try {
			$scope = $this->database->singleQuery('SELECT `' . $definition->parentKey . '` FROM `' . $definition->parentTable . '` WHERE `' . $definition->parentKey . '` = ' . $scopeId . ' FOR UPDATE');
			$this->check();
			if ($scope === null) throw new \InvalidArgumentException('Nested-set scope not found.');
			$rows = $this->database->multiQuery('SELECT `' . $definition->idColumn . '` AS id, `' . $definition->parentColumn . '` AS parent_id, `' . $definition->leftColumn . '` AS lft, `' . $definition->rightColumn . '` AS rgt FROM `' . $definition->table . '` WHERE `' . $definition->scopeColumn . '` = ' . $scopeId . ' ORDER BY `' . $definition->leftColumn . '`, `' . $definition->idColumn . '` FOR UPDATE');
			$this->check();
			$result = $callback($rows);
			$this->database->commit();
			return $result;
		} catch (Throwable $error) {
			$this->database->rollback();
			throw $error;
		}
	}

	private function write(NestedSetDefinition $definition, int $scopeId, array $planned): void {
		foreach ($planned as $node) {
			$id = $node['id'];
			$parent = $node['parent_id'] === null ? 'NULL' : (string)$node['parent_id'];
			$this->database->nonQuery('UPDATE `' . $definition->table . '` SET `' . $definition->parentColumn . '` = ' . $parent . ', `' . $definition->leftColumn . '` = ' . $node['lft'] . ', `' . $definition->rightColumn . '` = ' . $node['rgt'] . ' WHERE `' . $definition->scopeColumn . '` = ' . $scopeId . ' AND `' . $definition->idColumn . '` = ' . $id);
			$this->check();
		}
	}

	private function check(): void {
		if ($this->database->isError()) throw new RuntimeException('Nested-set database write failed: ' . $this->database->errorMessage());
	}
}
