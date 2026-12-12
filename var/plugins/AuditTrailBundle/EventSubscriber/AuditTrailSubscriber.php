<?php

namespace KimaiPlugin\AuditTrailBundle\EventSubscriber;

use App\Entity\Activity;
use App\Entity\Configuration;
use App\Entity\Customer;
use App\Entity\Invoice;
use App\Entity\Project;
use App\Entity\Timesheet;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class AuditTrailSubscriber
{
    /** @var array<int, array{entity: object, type: string, action: string, changes: array<string, array{old: mixed, new: mixed}>}> */
    private array $pending = [];
    private bool $writing = false;

    /** @var array<class-string, string> */
    private const TYPES = [
        Timesheet::class => 'timesheet',
        Customer::class => 'customer',
        Project::class => 'project',
        Activity::class => 'activity',
        User::class => 'user',
        Configuration::class => 'configuration',
        Invoice::class => 'invoice',
    ];

    /** @var array<string, list<string>> */
    private const FIELDS = [
        'timesheet' => ['begin', 'end', 'duration', 'timezone', 'user', 'activity', 'project', 'description', 'rate', 'fixedRate', 'hourlyRate', 'exported', 'billable', 'internalRate', 'category', 'modifiedAt'],
        'customer' => ['name', 'number', 'comment', 'visible', 'company', 'contact', 'address', 'country', 'currency', 'phone', 'fax', 'mobile', 'email', 'homepage', 'timezone', 'fixedRate', 'color', 'budget', 'timeBudget', 'vatId'],
        'project' => ['customer', 'name', 'orderNumber', 'comment', 'visible', 'budget', 'fixedRate', 'hourlyRate', 'color', 'timeBudget', 'start', 'end', 'timezone'],
        'activity' => ['project', 'name', 'comment', 'visible', 'fixedRate', 'hourlyRate', 'color', 'budget', 'timeBudget'],
        'user' => ['username', 'email', 'enabled', 'roles', 'alias', 'title', 'avatar', 'auth', 'registrationDate'],
        'configuration' => ['name', 'value'],
        'invoice' => ['customer', 'user', 'invoiceNumber', 'createdAt', 'timezone', 'total', 'tax', 'currency', 'status', 'dueDays', 'vat', 'invoiceFilename'],
    ];

    public function __construct(
        private readonly TokenStorageInterface $tokens,
        private readonly LoggerInterface $logger,
    )
    {
    }

    public function onFlush(OnFlushEventArgs $event): void
    {
        if ($this->writing) {
            return;
        }

        $manager = $event->getObjectManager();
        if (!$manager instanceof EntityManagerInterface) {
            return;
        }

        $unitOfWork = $manager->getUnitOfWork();
        foreach ($unitOfWork->getScheduledEntityInsertions() as $entity) {
            $this->remember($manager, $unitOfWork, $entity, 'create');
        }
        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            $this->remember($manager, $unitOfWork, $entity, 'update');
        }
        foreach ($unitOfWork->getScheduledEntityDeletions() as $entity) {
            $this->remember($manager, $unitOfWork, $entity, 'delete');
        }
    }

    public function postFlush(PostFlushEventArgs $event): void
    {
        if ($this->writing || $this->pending === []) {
            return;
        }

        $manager = $event->getObjectManager();
        if (!$manager instanceof EntityManagerInterface) {
            return;
        }

        $pending = $this->pending;
        $this->pending = [];
        $user = $this->tokens->getToken()?->getUser();
        $actorId = $user instanceof User ? $user->getId() : null;
        $actorUsername = $user instanceof User ? $user->getUserIdentifier() : 'system';
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        $this->writing = true;
        try {
            foreach ($pending as $item) {
                $entity = $item['entity'];
                $id = method_exists($entity, 'getId') ? $entity->getId() : null;
                $manager->persist(new \KimaiPlugin\AuditTrailBundle\Entity\AuditLog(
                    $item['type'],
                    $id,
                    $item['action'],
                    $this->label($entity),
                    $actorId,
                    $actorUsername,
                    $now,
                    $item['changes'],
                ));
            }
            $manager->flush();
        } catch (\Throwable $exception) {
            // Audit history is supplemental. A missing/unavailable audit table
            // must never turn a successful Kimai write into a 500 response.
            $this->logger->warning('Could not write an audit trail event.', ['exception' => $exception]);
        } finally {
            $this->writing = false;
        }
    }

    private function remember(EntityManagerInterface $manager, \Doctrine\ORM\UnitOfWork $unitOfWork, object $entity, string $action): void
    {
        $class = $entity::class;
        $type = self::TYPES[$class] ?? null;
        if ($type === null) {
            return;
        }

        $raw = $action === 'delete' ? $unitOfWork->getOriginalEntityData($entity) : $unitOfWork->getEntityChangeSet($entity);
        $changes = [];
        foreach ($raw as $field => $values) {
            if (!in_array($field, self::FIELDS[$type], true)) {
                continue;
            }
            if ($action === 'delete') {
                $changes[$field] = ['old' => $this->value($values), 'new' => null];
            } elseif ($action === 'create') {
                $changes[$field] = ['old' => null, 'new' => $this->value(is_array($values) && count($values) === 2 ? $values[1] : $values)];
            } elseif (is_array($values) && count($values) === 2) {
                $changes[$field] = ['old' => $this->value($values[0]), 'new' => $this->value($values[1])];
            }
        }

        if ($changes !== []) {
            $this->pending[] = ['entity' => $entity, 'type' => $type, 'action' => $action, 'changes' => $changes];
        }
    }

    private function value(mixed $value): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format(DATE_ATOM);
        }
        if (is_scalar($value) || $value === null) {
            return $value;
        }
        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => $this->value($item), $value);
        }
        if (is_object($value) && method_exists($value, 'getId')) {
            $label = $this->label($value);
            return ['id' => $value->getId(), 'label' => $label];
        }

        return (string) $value;
    }

    private function label(object $entity): ?string
    {
        foreach (['getDisplayName', 'getName', 'getUserIdentifier', 'getInvoiceNumber'] as $method) {
            if (method_exists($entity, $method)) {
                $value = $entity->{$method}();
                if (is_string($value) && $value !== '') {
                    return $value;
                }
            }
        }

        if (method_exists($entity, 'getId')) {
            $id = $entity->getId();
            return $id === null ? null : '#' . $id;
        }

        return null;
    }
}
