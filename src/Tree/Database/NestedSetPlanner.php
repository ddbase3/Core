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

use InvalidArgumentException;

/**
 * Deterministic, database-independent nested-set planner.
 */
final class NestedSetPlanner {

	/**
	 * @param array<int,array<string,mixed>> $rows
	 * @return array<int,array{id:int,parent_id:?int,lft:int,rgt:int}>
	 */
	public static function plan(array $rows, ?int $movedId = null, ?int $parentId = null, ?int $beforeId = null): array {
		$nodes = [];
		foreach ($rows as $row) {
			$id = (int)$row['id'];
			if ($id <= 0 || isset($nodes[$id])) throw new InvalidArgumentException('Invalid or duplicate nested-set node.');
			$nodes[$id] = [
				'id' => $id,
				'parent_id' => $row['parent_id'] === null ? null : (int)$row['parent_id'],
				'lft' => (int)$row['lft'],
				'rgt' => (int)$row['rgt']
			];
		}
		if ($movedId !== null && !isset($nodes[$movedId])) throw new InvalidArgumentException('Node not found in the specified scope.');
		if ($movedId !== null && $parentId !== null && !isset($nodes[$parentId])) throw new InvalidArgumentException('Parent not found in the specified scope.');
		if ($movedId !== null && $parentId === $movedId) throw new InvalidArgumentException('A node cannot contain itself.');
		if ($movedId !== null && $beforeId === $movedId) throw new InvalidArgumentException('Cannot place a node before itself.');
		if ($movedId !== null && $beforeId !== null && !isset($nodes[$beforeId])) throw new InvalidArgumentException('Sibling not found.');

		$children = [];
		foreach ($nodes as $node) {
			$p = $node['parent_id'] ?? 0;
			if ($p !== 0 && !isset($nodes[$p])) throw new InvalidArgumentException('Orphaned nested-set node.');
			$children[$p][] = $node['id'];
		}
		foreach ($children as &$ids) {
			usort($ids, static function(int $a, int $b) use ($nodes): int {
				$leftA = $nodes[$a]['lft'] > 0 ? $nodes[$a]['lft'] : PHP_INT_MAX;
				$leftB = $nodes[$b]['lft'] > 0 ? $nodes[$b]['lft'] : PHP_INT_MAX;
				return ($leftA <=> $leftB) ?: ($a <=> $b);
			});
		}
		unset($ids);

		if ($movedId !== null) {
			$old = $nodes[$movedId]['parent_id'] ?? 0;
			$children[$old] = array_values(array_filter($children[$old], static fn(int $v): bool => $v !== $movedId));
			$dest = $parentId ?? 0;
			$target = $children[$dest] ?? [];
			$index = count($target);
			if ($beforeId !== null) {
				$found = array_search($beforeId, $target, true);
				if ($found === false) throw new InvalidArgumentException('Insertion target must be a sibling of the new parent.');
				$index = (int)$found;
			}
			array_splice($target, $index, 0, [$movedId]);
			$children[$dest] = $target;
			$nodes[$movedId]['parent_id'] = $parentId;
		}

		$result = [];
		$visited = [];
		$active = [];
		$counter = 1;
		$visit = static function(int $id) use (&$visit, &$nodes, &$result, &$visited, &$active, &$counter, $children): void {
			if (isset($active[$id])) throw new InvalidArgumentException('Nested-set cycle detected.');
			if (isset($visited[$id])) throw new InvalidArgumentException('Node visited twice.');
			$active[$id] = true;
			$node = $nodes[$id];
			$node['lft'] = $counter++;
			foreach ($children[$id] ?? [] as $child) $visit($child);
			$node['rgt'] = $counter++;
			$result[$id] = $node;
			$visited[$id] = true;
			unset($active[$id]);
		};
		foreach ($children[0] ?? [] as $root) $visit($root);
		if (count($visited) !== count($nodes)) throw new InvalidArgumentException('Nested-set cycle or unreachable node detected.');
		return $result;
	}

	/**
	 * @return array<int,int>
	 */
	public static function subtreeIds(array $rows, int $id): array {
		$nodes = [];
		foreach ($rows as $row) $nodes[(int)$row['id']] = $row;
		if (!isset($nodes[$id])) throw new InvalidArgumentException('Node not found in the specified scope.');
		// Validate the source parent graph before traversing a subtree.
		self::plan($rows);
		$ids = [$id];
		$seen = [$id => true];
		for ($i = 0; $i < count($ids); ++$i) {
			foreach ($nodes as $candidateId => $row) {
				if ($row['parent_id'] !== null && (int)$row['parent_id'] === $ids[$i]) {
					if (isset($seen[$candidateId])) throw new InvalidArgumentException('Nested-set node visited twice.');
					$seen[$candidateId] = true;
					$ids[] = (int)$candidateId;
				}
			}
		}
		return $ids;
	}
}
