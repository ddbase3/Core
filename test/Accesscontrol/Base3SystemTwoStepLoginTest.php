<?php declare(strict_types=1);

namespace Base3\Core\Test\Accesscontrol;

use Base3\Core\Accesscontrol\Authentication\Base3SystemAuth;
use Base3\Core\Accesscontrol\Authentication\Base3SystemPassword;
use Base3\Core\Accesscontrol\Authentication\SessionAuth;
use Base3\Core\Accesscontrol\Selected\SelectedAccesscontrol;
use Base3\CoreFoundation\Accesscontrol\InteractiveLoginSession;
use Base3\CoreFoundation\Session\Api\IPersistentSession;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use Base3\Core\ServiceLocator;
use Base3\CoreFoundation\Accesscontrol\Api\IAccountLoginGuard;
use Base3\CoreFoundation\Api\IContainer;
use Base3\CoreFoundation\Database\Api\IDatabase;
use Base3\CoreFoundation\State\Api\IStateStore;
use PHPUnit\Framework\TestCase;

final class Base3SystemTwoStepLoginTest extends TestCase {

	private ServiceLocator $old;
	private array $row;
	private array $items = [];
	private bool $factorRequired = true;
	private bool $allowed = true;
	private bool $claimAllowed = true;
	private array $factors = [];
	private array $writes = [];

	protected function setUp(): void {
		$this->old = ServiceLocator::getInstance();
		$this->row = ['id'=>42,'name'=>'alice','mode'=>1,'password_algorithm'=>'argon2id',
			'password'=>Base3SystemPassword::hash('synthetic-password'),'credential_revision'=>7,'password_change_required'=>0];
	}

	protected function tearDown(): void { ServiceLocator::useInstance($this->old); }

	private function auth(): Base3SystemAuth {
		$db = $this->createStub(IDatabase::class);
		$db->method('singleQuery')->willReturnCallback(fn(): array => $this->row);
		$db->method('escape')->willReturnArgument(0);
		$db->method('nonQuery')->willReturnCallback(function(string $sql): void { $this->writes[] = $sql; });
		$db->method('affectedRows')->willReturn(1);
		$container = new ServiceLocator();
		$container->set('database', $db, IContainer::SHARED);
		ServiceLocator::useInstance($container);
		$guard = $this->createStub(IAccountLoginGuard::class);
		$guard->method('allowAttempt')->willReturnCallback(fn(): bool => $this->allowed);
		$guard->method('requiresFactorAfterPassword')->willReturnCallback(fn(): bool => $this->factorRequired);
		$guard->method('verifyAfterPassword')->willReturnCallback(function(int $id, string $login, int $revision, string $factor): bool {
			$this->factors[] = $factor;
			return $id === 42 && $login === 'alice' && $revision === $this->row['credential_revision']
				&& (!$this->factorRequired || $factor === '123456' || $factor === 'aaaaaaaa-bbbbbbbb-cccccccc-dddddddd');
		});
		$state = $this->createStub(IStateStore::class);
		$state->method('setIfNotExists')->willReturnCallback(function(string $key, mixed $value, ?int $ttl): bool {
			self::assertGreaterThan(0, $ttl);
			self::assertLessThanOrEqual(300, $ttl);
			if (isset($this->items[$key])) return false;
			$this->items[$key] = $value;
			return true;
		});
		$state->method('get')->willReturnCallback(fn(string $key): mixed => $this->items[$key] ?? null);
		$state->method('delete')->willReturnCallback(function(string $key): bool {
			if (!$this->claimAllowed || !isset($this->items[$key])) return false;
			unset($this->items[$key]);
			return true;
		});
		return new Base3SystemAuth($guard, $state);
	}

	private function start(Base3SystemAuth $auth, string $password = 'synthetic-password', bool $initial = false): string|array|null {
		return $auth->loginForCaller(['login_step'=>'password','username'=>'alice','password'=>$password,
			'initial_password_challenge'=>$initial], 'keyharbor:manager');
	}

