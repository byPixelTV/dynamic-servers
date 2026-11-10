<?php

namespace ByPixelTV\Dynamicservers\Http\Controllers;

use ByPixelTV\Dynamicservers\Http\Requests\DynamicServerApiRequest;
use ByPixelTV\Dynamicservers\Models\DynamicTemplate;
use ByPixelTV\Dynamicservers\Services\DynamicServerCreationService;
use ByPixelTV\Dynamicservers\Services\DynamicServerLifecycleService;
use ByPixelTV\Dynamicservers\Services\DynamicServerStatusService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class DynamicServerController
{
    public function index(DynamicServerApiRequest $request): JsonResponse
    {
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $page = DynamicTemplate::query()->orderBy('id')->paginate($data['per_page'] ?? 25);
        $page->through(fn ($template) => $this->templateData($template));

        return response()->json($page);
    }

    public function show(DynamicServerApiRequest $request, DynamicTemplate $template, DynamicServerStatusService $status): JsonResponse
    {
        return response()->json(['data' => $this->templateData($template) + $status->status($template->getKey())]);
    }

    public function status(DynamicServerApiRequest $request, DynamicServerStatusService $status): JsonResponse
    {
        return response()->json(['data' => $status->status()]);
    }

    public function create(DynamicServerApiRequest $request, DynamicTemplate $template, DynamicServerCreationService $creation): JsonResponse
    {
        $data = $request->validate(['amount' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $servers = [];
        $failed = false;
        for ($i = 0; $i < ($data['amount'] ?? 1); $i++) {
            try {
                $server = $creation->create($template);
                $servers[] = ['id' => $server->getKey(), 'uuid' => $server->uuid, 'name' => $server->name];
            } catch (HttpExceptionInterface $exception) {
                if (! $servers) {
                    throw $exception;
                }
                $failed = true;
                break;
            } catch (Throwable $exception) {
                report($exception);
                $failed = true;
                break;
            }
        }

        return response()->json([
            'data' => $servers,
            'meta' => ['created' => count($servers), 'requested' => $data['amount'] ?? 1],
            'message' => $failed ? 'Creation incomplete. Check template dependencies, free allocations, and panel logs.' : 'Servers created; installation and startup are asynchronous.',
        ], $failed ? ($servers ? 207 : 409) : 201);
    }

    public function stop(DynamicServerApiRequest $request, DynamicTemplate $template, DynamicServerLifecycleService $lifecycle): JsonResponse
    {
        return response()->json(['data' => ['queued' => $lifecycle->stop($template)], 'message' => 'Auto creation disabled. Servers queued for stop and deletion.'], 202);
    }

    public function stopAll(DynamicServerApiRequest $request, DynamicServerLifecycleService $lifecycle): JsonResponse
    {
        $results = [];
        foreach (DynamicTemplate::query()->orderBy('id')->cursor() as $template) {
            try {
                $results[] = ['template_id' => $template->getKey(), 'queued' => $lifecycle->stop($template), 'status' => 'accepted'];
            } catch (HttpExceptionInterface $exception) {
                $results[] = ['template_id' => $template->getKey(), 'status' => 'busy'];
            }
        }

        return response()->json(['data' => $results], collect($results)->contains('status', 'busy') ? 207 : 202);
    }

    public function rebuild(DynamicServerApiRequest $request, DynamicTemplate $template, DynamicServerLifecycleService $lifecycle): JsonResponse
    {
        return response()->json(['data' => ['rebuild_token' => $lifecycle->rebuild($template)], 'message' => 'Rebuild queued. Auto healing will restore min_servers after all existing servers are deleted.'], 202);
    }

    public function update(DynamicServerApiRequest $request, DynamicTemplate $template, DynamicServerLifecycleService $lifecycle): JsonResponse
    {
        $data = $request->validate([
            'auto_creation' => ['sometimes', 'required', 'boolean'],
            'min_servers' => ['sometimes', 'required', 'integer', 'min:0', 'max:1000'],
        ]);

        return response()->json(['data' => $this->templateData($lifecycle->configure($template, $data))]);
    }

    private function templateData(DynamicTemplate $template): array
    {
        return [
            'id' => $template->getKey(), 'name' => $template->name,
            'node_id' => $template->node_id, 'egg_id' => $template->egg_id,
            'min_servers' => (int) $template->min_servers,
            'auto_creation' => (bool) $template->auto_creation,
            'rebuilding' => (bool) $template->rebuild_token,
            'rebuild_token' => $template->rebuild_token, 'rebuild_error' => $template->rebuild_error,
        ];
    }
}
