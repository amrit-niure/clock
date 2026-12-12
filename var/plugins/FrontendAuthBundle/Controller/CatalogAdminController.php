<?php

namespace KimaiPlugin\FrontendAuthBundle\Controller;

use App\Activity\ActivityService;
use App\Entity\Activity;
use App\Entity\Tag;
use App\Entity\Timesheet;
use App\Repository\ActivityRepository;
use App\Repository\TagRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The parts of Kimai's activity and tag pages that its API leaves out: deleting an activity while moving its times to
 * another one, and the tag list with usage counts, editing tags, and hiding, showing or deleting several at once.
 * Each route checks the same permission Kimai's own page checks.
 */
final class CatalogAdminController
{
    public function __construct(
        private readonly Security $security,
        private readonly ActivityRepository $activities,
        private readonly ActivityService $activityService,
        private readonly TagRepository $tags,
        private readonly ValidatorInterface $validator,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    // ---- activities --------------------------------------------------------------------------------------------

    /** The fields Kimai's API accepts but never sends back: the invoice text. */
    #[Route(path: '/api/frontend/activities/{id}', name: 'frontend_activity_extra', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function activityExtra(int $id): JsonResponse
    {
        $activity = $this->activities->find($id);
        if (!$activity instanceof Activity || !$this->security->isGranted('view', $activity)) {
            return $this->error(Response::HTTP_NOT_FOUND, 'No such activity.');
        }

        return new JsonResponse(['invoiceText' => $activity->getInvoiceText()]);
    }

    /** Deletes an activity. Body: {"replaceWith": 3} moves its time entries to that activity first. */
    #[Route(path: '/api/frontend/activities/{id}', name: 'frontend_activity_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    public function deleteActivity(int $id, Request $request): Response
    {
        $activity = $this->activities->find($id);
        if (!$activity instanceof Activity) {
            return $this->error(Response::HTTP_NOT_FOUND, 'No such activity.');
        }
        if (!$this->security->isGranted('delete', $activity)) {
            return $this->error(Response::HTTP_FORBIDDEN, 'You may not delete this activity.');
        }
        $replace = null;
        $body = $this->body($request);
        if (isset($body['replaceWith'])) {
            $replace = $this->activities->find((int) $body['replaceWith']);
            if (!$replace instanceof Activity || $replace->getId() === $activity->getId()) {
                return $this->error(Response::HTTP_BAD_REQUEST, 'Choose another activity to take over the times.');
            }
        }
        $this->activityService->deleteActivity($activity, $replace);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    // ---- tags --------------------------------------------------------------------------------------------------

    /** Every tag with how many time entries use it. Query: visible=1|2|3 (default 3), term. */
    #[Route(path: '/api/frontend/tags', name: 'frontend_tags', methods: ['GET'])]
    public function tagList(Request $request): JsonResponse
    {
        if (!$this->security->isGranted('view_tag')) {
            return $this->error(Response::HTTP_FORBIDDEN, 'You may not see tags.');
        }
        $qb = $this->tags->createQueryBuilder('tag');
        $count = $qb->getEntityManager()->createQueryBuilder()
            ->from(Timesheet::class, 't')->select('COUNT(t2.id)')->innerJoin('t.tags', 't2')->where('t2.id = tag.id')
            ->getDQL();
        $qb->select('tag.id, tag.name, tag.color, tag.visible')->addSelect('(' . $count . ') AS amount')->orderBy('tag.name', 'ASC');

        $visible = (int) $request->query->get('visible', '3');
        if ($visible === 1 || $visible === 2) {
            $qb->andWhere('tag.visible = :visible')->setParameter('visible', $visible === 1);
        }
        $term = trim((string) $request->query->get('term', ''));
        if ($term !== '') {
            $qb->andWhere('tag.name LIKE :term')->setParameter('term', '%' . addcslashes($term, '%_') . '%');
        }

        $rows = array_map(fn (array $r) => [
            'id' => (int) $r['id'],
            'name' => $r['name'],
            'color' => $r['color'],
            'visible' => (bool) $r['visible'],
            'amount' => (int) $r['amount'],
        ], $qb->getQuery()->getArrayResult());

        return new JsonResponse([
            'tags' => $rows,
            'canManage' => $this->security->isGranted('manage_tag'),
            'canDelete' => $this->security->isGranted('delete_tag'),
        ]);
    }

    /** Changes a tag. Body: any of {"name", "color", "visible"}. Renaming changes it on every entry that has it. */
    #[Route(path: '/api/frontend/tags/{id}', name: 'frontend_tag_edit', requirements: ['id' => '\d+'], methods: ['PATCH'])]
    public function editTag(int $id, Request $request): JsonResponse
    {
        if (!$this->security->isGranted('manage_tag')) {
            return $this->error(Response::HTTP_FORBIDDEN, 'You may not change tags.');
        }
        $tag = $this->tags->find($id);
        if (!$tag instanceof Tag) {
            return $this->error(Response::HTTP_NOT_FOUND, 'No such tag.');
        }
        $body = $this->body($request);
        if (\array_key_exists('name', $body)) {
            $tag->setName(trim((string) $body['name']));
        }
        if (\array_key_exists('color', $body)) {
            $tag->setColor(\is_string($body['color']) && $body['color'] !== '' ? $body['color'] : null);
        }
        if (\array_key_exists('visible', $body)) {
            $tag->setVisible((bool) $body['visible']);
        }
        $violations = $this->validator->validate($tag);
        if (\count($violations) > 0) {
            $this->entityManager->refresh($tag);
            $v = $violations[0];
            $message = $v->getPropertyPath() === 'name' && str_contains((string) $v->getMessage(), 'already')
                ? 'A tag with this name already exists.'
                : (string) $v->getMessage();

            return $this->error(Response::HTTP_BAD_REQUEST, $message);
        }
        $this->tags->saveTag($tag);

        return new JsonResponse(['id' => $tag->getId(), 'name' => $tag->getName(), 'color' => $tag->getColor(), 'visible' => $tag->isVisible()]);
    }

    /** Several tags at once, like Kimai's list. Body: {"ids": [1, 2], "action": "show" | "hide" | "delete"}. */
    #[Route(path: '/api/frontend/tags/batch', name: 'frontend_tags_batch', methods: ['POST'])]
    public function batch(Request $request): JsonResponse
    {
        $body = $this->body($request);
        $action = $body['action'] ?? null;
        $ids = array_values(array_filter(array_map('intval', (array) ($body['ids'] ?? []))));
        if (!\in_array($action, ['show', 'hide', 'delete'], true) || $ids === []) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'Choose tags and an action.');
        }
        if (!$this->security->isGranted($action === 'delete' ? 'delete_tag' : 'manage_tag')) {
            return $this->error(Response::HTTP_FORBIDDEN, 'You may not do that to tags.');
        }
        $found = $this->tags->findBy(['id' => $ids]);
        if ($action === 'delete') {
            $this->tags->multiDelete($found);
        } else {
            foreach ($found as $tag) {
                $tag->setVisible($action === 'show');
            }
            $this->tags->multiUpdate($found);
        }

        return new JsonResponse(['count' => \count($found)]);
    }

    private function body(Request $request): array
    {
        try {
            $body = json_decode($request->getContent() ?: '{}', true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return \is_array($body) ? $body : [];
    }

    private function error(int $status, string $message): JsonResponse
    {
        return new JsonResponse(['code' => $status, 'message' => $message], $status);
    }
}
