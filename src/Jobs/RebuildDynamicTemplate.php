<?php

namespace ByPixelTV\Dynamicservers\Jobs;

use ByPixelTV\Dynamicservers\Models\DynamicTemplate;
use ByPixelTV\Dynamicservers\Models\DynamicTemplateServer;
use ByPixelTV\Dynamicservers\Repositories\DynamicServerRepository;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Throwable;

class RebuildDynamicTemplate implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 0;

    public int $maxExceptions = 3;

    public int $timeout = 120;

    public int $backoff = 15;

    public function __construct(public int $templateId, public string $token) {}

    public function handle(DynamicServerRepository $repository): void
    {
        $lock = Cache::lock("dynamicservers:lifecycle:{$this->templateId}", 180);
        if (! $lock->get()) {
            $this->release(5);

            return;
        }

        try {
            $template = DynamicTemplate::query()->find($this->templateId);
            if (! $template || $template->rebuild_token !== $this->token) {
                return;
            }

            $dynamicServer = DynamicTemplateServer::query()
                ->where('dynamic_template_id', $this->templateId)
                ->orderBy('id')->first();

            if ($dynamicServer) {
                if ($dynamicServer->server()->exists()) {
                    (new StopAndDeleteDynamicServer($dynamicServer->server_id, true))->handle($repository);
                } else {
                    $dynamicServer->delete();
                }
                // Continue only after this deletion succeeds. No replacements can
                // be created while the durable rebuild token is present.
                $this->release(1);

                return;
            }

            AutoScaleDynamicTemplate::dispatch($this->templateId)->delay(now()->addSecond());
            $template->forceFill(['rebuild_token' => null, 'rebuild_error' => null])->save();
        } finally {
            $lock->release();
        }
    }

    public function failed(?Throwable $exception): void
    {
        // Keep scaling paused on failure. Rebuild can be retried, or stop can
        // cancel it, without silently replacing a partially deleted fleet.
        DynamicTemplate::query()->whereKey($this->templateId)
            ->where('rebuild_token', $this->token)
            ->update(['rebuild_error' => 'Rebuild failed. Check the queue logs, then retry rebuild or stop all servers.']);
    }
}
