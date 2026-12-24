<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of BASE3 Framework.
 *
 * BASE3 Framework is a lightweight, modular PHP framework for scalable
 * and maintainable web applications. Built for extensibility,
 * performance, and modern development, it can run standalone or
 * integrate as a subsystem within a host system.
 *
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0-or-later
 * https://www.gnu.org/licenses/gpl-3.0.en.html
 *
 * https://base3.de
 * https://github.com/ddbase3/Base3Framework
 **********************************************************************/

namespace Base3\Core\Test\Worker;

use Base3\Core\Worker\Policy\Timing\MonthlyJobPolicy;
use Base3\Core\Worker\Policy\Timing\WeeklyJobPolicy;
use Base3\Core\Worker\Policy\Timing\YearlyJobPolicy;
use Base3\CoreFoundation\Api\IClassMap;
use Base3\CoreFoundation\State\Api\IStateStore;
use Base3\CoreFoundation\Translation\Api\ITranslation;
use Base3\CoreFoundation\Util\Schema\JsonSchemaValidator;
use Base3\CoreFoundation\Worker\Api\IJobExecutionPolicy;
use Base3\CoreFoundation\Worker\Base\AbstractCalendarJobPolicy;
use Base3\CoreFoundation\Worker\Policy\JobExecutionPolicyResolver;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class CalendarJobPolicyTest extends TestCase {

	private array $records = [];
	private IStateStore $state;
	private ITranslation $translation;

	protected function setUp(): void {
		$this->state = $this->createStub(IStateStore::class);
		$this->state->method('get')->willReturnCallback(fn($key, $default = null) => $this->records[$key] ?? $default);
		$this->state->method('set')->willReturnCallback(function($key, $value) { $this->records[$key] = $value; });
		$root = dirname(__DIR__, 3);
		$this->translation = $this->createStub(ITranslation::class);
		$this->translation->method('translate')->willReturnCallback(static function($set,$section,$key) use ($root): string {
			$module = $section === 'calendar_policies' ? 'Core' : 'CoreFoundation';
			$lang = parse_ini_file($root . '/' . $module . '/lang/' . $set . '/de.ini', true);
			return $lang[$section][$key];
		});
	}

	private function at(string $date): DateTimeImmutable {
		return new DateTimeImmutable($date, new DateTimeZone('Europe/Berlin'));
	}

	private function due(AbstractCalendarJobPolicy $policy, string $date, string $job = 'testjob'): bool {
		return (new ReflectionMethod(AbstractCalendarJobPolicy::class, 'shouldRunAt'))->invoke($policy, $job, $this->at($date));
	}

	private function mark(AbstractCalendarJobPolicy $policy, string $date, string $job = 'testjob'): void {
		(new ReflectionMethod(AbstractCalendarJobPolicy::class, 'markRunAt'))->invoke($policy, $job, $this->at($date));
	}

	public function testWeeklySelectedDaysTimeAndIndependentSuccessfulRunMarkers(): void {
		$policy = new WeeklyJobPolicy($this->state, $this->translation);
		$policy->setData(['weekdays'=>[1,5], 'time'=>'10:00', 'id'=>'weekly-a']);
		self::assertFalse($this->due($policy,'2026-01-05 09:59:59')); // Monday
		self::assertFalse($this->due($policy,'2026-01-06 15:00:00')); // Tuesday
		self::assertTrue($this->due($policy,'2026-01-05 10:00:00'));
		self::assertTrue($this->due($policy,'2026-01-05 10:10:00')); // no successful completion recorded yet
		self::assertSame([], $this->records);
		$this->mark($policy,'2026-01-05 10:11:00');
		self::assertFalse($this->due($policy,'2026-01-05 23:59:59'));
		self::assertTrue($this->due($policy,'2026-01-05 15:00:00','otherjob'));
		$policy->setData(['weekdays'=>[1,5], 'time'=>'10:00', 'id'=>'weekly-b']);
		self::assertTrue($this->due($policy,'2026-01-05 15:00:00'));
		$policy->setData(['weekdays'=>[1,5], 'time'=>'10:00', 'id'=>'weekly-a']);
		self::assertTrue($this->due($policy,'2026-01-09 16:00:00')); // Friday same week
		self::assertTrue($this->due($policy,'2026-01-12 11:00:00')); // following Monday
		self::assertFalse($this->due($policy,'2026-01-04 15:00:00')); // no backdated execution
	}

	public function testQuarterlyMonthsAndMissingMonthlyDates(): void {
		$policy = new MonthlyJobPolicy($this->state, $this->translation);
		$policy->setData(['months'=>[1,4,7,10], 'day'=>1, 'time'=>'08:00']);
		self::assertTrue($this->due($policy,'2026-01-01 08:00:00'));
		$this->mark($policy,'2026-01-01 08:05:00');
		self::assertFalse($this->due($policy,'2026-01-01 10:00:00'));
		self::assertFalse($this->due($policy,'2026-02-01 08:00:00'));
		self::assertFalse($this->due($policy,'2026-04-02 08:00:00'));
		self::assertTrue($this->due($policy,'2026-04-01 17:00:00'));
		$policy->setData(['months'=>[1,2,3], 'day'=>31, 'time'=>'08:00']);
		self::assertFalse($this->due($policy,'2026-02-28 17:00:00'));
		self::assertTrue($this->due($policy,'2026-03-31 08:00:00'));
		$policy->setData(['months'=>[2], 'day'=>31, 'time'=>'08:00']);
		self::assertFalse((new JsonSchemaValidator())->validate((object)['months'=>[2], 'day'=>31, 'time'=>'08:00'], $policy->getSchema())['valid']);
	}

	public function testYearlyLeapDayAndRepeatedLocalHour(): void {
		$year = new YearlyJobPolicy($this->state, $this->translation);
		$year->setData(['month'=>2, 'day'=>29, 'time'=>'12:00']);
		self::assertFalse($this->due($year,'2027-02-28 20:00:00'));
		self::assertFalse($this->due($year,'2028-02-29 11:59:00'));
		self::assertTrue($this->due($year,'2028-02-29 12:00:00'));
		$this->mark($year,'2028-02-29 12:01:00');
		self::assertFalse($this->due($year,'2028-02-29 15:00:00'));
		self::assertTrue($this->due($year,'2032-02-29 12:00:00'));
		$weekly = new WeeklyJobPolicy($this->state, $this->translation);
		$weekly->setData(['weekdays'=>[7], 'time'=>'02:30']);
		self::assertTrue($this->due($weekly,'2026-03-29 03:00:00')); // spring clock change
		self::assertTrue($this->due($weekly,'2026-10-25T02:30:00+02:00'));
		$this->mark($weekly,'2026-10-25T02:30:00+02:00');
		self::assertFalse($this->due($weekly,'2026-10-25T02:30:00+01:00')); // repeated autumn hour
	}

	public function testInvalidSettingsFailClosedAndDiscoveryUsesLocalizedSchemaTitle(): void {
		$weekly = new WeeklyJobPolicy($this->state, $this->translation);
		$monthly = new MonthlyJobPolicy($this->state, $this->translation);
		$yearly = new YearlyJobPolicy($this->state, $this->translation);
		$classes = $this->createStub(IClassMap::class);
		$classes->method('getInstancesByInterface')->willReturn([$weekly,$monthly,$yearly]);
		$classes->method('getInstanceByInterfaceName')->willReturnCallback(static fn($interface,$name) => [
			'weeklyjobpolicy'=>$weekly,'monthlyjobpolicy'=>$monthly,'yearlyjobpolicy'=>$yearly
		][$name] ?? null);
		$resolver = new JobExecutionPolicyResolver($classes);
		$options = $resolver->options();
		self::assertSame('Wöchentlich', $options['weeklyjobpolicy']['label']);
		self::assertSame('Monatlich', $options['monthlyjobpolicy']['label']);
		self::assertSame('Jährlich', $options['yearlyjobpolicy']['label']);
		self::assertSame('Montag', $options['weeklyjobpolicy']['schema']['properties']['weekdays']['items']['enumNames'][0]);
		$definition = ['policy'=>'weeklyjobpolicy','data'=>['weekdays'=>[1,5],'time'=>'10:00']];
		$isolated = $resolver->isolated($definition, 'mailing');
		self::assertArrayHasKey('id', $isolated['data']);
		self::assertSame($weekly, $resolver->resolve($isolated));
		self::assertTrue($this->due($weekly,'2026-01-05 10:00:00'));
		foreach ([['weekdays'=>[]],['weekdays'=>[1,1]],['weekdays'=>[0]],['weekdays'=>['1']],['time'=>'24:00'],['time'=>'9:00']] as $invalid) {
			$weekly->setData(array_replace($definition['data'], $invalid));
			self::assertFalse($this->due($weekly,'2026-01-05 15:00:00'));
		}
		self::assertSame([], $this->records);
	}

	public function testAllLanguageCatalogsParseWithNormalIniScanner(): void {
		$root = dirname(__DIR__, 3);
		foreach (['Core'=>'calendar_policies','CoreFoundation'=>'calendar_common'] as $module=>$section) {
			$files = glob($root . '/' . $module . '/lang/WorkerPolicy/*.ini');
			self::assertCount(12, $files);
			$reference = parse_ini_file($root . '/' . $module . '/lang/WorkerPolicy/en.ini', true)[$section];
			foreach ($files as $file) {
				$labels = parse_ini_file($file, true);
				self::assertIsArray($labels, $file);
				self::assertSame(array_keys($reference), array_keys($labels[$section]), $file);
				foreach ($labels[$section] as $value) self::assertNotSame('', $value);
			}
		}
	}
}
