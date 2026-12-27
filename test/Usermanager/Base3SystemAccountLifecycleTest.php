<?php declare(strict_types=1);

namespace Base3\Core\Test\Usermanager;

use Base3\Core\Usermanager\Base3System\Base3SystemAccountService;
use Base3\Core\Accesscontrol\Authentication\Base3SystemPassword;
use Base3\Core\Accesscontrol\Authentication\SessionAuth;
use Base3\CoreFoundation\Accesscontrol\Api\IAccesscontrol;
use Base3\CoreFoundation\Authorization\Api\IAuthorizationService;
use Base3\CoreFoundation\Authorization\Dto\AuthorizationDecision;
use Base3\CoreFoundation\Database\Api\IDatabase;
use Base3\CoreFoundation\Session\Api\ISession;
use Base3\CoreFoundation\State\Api\IStateStore;
use Base3\CoreFoundation\Token\Api\IToken;
use Base3\CoreFoundation\Usermanager\Api\IAccountNotificationSender;
use PHPUnit\Framework\TestCase;

final class Base3SystemAccountLifecycleTest extends TestCase {

	private function account(int $mode=4, ?string $verified=null): array {
		return ['id'=>42,'name'=>'alice','email'=>'alice@example.test','lang'=>'en','mode'=>$mode,'password'=>md5('old-pass'),
			'password_algorithm'=>'md5','email_verified_at'=>$verified,'credential_revision'=>0];
	}

	private function service(IDatabase $db, ?IAuthorizationService $authorization=null, ?IToken $tokens=null, ?IAccountNotificationSender $sender=null): Base3SystemAccountService {
		$access = $this->createStub(IAccesscontrol::class);
		$access->method('getUserId')->willReturn('alice');
		$state = $this->createStub(IStateStore::class);
		$state->method('setIfNotExists')->willReturn(true);
		return new Base3SystemAccountService($db,$access,$authorization ?? $this->createStub(IAuthorizationService::class),$state,
			$tokens ?? $this->createStub(IToken::class),$sender ?? $this->createStub(IAccountNotificationSender::class));
	}

	public function testRegistrationInsertsPendingModernCredentialAndSendsCode(): void {
		$db = $this->createMock(IDatabase::class);
		$db->method('escape')->willReturnArgument(0);
		$db->method('singleQuery')->willReturnOnConsecutiveCalls(['id'=>2],null,$this->account());
		$db->expects(self::once())->method('nonQuery')->with(self::callback(static function(string $sql): bool {
			return str_contains($sql,'INSERT INTO base3system_sysuser') && str_contains($sql,'argon2id') && str_ends_with($sql,',4)')
				&& !str_contains($sql,'long-password-123');
		}));
		$tokens = $this->createStub(IToken::class);
		$tokens->method('create')->willReturn(str_repeat('a',64));
		$sender = $this->createMock(IAccountNotificationSender::class);
		$sender->method('isAvailable')->willReturn(true);
		$sender->expects(self::once())->method('send')->with('verification','alice@example.test','en',str_repeat('a',64))->willReturn(true);
		self::assertTrue($this->service($db,null,$tokens,$sender)->register('alice','long-password-123',[
			'firstname'=>'Alice','surname'=>'Test','email'=>'alice@example.test','language'=>'en','termsAccepted'=>true
		]));
	}

	public function testVerificationRequiresPasswordAndDatabaseCompareAndSet(): void {
		$db = $this->createMock(IDatabase::class);
		$db->method('escape')->willReturnArgument(0);
		$db->method('singleQuery')->willReturn($this->account());
		$db->expects(self::once())->method('nonQuery')->with(self::callback(static fn($sql) => str_contains($sql,'email_verified_at IS NULL')
			&& str_contains($sql,'BINARY password =') && str_contains($sql,'credential_revision = 0')));
		$db->method('affectedRows')->willReturn(1);
		$tokens = $this->createMock(IToken::class);
		$tokens->method('check')->willReturn(true);
		$tokens->expects(self::once())->method('delete');
		$s = $this->service($db,null,$tokens);
		self::assertFalse($s->verifyEmail('alice',str_repeat('a',64),'wrong'));
		self::assertTrue($s->verifyEmail('alice',str_repeat('a',64),'old-pass'));
	}

	public function testUnverifiedAndPendingAccountsCannotRecover(): void {
		$db = $this->createMock(IDatabase::class);
		$db->method('escape')->willReturnArgument(0);
		$db->method('singleQuery')->willReturnOnConsecutiveCalls($this->account(0),$this->account(4,'2026-01-01 10:00:00'));
		$db->expects(self::never())->method('nonQuery');
		$tokens = $this->createMock(IToken::class);
		$tokens->expects(self::never())->method('check');
		$s = $this->service($db,null,$tokens);
		self::assertFalse($s->resetPassword('alice',str_repeat('a',64),'long-password-123'));
		self::assertFalse($s->resetPassword('alice',str_repeat('a',64),'long-password-123'));
	}

