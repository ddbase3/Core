<?php declare(strict_types=1);

namespace Base3\Core\Test\Migration;

use Base3\Core\Migration\Base3System\Base3SystemAccountSecurityMigration003;
use Base3\CoreFoundation\Database\Api\IDatabase;
use PHPUnit\Framework\TestCase;

final class Base3SystemAccountSecurityMigrationTest extends TestCase {

	public function testAdditiveAndRepeatable(): void {
		$db = $this->createMock(IDatabase::class);
		$column = ['data_type'=>'text','nullable'=>'YES'];
		$db->method('singleQuery')->willReturnOnConsecutiveCalls(null,$column,$column);
		$sql = [];
		$db->expects(self::exactly(3))->method('nonQuery')->with(self::callback(static function($statement) use (&$sql): bool {
			$sql[]=$statement; return true;
		}));
		$m = new Base3SystemAccountSecurityMigration003($db);
		$m->up(); $m->up();
		self::assertStringContainsString('ADD COLUMN account_security',$sql[0]);
		self::assertSame('UPDATE base3system_sysuser SET mode = 0 WHERE id > 1 AND mode = 4',$sql[1]);
		self::assertSame($sql[1],$sql[2]);
	}
}
