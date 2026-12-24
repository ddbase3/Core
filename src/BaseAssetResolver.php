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

namespace Base3\Core;

use Base3\CoreFoundation\Api\IAssetResolver;

class BaseAssetResolver implements IAssetResolver {

	public function resolve(string $path): string {
		$path = trim($path);
		if ($path === '' || $path[0] === '#' || $path[0] === '/'
			|| preg_match('/^[a-z][a-z0-9+.-]*:/i', $path) === 1) {
			return $path;
		}
		$relative = preg_replace('#^(?:\./)+#', '', $path);
		if ($relative === '..' || str_starts_with($relative, '../')) {
			throw new \InvalidArgumentException('Asset paths must remain inside the application.');
		}
		$script = (string)($_SERVER['SCRIPT_NAME'] ?? '/index.php');
		$entry = str_replace('\\', '/', dirname($script));
		$prefix = $entry === '/' || $entry === '.' ? '' : '/' . trim($entry, '/');
		return $prefix . '/' . ltrim($relative, '/');
	}
}
