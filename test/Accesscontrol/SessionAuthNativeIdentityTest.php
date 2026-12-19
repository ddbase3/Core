<?php declare(strict_types=1);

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
