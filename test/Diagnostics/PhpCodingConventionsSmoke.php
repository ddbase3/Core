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

use Base3\Core\Diagnostics\Check\PhpCodingConventionsDiagnosticCheck;

spl_autoload_register(static function (string $class): void {
	$parts = explode('\\', $class);
	if (array_shift($parts) !== 'Base3') return;
	$module = array_shift($parts);
	$file = dirname(__DIR__, 3) . '/' . $module . '/src/' . implode('/', $parts) . '.php';
	if (is_file($file)) require_once $file;
});

$reflection = new ReflectionClass(PhpCodingConventionsDiagnosticCheck::class);
$check = $reflection->newInstanceWithoutConstructor();
$inspect = $reflection->getMethod('inspect');
$valid = <<<'PHP'
<?php declare(strict_types=1);

class Example {

	public function __construct() {}

	public function run(bool $valid): void {
		if (!$valid) throw new \RuntimeException('invalid');
		for ($i = 0; $i < 3; $i++) echo $i;
	}
}
PHP;
$valid .= "\n";
$findings = $inspect->invoke($check, $valid);
if ($findings !== []) throw new RuntimeException(json_encode($findings));
$invalid = str_replace('public function __construct() {}', 'public function __construct() {echo 1;}', $valid);
$invalid = str_replace("\n\n\tpublic function run", "\n\tpublic function run", $invalid);
$invalid = str_replace('$i = 0', '$i=0', $invalid);
$findings = implode(' ', $inspect->invoke($check, $invalid));
foreach (['method-body-layout', 'method-separation', 'operator-spacing'] as $rule) {
	if (!str_contains($findings, $rule)) throw new RuntimeException('Missing rule: ' . $rule);
}
$interface = "<?php\ninterface Example {\n\n\tpublic function run(string \$value): void;\n}\n";
if (!str_contains(implode(' ', $inspect->invoke($check, $interface)), 'interface-method-doc')) {
	throw new RuntimeException('Missing interface documentation finding');
}
echo "PHP coding conventions smoke passed\n";

$structured = <<<'SOURCE'
<?php declare(strict_types=1);

class Structured {

	/**
	 * Example projection.
	 */
	public function project(array $d): array {
		return [
			'measured_at' => [
				'value' => $d['measured_at'],
				'format' => 'datetime'
			],
			'humidity' => ['value' => $d['humidity'], 'format' => 'number']
		];
	}

	public function call(
		string $first,
		string $second
	): void {
		printf(
			$first,
			$second
		);
	}
}
SOURCE;
$structured .= "\n";
$findings = $inspect->invoke($check, $structured);
if ($findings !== []) throw new RuntimeException(json_encode($findings));
$cases = [
	'phpdoc-delimiters' => str_replace("/**\n\t * Example projection.\n\t */", '/** Example projection. */', $structured),
	'array-entry-layout' => str_replace("\n\t\t\t\t'format'", " 'format'", $structured),
	'array-closing-layout' => str_replace("'datetime'\n\t\t\t]", "'datetime']", $structured),
	'array-key-layout' => str_replace("'format' => 'datetime'", "'format'\n\t\t\t\t\t=> 'datetime'", $structured),
	'parameter-list-entry-layout' => str_replace("\n\t\tstring $" . 'second', ' string $second', $structured)
];
foreach ($cases as $rule => $source) {
	if (!str_contains(implode(' ', $inspect->invoke($check, $source)), $rule)) {
		throw new RuntimeException('Missing rule: ' . $rule);
	}
}
echo "Structured layout regression tests passed\n";