	private function factor(Base3SystemAuth $auth, array $pending, string $code = '123456', string $caller = 'keyharbor:manager'): string|array|null {
		return $auth->loginForCaller(['login_step'=>'factor','challenge'=>$pending['challenge'],'factor'=>$code], $caller);
	}

	public function testPasswordDeterminesConditionalStepWithoutDisclosingFactorOnFailure(): void {
		$auth = $this->auth();
		self::assertNull($this->start($auth, 'wrong'));
		self::assertSame([], $this->items);
		$this->factorRequired = false;
		self::assertSame('alice', $this->start($auth));
		self::assertSame([], $this->items);
		self::assertSame([''], $this->factors);
		$this->factorRequired = true;
		$pending = $this->start($auth);
		self::assertTrue($pending['factorRequired']);
		self::assertCount(1, $this->items);
		self::assertStringNotContainsString('synthetic-password', json_encode($this->items));
		self::assertArrayNotHasKey('username', $pending);
		self::assertSame([''], $this->factors);
		self::assertSame('alice', $this->factor($auth, $pending));
		self::assertSame([], $this->items);
		self::assertNull($this->factor($auth, $pending));
		self::assertSame(['','123456'], $this->factors);
	}

	public function testWrongFactorRotatesHandleAndKeepsAbsoluteDeadline(): void {
		$auth = $this->auth();
		$p = $this->start($auth);
		$r = $this->factor($auth, $p, 'wrong');
		self::assertTrue($r['factorRequired']);
		self::assertTrue($r['rejected']);
		self::assertNotSame($p['challenge'], $r['challenge']);
		self::assertSame($p['expiresAt'], $r['expiresAt']);
		self::assertNull($this->factor($auth, $p));
		self::assertSame('alice', $this->factor($auth, $r, 'aaaaaaaa-bbbbbbbb-cccccccc-dddddddd'));
	}

	public function testCallerBindingAtomicClaimCancellationAndExpiry(): void {
		$auth = $this->auth();
		$p = $this->start($auth);
		self::assertNull($this->factor($auth, $p, '123456', 'keyharbor:contourz'));
		self::assertSame([], $this->factors);
		$this->claimAllowed = false;
		self::assertNull($this->factor($auth, $p));
		self::assertSame([], $this->factors);
		$this->claimAllowed = true;
		self::assertNull($auth->loginForCaller(['login_step'=>'cancel','challenge'=>$p['challenge']], 'keyharbor:manager'));
		self::assertNull($this->factor($auth, $p));
		$p = $this->start($auth);
		foreach ($this->items as &$proof) $proof['expiresAt'] = time() - 1;
		unset($proof);
		self::assertNull($this->factor($auth, $p));
		self::assertSame([], $this->factors);
	}

	public function testCredentialChangesAndRetirementDenyBeforeConsumingFactor(): void {
		$auth = $this->auth();
		$p = $this->start($auth);
		$this->row['credential_revision']++;
		self::assertNull($this->factor($auth, $p));
		$p = $this->start($auth);
		$this->row['mode'] = 3;
		self::assertNull($this->factor($auth, $p));
		self::assertSame([], $this->factors);
	}

	public function testAttemptLimitAndFactorRemovalDenyAndLegacyCompleteCallsRemainValid(): void {
		$auth = $this->auth();
		$p = $this->start($auth);
		$this->allowed = false;
		$r = $this->factor($auth, $p);
		self::assertTrue($r['rejected']);
		self::assertSame([], $this->factors);
		$this->allowed = true;
		$this->factorRequired = false;
		self::assertNull($this->factor($auth, $r));
		self::assertSame([], $this->factors);
		$this->factorRequired = true;
		self::assertNull($auth->login(['username'=>'alice','password'=>'synthetic-password']));
		self::assertSame('alice', $auth->login(['username'=>'alice','password'=>'synthetic-password','factor'=>'123456']));
		self::assertNull($auth->login(['login_step'=>'password','username'=>'alice','password'=>'synthetic-password']));
	}

