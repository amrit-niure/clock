<?php

namespace KimaiPlugin\AuditTrailBundle\Service;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use KimaiPlugin\AuditTrailBundle\Entity\AuditLog;
use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/** Writes non-entity events which Doctrine cannot observe, such as authentication events. */
final class AuditTrailRecorder
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TokenStorageInterface $tokens,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param array<string, scalar|null> $details
     */
    public function recordAuthentication(string $action, string $username, array $details = []): void
    {
        $actor = $this->tokens->getToken()?->getUser();
        $actorId = $actor instanceof User ? $actor->getId() : null;
        $actorUsername = $actor instanceof User ? $actor->getUserIdentifier() : $username;
        $changes = ['username' => ['old' => null, 'new' => $username]];

        foreach ($details as $name => $value) {
            $changes[$name] = ['old' => null, 'new' => $value];
        }

        try {
            $this->entityManager->persist(new AuditLog(
                'authentication',
                null,
                $action,
                $username,
                $actorId,
                $actorUsername,
                new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
                $changes,
            ));
            $this->entityManager->flush();
        } catch (\Throwable $exception) {
            // Authentication must continue even if the optional audit table is unavailable.
            $this->logger->warning('Could not write an authentication audit event.', ['exception' => $exception]);
        }
    }
}
