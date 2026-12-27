<?php declare(strict_types=1);

namespace Base3\Core\Test\Migration;

use Base3\Core\Migration\Base3System\Base3SystemAccountMigrationProvider;
use Base3\Core\Migration\Base3System\Base3SystemPasswordAlgorithmMigration001;
use Base3\Core\Usermanager\Base3System\Base3SystemUsermanager;
use Base3\CoreFoundation\Api\IContainer;
use Base3\CoreFoundation\Database\Api\IDatabase;
use Base3\CoreFoundation\Migration\Exception\MigrationException;
use Base3\CoreFoundation\Usermanager\Api\IUsermanager;
use PHPUnit\Framework\TestCase;

final class Base3SystemAccountMigrationTest extends TestCase {

	private const PASSWORD = ['data_type' => 'varchar', 'maximum_length' => '255', 'nullable' => 'NO',
		'collation_name' => 'utf8mb4_unicode_ci', 'default_value' => null];
	private const ALGORITHM = ['data_type' => 'varchar', 'maximum_length' => '32', 'nullable' => 'NO',
		'collation_name' => 'ascii_bin', 'default_value' => "'md5'"];

	public function testOnlyNativeBackendActivatesMigration(): void {
		foreach ([null, $this->createStub(IUsermanager::class)] as $host) {
			$c = $this->createMock(IContainer::class);
			$c->expects(self::exactly(2))->method('get')->with(IUsermanager::class)->willReturn($host);
			$provider = new Base3SystemAccountMigrationProvider($c);
			self::assertFalse($provider->isActive());
			self::assertSame([], $provider->getMigrations());
		}
		$c = $this->createStub(IContainer::class);
		$db = $this->createStub(IDatabase::class);
		$native = $this->createStub(Base3SystemUsermanager::class);
		$c->method('get')->willReturnCallback(static fn(string $id) => match ($id) {
			IUsermanager::class => $native, IDatabase::class => $db, default => null
		});
		$provider = new Base3SystemAccountMigrationProvider($c);
		self::assertTrue($provider->isActive());
		self::assertInstanceOf(Base3SystemPasswordAlgorithmMigration001::class, $provider->getMigrations()[0]);
		self::assertInstanceOf(\Base3\Core\Migration\Base3System\Base3SystemAccountLifecycleMigration002::class, $provider->getMigrations()[1]);
	}

	public function testAdditiveSchemaChangePreservesExistingPasswordColumnAndRows(): void {
		$db = $this->createMock(IDatabase::class);
		$db->expects(self::exactly(3))->method('singleQuery')->willReturnOnConsecutiveCalls(self::PASSWORD, null, self::ALGORITHM);
		$db->expects(self::once())->method('nonQuery')->with(self::callback(static fn(string $sql): bool =>
			str_contains($sql, 'ADD COLUMN `password_algorithm`') && str_contains($sql, "DEFAULT 'md5'")
			&& !str_contains($sql, 'MODIFY') && !str_contains($sql, 'UPDATE')));
		(new Base3SystemPasswordAlgorithmMigration001($db))->up();
	}

	public function testConfirmedExistingColumnIsSafeAfterInterruptedHistoryWrite(): void {
		$db = $this->createMock(IDatabase::class);
		$db->expects(self::exactly(2))->method('singleQuery')->willReturnOnConsecutiveCalls(self::PASSWORD, self::ALGORITHM);
		$db->expects(self::never())->method('nonQuery');
		(new Base3SystemPasswordAlgorithmMigration001($db))->up();
	}

	public function testUnexpectedExistingColumnNeverOverwritten(): void {
		$db = $this->createMock(IDatabase::class);
		$db->expects(self::exactly(2))->method('singleQuery')->willReturnOnConsecutiveCalls(self::PASSWORD,
			array_replace(self::ALGORITHM, ['default_value' => 'unknown']));
		$db->expects(self::never())->method('nonQuery');
		$this->expectException(MigrationException::class);
		(new Base3SystemPasswordAlgorithmMigration001($db))->up();
	}

	public function testInsufficientExistingHashColumnRequiresExplicitSchemaCorrection(): void {
		$db = $this->createMock(IDatabase::class);
		$db->expects(self::once())->method('singleQuery')->willReturn(array_replace(self::PASSWORD, ['maximum_length' => 32]));
		$db->expects(self::never())->method('nonQuery');
		$this->expectException(MigrationException::class);
		(new Base3SystemPasswordAlgorithmMigration001($db))->up();
	}
}
