<?php

namespace ByPixelTV\Dynamicservers\Services;

use ByPixelTV\Dynamicservers\Jobs\RebuildDynamicTemplate;
use ByPixelTV\Dynamicservers\Jobs\StopAndDeleteDynamicServer;
use ByPixelTV\Dynamicservers\Models\DynamicTemplate;
use ByPixelTV\Dynamicservers\Models\DynamicTemplateServer;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

class DynamicServerLifecycleService
{
    public static function locked(int $templateId, Closure $callback): mixed
    {
        $lock = Cache::lock("dynamicservers:lifecycle:{$templateId}", 180);
        abort_unless($lock->get(), 409, 'Another template operation is in progress. Retry shortly.');

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }

    public function stop(DynamicTemplate $template): int
    {
        return self::locked($template->getKey(), function () use ($template) {
            $template->refresh();
            // Clearing the token cancels any queued rebuild continuation.
            $template->forceFill([
                'auto_creation' => false,
                'rebuild_token' => null,
                'rebuild_error' => null,
            ])->save();

            $ids = DynamicTemplateServer::query()
                ->where('dynamic_template_id', $template->getKey())
                ->pluck('server_id');

            foreach ($ids as $id) {
                StopAndDeleteDynamicServer::dispatch((int) $id);
            }

            return $ids->count();
        });
    }

    public function rebuild(DynamicTemplate $template): string
    {
        return self::locked($template->getKey(), function () use ($template) {
            $template->refresh();
            abort_if($template->rebuild_token && ! $template->rebuild_error, 409, 'A rebuild is already in progress.');
            $token = (string) Str::uuid();
            $template->forceFill([
                'auto_creation' => true,
                'rebuild_token' => $token,
                'rebuild_error' => null,
            ])->save();

            try {
                RebuildDynamicTemplate::dispatch($template->getKey(), $token);
            } catch (Throwable $exception) {
                $template->forceFill(['rebuild_error' => 'Could not queue rebuild. Check the queue connection, then retry rebuild or stop all servers.'])->saveQuietly();
                throw $exception;
            }

            return $token;
        });
    }

    public function configure(DynamicTemplate $template, array $data): DynamicTemplate
    {
        return self::locked($template->getKey(), function () use ($template, $data) {
            $template->refresh();
            abort_if((bool) $template->rebuild_token, 409, 'Stop or finish the rebuild before changing auto creation.');
            $template->update($data);

            return $template;
        });
    }
}
