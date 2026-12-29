<?php declare(strict_types=1);

namespace Base3\Core\Test\Accesscontrol;

use Base3\Core\Accesscontrol\Authentication\Base3SystemAuth;
use Base3\Core\Accesscontrol\Authentication\Base3SystemPassword;
use Base3\Core\ServiceLocator;
use Base3\CoreFoundation\Api\IContainer;
use Base3\CoreFoundation\Configuration\Api\IConfiguration;
use Base3\CoreFoundation\Database\Api\IDatabase;
use PHPUnit\Framework\TestCase;

final class Base3SystemPasswordMigrationTest extends TestCase {

	private function row(string $algorithm = 'md5', ?string $hash = null): array {
		return ['id' => 42, 'name' => 'example', 'mode' => 1, 'password_algorithm' => $algorithm,
			'password' => $hash ?? md5('correct password')];
	}

	private function withAuth(IDatabase $db, callable $test, ?\Base3\CoreFoundation\Accesscontrol\Api\IAccountLoginGuard $guard = null): void {
		$old = ServiceLocator::getInstance();
		$request = $_REQUEST;
		try {
			$container = new ServiceLocator();
			$container->set('database', $db, IContainer::SHARED);
			$container->set(IConfiguration::class, static function() {
				throw new \LogicException('Native password verification must not resolve configuration.');
			}, IContainer::SHARED);
			ServiceLocator::useInstance($container);
			$_REQUEST = [];
			$test(new Base3SystemAuth($guard));
		} finally {
			ServiceLocator::useInstance($old);
			$_REQUEST = $request;
		}
	}

	private function credentials(string $password = 'correct password'): array {
		return ['username' => 'example', 'password' => $password];
	}

	public function testDeclaredAlgorithmAndHashMustMatch(): void {
		$hash = Base3SystemPassword::hash('correct password');
		self::assertTrue(Base3SystemPassword::verify('argon2id', $hash, 'correct password'));
		self::assertFalse(Base3SystemPassword::verify('argon2id', $hash, 'wrong'));
		self::assertFalse(Base3SystemPassword::verify('md5', $hash, 'correct password'));
		self::assertFalse(Base3SystemPassword::verify('argon2id', md5('correct password'), 'correct password'));
		self::assertFalse(Base3SystemPassword::verify('unknown', md5('correct password'), 'correct password'));
		self::assertFalse(Base3SystemPassword::verify('md5', str_repeat('!', 32), 'correct password'));
		self::assertTrue(Base3SystemPassword::verify('md5', strtoupper(md5('correct password')), 'correct password'));
		self::assertNotSame($hash, Base3SystemPassword::hash('correct password'));
	}

	public function testVerifiedLegacyHashIsReplacedOnceAndNoPlaintextIsSentToDatabase(): void {
		$db = $this->createMock(IDatabase::class);
		$db->method('escape')->willReturnCallback(static fn(string $s): string => str_replace("'", "''", $s));
		$db->expects(self::once())->method('singleQuery')->with(self::callback(static function(string $sql): bool {
			return str_contains($sql, '`password_algorithm`') && !str_contains($sql, md5('correct password'))
				&& !str_contains($sql, 'correct password');
		}))->willReturn($this->row());
		$db->expects(self::once())->method('nonQuery')->with(self::callback(static function(string $sql): bool {
			$found = preg_match("/SET `password` = '([^']+)', `password_algorithm` = 'argon2id'/", $sql, $match);
			return $found === 1 && password_verify('correct password', $match[1])
				&& str_contains($sql, '`id` = 42') && str_contains($sql, 'BINARY `name`')
				&& str_contains($sql, "BINARY `password` = '" . md5('correct password') . "'")
				&& str_contains($sql, "BINARY `password_algorithm` = 'md5'")
				&& !str_contains($sql, 'correct password');
		}));
		$db->expects(self::once())->method('affectedRows')->willReturn(1);
		$this->withAuth($db, function(Base3SystemAuth $auth): void {
			self::assertSame('example', $auth->login($this->credentials()));
		});
	}

	public function testLocalPasswordLoginUsesTheSameMigration(): void {
		$db = $this->createMock(IDatabase::class);
		$db->method('escape')->willReturnArgument(0);
		$db->expects(self::once())->method('singleQuery')->willReturn($this->row());
		$db->expects(self::once())->method('nonQuery')->with(self::callback(static fn(string $sql): bool =>
			str_contains($sql, "`password_algorithm` = 'argon2id'")));
		$db->expects(self::once())->method('affectedRows')->willReturn(1);
		$this->withAuth($db, function(Base3SystemAuth $auth): void {
			$_REQUEST = ['login' => 1, 'username' => 'example', 'password' => 'correct password'];
			self::assertSame('example', $auth->login());
		});
	}

