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

namespace Base3\Core\Worker\Policy\Timing;

use Base3\CoreFoundation\Worker\Base\AbstractCalendarJobPolicy;
use DateTimeImmutable;

final class MonthlyJobPolicy extends AbstractCalendarJobPolicy {

	public static function getName(): string {
		return 'monthlyjobpolicy';
	}

	protected function matchesDate(DateTimeImmutable $date): bool {
		return in_array((int)$date->format('n'), $this->data['months'], true)
			&& (int)$date->format('j') === $this->data['day'];
	}

	public function getSchema(): array {
		return $this->calendarSchema($this->translation->translate('WorkerPolicy', 'calendar_policies', 'monthlyjobpolicy'), [
			'months' => $this->monthsField(), 'day' => $this->dayField()
		]) + $this->monthDayConstraint(true);
	}
}
