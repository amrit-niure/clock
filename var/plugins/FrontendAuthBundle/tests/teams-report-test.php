<?php

require dirname(__DIR__, 4) . '/vendor/autoload.php';
require dirname(__DIR__) . '/Service/TeamsDailyReport.php';
require dirname(__DIR__) . '/Service/WorkHoursService.php';

use KimaiPlugin\FrontendAuthBundle\Service\TeamsDailyReport;
use KimaiPlugin\FrontendAuthBundle\Service\WorkHoursService;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

function expect($actual, $expected, string $message): void
{
    if ($actual !== $expected) {
        throw new RuntimeException($message . ': ' . var_export($actual, true));
    }
}

$darwin = new DateTimeZone('Australia/Darwin');
$start = new DateTimeImmutable('2026-03-29 00:00:00', $darwin);
$end = $start->modify('+1 day');
// An entry crossing the Darwin boundary contributes only the part in the report day.
$from = new DateTimeImmutable('2026-03-28 23:00:00', $darwin);
$to = new DateTimeImmutable('2026-03-29 01:30:00', $darwin);
expect(TeamsDailyReport::overlap($from->getTimestamp(), $to->getTimestamp(), $start->getTimestamp(), $end->getTimestamp()), 5400, 'midnight overlap');
// The London spring-forward day contains an hour less elapsed time.
$london = new DateTimeZone('Europe/London');
$from = new DateTimeImmutable('2026-03-29 00:30:00', $london);
$to = new DateTimeImmutable('2026-03-29 03:30:00', $london);
expect(TeamsDailyReport::overlap($from->getTimestamp(), $to->getTimestamp(), $from->getTimestamp(), $to->getTimestamp()), 7200, 'daylight saving elapsed time');

$report = (new ReflectionClass(TeamsDailyReport::class))->newInstanceWithoutConstructor();
$workHours = (new ReflectionClass(WorkHoursService::class))->newInstanceWithoutConstructor();
(new ReflectionProperty(TeamsDailyReport::class, 'workHours'))->setValue($report, $workHours);
$week = ['sunday' => [['start' => '00:30', 'end' => '03:30']]];
expect($report->expectedSeconds($start, $end, $london, $week, []), 7200, 'scheduled time across DST');
$off = ['2026-03-29' => ['working' => false, 'blocks' => [], 'note' => 'Leave']];
expect($report->expectedSeconds($start, $end, $london, $week, $off), 0, 'exception replaces usual hours');
expect($report->expectedSeconds($start, $end, $london, null, []), null, 'missing week');
$extra = [
    '2026-03-28' => ['working' => false, 'blocks' => [], 'note' => null],
    '2026-03-29' => ['working' => true, 'blocks' => [['start' => '04:00', 'end' => '06:00']], 'note' => null],
];
expect($report->expectedSeconds($start, $end, $london, null, $extra), 7200, 'exception without a week');
unset($extra['2026-03-28']);
expect($report->expectedSeconds($start, $end, $london, null, $extra), null, 'partial exception does not imply a complete schedule');
$darwinDay = new DateTimeImmutable('2026-01-06 00:00:00', $darwin);
$darwinEnd = $darwinDay->modify('+1 day');
$londonWeek = ['monday' => [['start' => '09:00', 'end' => '17:00']]];
expect($report->expectedSeconds($darwinDay, $darwinEnd, $london, $londonWeek, []), 9000, 'schedule crossing Darwin midnight');
$unrelated = ['2026-01-04' => ['working' => false, 'blocks' => [], 'note' => null]];
expect($report->expectedSeconds($darwinDay, $darwinEnd, $london, null, $unrelated), null, 'unrelated exception does not create schedule');
$card = $report->card($start, [
    ['name' => 'Missing', 'expected' => 28800, 'actual' => 0, 'running' => false],
    ['name' => 'Off', 'expected' => 0, 'actual' => 0, 'running' => false],
    ['name' => 'Unknown', 'expected' => null, 'actual' => 0, 'running' => false],
    ['name' => 'Running', 'expected' => 28800, 'actual' => 25200, 'running' => true],
]);
$lines = array_column($card['attachments'][0]['content']['body'], 'text');
expect(str_contains($lines[2], 'NO TIME LOGGED'), true, 'missing scheduled time');
expect(str_contains($lines[3], 'day off'), true, 'day off');
expect(str_contains($lines[4], 'schedule not set'), true, 'unknown schedule');
expect(str_contains($lines[5], '1h 00m short') && str_contains($lines[5], 'timer still running'), true, 'short running timer');
$client = new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
    expect($method, 'POST', 'webhook method');
    expect($url, 'https://example.invalid/workflow', 'webhook destination');
    expect(json_decode($options['body'], true)['type'], 'message', 'webhook payload');
    return new MockResponse('', ['http_code' => 202]);
});
(new ReflectionProperty(TeamsDailyReport::class, 'http'))->setValue($report, $client);
$report->send('https://example.invalid/workflow', $card);
try {
    $report->send('http://example.invalid/workflow', $card);
    throw new RuntimeException('Insecure URL accepted');
} catch (InvalidArgumentException) {
    // Expected.
}
echo "Teams report tests passed.\n";
