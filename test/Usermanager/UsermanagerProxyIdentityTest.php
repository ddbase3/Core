<?php declare(strict_types=1);

namespace Base3\Core\Test\Usermanager;

use Base3\Core\Usermanager\UsermanagerProxy;
use Base3\Core\Authorization\Base3System\Base3SystemAuthorizationService;
use Base3\CoreFoundation\Authorization\Dto\AuthorizationRequest;
use Base3\CoreFoundation\Authorization\Dto\SubjectReference;
use Base3\CoreFoundation\Usermanager\Permission;
use PHPUnit\Framework\TestCase;

final class UsermanagerProxyIdentityTest extends TestCase {

	public function testNumericLoginCannotShareNativeIdCacheOrAdministratorAuthority(): void {
		$connector = new class {
			public int $calls = 0;
			public function getUserById(int|string $id): array {
				$this->calls++;
				return is_int($id)
					? ['id'=>42,'userid'=>'administrator','credentialRevision'=>1,'permissions'=>[['scope'=>'system','permission'=>'admin']]]
					: ['id'=>43,'userid'=>'42','credentialRevision'=>7,'permissions'=>[]];
			}
		};
		$users = new UsermanagerProxy($connector);
		self::assertSame('42',$users->getUserById('42')->userid);
		self::assertSame('administrator',$users->getUserById(42)->userid);
		self::assertSame('42',$users->getUserById('42')->userid);
		self::assertSame(2,$connector->calls);
		$service = new Base3SystemAuthorizationService($users);
		$check = fn($id,$scope='system',$permission='admin') => $service->decide(new AuthorizationRequest(
			'base3',Permission::for($scope,$permission),subject:new SubjectReference('base3','user',$id)))->isAllowed();
		self::assertTrue($check(42));
		self::assertFalse($check('042'));
		self::assertFalse($check(42,'system','read'));
		self::assertFalse($check(42,'feature','anything'));
	}
}
