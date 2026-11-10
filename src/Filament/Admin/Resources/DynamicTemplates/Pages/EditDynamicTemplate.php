<?php

namespace ByPixelTV\Dynamicservers\Filament\Admin\Resources\DynamicTemplates\Pages;

use App\Models\Allocation;
use App\Models\Egg;
use App\Models\Server;
use App\Repositories\Daemon\DaemonServerRepository;
use ByPixelTV\Dynamicservers\Filament\Admin\Resources\DynamicTemplateResource;
use ByPixelTV\Dynamicservers\Jobs\AutoScaleDynamicTemplate;
use ByPixelTV\Dynamicservers\Livewire\TemplateFileManager;
use ByPixelTV\Dynamicservers\Models\DynamicTemplate;
use ByPixelTV\Dynamicservers\Models\DynamicTemplateServer;
use ByPixelTV\Dynamicservers\Repositories\DynamicServerCommandRepository;
use ByPixelTV\Dynamicservers\Services\DynamicServerCreationService;
use ByPixelTV\Dynamicservers\Services\DynamicServerLifecycleService;
use Closure;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\StateCasts\BooleanStateCast;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Log;
use Throwable;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class EditDynamicTemplate extends EditRecord
{
    protected static string $resource = DynamicTemplateResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        if (empty($data['startup']) && !empty($data['egg_id'])) {
            $egg = Egg::query()->find($data['egg_id']);

            if ($egg) {
                $data['startup'] = collect($egg->startup_commands ?? [])->first();
            }
        }

        return $data;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Tabs::make('Tabs')
                ->persistTabInQueryString()
                ->columnSpanFull()
                ->tabs([
                    Tab::make('General')
                        ->icon('tabler-info-circle')
                        ->columns()
                        ->schema([
                            Forms\Components\TextInput::make('name')
                                ->required()
                                ->columnSpanFull(),
                            Forms\Components\Select::make('owner_id')
                                ->label('Server Owner')
                                ->relationship('owner', 'username')
                                ->searchable()
                                ->preload()
                                ->required(),
                            Forms\Components\Select::make('egg_id')
                                ->relationship('egg', 'name')
                                ->searchable()
                                ->preload()
                                ->live()
                                ->afterStateUpdated(function ($state, Set $set) {
                                    $egg = Egg::query()->find($state);

                                    if (!$egg) {
                                        return;
                                    }

                                    $set('image', collect($egg->docker_images ?? [])->first());
                                    $set('startup', collect($egg->startup_commands ?? [])->first());
                                })
                                ->required(),
                            Forms\Components\Select::make('select_image')
                                ->label('Docker Image')
                                ->live()
                                ->afterStateUpdated(fn (Set $set, $state) => $set('image', $state))
                                ->options(function (Get $get) {
                                    $egg = Egg::query()->find($get('egg_id'));
                                    $images = $egg->docker_images ?? [];

                                    return array_flip($images) + ['ghcr.io/custom-image' => 'Custom Image'];
                                })
                                ->formatStateUsing(function (Get $get) {
                                    $egg = Egg::query()->find($get('egg_id'));
                                    $images = $egg->docker_images ?? [];
                                    $current = $get('image');

                                    return in_array($current, $images) ? $current : 'ghcr.io/custom-image';
                                })
                                ->selectablePlaceholder(false)
                                ->dehydrated(false),

                            Forms\Components\TextInput::make('image')
                                ->label('Image')
                                ->required()
                                ->afterStateUpdated(function ($state, Get $get, Set $set) {
                                    $egg = Egg::query()->find($get('egg_id'));
                                    $images = $egg->docker_images ?? [];

                                    $set('select_image', in_array($state, $images) ? $state : 'ghcr.io/custom-image');
                                })
                                ->live(onBlur: true)
                                ->columnSpanFull(),
                            Forms\Components\Textarea::make('startup')
                                ->label('Startup Command')
                                ->placeholder('java -Xms128M -Xmx{{SERVER_MEMORY}}M -jar {{SERVER_JARFILE}}')
                                ->helperText('Leave empty to use the default startup command from the selected egg.')
                                ->rows(3)
                                ->columnSpanFull(),
                            Forms\Components\Select::make('node_id')
                                ->relationship('node', 'name')
                                ->searchable()
                                ->preload()
                                ->live()
                                ->required(),
                        ]),

                    Tab::make('Resources')
                        ->icon('tabler-server-2')
                        ->schema([
                            Grid::make(4)
                                ->columnSpanFull()
                                ->schema([
                                    Forms\Components\TextInput::make('memory')
                                        ->label('Memory')->inlineLabel()
                                        ->numeric()->required()
                                        ->minValue(128)
                                        ->suffix('MB')
                                        ->helperText('Unlimited memory is not supported by the panel, so a minimum of 128MB is required.')
                                        ->columnSpan(2),
                                ]),

                            Grid::make(4)
                                ->columnSpanFull()
                                ->schema([
                                    Forms\Components\ToggleButtons::make('unlimited_cpu')
                                        ->label('CPU')->inlineLabel()->inline()
                                        ->live()
                                        ->dehydrated(false)
                                        ->formatStateUsing(fn (Get $get) => (int) $get('cpu') === 0)
                                        ->stateCast(new BooleanStateCast(false, true))
                                        ->afterStateUpdated(fn (Set $set) => $set('cpu', 0))
                                        ->options([1 => 'Unlimited', 0 => 'Limited'])
                                        ->colors([1 => 'primary', 0 => 'warning'])
                                        ->columnSpan(2),

                                    Forms\Components\TextInput::make('cpu')
                                        ->label('CPU Limit')->inlineLabel()
                                        ->hidden(fn (Get $get) => $get('unlimited_cpu'))
                                        ->dehydratedWhenHidden()
                                        ->numeric()->suffix('%')
                                        ->columnSpan(2),
                                ]),

                            Grid::make(4)
                                ->columnSpanFull()
                                ->schema([
                                    Forms\Components\TextInput::make('disk')
                                        ->label('Disk')->inlineLabel()
                                        ->numeric()->required()->suffix('MB')
                                        ->columnSpan(2),
                                ]),
                        ]),

                    Tab::make('Scaling')
                        ->icon('tabler-adjustments')
                        ->columns(3)
                        ->schema([
                            Forms\Components\TextInput::make('port_range_start')
                                ->numeric()
                                ->required()
                                ->live(onBlur: true),

                            Forms\Components\TextInput::make('port_range_end')
                                ->numeric()
                                ->required()
                                ->live(onBlur: true)
                                ->rules([
                                    fn (Get $get) => function (
                                        string $attribute,
                                               $value,
                                        Closure $fail
                                    ) use ($get) {
                                        $nodeId = $get('node_id');
                                        $start = (int) $get('port_range_start');
                                        $end = (int) $value;

                                        if (!$nodeId || !$start || !$end) {
                                            return;
                                        }

                                        if ($start > $end) {
                                            $fail('The end port must be greater than or equal to the start port.');

                                            return;
                                        }

                                        $exists = Allocation::query()
                                            ->where('node_id', $nodeId)
                                            ->whereBetween('port', [$start, $end])
                                            ->exists();

                                        if (!$exists) {
                                            $fail('No allocations exist in this port range on the selected node.');
                                        }
                                    },
                                ]),

                            Forms\Components\TextInput::make('min_servers')
                                ->numeric()
                                ->default(0)
                                ->minValue(0)
                                ->required()
                                ->live(onBlur: true)
                                ->rules([
                                    fn (Get $get) => function (
                                        string $attribute,
                                               $value,
                                        Closure $fail
                                    ) use ($get) {
                                        $nodeId = $get('node_id');
                                        $start = (int) $get('port_range_start');
                                        $end = (int) $get('port_range_end');
                                        $minServers = (int) $value;

                                        if (!$nodeId || !$start || !$end) {
                                            return;
                                        }

                                        if ($start > $end) {
                                            return;
                                        }

                                        $totalAllocations = Allocation::query()
                                            ->where('node_id', $nodeId)
                                            ->whereBetween('port', [$start, $end])
                                            ->count();

                                        if ($minServers > $totalAllocations) {
                                            $fail(
                                                "Minimum servers is set to $minServers, " .
                                                "but this range only contains $totalAllocations allocation(s)."
                                            );
                                        }
                                    },
                                ]),

                            TextEntry::make('allocation_status')
                                ->label('Allocation Status')
                                ->state(function (Get $get): string {
                                    $nodeId = $get('node_id');
                                    $start = (int) $get('port_range_start');
                                    $end = (int) $get('port_range_end');
                                    $minServers = (int) ($get('min_servers') ?? 0);

                                    if (!$nodeId || !$start || !$end) {
                                        return 'Select a node and enter a port range.';
                                    }

                                    if ($start > $end) {
                                        return '❌ The start port cannot be greater than the end port.';
                                    }

                                    $query = Allocation::query()
                                        ->where('node_id', $nodeId)
                                        ->whereBetween('port', [$start, $end]);

                                    $total = (clone $query)->count();

                                    if ($total === 0) {
                                        return "❌ No allocations exist on this node between $start and $end.";
                                    }

                                    $free = (clone $query)
                                        ->whereNull('server_id')
                                        ->count();

                                    $used = $total - $free;

                                    if ($minServers > $total) {
                                        return "❌ $total allocation(s) found, but min_servers is set to $minServers.";
                                    }

                                    if ($minServers > $free) {
                                        return "⚠️ $total allocation(s) found — $free free, $used in use. " .
                                            "min_servers is $minServers, so there are currently not enough free allocations.";
                                    }

                                    return "✅ $total allocation(s) found — $free free, $used in use. " .
                                        "min_servers $minServers can be satisfied.";
                                })
                                ->columnSpanFull(),

                            TextEntry::make('rebuild_status')
                                ->label('Rebuild status')
                                ->state(fn (): string => $this->getRecord()->rebuild_error
                                    ?: ($this->getRecord()->rebuild_token
                                        ? 'Deleting existing servers. Auto healing will resume when deletion is complete.'
                                        : 'No rebuild in progress.'))
                                ->columnSpanFull(),

                            Forms\Components\Toggle::make('auto_creation')
                                ->inline(false)
                                ->columnSpanFull(),
                        ]),
                    Tab::make('Files')
                        ->icon('tabler-folder')
                        ->schema([
                            Livewire::make(
                                TemplateFileManager::class,
                                fn ($record) => [
                                    'templateId' => $record->id,
                                ]
                            ),
                        ]),
                ]),
        ]);
    }

    protected function afterCreate(): void
    {
        /** @var DynamicTemplate $record */
        $record = $this->record;

        if (!$record->auto_creation) {
            return;
        }

        AutoScaleDynamicTemplate::dispatch(
            $record->getKey()
        );
    }
    protected function getHeaderActions(): array
    {
        return [
            Action::make('delete')
                ->hiddenLabel()
                ->color('danger')
                ->tooltip('Delete')
                ->icon('tabler-trash')
                ->requiresConfirmation()
                ->action(function () {
                    $this->record->delete();

                    $this->redirect(DynamicTemplateResource::getUrl('index'));
                }),

            Action::make('save')
                ->hiddenLabel()
                ->tooltip('Save')
                ->icon('tabler-device-floppy')
                ->keyBindings(['mod+s'])
                ->action('save'),

            Action::make('apply_template')
                ->label('Apply template to servers')
                ->icon('tabler-files')
                ->color('warning')
                ->requiresConfirmation()
                ->modalHeading('Apply template to all servers?')
                ->modalDescription(
                    'All template files will be copied again to every existing server created from this template. Existing files with the same name will be overwritten.'
                )
                ->visible(
                    fn (): bool =>
                    DynamicTemplateServer::query()
                        ->where(
                            'dynamic_template_id',
                            $this->getRecord()->getKey()
                        )
                        ->exists()
                )
                ->modalSubmitActionLabel('Apply template')
                ->action(function (
                    DynamicServerCreationService $creationService
                ): void {
                    /** @var DynamicTemplate $template */
                    $template = $this->getRecord();

                    $dynamicServers = DynamicTemplateServer::query()
                        ->where(
                            'dynamic_template_id',
                            $template->getKey()
                        )
                        ->with('server')
                        ->get();

                    $updated = 0;
                    $failed = 0;

                    /** @var DynamicTemplateServer $dynamicServer */
                    foreach ($dynamicServers as $dynamicServer) {
                        /** @var Server|null $server */
                        $server = $dynamicServer->getRelation('server');

                        if (!$server) {
                            continue;
                        }

                        $errors = [];

                        try {
                            $creationService->applyTemplateFiles(
                                $template,
                                $server
                            );

                            $updated++;
                        } catch (Throwable $exception) {
                            report($exception);

                            $failed++;

                            $errors[] =
                                "{$server->name}: {$exception->getMessage()}";
                        }
                    }

                    if ($failed > 0) {
                        Notification::make()
                            ->title('Template partially applied')
                            ->body(
                                "$updated server(s) updated, {$failed} failed." .
                                (!empty($errors)
                                    ? "\n" . implode("\n", $errors)
                                    : '')
                            )
                            ->warning()
                            ->send();

                        return;
                    }

                    Notification::make()
                        ->title('Template applied')
                        ->body(
                            "{$updated} server(s) updated successfully."
                        )
                        ->success()
                        ->send();
                }),

            Action::make('execute_command')
                ->label('Execute command')
                ->icon('tabler-terminal-2')
                ->color('primary')
                ->visible(
                    fn (): bool =>
                    DynamicTemplateServer::query()
                        ->where(
                            'dynamic_template_id',
                            $this->getRecord()->getKey()
                        )
                        ->exists()
                )
                ->schema([
                    Forms\Components\TextInput::make('command')
                        ->label('Console command')
                        ->placeholder('say Hello World!')
                        ->required()
                        ->autofocus(),
                ])
                ->modalHeading('Execute command on all dynamic servers')
                ->modalDescription(
                    'The command will be sent to every running server created from this template.'
                )
                ->modalSubmitActionLabel('Execute command')
                ->action(function (
                    array $data,
                    DynamicServerCommandRepository $repository
                ): void {
                    /** @var DynamicTemplate $template */
                    $template = $this->getRecord();

                    $dynamicServers = DynamicTemplateServer::query()
                        ->where(
                            'dynamic_template_id',
                            $template->getKey()
                        )
                        ->with('server')
                        ->get();

                    $sent = 0;
                    $skipped = 0;
                    $failed = 0;

                    /** @var DynamicTemplateServer $dynamicServer */
                    foreach ($dynamicServers as $dynamicServer) {
                        /** @var Server|null $server */
                        $server = $dynamicServer->getRelation('server');

                        if (!$server) {
                            $skipped++;
                            continue;
                        }

                        try {
                            $details = app(DaemonServerRepository::class)
                                ->setServer($server)
                                ->getDetails();

                            $state = strtolower(
                                (string) ($details['state'] ?? '')
                            );

                            if ($state !== 'running') {
                                $skipped++;

                                continue;
                            }

                            $repository
                                ->setServer($server)
                                ->command(
                                    (string) $data['command']
                                );

                            $sent++;
                        } catch (Throwable $exception) {
                            report($exception);

                            Log::warning(
                                'Could not execute command on dynamic server.',
                                [
                                    'server_id' => $server->getKey(),
                                    'command' => $data['command'],
                                    'error' => $exception->getMessage(),
                                ]
                            );

                            $failed++;
                        }
                    }

                    $notification = Notification::make()
                        ->title('Command executed')
                        ->body(
                            "{$sent} server(s) received the command, "
                            . "{$skipped} skipped, "
                            . "{$failed} failed."
                        );

                    if ($failed > 0) {
                        $notification->warning();
                    } else {
                        $notification->success();
                    }

                    $notification->send();
                }),

            Action::make('delete_all_servers')
                ->label('Delete all servers')
                ->icon('tabler-server-off')
                ->color('danger')
                ->visible(
                    fn (): bool =>
                    (bool) $this->getRecord()->rebuild_token
                    || DynamicTemplateServer::query()
                        ->where(
                            'dynamic_template_id',
                            $this->getRecord()->getKey()
                        )
                        ->exists()
                )
                ->requiresConfirmation()
                ->modalHeading(function (): string {
                    $count = DynamicTemplateServer::query()
                        ->where(
                            'dynamic_template_id',
                            $this->getRecord()->getKey()
                        )
                        ->count();

                    return "Delete all {$count} dynamic servers?";
                })
                ->modalDescription(
                    'Every server will first be stopped gracefully. '
                    . 'If a server does not stop within 60 seconds, '
                    . 'it will be forcefully stopped. '
                    . 'Auto creation will also be disabled.'
                )
                ->modalSubmitActionLabel(
                    'Stop & delete all servers'
                )
                ->authorize(fn (): bool => auth()->user()->can('update', $this->getRecord()))
                ->action(function (DynamicServerLifecycleService $lifecycle): void {
                    try {
                        $count = $lifecycle->stop($this->getRecord());
                    } catch (HttpExceptionInterface $exception) {
                        Notification::make()->title('Template is busy')->body($exception->getMessage())->warning()->send();
                        return;
                    }
                    $this->refreshFormData(['auto_creation']);
                    Notification::make()
                        ->title('Server shutdown started')
                        ->body("{$count} server(s) queued for stop and deletion. Auto creation is disabled.")
                        ->success()
                        ->send();
                }),

            Action::make('rebuild_all_servers')
                ->label('Rebuild all servers')
                ->icon('tabler-refresh')
                ->color('warning')
                ->visible(
                    fn (): bool => DynamicTemplateServer::query()
                        ->where('dynamic_template_id', $this->getRecord()->getKey())
                        ->exists()
                )
                ->authorize(fn (): bool => auth()->user()->can('update', $this->getRecord()))
                ->requiresConfirmation()
                ->modalHeading('Rebuild all dynamic servers?')
                ->modalDescription(
                    'All existing servers will be stopped and deleted. After every server is deleted, '
                    . 'new servers will be created from the template to reach its minimum server count. '
                    . 'Auto creation will be enabled. This also retries a failed rebuild.'
                )
                ->modalSubmitActionLabel('Stop, delete & rebuild')
                ->action(function (DynamicServerLifecycleService $lifecycle): void {
                    try {
                        $lifecycle->rebuild($this->getRecord());
                    } catch (HttpExceptionInterface $exception) {
                        Notification::make()->title('Rebuild unavailable')->body($exception->getMessage())->warning()->send();
                        return;
                    }
                    $this->refreshFormData(['auto_creation']);
                    Notification::make()
                        ->title('Server rebuild queued')
                        ->body('Servers will be replaced after all existing servers are deleted. Auto healing is enabled.')
                        ->success()
                        ->send();
                }),
        ];
    }

    protected function getFormActions(): array
    {
        return [];
    }
}