	public function testPasswordReplacementAndRevocationUseSameConditionalWrite(): void {
		$db = $this->createMock(IDatabase::class);
		$db->method('escape')->willReturnArgument(0);
		$db->method('singleQuery')->willReturn($this->account(0,'2026-01-01 10:00:00'));
		$db->expects(self::once())->method('nonQuery')->with(self::callback(static fn($sql) => str_contains($sql,'credential_revision = credential_revision + 1')
			&& str_contains($sql,'AND email_verified_at IS NOT NULL') && str_contains($sql,'argon2id')));
		$db->method('affectedRows')->willReturn(0);
		$tokens = $this->createMock(IToken::class);
		$tokens->method('check')->willReturn(true);
		$tokens->expects(self::never())->method('delete');
		self::assertFalse($this->service($db,null,$tokens)->resetPassword('alice',str_repeat('a',64),'long-password-123'));
	}

	public function testApprovalUsesCurrentAuthorizationAndNeverGrantsRoles(): void {
		$db = $this->createMock(IDatabase::class);
		$db->expects(self::once())->method('nonQuery')->with(self::callback(static fn($sql) => str_contains($sql,'SET mode = 0')
			&& str_contains($sql,'mode = 4') && str_contains($sql,'email_verified_at IS NOT NULL')));
		$db->method('affectedRows')->willReturn(1);
		$auth = $this->createMock(IAuthorizationService::class);
		$auth->expects(self::exactly(2))->method('decide')->willReturnOnConsecutiveCalls(AuthorizationDecision::deny(),AuthorizationDecision::allow());
		$s = $this->service($db,$auth);
		self::assertFalse($s->approve(42));
		self::assertTrue($s->approve(42));
	}

	public function testPendingPageUsesMatchingPredicateAndLiteralSearch(): void {
		$db = $this->createMock(IDatabase::class);
		$auth = $this->createStub(IAuthorizationService::class);
		$auth->method('decide')->willReturn(AuthorizationDecision::allow());
		$db->method('escape')->willReturnArgument(0);
		$where = " FROM base3system_sysuser WHERE id > 1 AND mode = 4 AND email_verified_at IS NOT NULL AND "
			."(name LIKE '%a!_!%%' ESCAPE '!' OR fullname LIKE '%a!_!%%' ESCAPE '!' OR email LIKE '%a!_!%%' ESCAPE '!')";
		$db->expects(self::once())->method('scalarQuery')->with('SELECT COUNT(*)'.$where)->willReturn('51');
		$rows = [['id'=>42,'name'=>'alice','fullname'=>'Alice','email'=>'alice@example.test','email_verified_at'=>'2026-01-01 10:00:00']];
		$db->expects(self::once())->method('multiQuery')->with(
			'SELECT id,name,fullname,email,email_verified_at'.$where.' ORDER BY email DESC, id ASC LIMIT 50 OFFSET 50'
		)->willReturn($rows);
		self::assertSame(['rows'=>$rows,'total'=>51],$this->service($db,$auth)->pendingAccounts(2,50,'a_%','email','desc'));
	}

	public function testPendingPageDeniedBeforeDatabaseAccess(): void {
		$db = $this->createMock(IDatabase::class);
		$db->expects(self::never())->method('connect');
		$auth = $this->createStub(IAuthorizationService::class);
		$auth->method('decide')->willReturn(AuthorizationDecision::deny());
		$this->expectException(\RuntimeException::class);
		$this->service($db,$auth)->pendingAccounts();
	}

	public function testPendingPageRejectsUnlistedSortBeforeDatabaseAccess(): void {
		$db = $this->createMock(IDatabase::class);
		$db->expects(self::never())->method('connect');
		$auth = $this->createStub(IAuthorizationService::class);
		$auth->method('decide')->willReturn(AuthorizationDecision::allow());
		$this->expectException(\InvalidArgumentException::class);
		$this->service($db,$auth)->pendingAccounts(1,50,'','password','asc');
	}

	public function testChangedCredentialRevisionRevokesExistingSession(): void {
		$previous = $_SESSION ?? [];
		try {
			$_SESSION = [];
			$revision = '0';
			$resolve = static function(string $login) use (&$revision): array { return ['id'=>'42','revision'=>$revision]; };
			$session = $this->createStub(ISession::class);
			$auth = new SessionAuth($session,$resolve);
			$auth->keep('alice');
			self::assertSame('alice',$auth->login());
			$revision = '1';
			$auth->keep('alice');
			self::assertSame('0',$_SESSION['authentication']['credential_revision']);
			self::assertNull((new SessionAuth($session,$resolve))->login());
			self::assertArrayNotHasKey('authentication',$_SESSION);
		} finally { $_SESSION = $previous; }
	}
}
