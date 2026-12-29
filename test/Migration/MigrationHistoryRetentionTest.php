<?php declare(strict_types=1);

namespace Base3\Core\Test\Migration;

use Base3\Core\Migration\Database\DatabaseMigrationRepository;
use Base3\Core\Migration\Database\DatabaseMigrationRunner;
use Base3\CoreFoundation\Api\IClassMap;
use Base3\CoreFoundation\Database\Api\IDatabase;
use PHPUnit\Framework\TestCase;

final class MigrationHistoryRetentionTest extends TestCase {
	public function testAbsentProviderDoesNotDeleteMigrationHistory(): void {
		$database = $this->createMock(IDatabase::class);
		$database->method('withConnectionScope')->willReturnCallback(fn(callable $work) => $work());
		$database->method('connected')->willReturn(true);
		$database->method('isError')->willReturn(false);
		$database->method('escape')->willReturnArgument(0);
		$database->method('scalarQuery')->willReturn('1');
		$database->expects(self::once())->method('nonQuery')->with(self::stringContains('CREATE TABLE IF NOT EXISTS `base3_migrations`'));
		$map = $this->createStub(IClassMap::class);
		$map->method('getInstancesByInterface')->willReturn([]);
		$runner = new DatabaseMigrationRunner($map, $database);
		$runner->migrate();
		self::assertFalse(method_exists($runner,'forgetRemovedProviders'));
		self::assertFalse(method_exists(DatabaseMigrationRepository::class,'forgetProviders'));
	}
}
