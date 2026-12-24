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

use Base3\Core\Diagnostics\Check\PhpSourceHeaderDiagnosticCheck;
use Base3\Core\Diagnostics\Check\PhpNamespaceDiagnosticCheck;
use Base3\Core\Test\Diagnostics\SourceModuleBoundaryRegistry;

spl_autoload_register(static function (string $class): void {
	$parts = explode('\\', $class);
	if(array_shift($parts) !== 'Base3') return;
	$module = array_shift($parts);
	$file = dirname(__DIR__, 3) . '/' . $module . '/src/' . implode('/', $parts) . '.php';
	if(is_file($file)) require_once $file;
});
require_once __DIR__ . '/SourceModuleBoundaryRegistry.php';
$root = sys_get_temp_dir() . '/base3-header-' . bin2hex(random_bytes(8));
$check = static function (bool $condition, string $message): void {
	if(!$condition) throw new RuntimeException($message);
};
try {
	foreach(['Base3Framework' => '', 'Child' => '/plugin/Child', 'Internal' => '/plugin/Internal'] as $name => $path) {
		$dir = $root . $path;
		mkdir($dir . '/src', 0700, true);
		$namespace = $path === '' ? 'Base3' : 'Base3\\' . $name;
		$license = $name === 'Internal' ? 'LicenseRef-Proprietary' : 'GPL-3.0-or-later';
		file_put_contents($dir . '/base3.json', json_encode(['manifestVersion' => 1, 'name' => $name, 'namespace' => $namespace, 'version' => '5.0.0', 'license' => $license], JSON_THROW_ON_ERROR));
		$owner = $path === '' ? 'BASE3 Framework' : $name . ' for BASE3 Framework';
		$description = $path === '' ? 'BASE3 Framework' : $name;
		$terms = $name === 'Internal' ? 'Licensed under LicenseRef-Proprietary' : "Licensed under GPL-3.0\n * https://www.gnu.org/licenses/gpl-3.0.en.html";
		$links = $path === '' ? "https://base3.de\n * https://github.com/ddbase3/Base3Framework" : 'https://base3.de/v/' . strtolower($name) . "\n * https://github.com/ddbase3/$name";
		file_put_contents($dir . '/src/Example.php', "<?php\n/********\n * This file is part of $owner.\n *\n * $description provides a modular source inspection fixture for diagnostic behavior testing.\n *\n * Developed by Daniel Dahme\n * $terms\n *\n * $links\n ********/\nnamespace $namespace;\nclass Example {}\n");
	}
	$registry = new SourceModuleBoundaryRegistry($root);
	$header = new PhpSourceHeaderDiagnosticCheck($registry, $root, $root . '/plugin', $root . '/test');
	$namespace = new PhpNamespaceDiagnosticCheck($registry, $root, $root . '/plugin', $root . '/test');
	foreach([$header, $namespace] as $diagnostic) {
		$result = $diagnostic->run();
		$check($result->status === 'passed' && $result->details['inspected'] === 3, json_encode($result, JSON_THROW_ON_ERROR));
	}
	$child = $root . '/plugin/Child';
	$original = file_get_contents($child . '/src/Example.php');
	mkdir($child . '/tpl');
	$template = $child . '/tpl/View.php';
	file_put_contents($template, substr($original, 0, strpos($original, 'namespace')) . 'echo 1;');
	$check($header->run()->status === 'passed', 'Valid template must pass');
	file_put_contents($template, str_replace('provides a modular', 'provides another modular', file_get_contents($template)));
	$check(count($header->run()->findings['failures']) === 2, 'Both description variants must be reported');
	file_put_contents($template, '<?php echo 1;');
	$check(count($header->run()->findings['failures']) === 1, 'Missing template header must fail');
	unlink($template);
	foreach([
		'https://base3.de/v/child' => 'https://base3.de/v/wrong',
		'Licensed under GPL-3.0' => 'Licensed under MIT',
		" *\n * Developed" => ' * Developed',
	] as $before => $after) {
		file_put_contents($child . '/src/Example.php', str_replace($before, $after, $original));
		$check($header->run()->status === 'failed', 'Invalid header must fail: ' . $before);
	}
	file_put_contents($root . '/plugin/Child/src/Example.php', '<?php namespace Base3\\Child; class Example {}');
	$result = $header->run();
	$check($result->findings['failures'] === ['Child/src/Example.php: missing or malformed BASE3 file header'], json_encode($result, JSON_THROW_ON_ERROR));
	unlink($root . '/plugin/Child/base3.json');
	$result = $header->run();
	$check($result->details['inspected'] === 2 && count($result->findings['failures']) === 1, json_encode($result, JSON_THROW_ON_ERROR));
	echo "Source module boundary smoke passed\n";
} finally {
	foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
		if($entry->isDir()) rmdir($entry->getPathname()); else unlink($entry->getPathname());
	}
	rmdir($root);
}
