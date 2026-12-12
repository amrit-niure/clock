<?php

namespace KimaiPlugin\FrontendAuthBundle\Controller;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Timesheet\DateTimeFactory;
use App\WorkingTime\Model\DayAddon;
use App\WorkingTime\WorkingTimeService;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Kimai's Working times screen (ContractController): a user's expected and actual hours for a year, month by month
 * and day by day, from their employment contract. Kimai has no API for it. Same permission as Kimai: "hours" on the
 * user (hours_own_profile for yourself, hours_other_profile for others).
 */
final class WorkingTimeController
{
    public function __construct(
        private readonly Security $security,
        private readonly WorkingTimeService $workingTimeService,
        private readonly UserRepository $users,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /** Query: year (default this year), user (default yourself). */
    #[Route(path: '/api/frontend/working-times', name: 'frontend_working_times', methods: ['GET'])]
    public function year(Request $request): JsonResponse
    {
        $me = $this->security->getUser();
        if (!$me instanceof User) {
            return $this->error(Response::HTTP_UNAUTHORIZED, 'Not signed in.');
        }
        $profile = $me;
        if ($request->query->has('user')) {
            $profile = $this->users->find($request->query->getInt('user'));
            if (!$profile instanceof User) {
                return $this->error(Response::HTTP_NOT_FOUND, 'No such user.');
            }
        }
        if (!$this->security->isGranted('hours', $profile)) {
            return $this->error(Response::HTTP_FORBIDDEN, 'You may not see the working times of this user.');
        }

        $factory = DateTimeFactory::createByUser($profile);
        $now = $factory->createDateTime();
        $yearNumber = $request->query->getInt('year', (int) $now->format('Y'));
        if ($yearNumber < 1970 || $yearNumber > 2100) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'Invalid year.');
        }
        $yearDate = $factory->createStartOfYear($factory->createDateTime($yearNumber . '-01-01 00:00:00'));
        $year = $this->workingTimeService->getYear($profile, $yearDate, $now);
        $summary = $this->workingTimeService->getYearSummary($year, $now);

        $months = [];
        foreach ($year->getMonths() as $month) {
            $days = [];
            foreach ($month->getDays() as $day) {
                $wt = $day->getWorkingTime();
                $days[] = [
                    'date' => $day->getDay()->format('Y-m-d'),
                    'expected' => $wt?->getExpectedTime() ?? 0,
                    'actual' => $wt?->getActualTime() ?? 0,
                    'addons' => array_map(fn (DayAddon $a) => [
                        'title' => $this->translator->trans($a->getTitle()),
                        'duration' => $a->getVisibleDuration(),
                        'type' => $a->getType(),
                    ], $day->getAddons()),
                ];
            }
            $lockedBy = $month->getLockedBy();
            $months[] = [
                'month' => $month->getMonth()->format('Y-m'),
                // like Kimai: expected time only up to today, so the current month is not shown as behind
                'expected' => $month->getExpectedTime($now),
                'actual' => $month->getActualTime(),
                'locked' => $month->isLocked(),
                'lockedBy' => $lockedBy === null ? null : ($lockedBy->getAlias() ?: $lockedBy->getUserIdentifier()),
                'lockDate' => $month->getLockDate()?->format('Y-m-d'),
                'days' => $days,
            ];
        }

        $summaries = [];
        foreach ($summary->getSummaries() as $row) {
            $summaries[] = [
                'title' => $this->translator->trans($row->getTitle()),
                'expected' => $row->getExpectedTime(),
                'actual' => $row->getActualTime(),
                'months' => array_map(fn ($m) => ['month' => $m->getMonth()->format('Y-m'), 'expected' => $m->getExpectedTime(), 'actual' => $m->getActualTime()], array_values($row->getMonths())),
            ];
        }

        // the contract's week, Monday to Sunday (or as the user's week starts)
        $week = [];
        if ($profile->hasWorkHourConfiguration()) {
            $calculator = $this->workingTimeService->getContractMode($profile)->getCalculator($profile);
            $start = $factory->getStartOfWeek($now);
            for ($i = 0; $i < 7; $i++) {
                $date = (clone $start)->modify('+' . $i . ' days');
                $week[] = ['weekday' => strtolower($date->format('l')), 'seconds' => $calculator->isWorkDay($date) ? $calculator->getWorkHoursForDay($date) : null];
            }
        }

        return new JsonResponse([
            'user' => ['id' => $profile->getId(), 'name' => $profile->getAlias() ?: $profile->getUserIdentifier()],
            'year' => $yearNumber,
            'today' => $now->format('Y-m-d'),
            'hasContract' => $profile->hasWorkHourConfiguration(),
            'canEditContract' => $this->security->isGranted('contract', $profile),
            'canChooseUser' => $this->security->isGranted('hours_other_profile'),
            'week' => $week,
            // expected hours are only counted between these days (Kimai's work_start_day / work_last_day)
            'workStart' => $profile->getWorkStartingDay()?->format('Y-m-d'),
            'workEnd' => $profile->getLastWorkingDay()?->format('Y-m-d'),
            'expected' => $year->getExpectedTime($now),
            'actual' => $year->getActualTime(),
            'months' => $months,
            'summaries' => $summaries,
        ]);
    }

    private function error(int $status, string $message): JsonResponse
    {
        return new JsonResponse(['code' => $status, 'message' => $message], $status);
    }
}
