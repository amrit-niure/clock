<?php

namespace KimaiPlugin\FrontendAuthBundle\Service;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\DBAL\Connection;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Builds a report for a Darwin calendar day from actual intervals and local work schedules. */
final class TeamsDailyReport
{
    public function __construct(
        private readonly Connection $db,
        private readonly UserRepository $users,
        private readonly WorkHoursStore $store,
        private readonly WorkHoursService $workHours,
        private readonly HttpClientInterface $http,
    ) {
    }

    /** @return list<array{name: string, expected: ?int, actual: int, running: bool}> */
    public function build(\DateTimeImmutable $day): array
    {
        $darwin = new \DateTimeZone('Australia/Darwin');
        $utc = new \DateTimeZone('UTC');
        $start = new \DateTimeImmutable($day->format('Y-m-d') . ' 00:00:00', $darwin);
        $end = $start->modify('+1 day');
        $people = array_values(array_filter($this->users->findBy(['enabled' => true]), static fn ($u) => $u instanceof User && !$u->isSystemAccount()));
        $ids = array_map(static fn (User $u) => (int) $u->getId(), $people);
        $weeks = $this->store->findWeeks($ids);
        // The largest timezone difference from Darwin is less than two days.
        $first = $start->modify('-2 days')->format('Y-m-d');
        $last = $end->modify('+2 days')->format('Y-m-d');
        $exceptions = [];
        foreach ($this->store->findExceptions($ids, $first, $last) as $row) {
            $exceptions[$row['userId']][$row['date']] = $row;
        }
        $timesheets = $this->db->fetchAllAssociative(
            'SELECT `user`, start_time, end_time, duration FROM kimai2_timesheet WHERE start_time < ? AND (end_time IS NULL OR end_time > ?)',
            [$end->setTimezone($utc)->format('Y-m-d H:i:s'), $start->setTimezone($utc)->format('Y-m-d H:i:s')]
        );
        $actual = [];
        $running = [];
        foreach ($timesheets as $entry) {
            $begin = new \DateTimeImmutable((string) $entry['start_time'], $utc);
            $finish = $entry['end_time'] === null ? min($end->getTimestamp(), time()) : (new \DateTimeImmutable((string) $entry['end_time'], $utc))->getTimestamp();
            $length = $finish - $begin->getTimestamp();
            $overlap = self::overlap($begin->getTimestamp(), $finish, $start->getTimestamp(), $end->getTimestamp());
            if ($length <= 0 || $overlap <= 0) {
                continue;
            }
            $id = (int) $entry['user'];
            // Kimai stores the total after breaks; apportion that total when an entry crosses midnight.
            $seconds = $entry['end_time'] === null || $entry['duration'] === null ? $overlap : (int) round($overlap * (int) $entry['duration'] / $length);
            $actual[$id] = ($actual[$id] ?? 0) + $seconds;
            $running[$id] = ($running[$id] ?? false) || $entry['end_time'] === null;
        }
        $report = [];
        foreach ($people as $user) {
            $id = (int) $user->getId();
            $expected = $this->expectedSeconds($start, $end, new \DateTimeZone($user->getTimezone()), $weeks[$id] ?? null, $exceptions[$id] ?? []);
            $report[] = ['name' => $user->getDisplayName(), 'expected' => $expected, 'actual' => $actual[$id] ?? 0, 'running' => $running[$id] ?? false];
        }
        usort($report, static fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));

        return $report;
    }

    public static function overlap(int $from, int $to, int $start, int $end): int
    {
        return max(0, min($to, $end) - max($from, $start));
    }

    /** @param array<string, list<array{start: string, end: string}>>|null $week
     *  @param array<string, array{working: bool, blocks: array, note: ?string}> $exceptions
     */
    public function expectedSeconds(\DateTimeImmutable $start, \DateTimeImmutable $end, \DateTimeZone $zone, ?array $week, array $exceptions): ?int
    {
        $expected = $week === null ? null : 0;
        $first = $start->setTimezone($zone)->setTime(0, 0);
        $last = $end->setTimezone($zone)->setTime(0, 0);
        for ($date = $first; $date <= $last; $date = $date->modify('+1 day')) {
            $dayKey = $date->format('Y-m-d');
            $exception = $exceptions[$dayKey] ?? null;
            $localDayOverlap = self::overlap($date->getTimestamp(), $date->modify('+1 day')->getTimestamp(), $start->getTimestamp(), $end->getTimestamp());
            if ($week === null && $exception === null && $localDayOverlap > 0) {
                return null;
            }
            if ($exception !== null && $expected === null && $localDayOverlap > 0) {
                $expected = 0;
            }
            if ($expected === null) {
                continue;
            }
            $resolved = $this->workHours->resolveDay($date, $week, $exception);
            foreach ($resolved['blocks'] as $block) {
                $from = new \DateTimeImmutable($dayKey . ' ' . $block['start'], $zone);
                $to = $block['end'] === '24:00' ? $date->modify('+1 day') : new \DateTimeImmutable($dayKey . ' ' . $block['end'], $zone);
                $expected += self::overlap($from->getTimestamp(), $to->getTimestamp(), $start->getTimestamp(), $end->getTimestamp());
            }
        }

        return $expected;
    }

    /** @param list<array{name: string, expected: ?int, actual: int, running: bool}> $rows */
    public function card(\DateTimeImmutable $day, array $rows): array
    {
        $body = [['type' => 'TextBlock', 'text' => 'Daily work report — ' . $day->format('j M Y'), 'weight' => 'Bolder', 'size' => 'Medium', 'wrap' => true],
            ['type' => 'TextBlock', 'text' => 'Reporting day: Australia/Darwin', 'isSubtle' => true, 'wrap' => true]];
        foreach ($rows as $row) {
            $expected = $row['expected'];
            $status = $expected === null ? 'schedule not set' : ($expected === 0 ? 'day off' : ($row['actual'] === 0 ? 'NO TIME LOGGED' : ($row['actual'] < $expected ? self::hours($expected - $row['actual']) . ' short' : 'complete')));
            $line = $row['name'] . ': ' . self::hours($row['actual']) . ' logged / ' . ($expected === null ? 'schedule not set' : self::hours($expected) . ' scheduled') . ' — ' . $status;
            if ($row['running']) {
                $line .= ' (timer still running)';
            }
            $body[] = ['type' => 'TextBlock', 'text' => $line, 'wrap' => true];
        }

        return ['type' => 'message', 'attachments' => [['contentType' => 'application/vnd.microsoft.card.adaptive', 'content' => ['$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json', 'type' => 'AdaptiveCard', 'version' => '1.4', 'body' => $body]]]];
    }

    public function send(string $url, array $card): void
    {
        if (!str_starts_with($url, 'https://')) {
            throw new \InvalidArgumentException('The Teams workflow URL must use HTTPS.');
        }
        // Do not include the webhook URL or response body in logs: the URL is a credential.
        try {
            $response = $this->http->request('POST', $url, ['json' => $card, 'timeout' => 20, 'max_redirects' => 0]);
            $status = $response->getStatusCode();
        } catch (\Throwable) {
            throw new \RuntimeException('Teams workflow request failed.');
        }
        if ($status < 200 || $status >= 300) {
            throw new \RuntimeException('Teams workflow returned HTTP ' . $status . '.');
        }
    }

    private static function hours(int $seconds): string
    {
        $minutes = (int) round($seconds / 60);
        return sprintf('%dh %02dm', intdiv($minutes, 60), $minutes % 60);
    }
}
