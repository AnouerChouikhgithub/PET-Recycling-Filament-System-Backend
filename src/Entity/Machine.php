<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\MachineRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A physical 3awedlou recycling machine.
 *
 * The system is designed for MULTIPLE machines — never assume there is only one.
 */
#[ORM\Entity(repositoryClass: MachineRepository::class)]
#[ORM\Table(name: 'machine')]
#[ORM\Index(columns: ['status'], name: 'idx_machine_status')]
#[ORM\Index(columns: ['owner_id'], name: 'idx_machine_owner')]
#[ORM\HasLifecycleCallbacks]
class Machine
{
    #[ORM\Column(type: Types::STRING, enumType: MachineStatus::class)]
    private MachineStatus $status = MachineStatus::Offline;

    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\Column(length: 120)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 120)]
    private string $name;

    /**
     * Unique machine identifier (e.g. "3awedlou-001"). This is what the
     * ESP32 controller will use to identify itself in phase 2 (MQTT topic / commands).
     */
    #[ORM\Column(length: 64, unique: true)]
    #[Assert\NotBlank]
    #[Assert\Regex(pattern: '/^[a-z0-9][a-z0-9\-_]{1,63}$/i', message: 'Identifier may only contain letters, digits, dashes and underscores.')]
    private string $identifier;

    /**
     * Last time the machine was observed alive (HTTP ping today, MQTT in phase 2).
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastSeenAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    #[ORM\ManyToOne(targetEntity: User::class, inversedBy: 'machines')]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $owner = null;

    /**
     * Device API tokens (hashed at rest). False disables every token of this
     * machine at once — the kill switch for a lost/compromised device.
     */
    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => true, 'comment' => 'Kill switch: when false, every device token of this machine is refused'])]
    private bool $deviceTokensEnabled = true;

    /**
     * Desired control state set by the operator (web/mobile).
     *
     * Saving these through PUT /api/machines/{id}/controls both persists the
     * intent and dispatches the matching guarded command (see
     * MachineControlDispatcher). The persisted intent is NOT proof of
     * execution: the device's command_ack and telemetry are.
     * Every column defaults to "off" so an existing machine is unaffected.
     */
    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
    private bool $fanEnabled = false;

    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
    private bool $motorEnabled = false;

    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
    private bool $heaterEnabled = false;

    #[ORM\Column(type: Types::SMALLINT, nullable: true, options: ['comment' => 'Desired heater target (deg C), NULL = none set'])]
    private ?int $targetTemperatureC = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true, options: ['comment' => 'Desired cooling fan duty (percent, 0-100). Linked fans: this one duty drives both.'])]
    private ?int $fanPercent = null;

    /**
     * Fan linkage (v2 contract): true = one duty drives both fans and the
     * backend dispatches `setFan`; false = fan A and fan B are saved and
     * dispatched separately (`setFanA` / `setFanB`).
     */
    #[ORM\Column(name: 'fan_linked', type: Types::BOOLEAN, options: ['default' => true, 'comment' => 'True = one duty drives both fans (setFan)'])]
    private bool $fanLinked = true;

    #[ORM\Column(name: 'fan_a_percent', type: Types::SMALLINT, nullable: true, options: ['comment' => 'Desired fan A duty (percent, 0-100); used when fan_linked is false'])]
    private ?int $fanAPercent = null;

    #[ORM\Column(name: 'fan_b_percent', type: Types::SMALLINT, nullable: true, options: ['comment' => 'Desired fan B duty (percent, 0-100); used when fan_linked is false'])]
    private ?int $fanBPercent = null;

    #[ORM\Column(type: Types::INTEGER, nullable: true, options: ['comment' => 'Desired stepper travel (steps)'])]
    private ?int $motorSteps = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true, options: ['comment' => 'Desired stepper speed (percent of 2500 steps/s, 1-100)'])]
    private ?int $motorSpeed = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $controlsUpdatedAt = null;

    /**
     * Reverse side of DeviceToken.machine. Tokens are created/revoked through
     * DeviceTokenRepository (never via this collection) — it exists so the
     * mapping is complete and admin tooling can list a machine's tokens.
     *
     * @var Collection<int, DeviceToken>
     */
    #[ORM\OneToMany(targetEntity: DeviceToken::class, mappedBy: 'machine', cascade: ['persist'], fetch: 'EXTRA_LAZY')]
    private Collection $deviceTokens;

    /**
     * @var Collection<int, MachineTelemetry>
     */
    #[ORM\OneToMany(targetEntity: MachineTelemetry::class, mappedBy: 'machine', orphanRemoval: true)]
    #[ORM\OrderBy(['recordedAt' => 'DESC'])]
    private Collection $telemetry;

    /**
     * @var Collection<int, MachineSession>
     */
    #[ORM\OneToMany(targetEntity: MachineSession::class, mappedBy: 'machine')]
    #[ORM\OrderBy(['startedAt' => 'DESC'])]
    private Collection $sessions;

    public function __construct()
    {
        $this->id = Uuid::v7();
        $this->telemetry = new ArrayCollection();
        $this->sessions = new ArrayCollection();
        $this->deviceTokens = new ArrayCollection();
    }

    public function __toString(): string
    {
        return $this->identifier;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = trim($name);

        return $this;
    }

    public function getIdentifier(): string
    {
        return $this->identifier;
    }

    public function setIdentifier(string $identifier): static
    {
        $this->identifier = strtolower(trim($identifier));

        return $this;
    }

    public function getStatus(): MachineStatus
    {
        return $this->status;
    }

    public function setStatus(MachineStatus $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function getLastSeenAt(): ?\DateTimeImmutable
    {
        return $this->lastSeenAt;
    }

    public function markAsSeen(?\DateTimeImmutable $at = null): static
    {
        $this->lastSeenAt = $at ?? new \DateTimeImmutable();

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getOwner(): ?User
    {
        return $this->owner;
    }

    public function setOwner(?User $owner): static
    {
        $this->owner = $owner;

        return $this;
    }

    public function isDeviceTokensEnabled(): bool
    {
        return $this->deviceTokensEnabled;
    }

    public function setDeviceTokensEnabled(bool $enabled): static
    {
        $this->deviceTokensEnabled = $enabled;

        return $this;
    }

    public function isFanEnabled(): bool
    {
        return $this->fanEnabled;
    }

    public function setFanEnabled(bool $enabled): static
    {
        $this->fanEnabled = $enabled;

        return $this;
    }

    public function isMotorEnabled(): bool
    {
        return $this->motorEnabled;
    }

    public function setMotorEnabled(bool $enabled): static
    {
        $this->motorEnabled = $enabled;

        return $this;
    }

    public function isHeaterEnabled(): bool
    {
        return $this->heaterEnabled;
    }

    public function setHeaterEnabled(bool $enabled): static
    {
        $this->heaterEnabled = $enabled;

        return $this;
    }

    public function getTargetTemperatureC(): ?int
    {
        return $this->targetTemperatureC;
    }

    public function setTargetTemperatureC(?int $targetC): static
    {
        $this->targetTemperatureC = $targetC;

        return $this;
    }

    public function getFanPercent(): ?int
    {
        return $this->fanPercent;
    }

    public function setFanPercent(?int $percent): static
    {
        $this->fanPercent = $percent;

        return $this;
    }

    public function isFanLinked(): bool
    {
        return $this->fanLinked;
    }

    public function setFanLinked(bool $linked): static
    {
        $this->fanLinked = $linked;

        return $this;
    }

    public function getFanAPercent(): ?int
    {
        return $this->fanAPercent;
    }

    public function setFanAPercent(?int $percent): static
    {
        $this->fanAPercent = $percent;

        return $this;
    }

    public function getFanBPercent(): ?int
    {
        return $this->fanBPercent;
    }

    public function setFanBPercent(?int $percent): static
    {
        $this->fanBPercent = $percent;

        return $this;
    }

    public function getMotorSteps(): ?int
    {
        return $this->motorSteps;
    }

    public function setMotorSteps(?int $steps): static
    {
        $this->motorSteps = $steps;

        return $this;
    }

    public function getMotorSpeed(): ?int
    {
        return $this->motorSpeed;
    }

    public function setMotorSpeed(?int $percent): static
    {
        $this->motorSpeed = $percent;

        return $this;
    }

    public function getControlsUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->controlsUpdatedAt;
    }

    public function touchControls(?\DateTimeImmutable $at = null): static
    {
        $this->controlsUpdatedAt = $at ?? new \DateTimeImmutable();

        return $this;
    }

    /**
     * Device tokens of this machine (EXTRA_LAZY: only loaded on demand).
     *
     * @return Collection<int, DeviceToken>
     */
    public function getDeviceTokens(): Collection
    {
        return $this->deviceTokens;
    }

    /**
     * @return Collection<int, MachineTelemetry>
     */
    public function getTelemetry(): Collection
    {
        return $this->telemetry;
    }

    /**
     * @return Collection<int, MachineSession>
     */
    public function getSessions(): Collection
    {
        return $this->sessions;
    }

    #[ORM\PrePersist]
    public function onPrePersist(): void
    {
        $now = new \DateTimeImmutable();
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }

    #[ORM\PreUpdate]
    public function onPreUpdate(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }
}
