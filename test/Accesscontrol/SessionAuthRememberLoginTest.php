<?php declare(strict_types=1);

namespace Base3\Core\Test\Accesscontrol;

use Base3\Core\Accesscontrol\Authentication\SessionAuth;
use Base3\CoreFoundation\Session\Api\IPersistentSession;
use PHPUnit\Framework\TestCase;

final class SessionAuthRememberLoginTest extends TestCase {

	private string $id = 'before';
	private int $lifetime = 604800;
	private ?string $revision = '7';
	private array $cookies = [];
	private bool $cookieSucceeds = true;
	private array $previous = [];

	protected function setUp(): void {
		$this->previous = [$_SESSION ?? [], $_POST, $_REQUEST, $_SERVER];
		$_SESSION = $_POST = $_REQUEST = [];
		$_SERVER['REQUEST_METHOD'] = 'GET';
	}

	protected function tearDown(): void {
		[$_SESSION, $_POST, $_REQUEST, $_SERVER] = $this->previous;
	}

	private function auth(): SessionAuth {
		$session = $this->createStub(IPersistentSession::class);
		$session->method('started')->willReturn(true);
		$session->method('getId')->willReturnCallback(fn(): string => $this->id);
		$session->method('getRememberLifetime')->willReturnCallback(fn(): int => $this->lifetime);
		$session->method('getIdleLifetime')->willReturn(1440);
		$session->method('setCookieExpiry')->willReturnCallback(function(int $expiry): bool {
			$this->cookies[] = $expiry;
			return $this->cookieSucceeds;
		});
		return new SessionAuth($session, fn(string $login): ?array =>
			$login === 'demo' && $this->revision !== null ? ['id' => '42', 'revision' => $this->revision] : null);
	}

	private function signIn(bool $remember): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST = ['login' => '1', 'username' => 'demo'] + ($remember ? ['remember_login' => '1'] : []);
		$auth = $this->auth();
		self::assertNull($auth->login());
		// Existing verified interactive providers renew this ID before keep().
		$this->id .= '-renewed';
		$auth->keep('demo');
	}

	public function testRememberedLoginUsesFixedDeadlineAndNormalBinding(): void {
		$this->signIn(true);
		$expiry = $_SESSION['authentication']['remember_until'];
		self::assertGreaterThanOrEqual(time() + $this->lifetime - 1, $expiry);
		self::assertSame([$expiry], $this->cookies);
		self::assertSame('7', $_SESSION['authentication']['credential_revision']);
		self::assertArrayNotHasKey('idle_until', $_SESSION['authentication']);
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_POST = [];
		$auth = $this->auth();
		self::assertSame('demo', $auth->login());
		$auth->keep('demo');
		self::assertSame($expiry, $_SESSION['authentication']['remember_until']);
		self::assertSame([$expiry], $this->cookies);
	}

	public function testOrdinaryLoginAndForgedPreferenceCannotBecomeRemembered(): void {
		$this->signIn(false);
		self::assertArrayNotHasKey('remember_until', $_SESSION['authentication']);
		self::assertGreaterThan(time(), $_SESSION['authentication']['idle_until']);
		$_POST = ['login' => '1', 'username' => 'demo', 'remember_login' => '1'];
		$auth = $this->auth();
		self::assertSame('demo', $auth->login());
		$auth->keep('demo'); // No verified renewal.
		self::assertSame([], $this->cookies);
		self::assertArrayNotHasKey('remember_until', $_SESSION['authentication']);
		$_SESSION['authentication']['idle_until'] = time() - 1;
		self::assertNull($this->auth()->login());
		self::assertArrayNotHasKey('authentication', $_SESSION);
	}

	public function testExpiredRememberedLoginClearsIdentity(): void {
		$this->signIn(true);
		$_SESSION['authentication']['remember_until'] = time();
		self::assertNull($this->auth()->login());
		self::assertArrayNotHasKey('authentication', $_SESSION);
		self::assertSame(0, end($this->cookies));
	}

	public function testCredentialRevisionAndRetiredAccountRevokeRememberedLogin(): void {
		$this->signIn(true);
		$this->revision = '8';
		self::assertNull($this->auth()->login());
		self::assertArrayNotHasKey('authentication', $_SESSION);
		self::assertSame(0, end($this->cookies));
		$this->signIn(true);
		$this->revision = null;
		self::assertNull($this->auth()->login());
		self::assertArrayNotHasKey('authentication', $_SESSION);
	}

	public function testLogoutAndDisabledCapabilityRevokeRememberedLogin(): void {
		$this->signIn(true);
		$_REQUEST = ['logout' => '1'];
		$this->auth()->logout();
		self::assertArrayNotHasKey('authentication', $_SESSION);
		self::assertSame(0, end($this->cookies));
		$_REQUEST = [];
		$this->signIn(true);
		$this->lifetime = 0;
		self::assertNull($this->auth()->login());
		self::assertArrayNotHasKey('authentication', $_SESSION);
		$this->signIn(true);
		self::assertArrayNotHasKey('remember_until', $_SESSION['authentication']);
	}

	public function testFailedCookieDoesNotCreateRememberedIdentity(): void {
		$this->cookieSucceeds = false;
		$this->signIn(true);
		self::assertArrayNotHasKey('remember_until', $_SESSION['authentication']);
		self::assertArrayHasKey('idle_until', $_SESSION['authentication']);
	}
}
