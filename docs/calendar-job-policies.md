# Calendar execution policies

Core supplies three additional policies through the existing IJobExecutionPolicy discovery. Define them using the standard policy/data structure. No new worker, registry, route, settings backend or migration is required. Each selected local civil date is eligible from the configured time until midnight. State is written through IStateStore by markRun only when the job reports successful completion (as for DailyAfterTimeJobPolicy). Repeated evaluations before successful completion do not consume the date. Jobs and optional instance IDs have independent markers. The configured PHP/server timezone determines the calendar and time, including daylight-saving changes. Missed dates are not replayed on an unselected day. A repeated local hour does not permit a second successful run on that date.

## Weekly

```php
['policy' => 'weeklyjobpolicy', 'data' => [
	'weekdays' => [1, 3, 5],
	'time' => '10:00'
]]
```

Monday, Wednesday and Friday, at or after 10:00. ISO weekdays are 1 (Monday) through 7 (Sunday). At least one distinct weekday is required.

## Monthly

```php
['policy' => 'monthlyjobpolicy', 'data' => [
	'months' => [1, 4, 7, 10],
	'day' => 1,
	'time' => '09:00'
]]
```

Quarterly on January 1, April 1, July 1 and October 1. Select all 12 months for every month. Months are integers 1 through 12 and must be distinct. Day is an integer 1 through 31. Combinations in which none of the selected months can contain the day are invalid; absent dates in other selected months are skipped, not moved into the next month.

## Yearly

```php
['policy' => 'yearlyjobpolicy', 'data' => [
	'month' => 2,
	'day' => 29,
	'time' => '12:00'
]]
```

February 29 at or after noon in leap years only. A never-occurring date, such as April 31, is invalid. Use a valid Gregorian month/day pair; time always follows HH:MM (00:00 through 23:59).

The schemas advertise translated labels and descriptions, distinct enumerated arrays for weekdays/months, and an optional technical instance ID. The shared schema validator rejects malformed schedules. Mailings and the agent editor obtain the schema from the normal policy resolver; the multi-selection control returns actual integer lists. Existing policy definitions and their state markers are unchanged. Calendar policies mark the completion date, not the requested start date, consistent with the daily policy. Jobs crossing midnight should consider this when choosing schedules.

Run Core/test/Worker/CalendarJobPolicyTest.php and the existing ClassMap integration and MessageHub/ClientStack/MissionBay tests. Test at least one selected and unselected date, threshold time, no-success retry, completion, separate instances, skipped dates, quarter boundaries, invalid field values, leap years and both daylight-saving transitions.

Policy evaluation is not a lock. The existing worker lifecycle must serialize job execution; a policy does not supply independent concurrency control or exactly-once execution.
