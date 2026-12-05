<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Api\ApiResponse;
use App\Service\Machine\MachineControlService;
use App\Service\Machine\MachineQueryService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Operator controls of a machine: cooling fans, stepper motor speed, heater
 * target.
 *
 * PUT saves the intent AND dispatches the matching guarded command through
 * the existing command pipeline (see MachineControlService /
 * MachineControlDispatcher). The response keeps the two apart: `dispatch` is
 * what happened to the command, `applied` is what the machine last reported
 * in telemetry, `acks` is the device's command_ack per command type. Only
 * the guarded command endpoint can reach a machine, and telemetry remains
 * the only proof of execution.
 */
final class MachineControlController
{
    public function __construct(
        private readonly MachineQueryService $queryService,
        private readonly MachineControlService $controls,
    ) {
    }

    /**
     * GET /api/machines/{id}/controls — the saved desired state.
     */
    #[Route('/api/machines/{id}/controls', name: 'api_machine_controls_show', methods: ['GET'])]
    public function show(string $id): JsonResponse
    {
        $machine = $this->queryService->getMachine($id);

        return ApiResponse::success($this->controls->view($machine));
    }

    /**
     * PUT /api/machines/{id}/controls — save a partial desired state and
     * dispatch the changed setpoints to the machine.
     *
     * Strict ownership, like the command endpoint: an admin may read a
     * machine, but only its owner sets what it should do.
     */
    #[Route('/api/machines/{id}/controls', name: 'api_machine_controls_update', methods: ['PUT'])]
    public function update(string $id, Request $request): JsonResponse
    {
        $machine = $this->queryService->getMachineStrict($id);

        return ApiResponse::success($this->controls->update($machine, $this->decodeBody($request)));
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeBody(Request $request): array
    {
        $content = $request->getContent();
        if ('' === trim($content)) {
            throw new BadRequestHttpException('Request body must be a JSON object.');
        }

        try {
            $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new BadRequestHttpException('Request body is not valid JSON.');
        }

        return \is_array($decoded) ? $decoded : throw new BadRequestHttpException('Request body must be a JSON object.');
    }
}
