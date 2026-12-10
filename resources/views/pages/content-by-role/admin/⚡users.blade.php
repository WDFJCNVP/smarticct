<?php

use Livewire\Component;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use App\Events\UserInfoUpdated;
use Livewire\Attributes\Computed;
use Livewire\WithPagination;
use App\Models\User;
use App\Services\QueueManagementService;
use Illuminate\Support\Carbon;

use App\Jobs\ProcessAfterDepart;
use App\Models\Queue;
use App\Models\Vehicle;
use App\Services\OperatorImportService;
use Livewire\WithFileUploads;
use Livewire\Attributes\Locked;
use Flux\Flux;



new  #[Layout('layouts.admin-layout')] class extends Component
{
    use WithPagination, WithFileUploads;

    public $filtered_role = "";
    public $filtered_status = "";
    public $filtered_account = "";
    public $search = "";
    public $selectedUserId = null;

    public $user;

    // ===================== EXPORT OPERATORS MODAL =====================

    public string $exportDateFrom = '';
    public string $exportDateTo = '';
    public string $exportVehicleType = '';
    public string $exportStatus = '';

    // Left blank by default — an export scoped to "today" would exclude
    // almost every existing operator, so this starts as "all time" and can
    // be narrowed down from there.
    public function prepareExportModal()
    {
        $this->exportDateFrom = '';
        $this->exportDateTo = '';
        $this->exportVehicleType = '';
        $this->exportStatus = '';
    }

    public function resetExportDateRange()
    {
        $this->exportDateFrom = '';
        $this->exportDateTo = '';
    }

    public function setExportDateRangeToday()
    {
        $this->exportDateFrom = today()->toDateString();
        $this->exportDateTo = today()->toDateString();
    }

    #[Computed]
    public function exportUrl(): string
    {
        return route('admin.operators.export', array_filter([
            'from'         => $this->exportDateFrom,
            'to'           => $this->exportDateTo,
            'vehicle_type' => $this->exportVehicleType,
            'status'       => $this->exportStatus,
        ]));
    }

    #[Computed]
    public function vehicleTypes()
    {
        return Vehicle::query()->distinct()->pluck('vehicle_type');
    }

    // ===================== IMPORT OPERATORS MODAL =====================
    // The parsing, validation and saving live in OperatorImportService.
    // Imported operators are saved without an account ("No account").

    public $importFile;

    // Locked: the browser must not be able to edit the previewed rows before confirming.
    #[Locked]
    public array $importRows = [];

    public function prepareImportModal(): void
    {
        $this->reset(['importFile', 'importRows']);
        $this->resetValidation();
    }

    public function downloadImportTemplate()
    {
        $service = app(OperatorImportService::class);

        return response()->streamDownload(function () use ($service) {
            $out = fopen('php://output', 'w');
            fputcsv($out, OperatorImportService::COLUMNS);
            foreach ($service->templateRows() as $row) {
                fputcsv($out, $row);
            }
            fclose($out);
        }, 'operators-import-template.csv');
    }

    public function updatedImportFile(): void
    {
        $this->reset('importRows');

        $this->validate([
            'importFile' => 'required|file|mimes:xlsx,csv,txt|max:5120',
        ]);

        try {
            $this->importRows = app(OperatorImportService::class)->parse($this->importFile->getRealPath());
        } catch (\Throwable $e) {
            report($e);
            $this->addError('importFile', 'This file could not be read. Please use the template.');
        }
    }

    #[Computed]
    public function importValidCount(): int
    {
        return collect($this->importRows)->filter(fn ($r) => empty($r['errors']))->count();
    }

    #[Computed]
    public function importInvalidCount(): int
    {
        return count($this->importRows) - $this->importValidCount;
    }

    #[Computed]
    public function importNewOperatorCount(): int
    {
        return collect($this->importRows)
            ->filter(fn ($r) => empty($r['errors']) && empty($r['data']['operator_id']))
            ->pluck('data.operator_key')
            ->unique()
            ->count();
    }

    public function confirmImport(): void
    {
        if ($this->importValidCount === 0) {
            return;
        }

        $invalid = $this->importInvalidCount;
        $result  = app(OperatorImportService::class)->commit($this->importRows);

        $this->reset(['importFile', 'importRows']);
        unset(
            $this->getUsers,
            $this->withCardCount,
            $this->noAccountOperatorCount,
            $this->importValidCount,
            $this->importInvalidCount,
            $this->importNewOperatorCount
        );

        Flux::modal('import-operators')->close();

        $skipped = $invalid + $result['skipped'];

        Flux::toast(
            variant: 'success',
            duration: 6000,
            heading: 'Import complete.',
            text: "{$result['operators']} new operator(s) without an account and {$result['vehicles']} vehicle(s) added."
                . ($skipped ? " {$skipped} row(s) skipped." : '')
        );
    }

    public function mount() {

        app(QueueManagementService::class)->generateSchedule(today());
    }

    public function selectUser($id) {
        $this->selectedUserId = $id;
    }

    public function setRoleFilter($role) {
        $this->filtered_role = $role;
        $this->resetPage();
    }

    public function updatedFilteredStatus() {
        $this->resetPage();
    }

    public function updatedFilteredAccount() {
        $this->resetPage();
    }

    // Worst-case franchise status across an operator's vehicles,
    // for the "Docs Expiring" / "Docs Expired" badge in the users table.
    public function operatorDocumentStatus(User $user): ?string
    {
        if ($user->role !== 'operator') {
            return null;
        }

        $statuses = $user->vehicles->map(fn ($vehicle) => $vehicle->documentStatus())->filter();

        if ($statuses->contains('expired')) {
            return 'expired';
        }

        if ($statuses->contains('expiring')) {
            return 'expiring';
        }

        return null;
    }

    #[Computed]
    public function getUsers() {
        return User::with('card', 'userStatus', 'vehicles')
            ->whereIn('role', ['operator', 'commuter'])
            ->when($this->filtered_role, fn($q) => $q->where('role', $this->filtered_role))
            ->when($this->filtered_account, fn ($q) => match ($this->filtered_account) {
                'with_account'    => $q->withAccount(),
                'without_account' => $q->withoutAccount(),
                default           => $q,
            })
            ->when($this->filtered_status, function ($q) {
                match ($this->filtered_status) {
                    'active' => $q->whereDoesntHave('userStatus', function ($s) {
                        $s->where('is_deleted', true)->orWhere('status', 'suspended');
                    }),
                    'suspended' => $q->whereHas('userStatus', function ($s) {
                        $s->where('status', 'suspended')->where('is_deleted', false);
                    }),
                    'deleted' => $q->whereHas('userStatus', function ($s) {
                        $s->where('is_deleted', true);
                    }),
                    default => null,
                };
            })
            ->when($this->search, fn($q) => $q->where(function ($q2) {
                $q2->where('name', 'like', '%' . $this->search . '%')
                ->orWhere('email_address', 'like', '%' . $this->search . '%')
                ->orWhere('phone_number', 'like', '%' . $this->search . '%')
                ->orWhere('user_code', 'like', '%' . $this->search . '%');
            }))
            ->paginate(10);
    }

    #[Computed]
    public function withCardCount() {
        return User::whereIn('role', ['operator', 'commuter'])
            ->whereHas('card')
            ->count();
    }



    #[Computed]
    public function noAccountOperatorCount(): int
    {
        return User::where('role', 'operator')->withoutAccount()->count();
    }

    #[On('echo:user-info-updated,.UserInfoUpdated')]
    public function refreshUserInfo() {

        unset($this->getUsers);
        unset($this->withCardCount);
        unset($this->noAccountOperatorCount);
    }



};
?>

