<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Machine;
use App\Entity\MachineCommandAudit;
use App\Entity\MachineCommandType;
use App\Entity\MachineStatus;
use App\Entity\MachineTelemetry;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Uid\Uuid;

/**
 * PUT/GET /api/machines/{id}/controls — the v2 contract over real HTTP.
 *
 * Locks down the rules the UI depends on:
 *
 *   - fanLinked true  -> ONE `setFan`;
 *   - fanLinked false -> `setFanA` and `setFanB` with their own values;
 *   - targetTemperatureC alone -> `setTargetTemperature` and NEVER `start`;
 *   - heaterOn true without a saved target -> 422 with a plain sentence,
 *     no audit row and no publish;
 *   - an empty plan is reported explicitly (`dispatch.state = unchanged`
 *     plus a sentence), never as a silent success;
 *   - the device ack reason code is exposed with plain-language text.
 */
final class MachineControlsApiTest extends WebTestCase
{
    private KernelBrowser $client;

    private EntityManagerInterface $em;

    private User $user;

    private string $email;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        // Keep the same container across login + the request under test.
        $this->client->disableReboot();

        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em = $em;

        $this->email = strtolower(sprintf('controls-api-%s@3awedlou.test', Uuid::v7()->toBase32()));

        /** @var UserPasswordHasherInterface $hasher */
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);

        $user = new User();
        $user->setEmail($this->email)->setName('Controls API Tester');
        $user->setPassword($hasher->hashPassword($user, 'secret-password'));
        $this->em->persist($user);
        $this->em->flush();
        $this->user = $user;

        $this->login();
    }

    public function testLinkedFansApplyOneSetFan(): void
    {
        $machine = $this->createOnlineMachine();

        $controls = $this->put($machine, ['fanOn' => true, 'fanPercent' => 35]);

        self::assertTrue($controls['fanLinked'], 'the default is one speed for both fans');
        self::assertSame(35, $controls['fanPercent']);
        self::assertSame('sent', $controls['dispatch']['state']);
        self::assertSame(['setFan'], array_column($controls['dispatch']['commands'], 'command'));

        self::assertSame(['setFan'], $this->auditedCommands($machine));
    }

    public function testUnlinkedFansApplyFanAAndFanBWithTheirOwnValues(): void
    {
        $machine = $this->createOnlineMachine();

        $controls = $this->put($machine, [
            'fanLinked' => false,
            'fanOn' => true,
            'fanAPercent' => 25,
            'fanBPercent' => 75,
        ]);

        self::assertFalse($controls['fanLinked']);
        self::assertSame(25, $controls['fanAPercent']);
        self::assertSame(75, $controls['fanBPercent']);

        $commands = $controls['dispatch']['commands'];
        self::assertSame(['setFanA', 'setFanB'], array_column($commands, 'command'));
        self::assertSame(25.0, $commands[0]['value']);
        self::assertSame(75.0, $commands[1]['value']);

        self::assertSame(['setFanA', 'setFanB'], $this->auditedCommands($machine, sort: false));
    }

    public function testTargetTemperatureAloneDispatchesTheSetpointAndNeverStarts(): void
    {
        $machine = $this->createOnlineMachine();

        $controls = $this->put($machine, ['targetTemperatureC' => 200]);

        self::assertSame(['setTargetTemperature'], array_column($controls['dispatch']['commands'], 'command'));
        self::assertSame(200.0, $controls['dispatch']['commands'][0]['value']);
        self::assertFalse($controls['heaterOn'], 'saving a setpoint does not switch the heater on');
        self::assertSame(['setTargetTemperature'], $this->auditedCommands($machine));
    }

    public function testHeaterOnWithoutASavedTargetIs422AndPublishesNothing(): void
    {
        $machine = $this->createOnlineMachine();

        $this->client->request(
            'PUT',
            '/api/machines/'.$machine->getId()->toRfc4122().'/controls',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            (string) json_encode(['heaterOn' => true]),
        );

        self::assertResponseStatusCodeSame(422, 'the heater must not start without a setpoint');

        $body = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('target temperature', strtolower($body), 'the error says what to do');

        self::assertSame([], $this->auditsFor($machine), 'a refused start writes no audit row');
        self::assertFalse($this->reload($machine)->isHeaterEnabled(), 'a refused start changes no intent');
    }

    public function testAnEmptyPlanIsReportedExplicitly(): void
    {
        $machine = $this->createOnlineMachine();

        // The machine is idle and the heater is already off: there is nothing
        // to stop, and the operator must be told so instead of a silent 200.
        $controls = $this->put($machine, ['heaterOn' => false]);

        self::assertSame('unchanged', $controls['dispatch']['state']);
        self::assertSame([], $controls['dispatch']['commands']);
        self::assertNotSame('', $controls['dispatch']['message'], 'a no-op carries a plain sentence');
        self::assertSame([], $this->auditsFor($machine));
    }

    public function testControlsExposeTheDeviceAckReasonInPlainLanguage(): void
    {
        $machine = $this->createOnlineMachine();

        $audit = new MachineCommandAudit($machine, null, MachineCommandType::SetFanA, 40.0);
        $this->em->persist($audit);
        $this->em->flush();
        $audit->acknowledge('rejected', 3);
        $this->em->flush();

        $this->client->request('GET', '/api/machines/'.$machine->getId()->toRfc4122().'/controls');
        self::assertResponseStatusCodeSame(200);

        $ack = $this->json()['data']['acks']['setFanA'] ?? null;
        self::assertIsArray($ack, 'the ack is exposed per command type');
        self::assertSame('rejected', $ack['state']);
        self::assertSame(3, $ack['reason'], 'the device reason code is kept');
        self::assertIsString($ack['reasonText']);
        self::assertStringContainsString('range', strtolower($ack['reasonText']), 'code 3 is explained in words');
    }

    public function testControlsViewCarriesThePerFanAppliedValues(): void
    {
        $machine = $this->createOnlineMachine();

        $this->client->request('GET', '/api/machines/'.$machine->getId()->toRfc4122().'/controls');
        self::assertResponseStatusCodeSame(200);

        $data = $this->json()['data'];
        foreach (['fanLinked', 'fanPercent', 'fanAPercent', 'fanBPercent', 'targetTemperatureC', 'motorSpeed'] as $field) {
            self::assertArrayHasKey($field, $data, $field.' is part of the controls contract');
        }

        self::assertArrayHasKey('fanAPercent', $data['applied']);
        self::assertArrayHasKey('fanBPercent', $data['applied']);
        self::assertNull($data['applied']['fanAPercent'], 'no telemetry yet: not reported, not 0');
        self::assertNull($data['applied']['fanBPercent']);
    }

    public function testTheAcceptedTargetIsCappedAt250C(): void
    {
        $machine = $this->createOnlineMachine();

        $this->client->request(
            'PUT',
            $this->controlsUrl($machine),
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            (string) json_encode(['targetTemperatureC' => 251]),
        );

        self::assertResponseStatusCodeSame(422, '251 C is above the accepted cap');
        self::assertStringContainsString(
            '250',
            (string) $this->client->getResponse()->getContent(),
            'the refusal names the accepted maximum',
        );

        $controls = $this->put($machine, ['targetTemperatureC' => 250]);
        self::assertSame(250, $controls['targetTemperatureC'], '250 C is still accepted');
    }

    public function testHeaterOnNeedsFreshTelemetry(): void
    {
        $machine = $this->createOnlineMachine();
        $machine->setTargetTemperatureC(200);
        $this->em->flush();

        // No reading at all: the saved target alone proves nothing.
        $this->client->request('PUT', $this->controlsUrl($machine), [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode(['heaterOn' => true]));
        self::assertResponseStatusCodeSame(422, 'no telemetry means no start');
        self::assertStringContainsString('telemetry', strtolower((string) $this->client->getResponse()->getContent()));

        // A reading older than 10 s is stale.
        $this->addTelemetry($machine, recordedAt: new \DateTimeImmutable('-30 seconds'));
        $this->client->request('PUT', $this->controlsUrl($machine), [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode(['heaterOn' => true]));
        self::assertResponseStatusCodeSame(422, 'a stale reading means no start');
        self::assertStringContainsString('older than 10 s', strtolower((string) $this->client->getResponse()->getContent()));

        self::assertFalse($this->reload($machine)->isHeaterEnabled(), 'a refused start changes no intent');
    }

    public function testHeaterOnIsRefusedWhileAFaultIsLatched(): void
    {
        $machine = $this->createOnlineMachine();
        $machine->setTargetTemperatureC(200);
        $this->em->flush();

        $this->addTelemetry($machine, faultCode: 4);

        $this->client->request('PUT', $this->controlsUrl($machine), [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode(['heaterOn' => true]));
        self::assertResponseStatusCodeSame(422, 'a latched fault refuses the start');
        self::assertStringContainsString('fault', strtolower((string) $this->client->getResponse()->getContent()));

        self::assertFalse($this->reload($machine)->isHeaterEnabled());
    }

    public function testHeaterOnIsRefusedWhenTheMachineIsOffline(): void
    {
        $machine = $this->createOnlineMachine();
        $machine->setTargetTemperatureC(200);
        $machine->markAsSeen(new \DateTimeImmutable('-5 minutes'));
        $this->em->flush();

        // Fresh sample, but the machine itself has not been seen for 5 minutes.
        $this->addTelemetry($machine);

        $this->client->request('PUT', $this->controlsUrl($machine), [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode(['heaterOn' => true]));
        self::assertResponseStatusCodeSame(422, 'an offline machine refuses the start');
        self::assertStringContainsString('offline', strtolower((string) $this->client->getResponse()->getContent()));
    }

    public function testHeaterOnStartsWithFreshTelemetryAndASavedTarget(): void
    {
        $machine = $this->createOnlineMachine();
        $machine->setTargetTemperatureC(200);
        $this->em->flush();

        $this->addTelemetry($machine);

        $controls = $this->put($machine, ['heaterOn' => true]);

        self::assertTrue($controls['heaterOn']);
        self::assertSame(
            ['setTargetTemperature', 'start'],
            array_column($controls['dispatch']['commands'], 'command'),
        );
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed> the controls view returned by the API
     */
    private function put(Machine $machine, array $payload): array
    {
        $this->client->request(
            'PUT',
            '/api/machines/'.$machine->getId()->toRfc4122().'/controls',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            (string) json_encode($payload),
        );

        self::assertResponseStatusCodeSame(200);

        $data = $this->json()['data'];
        self::assertIsArray($data);

        return $data;
    }

    /** @return array<string, mixed> */
    private function json(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private function login(): void
    {
        $this->client->request('POST', '/api/auth/login', [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode([
            'email' => $this->email,
            'password' => 'secret-password',
        ]));

        self::assertResponseStatusCodeSame(200, 'Login must succeed for the API tests to proceed.');

        $token = $this->json()['data']['token'] ?? null;
        self::assertNotEmpty($token);

        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$token);
    }

    private function createOnlineMachine(): Machine
    {
        $machine = new Machine();
        $machine->setName('Controls API Unit')
            ->setIdentifier('controls-api-'.bin2hex(random_bytes(4)))
            ->setStatus(MachineStatus::Idle)
            ->setOwner($this->user);
        $machine->markAsSeen();
        $this->em->persist($machine);
        $this->em->flush();

        return $machine;
    }

    private function controlsUrl(Machine $machine): string
    {
        return '/api/machines/'.$machine->getId()->toRfc4122().'/controls';
    }

    private function addTelemetry(
        Machine $machine,
        ?float $temperature = 21.0,
        ?float $targetTemperature = 200.0,
        ?bool $heaterState = false,
        ?int $faultCode = null,
        ?\DateTimeImmutable $recordedAt = null,
    ): MachineTelemetry {
        // A previous HTTP request may have cleared the entity manager: take
        // the machine from the current one before adding a telemetry row.
        $managed = $this->em->find(Machine::class, $machine->getId());
        if ($managed instanceof Machine) {
            $machine = $managed;
        }

        $telemetry = new MachineTelemetry();
        $telemetry->setMachine($machine)
            ->setTemperature($temperature)
            ->setTargetTemperature($targetTemperature)
            ->setHeaterState($heaterState)
            ->setFaultCode($faultCode)
            ->setRecordedAt($recordedAt ?? new \DateTimeImmutable());

        $this->em->persist($telemetry);
        $this->em->flush();

        return $telemetry;
    }

    private function reload(Machine $machine): Machine
    {
        $reloaded = $this->em->find(Machine::class, $machine->getId());
        if (!$reloaded instanceof Machine) {
            throw new \LogicException('Machine disappeared from the database.');
        }

        return $reloaded;
    }

    /**
     * @return list<string>
     */
    private function auditedCommands(Machine $machine, bool $sort = true): array
    {
        $commands = array_map(
            static fn (MachineCommandAudit $audit): string => $audit->getCommand()->value,
            $this->auditsFor($machine),
        );

        if ($sort) {
            sort($commands);
        }

        return $commands;
    }

    /** @return list<MachineCommandAudit> */
    private function auditsFor(Machine $machine): array
    {
        /** @var list<MachineCommandAudit> $rows */
        $rows = $this->em->getRepository(MachineCommandAudit::class)->findBy(['machine' => $machine]);

        return $rows;
    }
}
