<?php declare(strict_types=1);

namespace Base3\Core\Test\Accesscontrol;

use Base3\Core\Accesscontrol\Authentication\SessionAuth;
use Base3\CoreFoundation\Session\Api\ISession;
use Base3\CoreFoundation\Logger\Api\ILogger;
use PHPUnit\Framework\TestCase;

final class SessionAuthSwitchTest extends TestCase {

	public function testSwitchMaintainsOnlyTargetIdentityAndRevokesOnOriginalPermissionLoss(): void {
		$before = $_SESSION ?? [];
		$allowed = true;
		$revision = '7';
		try {
			$original = ['userid'=>'administrator','native_id'=>'2','credential_revision'=>'1'];
			$_SESSION = ['authentication'=>['userid'=>'member','native_id'=>'42','credential_revision'=>'7',
				'switch'=>['original'=>$original,'expires'=>time()+300]]];
			$auth = new SessionAuth($this->createStub(ISession::class),static function(string $login) use (&$revision): ?array {
				return match ($login) {
					'administrator'=>['id'=>'2','revision'=>'1'],
					'member'=>['id'=>'42','revision'=>$revision],
					default=>null
				};
			},static function(string $id) use (&$allowed): bool { return $id === '2' && $allowed; },fn() => $this->createStub(ILogger::class));
			self::assertSame('member',$auth->login());
			$auth->keep('member');
			self::assertSame('member',$_SESSION['authentication']['userid']);
			self::assertSame('administrator',$auth->accountSwitch()['original']);
			self::assertArrayNotHasKey('remember_until',$_SESSION['authentication']);
			$saved = $_SESSION;
			$allowed = false;
			self::assertNull($auth->login());
			self::assertArrayNotHasKey('authentication',$_SESSION);
			$_SESSION = $saved; $allowed = true; $revision = '8';
			self::assertNull($auth->login());
			self::assertArrayNotHasKey('authentication',$_SESSION);
		} finally { $_SESSION = $before; }
	}
}