<div>
    <x-page-header
        description="Registered Users"
        class="mb-4"
    >
        <div class="flex items-center gap-2">
        <flux:modal.trigger name="import-operators" wire:click="prepareImportModal">
            <flux:button
                icon="arrow-up-tray"
                size="sm"
                variant="outline"
                class="font-secondary justify-center"
            >
                Import Operators
            </flux:button>
        </flux:modal.trigger>
        <flux:modal.trigger name="export-operators" wire:click="prepareExportModal">
            <flux:button
                icon="arrow-down-tray"
                size="sm"
                class="font-secondary w-full sm:w-auto justify-center !bg-black !text-white !border-0 hover:!bg-neutral-800 dark:!bg-white dark:!text-black dark:hover:!bg-neutral-200"
            >
                Export Operators
            </flux:button>
        </flux:modal.trigger>
        </div>
    </x-page-header>

    <div class="hidden sm:flex sm:items-center sm:justify-between gap-3 mb-6">
        <x-heading
            class="!font-primary !font-bold !text-light-txt-primary dark:!text-dark-txt-primary"
            style="font-size: var(--text-section-heading)"
        >
            Every commuter and operator registered in the system.
        </x-heading>

        <flux:link href="{{ route('admin.register.user') }}" wire:navigate class="w-full sm:w-auto">
            <flux:button variant="primary" icon="plus" size="sm" class="font-secondary w-full sm:w-auto justify-center bg-primary text-white hover:bg-primary-hover dark:bg-secondary dark:text-[var(--color-dark-primary)] dark:hover:bg-secondary-hover">
                Add user
            </flux:button>
        </flux:link>
    </div>

    {{-- Mobile-visible heading, since the page header above is desktop-only --}}
    <div class="sm:hidden flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 mb-6">
        <div>
            <x-heading
                size="xl"
                class="!font-primary !font-bold !text-light-txt-primary dark:!text-dark-txt-primary"
                style="font-size: var(--text-page-title)"
            >
                Users
            </x-heading>
        </div>

        <div class="flex flex-col sm:flex-row items-stretch sm:items-center gap-2 w-full sm:w-auto shrink-0">
            <flux:modal.trigger name="import-operators" wire:click="prepareImportModal">
                <flux:button
                    icon="arrow-up-tray"
                    size="sm"
                    variant="outline"
                    class="font-secondary w-full sm:w-auto justify-center"
                >
                    Import Operators
                </flux:button>
            </flux:modal.trigger>
            <flux:modal.trigger name="export-operators" wire:click="prepareExportModal">
                <flux:button
                    icon="arrow-down-tray"
                    size="sm"
                    class="font-secondary w-full sm:w-auto justify-center !bg-black !text-white !border-0 hover:!bg-neutral-800 dark:!bg-white dark:!text-black dark:hover:!bg-neutral-200"
                >
                    Export Operators
                </flux:button>
            </flux:modal.trigger>
            <flux:link href="{{ route('admin.register.user') }}" wire:navigate class="w-full sm:w-auto">
                <flux:button variant="primary" icon="plus" size="sm" class="font-secondary w-full sm:w-auto justify-center bg-primary text-white hover:bg-primary-hover dark:bg-secondary dark:text-[var(--color-dark-primary)] dark:hover:bg-secondary-hover">
                    Add user
                </flux:button>
            </flux:link>
        </div>
    </div>

    {{-- ===================== EXPORT OPERATORS MODAL ===================== --}}
    <flux:modal
        name="export-operators"
        :closable="false"
        class="w-[calc(100%-2rem)] sm:max-w-lg mx-auto rounded-xl overflow-hidden"
    >
        <div class="flex flex-col p-4 sm:p-6 !pr-4 sm:!pr-6 space-y-5 overflow-y-auto max-h-[70vh]">
            <div class="flex items-start justify-between">
                <div>
                    <flux:heading size="xl" class="!font-primary !font-bold text-light-txt-primary dark:text-dark-txt-primary">
                        Export operators
                    </flux:heading>
                    <flux:text class="mt-1 font-secondary text-sm text-light-txt-muted dark:text-dark-txt-muted">
                        Choose what to include in the spreadsheet. Leave the date range blank to include every registered vehicle.
                    </flux:text>
                </div>
                <flux:modal.close>
                    <button type="button" class="p-1 rounded-full hover:bg-light-subtle dark:hover:bg-dark-subtle text-light-txt-muted dark:text-dark-txt-muted -mt-1">
                        <flux:icon name="x-mark" class="w-5 h-5" />
                    </button>
                </flux:modal.close>
            </div>

            <flux:field>
                <flux:label class="font-secondary text-table-row font-medium text-light-txt-body dark:text-dark-txt-primary">Registered date range</flux:label>
                <div class="flex items-center gap-2">
                    <flux:input
                        type="date"
                        wire:model.live="exportDateFrom"
                        size="sm"
                        class="font-secondary text-table-row bg-light-primary dark:bg-dark-surface text-light-txt-body dark:text-dark-txt-primary border-light-bd-default dark:border-dark-bd-default"
                    />
                    <span class="text-light-txt-muted dark:text-dark-txt-muted text-sm shrink-0">to</span>
                    <flux:input
                        type="date"
                        wire:model.live="exportDateTo"
                        size="sm"
                        class="font-secondary text-table-row bg-light-primary dark:bg-dark-surface text-light-txt-body dark:text-dark-txt-primary border-light-bd-default dark:border-dark-bd-default"
                    />
                </div>
                <div class="flex items-center gap-2 mt-2">
                    <button
                        type="button"
                        wire:click="resetExportDateRange"
                        @class([
                            'px-3 py-1 rounded-md font-secondary text-xs font-medium transition-colors',
                            'bg-light-subtle dark:bg-dark-subtle text-light-txt-primary dark:text-dark-txt-primary' => $exportDateFrom === '' && $exportDateTo === '',
                            'text-light-txt-muted dark:text-dark-txt-muted hover:text-light-txt-primary dark:hover:text-dark-txt-primary' => !($exportDateFrom === '' && $exportDateTo === ''),
                        ])
                    >
                        All time
                    </button>
                    <button
                        type="button"
                        wire:click="setExportDateRangeToday"
                        @class([
                            'px-3 py-1 rounded-md font-secondary text-xs font-medium transition-colors',
                            'bg-light-subtle dark:bg-dark-subtle text-light-txt-primary dark:text-dark-txt-primary' => $exportDateFrom === today()->toDateString() && $exportDateTo === today()->toDateString(),
                            'text-light-txt-muted dark:text-dark-txt-muted hover:text-light-txt-primary dark:hover:text-dark-txt-primary' => !($exportDateFrom === today()->toDateString() && $exportDateTo === today()->toDateString()),
                        ])
                    >
                        Today
                    </button>
                </div>
            </flux:field>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <flux:field>
                    <flux:label class="font-secondary text-table-row font-medium text-light-txt-body dark:text-dark-txt-primary">Vehicle type</flux:label>
                    <flux:select
                        wire:model.live="exportVehicleType"
                        size="sm"
                        placeholder="All vehicle types"
                        class="font-secondary text-table-row bg-light-primary dark:bg-dark-surface text-light-txt-body dark:text-dark-txt-primary border-light-bd-default dark:border-dark-bd-default"
                    >
                        <flux:select.option value="">All vehicle types</flux:select.option>
                        @foreach ($this->vehicleTypes as $type)
                            <flux:select.option value="{{ $type }}">{{ $type }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </flux:field>

                <flux:field>
                    <flux:label class="font-secondary text-table-row font-medium text-light-txt-body dark:text-dark-txt-primary">Account status</flux:label>
                    <flux:select
                        wire:model.live="exportStatus"
                        size="sm"
                        placeholder="All statuses"
                        class="font-secondary text-table-row bg-light-primary dark:bg-dark-surface text-light-txt-body dark:text-dark-txt-primary border-light-bd-default dark:border-dark-bd-default"
                    >
                        <flux:select.option value="">All statuses</flux:select.option>
                        <flux:select.option value="active">Active</flux:select.option>
                        <flux:select.option value="suspended">Suspended</flux:select.option>
                    </flux:select>
                </flux:field>
            </div>

            <div class="flex flex-col-reverse sm:flex-row justify-end items-stretch sm:items-center gap-2 pt-2 border-t border-light-bd-default dark:border-dark-bd-default">
                <flux:modal.close class="w-full sm:w-auto">
                    <flux:button type="button" variant="ghost" class="w-full sm:w-auto justify-center font-secondary">
                        Cancel
                    </flux:button>
                </flux:modal.close>
                <flux:button
                    href="{{ $this->exportUrl }}"
                    icon="arrow-down-tray"
                    variant="primary"
                    class="font-secondary w-full sm:w-auto justify-center"
                >
                    Download Excel
                </flux:button>
            </div>
        </div>
    </flux:modal>

    {{-- ===================== IMPORT OPERATORS MODAL ===================== --}}
    <flux:modal
        name="import-operators"
        :closable="false"
        class="w-[calc(100%-2rem)] sm:max-w-lg md:max-w-3xl mx-auto rounded-xl overflow-hidden"
    >
        <div class="flex flex-col p-4 sm:p-6 !pr-4 sm:!pr-6 space-y-5 overflow-y-auto max-h-[70vh]">
            <div class="flex items-start justify-between">
                <div>
                    <flux:heading size="xl" class="!font-primary !font-bold text-light-txt-primary dark:text-dark-txt-primary">
                        Import operators
                    </flux:heading>
                    <flux:text class="mt-1 font-secondary text-sm text-light-txt-muted dark:text-dark-txt-muted">
                        Upload an Excel (.xlsx) or CSV file with one row per vehicle. Rows sharing a phone number (or email, or name) are added to the same operator.
                        Imported operators are saved without an account.
                    </flux:text>
                </div>
                <flux:modal.close>
                    <button type="button" class="p-1 rounded-full hover:bg-light-subtle dark:hover:bg-dark-subtle text-light-txt-muted dark:text-dark-txt-muted -mt-1">
                        <flux:icon name="x-mark" class="w-5 h-5" />
                    </button>
                </flux:modal.close>
            </div>

            <flux:field>
                <div class="flex items-center justify-between">
                    <flux:label class="font-secondary text-table-row font-medium text-light-txt-body dark:text-dark-txt-primary">Spreadsheet file</flux:label>
                    <flux:button type="button" variant="ghost" size="xs" icon="arrow-down-tray" wire:click="downloadImportTemplate" class="font-secondary">
                        Download template
                    </flux:button>
                </div>
                <flux:input type="file" wire:model="importFile" accept=".xlsx,.csv" />
                <flux:error name="importFile" />
                <div wire:loading wire:target="importFile" class="font-secondary text-xs text-light-txt-muted dark:text-dark-txt-muted mt-1">
                    Reading file…
                </div>
            </flux:field>

            @if (count($importRows))
                <div class="flex flex-wrap items-center gap-2">
                    <flux:badge color="green" size="sm">{{ $this->importValidCount }} ready</flux:badge>
                    @if ($this->importNewOperatorCount)
                        <flux:badge color="amber" size="sm">{{ $this->importNewOperatorCount }} new operator(s), no account</flux:badge>
                    @endif
                    @if ($this->importInvalidCount)
                        <flux:badge color="red" size="sm">{{ $this->importInvalidCount }} with errors (will be skipped)</flux:badge>
                    @endif
                </div>

                <div class="border border-light-bd-default dark:border-dark-bd-default rounded-lg overflow-hidden">
                    <div class="overflow-auto max-h-64">
                        <table class="w-full text-left font-secondary text-xs">
                            <thead class="sticky top-0 bg-light-subtle dark:bg-dark-secondary text-light-txt-muted dark:text-dark-txt-muted">
                                <tr>
                                    <th class="px-3 py-2">Row</th>
                                    <th class="px-3 py-2">Operator</th>
                                    <th class="px-3 py-2">Plate</th>
                                    <th class="px-3 py-2">Type</th>
                                    <th class="px-3 py-2">Status</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-light-bd-default dark:divide-dark-bd-default text-light-txt-body dark:text-dark-txt-primary">
                                @foreach ($importRows as $row)
                                    <tr wire:key="import-row-{{ $row['line'] }}">
                                        <td class="px-3 py-2 align-top">{{ $row['line'] }}</td>
                                        <td class="px-3 py-2 align-top">{{ $row['data']['operator_name'] ?: '—' }}</td>
                                        <td class="px-3 py-2 align-top">{{ $row['data']['plate_number'] ?: '—' }}</td>
                                        <td class="px-3 py-2 align-top">{{ $row['data']['vehicle_type'] ?: '—' }}</td>
                                        <td class="px-3 py-2 align-top">
                                            @if (empty($row['errors']))
                                                <span class="text-success dark:text-dark-success">
                                                    OK · {{ $row['data']['operator_id'] ? 'existing operator' : 'new operator' }}
                                                </span>
                                            @else
                                                <ul class="text-danger dark:text-dark-danger list-disc pl-4 space-y-0.5">
                                                    @foreach ($row['errors'] as $error)
                                                        <li>{{ $error }}</li>
                                                    @endforeach
                                                </ul>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endif

            <div class="flex flex-col-reverse sm:flex-row justify-end items-stretch sm:items-center gap-2 pt-2 border-t border-light-bd-default dark:border-dark-bd-default">
                <flux:modal.close class="w-full sm:w-auto">
                    <flux:button type="button" variant="ghost" class="w-full sm:w-auto justify-center font-secondary">
                        Cancel
                    </flux:button>
                </flux:modal.close>

                {{-- Only rendered when there is something valid to import --}}
                @if (count($importRows) && $this->importValidCount > 0)
                    <flux:button
                        type="button"
                        icon="arrow-up-tray"
                        wire:click="confirmImport"
                        wire:loading.attr="disabled"
                        wire:target="confirmImport"
                        class="font-secondary w-full sm:w-auto justify-center bg-primary text-white hover:bg-primary-hover dark:bg-secondary dark:text-[var(--color-dark-primary)] dark:hover:bg-secondary-hover"
                    >
                        Import {{ $this->importValidCount }} valid row(s)
                    </flux:button>
                @endif
            </div>
        </div>
    </flux:modal>

    {{-- Stat cards --}}
    <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 sm:gap-3 mb-5">
        <flux:card class="p-3 sm:p-4">
            <div class="flex items-center gap-1.5 sm:gap-2 mb-1.5">
                <div class="flex items-center justify-center w-6 h-6 sm:w-7 sm:h-7 rounded-lg bg-primary/10 dark:bg-primary/20 shrink-0">
                    <flux:icon.users class="w-3.5 h-3.5 sm:w-4 sm:h-4 text-primary dark:text-dark-txt-primary" />
                </div>
                <x-text class="font-secondary text-xs sm:text-stat-label text-light-txt-muted dark:text-dark-txt-muted">
                    Total users
                </x-text>
            </div>
            <x-text class="font-primary text-stat-value font-bold text-light-txt-primary dark:text-dark-txt-primary block">
                {{ $this->getUsers->total() }}
            </x-text>
            <x-text class="font-secondary text-xs text-light-txt-muted dark:text-dark-txt-muted">
                across all roles
            </x-text>
        </flux:card>

        <flux:card class="p-3 sm:p-4">
            <div class="flex items-center gap-1.5 sm:gap-2 mb-1.5">
                <div class="flex items-center justify-center w-6 h-6 sm:w-7 sm:h-7 rounded-lg bg-info/10 dark:bg-dark-info/20 shrink-0">
                    <flux:icon.truck class="w-3.5 h-3.5 sm:w-4 sm:h-4 text-info dark:text-dark-info" />
                </div>
                <x-text class="font-secondary text-xs sm:text-stat-label text-light-txt-muted dark:text-dark-txt-muted">
                    Operators
                </x-text>
            </div>
            <x-text class="font-primary text-stat-value font-bold text-info dark:text-dark-info block">
                {{ User::where('role', 'operator')->count() }}
            </x-text>
            <x-text class="font-secondary text-xs text-light-txt-muted dark:text-dark-txt-muted">
                @if ($this->noAccountOperatorCount > 0)
                    {{ $this->noAccountOperatorCount }} without an account
                @else
                    vehicle owners &amp; drivers
                @endif
            </x-text>
        </flux:card>

        <flux:card class="p-3 sm:p-4">
            <div class="flex items-center gap-1.5 sm:gap-2 mb-1.5">
                <div class="flex items-center justify-center w-6 h-6 sm:w-7 sm:h-7 rounded-lg bg-success/10 dark:bg-dark-success/20 shrink-0">
                    <flux:icon.credit-card class="w-3.5 h-3.5 sm:w-4 sm:h-4 text-success dark:text-dark-success" />
                </div>
                <x-text class="font-secondary text-xs sm:text-stat-label text-light-txt-muted dark:text-dark-txt-muted">
                    With card
                </x-text>
            </div>
            <x-text class="font-primary text-stat-value font-bold text-success dark:text-dark-success block">
                {{ $this->withCardCount }}
            </x-text>
            <x-text class="font-secondary text-xs text-light-txt-muted dark:text-dark-txt-muted">
                {{ $this->getUsers->total() - $this->withCardCount }} awaiting issuance
            </x-text>
        </flux:card>

        <flux:card class="p-3 sm:p-4">
            <div class="flex items-center gap-1.5 sm:gap-2 mb-1.5">
                <div class="flex items-center justify-center w-6 h-6 sm:w-7 sm:h-7 rounded-lg bg-warning/10 dark:bg-dark-warning/20 shrink-0">
                    <flux:icon.calendar-days class="w-3.5 h-3.5 sm:w-4 sm:h-4 text-warning dark:text-dark-warning" />
                </div>
                <x-text class="font-secondary text-xs sm:text-stat-label text-light-txt-muted dark:text-dark-txt-muted">
                    Registered today
                </x-text>
            </div>
            <x-text class="font-primary text-stat-value font-bold text-warning dark:text-dark-warning block">
                {{ User::whereIn('role', ['operator', 'commuter'])->whereDate('created_at', today())->count() }}
            </x-text>
            <x-text class="font-secondary text-xs text-light-txt-muted dark:text-dark-txt-muted">
                new sign-ups
            </x-text>
        </flux:card>
    </div>

    {{-- Filter pills + search --}}
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 mb-6">
        <div class="flex sm:inline-flex items-center gap-1.5 p-1.5 rounded-lg bg-light-subtle dark:bg-dark-subtle w-full sm:w-fit">
            @foreach ([
                ''          => 'All',
                'commuter'  => 'Commuters',
                'operator'  => 'Operators',
            ] as $value => $label)
                <button
                    type="button"
                    wire:click="setRoleFilter('{{ $value }}')"
                    class="flex-1 sm:flex-none px-5 sm:px-6 py-2 rounded-md font-secondary text-sm sm:text-table-row font-medium text-center transition-colors cursor-pointer
                        {{ $filtered_role === $value
                            ? 'bg-light-secondary dark:bg-dark-secondary text-light-txt-primary dark:text-dark-txt-primary shadow-sm'
                            : 'text-light-txt-muted dark:text-dark-txt-muted hover:text-light-txt-body dark:hover:text-dark-txt-body' }}"
                >
                    {{ $label }}
                </button>
            @endforeach
        </div>

        <div class="flex flex-col sm:flex-row items-stretch sm:items-center sm:justify-end gap-2 w-full sm:flex-1">
            <flux:select
                wire:model.live="filtered_status"
                placeholder="All statuses"
                class="w-full sm:w-44 font-secondary text-table-row dark:bg-dark-secondary dark:border-dark-bd-default dark:text-dark-txt-primary"
            >
                <flux:select.option value="">All statuses</flux:select.option>
                <flux:select.option value="active">Active</flux:select.option>
                <flux:select.option value="suspended">Suspended</flux:select.option>
                <flux:select.option value="deleted">Deleted</flux:select.option>
            </flux:select>
            <flux:select
                wire:model.live="filtered_account"
                placeholder="All accounts"
                class="w-full sm:w-44 font-secondary text-table-row dark:bg-dark-secondary dark:border-dark-bd-default dark:text-dark-txt-primary"
            >
                <flux:select.option value="">All accounts</flux:select.option>
                <flux:select.option value="with_account">With account</flux:select.option>
                <flux:select.option value="without_account">No account</flux:select.option>
            </flux:select>

            <div class="w-full sm:flex-1 sm:max-w-md">
                <flux:input
                    type="text"
                    wire:model.live.debounce.300ms="search"
                    placeholder="Search name, ID, email or phone"
                    class="w-full font-secondary text-table-row dark:bg-dark-secondary dark:border-dark-bd-default dark:text-dark-txt-primary"
                    icon="magnifying-glass"
                />
            </div>
        </div>
    </div>

    <flux:card class="mb-4 p-0! overflow-hidden">
        <div class="overflow-x-auto">
            <flux:table container:class="md:max-h-160">
                <flux:table.columns sticky class="bg-light-subtle/50 dark:bg-dark-secondary/50 font-secondary text-nav-label text-light-txt-muted dark:text-dark-txt-muted">
                    <flux:table.column align="center" class="px-3! md:px-4! py-2">User</flux:table.column>
                    <flux:table.column align="center" class="px-2 md:px-4 py-2">Role</flux:table.column>
                    <flux:table.column align="center" class="px-2 md:px-4 py-2">Contact No.</flux:table.column>
                    <flux:table.column align="center" class="hidden lg:table-cell px-2 md:px-4 py-2">Address</flux:table.column>
                    <flux:table.column align="center" class="px-2! md:px-4! py-2">Details</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @forelse ($this->getUsers as $user)
                        <flux:table.row :key="$user->id">
                            <flux:table.cell class="px-3! md:px-4! py-2.5">
                                <div class="flex items-center gap-2.5">
                                    <flux:avatar size="sm" src="{{ $user->avatar_url }}" name="{{ $user->name }}" />
                                    <div class="min-w-0 flex flex-col">
                                        <span class="font-secondary text-xs md:text-table-row font-medium text-light-txt-body dark:text-dark-txt-primary truncate flex items-center gap-1.5">
                                            {{ $user->name }}
                                            @php
                                                // Collect every flag for this user; they're shown as ONE icon
                                                // with a tooltip listing each status (most severe first).
                                                $docStatus = $this->operatorDocumentStatus($user);
                                                $flags = [];

                                                if ($user->isDeleted()) {
                                                    $flags[] = ['label' => 'Deleted', 'hint' => 'This user has been deleted.', 'dot' => 'bg-zinc-400', 'severe' => true];
                                                } elseif ($user->isSuspended()) {
                                                    $flags[] = ['label' => 'Suspended', 'hint' => 'This account is suspended.', 'dot' => 'bg-red-500', 'severe' => true];
                                                }

                                                if ($docStatus === 'expired') {
                                                    $flags[] = ['label' => 'Docs Expired', 'hint' => 'Franchise documents have expired.', 'dot' => 'bg-red-500', 'severe' => true];
                                                } elseif ($docStatus === 'expiring') {
                                                    $flags[] = ['label' => 'Docs Expiring', 'hint' => 'Franchise documents are about to expire.', 'dot' => 'bg-orange-500', 'severe' => false];
                                                }

                                                if (! $user->hasAccount()) {
                                                    $flags[] = ['label' => 'No account', 'hint' => 'This user has no account yet.', 'dot' => 'bg-amber-500', 'severe' => false];
                                                }

                                                $hasSevereFlag = collect($flags)->contains('severe', true);
                                            @endphp

                                            @if (count($flags) > 0)
                                                <flux:tooltip position="top">
                                                    <flux:button
                                                        type="button"
                                                        variant="ghost"
                                                        size="xs"
                                                        inline
                                                        icon="exclamation-circle"
                                                        aria-label="{{ count($flags) }} notice(s): {{ collect($flags)->pluck('label')->join(', ') }}"
                                                        class="shrink-0 {{ $hasSevereFlag ? 'text-red-500! dark:text-red-400!' : 'text-amber-500! dark:text-amber-400!' }}"
                                                    />
                                                    <flux:tooltip.content class="max-w-64 space-y-1.5 font-secondary">
                                                        @foreach ($flags as $flag)
                                                            <div class="flex items-start gap-2">
                                                                <span class="mt-1.5 size-2 shrink-0 rounded-full {{ $flag['dot'] }}"></span>
                                                                <div class="text-left">
                                                                    <p class="text-xs font-semibold leading-tight">{{ $flag['label'] }}</p>
                                                                    <p class="text-xs opacity-80 leading-tight">{{ $flag['hint'] }}</p>
                                                                </div>
                                                            </div>
                                                        @endforeach
                                                    </flux:tooltip.content>
                                                </flux:tooltip>
                                            @endif
                                        </span>
                                        <span class="font-secondary text-xs text-light-txt-muted dark:text-dark-txt-muted truncate">
                                            {{ $user->email_address ?: 'No email on record' }}
                                        </span>
                                    </div>
                                </div>
                            </flux:table.cell>

                            <flux:table.cell align="center" class="px-2 md:px-4 py-2.5">
                                @if ($user->role === 'operator')
                                    <flux:badge color="blue" size="sm" class="font-secondary text-badge text-xs">Operator</flux:badge>
                                @else
                                    <flux:badge color="yellow" size="sm" class="font-secondary text-badge text-xs">Commuter</flux:badge>
                                @endif
                            </flux:table.cell>

                            <flux:table.cell align="center" class="px-2 md:px-4 py-2.5 font-secondary text-xs md:text-table-row text-light-txt-body dark:text-dark-txt-primary whitespace-nowrap">
                                @if ($user->phone_number)
                                    {{ $user->phone_number }}
                                @else
                                    <span class="text-light-txt-muted dark:text-dark-txt-muted">—</span>
                                @endif
                            </flux:table.cell>

                            <flux:table.cell align="center" class="hidden lg:table-cell px-2 md:px-4 py-2.5 font-secondary text-xs md:text-timestamp text-light-txt-muted dark:text-dark-txt-muted max-w-48 truncate">
                                {{ $user->address ?: '—' }}
                            </flux:table.cell>

                            <flux:table.cell align="center" class="px-2! md:px-4! py-2.5">
                                <flux:link href="/admin/edit/user/{{ $user->id }}" wire:navigate>
                                    <flux:button variant="ghost" size="sm" class="font-secondary text-xs md:text-table-row">
                                        View
                                    </flux:button>
                                </flux:link>
                            </flux:table.cell>
                        </flux:table.row>

                    @empty
                        <flux:table.row>
                            <flux:table.cell colspan="5" class="px-2 md:px-4 py-4">
                                <div class="flex flex-col items-center justify-center py-6 md:py-12 gap-2">
                                    <flux:icon.users class="w-6 h-6 md:w-8 md:h-8 text-light-txt-muted dark:text-dark-txt-muted" />
                                    <x-text class="font-secondary text-sm md:text-table-row text-light-txt-muted dark:text-dark-txt-muted">
                                        No users found.
                                    </x-text>
                                    @if ($this->search)
                                        <x-text class="font-secondary text-xs md:text-timestamp text-light-txt-muted dark:text-dark-txt-muted">
                                            Try a different search term.
                                        </x-text>
                                    @elseif ($this->filtered_status)
                                        <x-text class="font-secondary text-xs md:text-timestamp text-light-txt-muted dark:text-dark-txt-muted">
                                            No {{ $this->filtered_status }} users found.
                                        </x-text>
                                    @elseif ($this->filtered_role)
                                        <x-text class="font-secondary text-xs md:text-timestamp text-light-txt-muted dark:text-dark-txt-muted">
                                            No {{ $this->filtered_role }}s registered yet.
                                        </x-text>
                                    @endif
                                </div>
                            </flux:table.cell>
                        </flux:table.row>
                    @endforelse
                </flux:table.rows>
            </flux:table>
        </div>

        @if ($this->getUsers->hasPages())
            <div class="flex flex-wrap items-center justify-end gap-2 px-3 sm:px-4 py-2 border-t border-light-bd-default dark:border-dark-bd-default bg-light-secondary dark:bg-dark-secondary">
                {{ $this->getUsers->links() }}
            </div>
        @endif
    </flux:card>

{{-- <livewire:pages::content-by-role.admin.pending-users /> --}}
</div>