	public function testConcurrentUpdateRevalidatesWithoutOverwritingNewCredential(): void {
		foreach ([['argon2id', Base3SystemPassword::hash('correct password'), 'example'],
			['argon2id', Base3SystemPassword::hash('a different password'), null]] as [$algorithm, $hash, $expected]) {
			$db = $this->createMock(IDatabase::class);
			$db->expects(self::exactly(2))->method('singleQuery')->willReturnOnConsecutiveCalls($this->row(), $this->row($algorithm, $hash));
			$db->expects(self::once())->method('nonQuery');
			$db->expects(self::once())->method('affectedRows')->willReturn(0);
			$this->withAuth($db, function(Base3SystemAuth $auth) use ($expected): void {
				self::assertSame($expected, $auth->login($this->credentials()));
			});
		}
	}


	public function testConcurrentRetirementDoesNotAuthenticateStaleIdentity(): void {
		$db = $this->createMock(IDatabase::class);
		$db->expects(self::exactly(2))->method('singleQuery')->willReturnOnConsecutiveCalls(
			$this->row(), array_replace($this->row(), ['mode' => 3]));
		$db->expects(self::once())->method('nonQuery');
		$db->expects(self::once())->method('affectedRows')->willReturn(0);
		$this->withAuth($db, function(Base3SystemAuth $auth): void {
			self::assertNull($auth->login($this->credentials()));
		});
	}

	public function testDatabaseWriteFailureDoesNotAuthenticate(): void {
		$db = $this->createMock(IDatabase::class);
		$db->expects(self::once())->method('singleQuery')->willReturn($this->row());
		$db->expects(self::once())->method('nonQuery');
		$db->expects(self::exactly(2))->method('isError')->willReturnOnConsecutiveCalls(false, true);
		$db->expects(self::never())->method('affectedRows');
		$this->expectException(\RuntimeException::class);
		$this->withAuth($db, function(Base3SystemAuth $auth): void {
			$auth->login($this->credentials());
		});
	}

	public function testWrongUnknownAndRetiredAccountsNeverUpgrade(): void {
		foreach ([null, $this->row('unknown'), array_replace($this->row(), ['mode' => 3]),
			array_replace($this->row(), ['id' => 1]), $this->row('md5', md5('different'))] as $row) {
			$db = $this->createMock(IDatabase::class);
			$db->expects(self::once())->method('singleQuery')->willReturn($row);
			$db->expects(self::never())->method('nonQuery');
			$this->withAuth($db, function(Base3SystemAuth $auth): void {
				self::assertNull($auth->login($this->credentials()));
			});
		}
	}

	public function testModernAccountUsesSameVerificationAndNeverFallsBackToMd5(): void {
		$hash = Base3SystemPassword::hash('correct password');
		$db = $this->createMock(IDatabase::class);
		$db->expects(self::exactly(2))->method('singleQuery')->willReturn($this->row('argon2id', $hash));
		$db->expects(self::never())->method('nonQuery');
		$this->withAuth($db, function(Base3SystemAuth $auth): void {
			self::assertSame('example', $auth->login($this->credentials()));
			self::assertNull($auth->login($this->credentials('wrong')));
		});
	}
	public function testGuardDenialPreventsNativeLoginAndHashUpgrade(): void {
		$db = $this->createMock(IDatabase::class);
		$db->method('singleQuery')->willReturn($this->row() + ['credential_revision'=>7]);
		$db->expects(self::never())->method('nonQuery');
		$guard = $this->createMock(\Base3\CoreFoundation\Accesscontrol\Api\IAccountLoginGuard::class);
		$guard->method('allowAttempt')->willReturn(true);
		$guard->expects(self::once())->method('verifyAfterPassword')->with(42, 'example', 7, '')->willReturn(false);
		$this->withAuth($db, function(Base3SystemAuth $auth): void {
			self::assertNull($auth->login($this->credentials()));
		}, $guard);
	}


	public function testInitialCredentialCannotAuthenticateUntilAtomicallyReplaced(): void {
		$db = $this->createMock(IDatabase::class);
		$db->method('escape')->willReturnArgument(0);
		$db->method('singleQuery')->willReturn(array_replace($this->row(),['password_change_required'=>1]));
		$db->expects(self::once())->method('nonQuery')->with(self::callback(static fn($sql) =>
			str_contains($sql,'password_change_required = 0') && str_contains($sql,'AND password_change_required = 1')
			&& str_contains($sql,'credential_revision = credential_revision + 1') && !str_contains($sql,'replacement-password-123')));
		$db->method('affectedRows')->willReturn(1);
		$this->withAuth($db,function(Base3SystemAuth $auth): void {
			self::assertNull($auth->login($this->credentials()));
			self::assertSame(['passwordChangeRequired'=>true],$auth->login($this->credentials()+['initial_password_challenge'=>true]));
			self::assertNull($auth->login($this->credentials()+['initial_new_password'=>'correct password']));
			self::assertSame('example',$auth->login($this->credentials()+['initial_new_password'=>'replacement-password-123']));
		});
	}
}
