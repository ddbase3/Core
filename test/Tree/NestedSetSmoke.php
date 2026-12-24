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

/**
 * Contract and transactional smoke test for the framework-owned tree service.
 */
$root = dirname(__DIR__, 4) . DIRECTORY_SEPARATOR;
foreach (['ROOT' => '', 'CNF' => 'cnf/', 'LOCAL' => 'local/', 'PLUGIN' => 'plugin/', 'TEST' => 'test/', 'TMP' => 'tmp/'] as $name => $rel) {
	if (!defined('DIR_' . $name)) define('DIR_' . $name, $root . $rel);
}
require_once DIR_ROOT . 'bootstrap/Autoloader.php';
\Base3\Bootstrap\Autoloader::register();
require_once __DIR__ . '/Fixture/NestedSetFakeDatabase.php';

use Base3\Core\Test\Tree\Fixture\NestedSetFakeDatabase;
use Base3\Core\Tree\Database\NestedSetPlanner;
use Base3\Core\Tree\Database\NestedSetService;
use Base3\CoreFoundation\Tree\Dto\NestedSetDefinition;

$assert = static function(bool $valid, string $message): void {
	if (!$valid) throw new RuntimeException($message);
};
$db = new NestedSetFakeDatabase();
$trees = new NestedSetService($db);
$scope = new NestedSetDefinition('tree_test_nodes', 'tree_id', 'tree_test_scopes');
$first = $trees->insert($scope, 7, ['value' => 'one'], null, null, static function(int $id) use ($db): void { $db->labels[$id] = 'first'; });
$second = $trees->insert($scope, 7, ['value' => 'two'], $first);
$third = $trees->insert($scope, 7, ['value' => 'three'], null, $first);
$assert([$first, $second, $third] === [1, 2, 3], 'Wrong node insertion identities.');
$assert($db->rows[3]['lft'] === 1 && $db->rows[1]['lft'] === 3 && $db->rows[2]['rgt'] === 5, 'Nested intervals are incorrect.');
$assert($db->labels[1] === 'first' && $db->lockReads === 3, 'Initializer or scope locking did not run.');
$trees->move($scope, 7, $second, null, $third);
$assert($db->rows[2]['parent_id'] === null && $db->rows[2]['lft'] === 1, 'Moving a subtree to root failed.');
$rows = array_values($db->rows);
$assert(count(NestedSetPlanner::subtreeIds($rows, $first)) === 1, 'Subtree enumeration is inconsistent.');
$before = $db->rows;
try {
	$trees->move($scope, 7, $first, $first);
	throw new RuntimeException('A cyclic move did not fail.');
} catch (InvalidArgumentException $expected) {}
$assert($db->rows === $before && $db->rollbacks === 1, 'Cyclic move was not rolled back.');
try {
	$trees->insert($scope, 7, ['value' => 'bad'], null, null, static function(int $id): void {
		throw new RuntimeException('Initializer failure');
	});
	throw new RuntimeException('Initializer failure was not propagated.');
} catch (RuntimeException $error) {
	$assert($error->getMessage() === 'Initializer failure', 'Incorrect initializer error.');
}
$assert(count($db->rows) === 3 && $db->rollbacks === 2, 'Initializer failure changed persisted tree state.');
$trees->deleteSubtree($scope, 7, $first);
$assert(count($db->rows) === 2, 'Subtree deletion failed.');
$trees->rebuild($scope, 7);
$assert($db->lockReads === 8, 'Tree operation skipped the scope lock.');
echo 'Core nested-set smoke passed: insertion, movement, cycles, rollback, deletion and rebuild.' . PHP_EOL;
