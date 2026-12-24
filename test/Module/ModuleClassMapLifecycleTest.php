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

namespace Base3\Core\Test\Module;

use Base3\Core\ServiceLocator;
use Base3\CoreFoundation\Api\IBase;
use Base3\CoreFoundation\Api\IContainer;
use Base3\CoreFoundation\Api\IModuleRegistry;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\TestCase;

final class ModuleClassMapLifecycleTest extends TestCase {
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testInactiveModuleIsAbsentEvenWithPreviouslyGeneratedCaches(): void {
		$directory = sys_get_temp_dir() . '/base3-map-' . bin2hex(random_bytes(8));
		mkdir($directory, 0700);
		if (!defined('DIR_TMP')) define('DIR_TMP', $directory . DIRECTORY_SEPARATOR);
		$roots = [];
		try {
			foreach (['FirstModule', 'SecondModule'] as $name) {
				$roots[$name] = $directory . '/' . $name;
				mkdir($roots[$name] . '/src', 0700, true);
				file_put_contents($roots[$name] . '/base3.json', json_encode([
					'name' => $name, 'namespace' => 'Base3\\' . $name, 'version' => '1.0.0', 'manifestVersion' => 1
				], JSON_THROW_ON_ERROR));
				$identifier = strtolower($name) . 'component';
				file_put_contents($roots[$name] . '/src/' . $name . 'Component.php',
					'<?php namespace Base3\\' . $name . '; final class ' . $name . 'Component implements \\Base3\\CoreFoundation\\Api\\IBase { public static function getName(): string { return ' . var_export($identifier, true) . '; } }');
			}
			$registry = $this->createMock(IModuleRegistry::class);
			$registry->method('getModuleNames')->willReturn(array_keys($roots));
			$registry->method('requireModulePath')->willReturnCallback(fn($name) => $roots[$name]);
			$container = new ServiceLocator();
			$container->set(IModuleRegistry::class, $registry, IContainer::SHARED);
			$map = new LifecycleClassMapFixture($container, array_keys($roots), $directory);
			$map->generate(true);
			self::assertNotNull($map->getClassByInterfaceName(IBase::class, 'secondmodulecomponent'));

			$map = new LifecycleClassMapFixture($container, ['FirstModule'], $directory);
			self::assertSame(['FirstModule'], $map->getApps());
			self::assertNull($map->getClassByInterfaceName(IBase::class, 'secondmodulecomponent'));
			self::assertNull($map->instantiate('Base3\\SecondModule\\SecondModuleComponent'));
			self::assertNotNull($map->getClassByInterfaceName(IBase::class, 'firstmodulecomponent'));

			$map = new LifecycleClassMapFixture($container, array_keys($roots), $directory);
			self::assertNotNull($map->getClassByInterfaceName(IBase::class, 'secondmodulecomponent'));
		} finally {
			foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
				if ($entry->isDir()) rmdir($entry->getPathname());
				else unlink($entry->getPathname());
			}
			rmdir($directory);
		}
	}
}
