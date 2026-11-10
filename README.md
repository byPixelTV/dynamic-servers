# Dynamic servers

Create and maintain Pelican servers from saved templates. A running queue worker and a shared cache store with atomic locks (such as Redis or the database cache) are required. Use an asynchronous queue connection. Configure the queue's `retry_after` to exceed job timeouts (the existing file-copy job can run for 300 seconds).

## Updating

Deploy the plugin files, run `php artisan migrate --force` from the panel directory, refresh the route cache if your installation uses it, and restart queue workers with `php artisan queue:restart`. The migration adds persistent rebuild state to templates. The panel discovers enabled plugin migrations automatically.

## Controls

The template editor has two separate actions:

- **Delete all servers** stops and deletes the template's servers and disables auto creation. It also cancels a queued or paused rebuild.
- **Rebuild all servers** enables auto creation, stops and deletes every existing server, then creates replacements to satisfy `min_servers`. Auto healing stays enabled. Set a minimum above zero to get replacements. The old fleet is deleted before replacements are created; this operation causes downtime.

The rebuild status appears in the template editor and API. If deletion fails repeatedly, scaling stays paused and `rebuild_error` explains recovery. Resolve the Wings/queue issue and retry **Rebuild all servers**, or use **Delete all servers** to cancel it. Failed rebuilds retain their state across worker restarts.

## API

Base URL: `/api/application/dynamicservers`

Send `Authorization: Bearer YOUR_API_KEY`, `Accept: application/json`, and `Content-Type: application/json` for JSON bodies. The existing application API authentication, administrator checks, IP restrictions, and rate limits apply.

Enable the **dynamicTemplate** resource on the application API key: Read for GET/HEAD requests, Write for mutations. The key's user must also have `view dynamicTemplate`, `createServer dynamicTemplate` for creation, or `update dynamicTemplate` for other mutations. Root administrators may use account API keys under the panel's existing rules. Panel sessions follow the panel's normal role authorization.

| Method | Path | Behavior / body |
| --- | --- | --- |
| GET | `/templates` | Paginated template summaries; optional `per_page` (1–100, default 25) and `page`. |
| GET | `/templates/{id}` | Template configuration, rebuild status, live counts and server list. |
| GET | `/status` | Live counts and server list across all dynamic templates. |
| POST | `/templates/{id}/servers` | Create servers from the template; `{"amount": 2}` (1–100, default 1). |
| POST | `/templates/{id}/stop` | Disable auto creation and queue stop/deletion for this template's servers. |
| POST | `/stop` | Disable auto creation and queue stop/deletion across all templates. |
| POST | `/templates/{id}/rebuild` | Delete the old fleet, then restore `min_servers` with auto healing enabled. Also retries a failed rebuild. |
| PATCH | `/templates/{id}` | Update `auto_creation` and/or `min_servers` (0–1000). Enabling auto creation queues reconciliation. Lowering the minimum does not delete excess servers. |

IDs are numeric template IDs. Only servers belonging to this plugin are affected. Creating servers does not change auto creation. New servers install, receive template files, and start asynchronously.

Successful creation returns `201`, and queued shutdown/rebuild operations return `202`. Creation returns the IDs of every successfully created server: if a later creation fails, `207` reports partial completion; if none are created, `409` reports failure. The global stop endpoint also returns `207` when some templates are busy; retry those templates individually. Invalid input returns `422`, denied access `403`, and unknown templates `404` under the panel's normal error handling.

Controls return `409` when another operation holds the template lock. Creation and configuration changes also return `409` while rebuilding. Poll the template endpoint for `rebuilding`, `rebuild_error`, and live counts. Once deletion finishes, `rebuilding` becomes false and the normal autoscaler restores the minimum; replacement installation can still be in progress.

### Examples

Create two servers:

```sh
curl -X POST 'https://panel.example.com/api/application/dynamicservers/templates/1/servers' \
  -H 'Authorization: Bearer YOUR_API_KEY' \
  -H 'Accept: application/json' \
  -H 'Content-Type: application/json' \
  -d '{"amount":2}'
```

Get the number currently running:

```sh
curl 'https://panel.example.com/api/application/dynamicservers/status' \
  -H 'Authorization: Bearer YOUR_API_KEY' \
  -H 'Accept: application/json'
```

Read `data.counts.running`. The response also includes `total`, `starting`, `stopping`, `offline`, `missing`, `installing`, and `unknown` counts, plus each server's ID, UUID, template ID, name, and state. Counts query Wings live; `total` counts existing panel server records, not just running containers. Connection failures are reported as `unknown`, while a confirmed Wings 404 is `missing`. Counts are a snapshot collected across requests, so state can change during polling.

Rebuild a template without disabling auto healing:

```sh
curl -X POST 'https://panel.example.com/api/application/dynamicservers/templates/1/rebuild' \
  -H 'Authorization: Bearer YOUR_API_KEY' \
  -H 'Accept: application/json'
```

Resume auto healing or change its minimum:

```sh
curl -X PATCH 'https://panel.example.com/api/application/dynamicservers/templates/1' \
  -H 'Authorization: Bearer YOUR_API_KEY' \
  -H 'Accept: application/json' \
  -H 'Content-Type: application/json' \
  -d '{"auto_creation":true,"min_servers":3}'
```

## Tests

The isolated suite uses SQLite in memory, a fake queue, and mocked Wings responses. It never operates on real servers.

```sh
PELICAN_PATH=/path/to/pelican /path/to/pelican/vendor/bin/phpunit -c phpunit.xml
```

When the panel checkout is alongside this repository at `../pelican`, `PELICAN_PATH` is optional.
