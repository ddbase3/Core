<?php declare(strict_types=1);

namespace Base3\Core\Test\Migration;

use Base3\Core\Migration\Base3System\Base3SystemInitialPasswordMigration004;
use Base3\CoreFoundation\Database\Api\IDatabase;
use Base3\CoreFoundation\Migration\Exception\MigrationException;
use PHPUnit\Framework\TestCase;

final class Base3SystemInitialPasswordMigrationTest extends TestCase {

	public function testAdditiveAndRepeatable(): void {
		$db = $this->createMock(IDatabase::class);
		$column = ['data_type'=>'tinyint','nullable'=>'NO','default_value'=>'0'];
		$db->method('singleQuery')->willReturnOnConsecutiveCalls(null,$column,$column);
		$db->expects(self::once())->method('nonQuery')->with('ALTER TABLE base3system_sysuser ADD COLUMN password_change_required TINYINT UNSIGNED NOT NULL DEFAULT 0');
		$m = new Base3SystemInitialPasswordMigration004($db);
		$m->up(); $m->up();
	}

	public function testUnexpectedExistingColumnIsNotOverwritten(): void {
		$db = $this->createMock(IDatabase::class);
		$db->method('singleQuery')->willReturn(['data_type'=>'text','nullable'=>'YES','default_value'=>null]);
		$db->expects(self::never())->method('nonQuery');
		$this->expectException(MigrationException::class);
		(new Base3SystemInitialPasswordMigration004($db))->up();
	}
}
