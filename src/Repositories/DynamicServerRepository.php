<?php

namespace ByPixelTV\Dynamicservers\Repositories;

use App\Repositories\Daemon\DaemonServerRepository;
use Illuminate\Http\Client\RequestException;

class DynamicServerRepository extends DaemonServerRepository
{
    /**
     * Preserve connection errors so an unreachable node is never counted as
     * an offline server or treated as confirmation that deletion succeeded.
     */
    public function getDetails(int $timeout = 1): array
    {
        try {
            return $this->getHttpClient()->connectTimeout($timeout)->timeout($timeout)
                ->get("/api/servers/{$this->server->uuid}")->throw()->json();
        } catch (RequestException $exception) {
            if ($exception->response->status() === 404) {
                return ['state' => 'missing'];
            }

            throw $exception;
        }
    }

    public function delete(): void
    {
        try {
            $this->getHttpClient()->delete("/api/servers/{$this->server->uuid}")->throw();
        } catch (RequestException $exception) {
            // Retrying after Wings deleted a server but the database write
            // failed must still be able to complete the database cleanup.
            if ($exception->response->status() !== 404) {
                throw $exception;
            }
        }
    }
}
