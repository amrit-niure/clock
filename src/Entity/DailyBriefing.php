<?php

namespace App\Entity;

use App\Repository\DailyBriefingRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Table(name: 'kimai2_daily_briefings')]
#[ORM\UniqueConstraint(columns: ['briefing_date'])]
#[ORM\Entity(repositoryClass: DailyBriefingRepository::class)]
class DailyBriefing
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'id', type: Types::INTEGER)]
    private ?int $id = null;

    #[ORM\Column(name: 'briefing_date', type: Types::DATE_IMMUTABLE)]
    private DateTimeImmutable $briefingDate;

    #[ORM\Column(name: 'detailed_text', type: Types::TEXT)]
    private string $detailedText = '';

    #[ORM\Column(name: 'ai_text', type: Types::TEXT, nullable: true)]
    private ?string $aiText = null;

    #[ORM\Column(name: 'ai_model', type: Types::STRING, length: 120, nullable: true)]
    private ?string $aiModel = null;

    #[ORM\Column(name: 'audio_data', type: Types::BLOB, nullable: true, options: ['length' => 16777215])]
    private mixed $audioData = null;

    #[ORM\Column(name: 'audio_mime_type', type: Types::STRING, length: 80, nullable: true)]
    private ?string $audioMimeType = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $updatedAt;

    public function __construct(DateTimeImmutable $briefingDate)
    {
        $now = new DateTimeImmutable();
        $this->briefingDate = $briefingDate;
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getBriefingDate(): DateTimeImmutable
    {
        return $this->briefingDate;
    }

    public function setDetailedText(string $detailedText): void
    {
        $this->detailedText = $detailedText;
        $this->touch();
    }

    public function getDetailedText(): string
    {
        return $this->detailedText;
    }

    public function setAiText(?string $aiText): void
    {
        $this->aiText = $aiText;
        $this->touch();
    }

    public function getAiText(): ?string
    {
        return $this->aiText;
    }

    public function setAiModel(?string $aiModel): void
    {
        $this->aiModel = $aiModel;
        $this->touch();
    }

    public function getAiModel(): ?string
    {
        return $this->aiModel;
    }

    public function setAudioData(?string $audioData, ?string $mimeType = null): void
    {
        $this->audioData = $audioData;
        $this->audioMimeType = $audioData === null ? null : ($mimeType ?: 'audio/wav');
        $this->touch();
    }

    public function getAudioData(): mixed
    {
        return $this->audioData;
    }

    public function getAudioMimeType(): ?string
    {
        return $this->audioMimeType;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    private function touch(): void
    {
        $this->updatedAt = new DateTimeImmutable();
    }
}
