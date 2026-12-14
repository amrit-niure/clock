<?php

namespace KimaiPlugin\FrontendAuthBundle\Service;

use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * When people work: a repeating week (e.g. Monday to Friday, 09:00 to 17:00, one or more blocks a day) and
 * exceptions for single dates (a day off, or other hours). Times are wall-clock times in the person's own timezone.
 *
 * Who may see and change them:
 * - every signed-in user sees everyone's hours, so anyone can tell who is working when
 * - only the person themselves changes theirs, and those with Kimai's "edit" on that user (admins); team leads
 *   do not, unless their role was given edit_other_profile
 */
final class WorkHoursService
{
    public const WEEKDAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
    public const MAX_BLOCKS = 6;
    public const MAX_NOTE = 255;

    public function __construct(private readonly Security $security)
    {
    }

    /** Everyone's hours are visible to everyone; only system accounts are left out (except to themselves). */
    public function canView(User $me, User $user): bool
    {
        return $me->getId() === $user->getId() || !$user->isSystemAccount();
    }

    public function canEdit(User $me, User $user): bool
    {
        return $me->getId() === $user->getId() || $this->security->isGranted('edit', $user);
    }

    /**
     * A week from the request: every weekday, each with its blocks (none for a day off).
     *
     * @return array<string, list<array{start: string, end: string}>>
     * @throws \InvalidArgumentException with a message for the user
     */
    public function parseWeek(mixed $input): array
    {
        if (!\is_array($input)) {
            throw new \InvalidArgumentException('Send the week as an object with one list of times per weekday.');
        }
        foreach (array_keys($input) as $key) {
            if (!\in_array($key, self::WEEKDAYS, true)) {
                throw new \InvalidArgumentException(\sprintf('Unknown weekday "%s".', $key));
            }
        }
        $week = [];
        foreach (self::WEEKDAYS as $weekday) {
            $week[$weekday] = $this->parseBlocks($input[$weekday] ?? [], ucfirst($weekday));
        }

        return $week;
    }

    /**
     * Time blocks like [{"start": "09:00", "end": "12:30"}], sorted, not overlapping. "24:00" may end a block.
     *
     * @return list<array{start: string, end: string}>
     * @throws \InvalidArgumentException with a message for the user
     */
    public function parseBlocks(mixed $input, string $label): array
    {
        if (!\is_array($input) || !array_is_list($input)) {
            throw new \InvalidArgumentException($label . ': send a list of times.');
        }
        if (\count($input) > self::MAX_BLOCKS) {
            throw new \InvalidArgumentException(\sprintf('%s: at most %d time blocks a day.', $label, self::MAX_BLOCKS));
        }
        $blocks = [];
        foreach ($input as $block) {
            if (!\is_array($block)) {
                throw new \InvalidArgumentException($label . ': each time needs a start and an end.');
            }
            $start = $this->minutes($block['start'] ?? null);
            $end = $this->minutes($block['end'] ?? null);
            if ($start === null || $end === null || $start >= 1440) {
                throw new \InvalidArgumentException($label . ': write times like 09:00 or 17:30.');
            }
            if ($end <= $start) {
                throw new \InvalidArgumentException($label . ': each end time must be after its start. For work past midnight, end the day at 24:00 and start the next at 00:00.');
            }
            $blocks[] = [$start, $end];
        }
        usort($blocks, fn (array $a, array $b) => $a[0] <=> $b[0]);
        for ($i = 1; $i < \count($blocks); $i++) {
            if ($blocks[$i][0] < $blocks[$i - 1][1]) {
                throw new \InvalidArgumentException($label . ': the times overlap.');
            }
        }

        return array_map(fn (array $b) => ['start' => $this->clock($b[0]), 'end' => $this->clock($b[1])], $blocks);
    }

    /**
     * @throws \InvalidArgumentException with a message for the user
     */
    public function parseNote(mixed $input): ?string
    {
        if ($input === null) {
            return null;
        }
        if (!\is_string($input)) {
            throw new \InvalidArgumentException('The note must be text.');
        }
        $note = trim($input);
        if (mb_strlen($note) > self::MAX_NOTE) {
            throw new \InvalidArgumentException(\sprintf('The note can have at most %d characters.', self::MAX_NOTE));
        }

        return $note === '' ? null : $note;
    }

    /**
     * A date like "2026-12-24", or null when it is not one.
     */
    public function parseDate(mixed $input): ?\DateTimeImmutable
    {
        if (!\is_string($input) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $input) !== 1) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $input, new \DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $input) {
            return null;
        }

        return $date;
    }

    /**
     * One day as it applies to someone: the exception on that date, otherwise their usual week.
     *
     * @param array<string, list<array{start: string, end: string}>>|null $week null when no week is set
     * @param array{working: bool, blocks: list<array{start: string, end: string}>, note: string|null}|null $exception
     * @return array{date: string, working: bool, blocks: list<array{start: string, end: string}>, note: string|null, exception: bool}
     */
    public function resolveDay(\DateTimeImmutable $date, ?array $week, ?array $exception): array
    {
        if ($exception !== null) {
            $blocks = $exception['working'] ? $exception['blocks'] : [];

            return ['date' => $date->format('Y-m-d'), 'working' => $exception['working'], 'blocks' => $blocks, 'note' => $exception['note'], 'exception' => true];
        }
        $blocks = $week[strtolower($date->format('l'))] ?? [];

        return ['date' => $date->format('Y-m-d'), 'working' => $blocks !== [], 'blocks' => $blocks, 'note' => null, 'exception' => false];
    }

    /**
     * Seconds of work in these blocks.
     *
     * @param list<array{start: string, end: string}> $blocks
     */
    public function seconds(array $blocks): int
    {
        $total = 0;
        foreach ($blocks as $block) {
            $total += (($this->minutes($block['end']) ?? 0) - ($this->minutes($block['start']) ?? 0)) * 60;
        }

        return $total;
    }

    /** "09:30" -> 570; "24:00" -> 1440; null when it is not a time. */
    private function minutes(mixed $time): ?int
    {
        if (!\is_string($time) || preg_match('/^(\d{1,2}):(\d{2})$/', trim($time), $m) !== 1) {
            return null;
        }
        $hours = (int) $m[1];
        $minutes = (int) $m[2];
        if ($minutes > 59 || $hours > 24 || ($hours === 24 && $minutes !== 0)) {
            return null;
        }

        return $hours * 60 + $minutes;
    }

    private function clock(int $minutes): string
    {
        return \sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }
}
