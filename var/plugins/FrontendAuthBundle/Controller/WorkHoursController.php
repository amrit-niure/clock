<?php

namespace KimaiPlugin\FrontendAuthBundle\Controller;

use App\Entity\Team;
use App\Entity\User;
use App\Repository\UserRepository;
use KimaiPlugin\FrontendAuthBundle\Service\WorkHoursService;
use KimaiPlugin\FrontendAuthBundle\Service\WorkHoursStore;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Work hours: when people work. A repeating week per person plus exceptions for single dates, and a team overview of
 * who works on which day. Kimai has nothing like it; the rules are in WorkHoursService.
 */
final class WorkHoursController
{
    private const MAX_DAYS = 42;

    public function __construct(
        private readonly Security $security,
        private readonly UserRepository $users,
        private readonly WorkHoursService $workHours,
        private readonly WorkHoursStore $store,
    ) {
    }

    /**
     * Every active user, with their hours on each day of a range.
     * Query: from (YYYY-MM-DD, default today in your timezone), days (1 to 42, default 7).
     */
    #[Route(path: '/api/frontend/work-hours', name: 'frontend_work_hours_overview', methods: ['GET'])]
    public function overview(Request $request): JsonResponse
    {
        $me = $this->security->getUser();
        if (!$me instanceof User) {
            return $this->error(Response::HTTP_UNAUTHORIZED, 'Not signed in.');
        }
        $from = $request->query->has('from') ? $this->workHours->parseDate($request->query->get('from')) : $this->today($me);
        if ($from === null) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'Send the start date as YYYY-MM-DD.');
        }
        $days = $request->query->getInt('days', 7);
        if ($days < 1 || $days > self::MAX_DAYS) {
            return $this->error(Response::HTTP_BAD_REQUEST, \sprintf('Ask for 1 to %d days.', self::MAX_DAYS));
        }
        $to = $from->modify('+' . ($days - 1) . ' days');

        $people = [];
        foreach ($this->users->findBy(['enabled' => true]) as $user) {
            if (!$user instanceof User) {
                continue;
            }
            if ($this->workHours->canView($me, $user)) {
                $people[(int) $user->getId()] = $user;
            }
        }

        $ids = array_keys($people);
        $weeks = $this->store->findWeeks($ids);
        $exceptions = [];
        foreach ($this->store->findExceptions($ids, $from->format('Y-m-d'), $to->format('Y-m-d')) as $row) {
            $exceptions[$row['userId']][$row['date']] = $row;
        }

        $rows = [];
        foreach ($people as $id => $user) {
            $week = $weeks[$id] ?? null;
            $list = [];
            for ($date = $from; $date <= $to; $date = $date->modify('+1 day')) {
                $list[] = $this->workHours->resolveDay($date, $week, $exceptions[$id][$date->format('Y-m-d')] ?? null);
            }
            $rows[] = $this->person($me, $user) + ['hasWeek' => $week !== null, 'week' => $week, 'days' => $list];
        }
        // you first, then by name
        usort($rows, fn (array $a, array $b) => [$b['me'], mb_strtolower($a['name'])] <=> [$a['me'], mb_strtolower($b['name'])]);

        return new JsonResponse([
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
            'today' => $this->today($me)->format('Y-m-d'),
            'people' => $rows,
        ]);
    }

    /**
     * One person's usual week and their exceptions.
     * Query: from and to (YYYY-MM-DD) for the exceptions, default from 30 days ago, for about a year ahead.
     */
    #[Route(path: '/api/frontend/work-hours/users/{id}', name: 'frontend_work_hours_user', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function user(int $id, Request $request): JsonResponse
    {
        [$me, $user, $error] = $this->load($id, false);
        if ($error !== null) {
            return $error;
        }
        $from = $request->query->has('from') ? $this->workHours->parseDate($request->query->get('from')) : $this->today($user)->modify('-30 days');
        $to = $request->query->has('to') ? $this->workHours->parseDate($request->query->get('to')) : $from?->modify('+430 days');
        if ($from === null || $to === null || $to < $from) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'Send the dates as YYYY-MM-DD, "to" not before "from".');
        }
        $week = $this->store->findWeeks([$id])[$id] ?? null;
        $exceptions = array_map(fn (array $row) => [
            'date' => $row['date'],
            'working' => $row['working'],
            'blocks' => $row['working'] ? $row['blocks'] : [],
            'note' => $row['note'],
        ], $this->store->findExceptions([$id], $from->format('Y-m-d'), $to->format('Y-m-d')));

        return new JsonResponse($this->person($me, $user) + [
            'today' => $this->today($user)->format('Y-m-d'),
            'hasWeek' => $week !== null,
            'week' => $week ?? $this->emptyWeek(),
            'exceptions' => $exceptions,
        ]);
    }

    /** Body: {"week": {"monday": [{"start": "09:00", "end": "17:00"}], ...}}; null clears it. */
    #[Route(path: '/api/frontend/work-hours/users/{id}/week', name: 'frontend_work_hours_week', methods: ['PUT'], requirements: ['id' => '\d+'])]
    public function saveWeek(int $id, Request $request): JsonResponse
    {
        [$me, , $error] = $this->load($id, true);
        if ($error !== null) {
            return $error;
        }
        $body = $this->body($request);
        if ($body === null || !\array_key_exists('week', $body)) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'Send {"week": {...}}.');
        }
        if ($body['week'] === null) {
            $this->store->deleteWeek($id);

            return new JsonResponse(null, Response::HTTP_NO_CONTENT);
        }
        try {
            $week = $this->workHours->parseWeek($body['week']);
        } catch (\InvalidArgumentException $e) {
            return $this->error(Response::HTTP_BAD_REQUEST, $e->getMessage());
        }
        $this->store->saveWeek($id, $week, $me->getId());

        return new JsonResponse(['week' => $week]);
    }

    /** Body: {"working": false, "note": "Leave"} or {"working": true, "blocks": [{"start": "11:00", "end": "15:00"}], "note": null}. */
    #[Route(path: '/api/frontend/work-hours/users/{id}/exceptions/{date}', name: 'frontend_work_hours_exception_save', methods: ['PUT'], requirements: ['id' => '\d+'])]
    public function saveException(int $id, string $date, Request $request): JsonResponse
    {
        [$me, , $error] = $this->load($id, true);
        if ($error !== null) {
            return $error;
        }
        $day = $this->workHours->parseDate($date);
        if ($day === null) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'Send the date as YYYY-MM-DD.');
        }
        $body = $this->body($request);
        if ($body === null || !\is_bool($body['working'] ?? null)) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'Say whether the person works that day ("working": true or false).');
        }
        try {
            $blocks = $body['working'] ? $this->workHours->parseBlocks($body['blocks'] ?? [], 'Hours') : [];
            $note = $this->workHours->parseNote($body['note'] ?? null);
        } catch (\InvalidArgumentException $e) {
            return $this->error(Response::HTTP_BAD_REQUEST, $e->getMessage());
        }
        if ($body['working'] && $blocks === []) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'Add the hours worked that day, or mark it as not working.');
        }
        $this->store->saveException($id, $day->format('Y-m-d'), $body['working'], $blocks, $note, $me->getId());

        return new JsonResponse(['date' => $day->format('Y-m-d'), 'working' => $body['working'], 'blocks' => $blocks, 'note' => $note]);
    }

    #[Route(path: '/api/frontend/work-hours/users/{id}/exceptions/{date}', name: 'frontend_work_hours_exception_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function deleteException(int $id, string $date): JsonResponse
    {
        [, , $error] = $this->load($id, true);
        if ($error !== null) {
            return $error;
        }
        $day = $this->workHours->parseDate($date);
        if ($day === null) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'Send the date as YYYY-MM-DD.');
        }
        if (!$this->store->deleteException($id, $day->format('Y-m-d'))) {
            return $this->error(Response::HTTP_NOT_FOUND, 'There is no exception on that day.');
        }

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * The signed-in user and the user asked for, or an error response.
     *
     * @return array{0: User, 1: User, 2: null}|array{0: null, 1: null, 2: JsonResponse}
     */
    private function load(int $id, bool $edit): array
    {
        $me = $this->security->getUser();
        if (!$me instanceof User) {
            return [null, null, $this->error(Response::HTTP_UNAUTHORIZED, 'Not signed in.')];
        }
        $user = $this->users->find($id);
        if (!$user instanceof User || !$this->workHours->canView($me, $user)) {
            return [null, null, $this->error(Response::HTTP_NOT_FOUND, 'No such user.')];
        }
        if ($edit && !$this->workHours->canEdit($me, $user)) {
            return [null, null, $this->error(Response::HTTP_FORBIDDEN, 'You may not change the work hours of this user.')];
        }

        return [$me, $user, null];
    }

    /**
     * @return array{id: int, name: string, title: string|null, initials: string, color: string, timezone: string, teams: list<array{id: int, name: string}>, me: bool, canEdit: bool}
     */
    private function person(User $me, User $user): array
    {
        return [
            'id' => (int) $user->getId(),
            'name' => $user->getDisplayName(),
            'title' => $user->getTitle() ?: null,
            'initials' => $user->getInitials(),
            'color' => $user->getColorSafe(),
            'timezone' => $user->getTimezone(),
            'teams' => array_values(array_map(fn (Team $t) => ['id' => (int) $t->getId(), 'name' => (string) $t->getName()], $user->getTeams())),
            'me' => $user->getId() === $me->getId(),
            'canEdit' => $this->workHours->canEdit($me, $user),
        ];
    }

    /** @return array<string, list<array{start: string, end: string}>> */
    private function emptyWeek(): array
    {
        return array_fill_keys(WorkHoursService::WEEKDAYS, []);
    }

    private function today(User $user): \DateTimeImmutable
    {
        $local = new \DateTimeImmutable('now', new \DateTimeZone($user->getTimezone()));

        return new \DateTimeImmutable($local->format('Y-m-d'), new \DateTimeZone('UTC'));
    }

    /** @return array<string, mixed>|null */
    private function body(Request $request): ?array
    {
        try {
            $body = json_decode($request->getContent(), true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return \is_array($body) ? $body : null;
    }

    private function error(int $status, string $message): JsonResponse
    {
        return new JsonResponse(['code' => $status, 'message' => $message], $status);
    }
}
