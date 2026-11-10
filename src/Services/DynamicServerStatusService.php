<?php

namespace ByPixelTV\Dynamicservers\Services;

use App\Enums\ServerState;
use ByPixelTV\Dynamicservers\Models\DynamicTemplateServer;
use ByPixelTV\Dynamicservers\Repositories\DynamicServerRepository;
use Throwable;

class DynamicServerStatusService
{
    public function status(?int $templateId = null): array
    {
        $servers = [];
        $counts = array_fill_keys(['total', 'running', 'starting', 'stopping', 'offline', 'missing', 'installing', 'unknown'], 0);
        DynamicTemplateServer::query()->when($templateId !== null, fn ($query) => $query->where('dynamic_template_id', $templateId))
            ->with('server')->chunkById(100, function ($links) use (&$servers, &$counts) {
                foreach ($links as $link) {
                    $server = $link->server;
                    if (! $server) {
                        continue;
                    }
                    $state = 'unknown';
                    try {
                        if ($server->status !== null) {
                            $state = $server->status === ServerState::Installing ? 'installing' : 'unknown';
                        } else {
                            $details = app(DynamicServerRepository::class)->setServer($server)->getDetails();
                            $state = strtolower((string) ($details['state'] ?? 'unknown'));
                        }
                    } catch (Throwable $exception) {
                        report($exception);
                    }
                    if (! array_key_exists($state, $counts) || $state === 'total') {
                        $state = 'unknown';
                    }
                    $counts['total']++;
                    $counts[$state]++;
                    $servers[] = [
                        'id' => $server->getKey(), 'uuid' => $server->uuid,
                        'name' => $server->name, 'template_id' => $link->dynamic_template_id,
                        'state' => $state,
                    ];
                }
            });

        return ['counts' => $counts, 'servers' => $servers];
    }
}
