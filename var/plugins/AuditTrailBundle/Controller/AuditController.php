<?php

namespace KimaiPlugin\AuditTrailBundle\Controller;

use KimaiPlugin\AuditTrailBundle\Entity\AuditLog;
use KimaiPlugin\AuditTrailBundle\Repository\AuditLogRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class AuditController
{
    #[Route('/api/frontend/audit', name: 'frontend_audit_list', methods: ['GET'])]
    #[IsGranted('audit_logs')]
    public function list(Request $request, AuditLogRepository $repository): JsonResponse
    {
        $page = max(1, $request->query->getInt('page', 1));
        $size = min(100, max(1, $request->query->getInt('size', 25)));
        $result = $repository->search(
            $this->stringQuery($request, 'term'),
            $this->stringQuery($request, 'type'),
            $this->stringQuery($request, 'action'),
            $page,
            $size,
        );

        return new JsonResponse([
            'items' => array_map(fn (AuditLog $log): array => $this->serialize($log), $result['items']),
            'total' => $result['total'],
            'page' => $page,
            'size' => $size,
        ]);
    }

    #[Route('/api/frontend/audit/{id}', name: 'frontend_audit_detail', requirements: ['id' => '\\d+'], methods: ['GET'])]
    #[IsGranted('audit_logs')]
    public function detail(int $id, AuditLogRepository $repository): JsonResponse
    {
        $log = $repository->find($id);
        if (!$log instanceof AuditLog) {
            return new JsonResponse(['message' => 'Audit entry not found.'], 404);
        }

        return new JsonResponse($this->serialize($log));
    }

    private function stringQuery(Request $request, string $name): ?string
    {
        $value = $request->query->get($name);
        return is_string($value) && $value !== '' ? $value : null;
    }

    /** @return array<string, mixed> */
    private function serialize(AuditLog $log): array
    {
        return [
            'id' => $log->getId(),
            'entityType' => $log->getEntityType(),
            'entityId' => $log->getEntityId(),
            'entityLabel' => $log->getEntityLabel(),
            'action' => $log->getAction(),
            'actorUsername' => $log->getActorUsername(),
            'occurredAt' => $log->getOccurredAt()->format(DATE_ATOM),
            'changes' => $log->getChanges(),
        ];
    }
}
