<?php

namespace KimaiPlugin\AuditTrailBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use KimaiPlugin\AuditTrailBundle\Repository\AuditLogRepository;

#[ORM\Entity(repositoryClass: AuditLogRepository::class)]
#[ORM\Table(name: 'kimai2_audit_trail')]
#[ORM\Index(columns: ['entity_type', 'entity_id'], name: 'IDX_AUDIT_ENTITY')]
#[ORM\Index(columns: ['actor_id'], name: 'IDX_AUDIT_ACTOR')]
#[ORM\Index(columns: ['occurred_at'], name: 'IDX_AUDIT_DATE')]
class AuditLog
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private ?int $id = null;

    #[ORM\Column(name: 'entity_type', type: Types::STRING, length: 40)]
    private string $entityType;

    #[ORM\Column(name: 'entity_id', type: Types::INTEGER, nullable: true)]
    private ?int $entityId;

    #[ORM\Column(type: Types::STRING, length: 20)]
    private string $action;

    #[ORM\Column(name: 'entity_label', type: Types::STRING, length: 255, nullable: true)]
    private ?string $entityLabel;

    #[ORM\Column(name: 'actor_id', type: Types::INTEGER, nullable: true)]
    private ?int $actorId;

    #[ORM\Column(name: 'actor_username', type: Types::STRING, length: 180)]
    private string $actorUsername;

    #[ORM\Column(name: 'occurred_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $occurredAt;

    /** @var array<string, array{old: mixed, new: mixed}> */
    #[ORM\Column(type: Types::JSON)]
    private array $changes = [];

    /**
     * @param array<string, array{old: mixed, new: mixed}> $changes
     */
    public function __construct(
        string $entityType,
        ?int $entityId,
        string $action,
        ?string $entityLabel,
        ?int $actorId,
        string $actorUsername,
        \DateTimeImmutable $occurredAt,
        array $changes,
    ) {
        $this->entityType = $entityType;
        $this->entityId = $entityId;
        $this->action = $action;
        $this->entityLabel = $entityLabel;
        $this->actorId = $actorId;
        $this->actorUsername = $actorUsername;
        $this->occurredAt = $occurredAt;
        $this->changes = $changes;
    }

    public function getId(): ?int { return $this->id; }
    public function getEntityType(): string { return $this->entityType; }
    public function getEntityId(): ?int { return $this->entityId; }
    public function getAction(): string { return $this->action; }
    public function getEntityLabel(): ?string { return $this->entityLabel; }
    public function getActorId(): ?int { return $this->actorId; }
    public function getActorUsername(): string { return $this->actorUsername; }
    public function getOccurredAt(): \DateTimeImmutable { return $this->occurredAt; }

    /** @return array<string, array{old: mixed, new: mixed}> */
    public function getChanges(): array { return $this->changes; }
}
