<?php declare(strict_types=1);

namespace Base3\Core\Test\Migration;

use Base3\Core\Migration\Base3System\Base3SystemAccountLifecycleMigration002;
use Base3\CoreFoundation\Database\Api\IDatabase;
use Base3\CoreFoundation\Migration\Exception\MigrationException;
use PHPUnit\Framework\TestCase;

final class Base3SystemAccountLifecycleMigrationTest extends TestCase {
	private const EMAIL = ['data_type'=>'datetime','column_type'=>'datetime','nullable'=>'YES','default_value'=>null];
	private const REV = ['data_type'=>'int','column_type'=>'int(10) unsigned','nullable'=>'NO','default_value'=>'0'];

	public function testAdditiveAndRestartSafe(): void {
		$db = $this->createMock(IDatabase::class);
		$db->method('singleQuery')->willReturnOnConsecutiveCalls(null,self::EMAIL,null,self::REV,self::EMAIL,self::REV);
		$db->expects(self::exactly(2))->method('nonQuery')->with(self::callback(static fn($sql)=>str_starts_with($sql,'ALTER TABLE base3system_sysuser ADD COLUMN')));
		$m = new Base3SystemAccountLifecycleMigration002($db);
		$m->up();
		$m->up();
	}
	public function testUnexpectedExistingColumnFailsClosed(): void {
		$db = $this->createMock(IDatabase::class);
		$db->method('singleQuery')->willReturn(['data_type'=>'varchar','column_type'=>'varchar(20)','nullable'=>'YES','default_value'=>null]);
		$db->expects(self::never())->method('nonQuery');
		$this->expectException(MigrationException::class);
		(new Base3SystemAccountLifecycleMigration002($db))->up();
	}
}