	public function testRehashOnlyAfterFactorAndInitialPasswordRequiresBothSteps(): void {
		$this->row['password_algorithm'] = 'md5';
		$this->row['password'] = md5('synthetic-password');
		$auth = $this->auth();
		$p = $this->start($auth);
		self::assertSame([], $this->writes);
		self::assertSame('alice', $this->factor($auth, $p));
		self::assertCount(1, $this->writes);
		self::assertStringNotContainsString('synthetic-password', $this->writes[0]);
		$this->row['password_change_required'] = 1;
		self::assertNull($this->start($auth));
		$p = $this->start($auth, 'synthetic-password', true);
		$r = $this->factor($auth, $p);
		self::assertTrue($r['passwordChangeRequired']);
		self::assertCount(1, $this->writes);
		$input = ['login_step'=>'initial_password','challenge'=>$r['challenge'],'initial_new_password'=>'synthetic-password'];
		$retry = $auth->loginForCaller($input, 'keyharbor:manager');
		self::assertTrue($retry['rejected']);
		$input['challenge'] = $retry['challenge'];
		$input['initial_new_password'] = 'different-password';
		self::assertSame('alice', $auth->loginForCaller($input, 'keyharbor:manager'));
		self::assertCount(2, $this->writes);
		self::assertCount(2, $this->factors); // A second factor is never consumed again for initial replacement.
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testLocalBrowserAuthenticationDoesNotCreateSessionUntilFactorCompletion(): void {
		ini_set('session.use_cookies', '0');
		session_cache_limiter('');
		self::assertTrue(session_start());
		try {
			$token = str_repeat('a', 64);
			$_SESSION = ['base3_login_csrf'=>$token];
			$auth = $this->auth();
			$cookies = [];
			$session = $this->createStub(IPersistentSession::class);
			$session->method('started')->willReturnCallback(fn(): bool => session_status() === PHP_SESSION_ACTIVE);
			$session->method('getId')->willReturnCallback(fn(): string => session_id());
			$session->method('getRememberLifetime')->willReturn(604800);
			$session->method('getIdleLifetime')->willReturn(1440);
			$session->method('setCookieExpiry')->willReturnCallback(function(int $expiry) use (&$cookies): bool { $cookies[] = $expiry; return true; });
			$request = function(array $input) use ($auth, $session, $token): mixed {
				$_SERVER['REQUEST_METHOD'] = 'POST';
				$_POST = $_REQUEST = $input + ['login'=>'1','login_csrf'=>$token];
				$access = new SelectedAccesscontrol([new SessionAuth($session, fn(string $login): ?array =>
					$login === 'alice' ? ['id'=>'42','revision'=>(string)$this->row['credential_revision']] : null), $auth]);
				$access->authenticate();
				return $access->getUserId();
			};
			$id = session_id();
			self::assertNull($request(['login_step'=>'factor','factor'=>'123456']));
			self::assertNull($request(['login_step'=>'password','username'=>'alice','password'=>'wrong']));
			self::assertFalse(InteractiveLoginSession::status()['factorRequired']);
			self::assertNull($request(['login_step'=>'password','username'=>'alice','password'=>'synthetic-password','remember_login'=>'1']));
			self::assertTrue(InteractiveLoginSession::status()['factorRequired']);
			self::assertArrayNotHasKey('authentication', $_SESSION);
			self::assertStringNotContainsString('synthetic-password', json_encode($_SESSION));
			self::assertSame($id,session_id());
			self::assertSame([], $cookies);
			self::assertNull($request(['login_step'=>'factor','factor'=>'wrong']));
			self::assertTrue(InteractiveLoginSession::status()['loginFailed']);
			self::assertSame('alice', $request(['login_step'=>'factor','factor'=>'123456']));
			self::assertNotSame($id, session_id());
			self::assertSame('alice', $_SESSION['authentication']['userid']);
			self::assertSame([$_SESSION['authentication']['remember_until']], $cookies);
			self::assertArrayNotHasKey('base3_login_pending', $_SESSION);
			self::assertFalse(InteractiveLoginSession::status()['factorRequired']);
		} finally {
			if (session_status() === PHP_SESSION_ACTIVE) session_destroy();
		}
	}
}
