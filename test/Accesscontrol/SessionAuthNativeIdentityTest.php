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

namespace Base3\Core\Test\Accesscontrol;

use Base3\Core\Accesscontrol\Authentication\SessionAuth;
use Base3\CoreFoundation\Session\Api\ISession;
use PHPUnit\Framework\TestCase;

final class SessionAuthNativeIdentityTest extends TestCase {

	public function testRetiredAccountAndReusedLoginDoNotInheritSession(): void {
		$previous = $_SESSION ?? [];
		try {
			$active = 42;
			$auth = new SessionAuth($this->createStub(ISession::class), static function(string $login) use (&$active): ?int {
				return $login === 'demo' ? $active : null;
			});
			$_SESSION = ['authentication' => ['userid' => 'demo']];
			self::assertNull($auth->login());
			$auth->keep('demo');
			self::assertSame('demo', $auth->login());
			$active = 99;
			self::assertNull($auth->login());
			$auth->keep('demo');
			$active = null;
			self::assertNull($auth->login());
			self::assertArrayNotHasKey('authentication', $_SESSION);
		} finally {
			$_SESSION = $previous;
		}
	}

	public function testNonNativeHostSessionRemainsUnchanged(): void {
		$previous = $_SESSION ?? [];
		try {
			$_SESSION = [];
			$auth = new SessionAuth($this->createStub(ISession::class));
			$auth->keep('demo');
			self::assertSame('demo', $auth->login());
		} finally {
			$_SESSION = $previous;
		}
	}
}
