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

use Base3\Core\PluginClassMap;
use Base3\Core\ServiceLocator;
use Base3\CoreFoundation\Api\IContainer;
use Base3\CoreFoundation\Api\IModuleRegistry;

spl_autoload_register(static function (string $class): void {
	$parts = explode('\\', $class);
	if (array_shift($parts) !== 'Base3') return;
	$module = array_shift($parts);
	$file = dirname(__DIR__, 3) . '/' . $module . '/src/' . implode('/', $parts) . '.php';
	if (is_file($file)) require_once $file;
});

$directory = sys_get_temp_dir() . '/base3-interface-map-' . bin2hex(random_bytes(8));
mkdir($directory, 0700);
define('DIR_TMP', $directory . '/');
$check = static function (bool $condition, string $message): void {
	if (!$condition) throw new RuntimeException($message);
};
try {
	foreach (['Contracts', 'Implementation'] as $module) {
		mkdir($directory . '/' . $module . '/src', 0700, true);
		file_put_contents($directory . '/' . $module . '/base3.json', json_encode(['namespace' => 'Base3\\' . $module], JSON_THROW_ON_ERROR));
	}
	$files = [
		'Contracts/src/IUnused.php' => 'namespace Base3\\Contracts; interface IUnused {}',
		'Contracts/src/IParent.php' => 'namespace Base3\\Contracts; interface IParent {}',
		'Contracts/src/IChild.php' => 'namespace Base3\\Contracts; interface IChild extends IParent {}',
		'Implementation/src/Concrete.php' => 'namespace Base3\\Implementation; class Concrete implements \\Base3\\Contracts\\IChild { public function __construct() { throw new \\RuntimeException("Unexpected instantiation"); } }',
		'Implementation/src/AbstractOnly.php' => 'namespace Base3\\Implementation; abstract class AbstractOnly implements \\Base3\\Contracts\\IUnused {}',
	];
	foreach ($files as $file => $source) file_put_contents($directory . '/' . $file, '<?php ' . $source);
	require_once $directory . '/Contracts/src/IParent.php';
	require_once $directory . '/Contracts/src/IChild.php';
	require_once $directory . '/Contracts/src/IUnused.php';
	$registry = new class($directory) implements IModuleRegistry {
		public function __construct(private string $root) {}
		public function getModuleNames(): array { return ['Contracts', 'Implementation']; }
		public function getModulePath(string $name): ?string { return in_array($name, $this->getModuleNames(), true) ? $this->root . '/' . $name : null; }
		public function requireModulePath(string $name): string { return $this->getModulePath($name) ?? throw new RuntimeException('Unknown module'); }
	};
	$container = new ServiceLocator();
	$container->set(IModuleRegistry::class, $registry, IContainer::SHARED);
	$map = new PluginClassMap($container);
	$map->generate(true);
	$expected = ['Base3\\Contracts\\IChild', 'Base3\\Contracts\\IParent', 'Base3\\Contracts\\IUnused'];
	$check($map->getInterfaces() === $expected, 'Interface discovery failed');
	$check($map->getClassesByInterface($expected[0]) === ['Base3\\Implementation\\Concrete'], 'Child lookup failed');
	$check($map->getClassesByInterface($expected[1]) === ['Base3\\Implementation\\Concrete'], 'Parent lookup failed');
	$check($map->getClassesByInterface($expected[2]) === [], 'Abstract class was indexed');
	$check($map->getClassesByInterface('Unknown') === [], 'Unknown interface lookup failed');
	$check($map->getPlugins() === [], 'False plugin detection');
	$cached = new PluginClassMap($container);
	$check($cached->getInterfaces() === $expected, 'Cache reload failed');
	$selected = new PluginClassMap($container, ['Contracts']);
	$check($selected->getInterfaces() === $expected, 'Selected declaration discovery failed');
	$check($selected->getClassesByInterface($expected[0]) === [], 'Inactive implementation leaked');
	// Exercise the real Composer path in an isolated installation layout.
	mkdir($directory . '/plugin/Core/src', 0700, true);
	mkdir($directory . '/vendor/composer', 0700, true);
	copy(dirname(__DIR__, 2) . '/src/ComposerClassMap.php', $directory . '/plugin/Core/src/ComposerClassMap.php');
	$composerEntries = [];
	foreach ($files as $file => $source) {
		$parts = explode('/', $file);
		$composerEntries['Base3\\' . $parts[0] . '\\' . basename($file, '.php')] = $directory . '/' . $file;
	}
	file_put_contents($directory . '/vendor/composer/autoload_classmap.php', '<?php return ' . var_export($composerEntries, true) . ';');
	require_once $directory . '/plugin/Core/src/ComposerClassMap.php';
	$composer = new \Base3\Core\ComposerClassMap($container);
	$composer->generate(true);
	$check($composer->getInterfaces() === $expected, 'Composer interface discovery failed');
	$check($composer->getClassesByInterface($expected[1]) === ['Base3\\Implementation\\Concrete'], 'Composer implementation lookup failed');
	$check($composer->getClassesByInterface($expected[2]) === [], 'Composer abstract class was indexed');
	echo "ClassMap interface discovery smoke passed\n";
} finally {
	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
		if ($entry->isDir()) rmdir($entry->getPathname());
		else unlink($entry->getPathname());
	}
	rmdir($directory);
}
