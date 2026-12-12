<?php

namespace KimaiPlugin\FrontendAuthBundle\Controller;

use App\Entity\User;
use App\Export\Base\DispositionInlineInterface;
use App\Export\ServiceExport;
use App\Export\TooManyItemsExportException;
use App\Repository\ActivityRepository;
use App\Repository\CustomerRepository;
use App\Repository\ProjectRepository;
use App\Repository\Query\ExportQuery;
use App\Repository\Query\TimesheetQuery;
use App\Repository\TagRepository;
use App\Repository\UserRepository;
use App\Utils\SearchTerm;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Kimai's export (the /export page) for the custom frontend. Kimai has no API for it, so these routes run the same
 * export service the page uses, with the same renderers, templates and permissions.
 *
 * Under /api, so Kimai's API firewall signs the user in from the Bearer token.
 */
final class ExportController
{
    public function __construct(
        private readonly ServiceExport $export,
        private readonly Security $security,
        private readonly CustomerRepository $customers,
        private readonly ProjectRepository $projects,
        private readonly ActivityRepository $activities,
        private readonly TagRepository $tags,
        private readonly UserRepository $users,
    ) {
    }

    /**
     * The formats Kimai offers: [{"id": "csv", "title": "CSV", "type": "csv"}, ...], plus what the user may do.
     */
    #[Route(path: '/api/frontend/export/renderers', name: 'frontend_export_renderers', methods: ['GET'])]
    public function renderers(): JsonResponse
    {
        if (!$this->security->isGranted('create_export')) {
            return $this->error(Response::HTTP_FORBIDDEN, 'You may not export.');
        }

        $list = [];
        foreach ($this->export->getRenderer() as $renderer) {
            $list[] = [
                'id' => $renderer->getId(),
                'title' => $renderer->getTitle(),
                'type' => method_exists($renderer, 'getType') ? $renderer->getType() : 'other',
            ];
        }

        return new JsonResponse([
            'renderers' => $list,
            'canMarkExported' => $this->security->isGranted('edit_export_other_timesheet'),
            'canChooseUsers' => $this->security->isGranted('view_other_timesheet'),
        ]);
    }

    /**
     * Body (JSON): {"renderer": "csv", "begin": "2026-12-01", "end": "2026-12-31", "customers": [1], "projects": [],
     * "activities": [], "tags": ["name"], "users": [1], "exported": 1|4|5, "state": 1|2|3, "billable": true|false|null,
     * "term": "text", "markAsExported": false}. Dates are days in the user's timezone. Answers with the file.
     */
    #[Route(path: '/api/frontend/export', name: 'frontend_export', methods: ['POST'])]
    public function export(Request $request): Response
    {
        if (!$this->security->isGranted('create_export')) {
            return $this->error(Response::HTTP_FORBIDDEN, 'You may not export.');
        }
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return $this->error(Response::HTTP_UNAUTHORIZED, 'Sign in first.');
        }

        try {
            $body = json_decode($request->getContent(), true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'The request body is not valid JSON.');
        }
        if (!\is_array($body)) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'The request body is not valid JSON.');
        }

        $renderer = $this->export->getRendererById((string) ($body['renderer'] ?? ''));
        if ($renderer === null) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'Unknown export format.');
        }

        $timezone = new \DateTimeZone($user->getTimezone());
        $query = new ExportQuery();
        $query->setCurrentUser($user);

        try {
            $query->setBegin(new \DateTime($this->day($body['begin'] ?? null) . ' 00:00:00', $timezone));
            $query->setEnd(new \DateTime($this->day($body['end'] ?? null) . ' 23:59:59', $timezone));
        } catch (\InvalidArgumentException $e) {
            return $this->error(Response::HTTP_BAD_REQUEST, $e->getMessage());
        }

        $query->setCustomers($this->find($this->customers, $body['customers'] ?? []));
        $query->setProjects($this->find($this->projects, $body['projects'] ?? []));
        $query->setActivities($this->find($this->activities, $body['activities'] ?? []));
        foreach ((array) ($body['tags'] ?? []) as $name) {
            $tag = \is_string($name) ? $this->tags->findOneBy(['name' => $name]) : null;
            if ($tag !== null) {
                $query->addTag($tag);
            }
        }

        // Someone who may only see their own times exports only their own times, whatever was asked.
        if ($this->security->isGranted('view_other_timesheet')) {
            foreach ($this->find($this->users, $body['users'] ?? []) as $other) {
                $query->addUser($other);
            }
        } else {
            $query->addUser($user);
        }

        $exported = (int) ($body['exported'] ?? TimesheetQuery::STATE_ALL);
        if (\in_array($exported, [TimesheetQuery::STATE_ALL, TimesheetQuery::STATE_EXPORTED, TimesheetQuery::STATE_NOT_EXPORTED], true)) {
            $query->setExported($exported);
        }
        $state = (int) ($body['state'] ?? TimesheetQuery::STATE_ALL);
        if (\in_array($state, [TimesheetQuery::STATE_ALL, TimesheetQuery::STATE_RUNNING, TimesheetQuery::STATE_STOPPED], true)) {
            $query->setState($state);
        }
        if (\array_key_exists('billable', $body) && ($body['billable'] === null || \is_bool($body['billable']))) {
            $query->setBillable($body['billable']);
        }
        if (\is_string($body['term'] ?? null) && trim($body['term']) !== '') {
            $query->setSearchTerm(new SearchTerm(trim($body['term'])));
        }

        $mark = ($body['markAsExported'] ?? false) === true;
        if ($mark && !$this->security->isGranted('edit_export_other_timesheet')) {
            return $this->error(Response::HTTP_FORBIDDEN, 'You may not mark entries as exported.');
        }
        $query->setMarkAsExported($mark);
        $query->setRenderer($renderer->getId());

        // Files Kimai can show in the browser (PDF, print view) open there instead of downloading.
        if ($renderer instanceof DispositionInlineInterface && !$mark) {
            $renderer->setDispositionInline(true);
        }

        try {
            $entries = $this->export->getExportItems($query);
        } catch (TooManyItemsExportException $e) {
            return $this->error(Response::HTTP_BAD_REQUEST, $e->getMessage());
        }
        if (\count($entries) === 0) {
            return $this->error(Response::HTTP_NOT_FOUND, 'No entries match these filters.');
        }

        $response = $renderer->render($entries, $query);
        if ($mark) {
            $this->export->setExported($entries);
        }
        $response->headers->set('X-Export-Count', (string) \count($entries));
        $response->headers->set('Access-Control-Expose-Headers', 'Content-Disposition, X-Export-Count');

        return $response;
    }

    private function day(mixed $value): string
    {
        if (!\is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            throw new \InvalidArgumentException('Give begin and end as YYYY-MM-DD.');
        }

        return $value;
    }

    /**
     * @return array<object>
     */
    private function find(object $repository, mixed $ids): array
    {
        $ids = array_values(array_filter(array_map('intval', (array) $ids), fn (int $id) => $id > 0));
        if ($ids === []) {
            return [];
        }

        return $repository->findBy(['id' => $ids]);
    }

    private function error(int $status, string $message): JsonResponse
    {
        return new JsonResponse(['code' => $status, 'message' => $message], $status);
    }
}
