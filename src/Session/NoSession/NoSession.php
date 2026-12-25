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

namespace Base3\Core\Session\NoSession;

use Base3\CoreFoundation\Session\Api\ISession;

class NoSession implements ISession {

	public function started(): bool {
		return false;
	}

	public function getId(): string {
		return '';
	}

	public function start(): bool {
		return false;
	}

	public function release(): bool {
		return true;
	}

	public function withSession(callable $work): mixed {
		throw new \RuntimeException('No session is available.');
	}

	public function destroy(): bool {
		return false;
	}

	public function get(string $key, mixed $default = null): mixed {
		return $default;
	}

	public function set(string $key, mixed $value): void {
		// no-op
	}

	public function has(string $key): bool {
		return false;
	}

	public function remove(string $key): void {
		// no-op
	}
}
