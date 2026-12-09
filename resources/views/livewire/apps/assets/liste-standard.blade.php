<?php

use Hwkdo\IntranetAppAssets\Exports\AssetsTableExport;
use Hwkdo\IntranetAppAssets\Enums\ReturnScheduleType;
use Hwkdo\IntranetAppAssets\Models\Asset;
use Hwkdo\IntranetAppAssets\Models\AssetHistory;
use Hwkdo\IntranetAppAssets\Models\AssetReturn;
use Hwkdo\IntranetAppAssets\Models\AssetType;
use Hwkdo\IntranetAppAssets\Models\Handover;
use Hwkdo\IntranetAppAssets\Models\IntranetAppAssetsSettings;
use Hwkdo\IntranetAppAssets\Services\AssetAdminMarkClarificationService;
use Hwkdo\IntranetAppAssets\Services\AssetLocationDisplayResolver;
use Hwkdo\IntranetAppAssets\Livewire\Concerns\SortsAssetTable;
use Hwkdo\IntranetAppAssets\Support\AssetListeAdminActions;
use Hwkdo\IntranetAppAssets\Support\BulkAdminWorkflowSession;
use Flux\Flux;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Session as SessionAttribute;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Maatwebsite\Excel\Facades\Excel;

new #[Layout('components.layouts.app')] #[Title('Alle Assets (Tabellenstandard)')] class extends Component
{
    use SortsAssetTable;
    use WithPagination {
        gotoPage as private gotoPageWithoutFocus;
        nextPage as private nextPageWithoutFocus;
        previousPage as private previousPageWithoutFocus;
    }

    #[Url(as: 'q')]
    public string $search = '';

    /** @var list<int|string> */
    #[Url(as: 'types')]
    public array $typeIds = [];

    #[Url]
    public string $statusFilter = '';

    /** @var list<string> */
    #[SessionAttribute(key: 'intranet_app_assets.liste_standard.columns')]
    public array $hiddenColumns = ['type', 'model', 'vendor'];

    #[SessionAttribute(key: 'intranet_app_assets.liste_standard.compact')]
    public bool $compact = false;

    #[SessionAttribute(key: 'intranet_app_assets.liste_standard.per_page')]
    public int $perPage = 25;

    /** @var list<int> */
    public array $selectedAssetIds = [];

    public bool $selectPage = false;

    public string $bulkReason = '';

    private const SELECTION_SESSION_KEY = 'intranet_app_assets.bulk.assets_list_standard.selection';

    /**
     * @return list<string>
     */
    protected function sortableColumns(): array
    {
        return ['display_name', 'model', 'serial_number', 'type', 'vendor', 'owner', 'location', 'status', 'created_at'];
    }

    /**
     * @return list<int>
     */
    public function perPageOptions(): array
    {
        return [25, 50, 100];
    }

    public function updatedPerPage(): void
    {
        if (! in_array($this->perPage, $this->perPageOptions(), true)) {
            $this->perPage = $this->perPageOptions()[0];
        }

        $this->resetPage();
        $this->selectPage = $this->areAllCurrentPageSelected();
    }

    /**
     * Felder für das Sortiermenü der Mobilliste. Dort gibt es keine Spaltenköpfe, das Menü ist die einzige Sortierung.
     *
     * @return array<string, string>
     */
    public function sortOptions(): array
    {
        return [
            'created_at' => 'Angelegt',
            'display_name' => 'Gerät',
            'serial_number' => 'Seriennummer',
            'type' => 'Typ',
            'model' => 'Modell',
            'vendor' => 'Hersteller',
            'owner' => 'Besitzer',
            'location' => 'Standort',
            'status' => 'Status',
        ];
    }

    public function setSort(string $column, string $direction): void
    {
        if (! in_array($column, $this->sortableColumns(), true) || ! in_array($direction, ['asc', 'desc'], true)) {
            return;
        }

        $this->sortColumn = $column;
        $this->sortDirection = $direction;
        $this->resetPage();
    }

    public function mount(): void
    {
        $stored = Session::get(self::SELECTION_SESSION_KEY, []);
        $this->selectedAssetIds = $this->sanitizeIds(is_array($stored) ? $stored : []);
        $this->pruneStaleSelection();
    }

    public function updatedSearch(): void
    {
        $this->applyFilterChange();
    }

    public function updatedTypeIds(): void
    {
        $this->applyFilterChange();
    }

    public function updatedStatusFilter(): void
    {
        $this->applyFilterChange();
    }

    /**
     * Nach Suche oder Filterwechsel wird die Auswahl aufgehoben. Sonst bliebe sie für Assets bestehen,
     * die nicht mehr sichtbar sind, und eine Sammelaktion träfe Einträge außerhalb der Anzeige.
     */
    private function applyFilterChange(): void
    {
        $this->resetPage();
        $this->deselectAll();
    }

    private function deselectAll(): void
    {
        $this->selectedAssetIds = [];
        $this->selectPage = false;
        Session::forget(self::SELECTION_SESSION_KEY);
    }

    /**
     * Shift-Klick: wählt alle Zeilen zwischen zwei Checkboxen der aktuellen Seite aus oder ab.
     *
     * @param  list<int|string>  $ids
     */
    public function selectRange(array $ids, bool $checked): void
    {
        $rangeIds = array_values(array_intersect($this->sanitizeIds($ids), $this->currentPageBulkSelectableAssetIds()));

        $this->selectedAssetIds = $checked
            ? $this->sanitizeIds([...$this->selectedAssetIds, ...$rangeIds])
            : array_values(array_diff($this->selectedAssetIds, $rangeIds));
        Session::put(self::SELECTION_SESSION_KEY, $this->selectedAssetIds);
        $this->selectPage = $this->areAllCurrentPageSelected();
        $this->skipRender();
    }

    /*
     * Auswahländerungen rendern die Seite nicht neu: Bulk-Leiste, Zähler und Zeilenmarkierung lesen
     * $wire.selectedAssetIds im Browser. Ein Neurendern schickte bei 25 Zeilen rund 700 KB pro Klick.
     * Der Server bleibt Quelle der Wahrheit: Er behält nur auswählbare Assets und speichert die Auswahl.
     */
    public function updatedSelectedAssetIds(): void
    {
        $this->selectedAssetIds = $this->bulkEligibleIds($this->sanitizeIds($this->selectedAssetIds));
        Session::put(self::SELECTION_SESSION_KEY, $this->selectedAssetIds);
        $this->selectPage = $this->areAllCurrentPageSelected();
        $this->skipRender();
    }

    public function updatedSelectPage(bool $checked): void
    {
        $pageIds = $this->currentPageBulkSelectableAssetIds();
        $this->selectedAssetIds = $checked
            ? $this->sanitizeIds([...$this->selectedAssetIds, ...$pageIds])
            : array_values(array_diff($this->selectedAssetIds, $pageIds));
        Session::put(self::SELECTION_SESSION_KEY, $this->selectedAssetIds);
        $this->skipRender();
    }

    public function updatedPage(): void
    {
        $this->selectPage = $this->areAllCurrentPageSelected();
    }

    /*
     * Nur Klicks in der Seitennavigation setzen den Fokus an den Anfang der Ergebnisse.
     * updatedPage() läuft auch bei resetPage() nach Suche, Filter oder Sortierung und würde
     * den Fokus dort aus dem Eingabefeld ziehen.
     */
    public function gotoPage(int|string $page, string $pageName = 'page'): void
    {
        $this->gotoPageWithoutFocus($page, $pageName);
        $this->focusResults();
    }

    public function nextPage(string $pageName = 'page'): void
    {
        $this->nextPageWithoutFocus($pageName);
        $this->focusResults();
    }

    public function previousPage(string $pageName = 'page'): void
    {
        $this->previousPageWithoutFocus($pageName);
        $this->focusResults();
    }

    private function focusResults(): void
    {
        $this->js("document.getElementById('hwk-results')?.focus()");
    }

    public function clearSelection(): void
    {
        $this->deselectAll();
        $this->skipRender();
    }

    /**
     * Spalten, die Nutzer über „Spalten“ ein- und ausblenden können. „Gerät“ und „Status“ bleiben immer sichtbar.
     *
     * @return array<string, string>
     */
    public function toggleableColumns(): array
    {
        return [
            'type' => 'Typ',
            'model' => 'Modell',
            'vendor' => 'Hersteller',
            'owner' => 'Besitzer',
            'location' => 'Standort',
            'created_at' => 'Angelegt',
        ];
    }

    public function isColumnVisible(string $column): bool
    {
        return ! in_array($column, $this->hiddenColumns, true);
    }

    public function toggleColumn(string $column): void
    {
        if (! array_key_exists($column, $this->toggleableColumns())) {
            return;
        }

        $this->hiddenColumns = $this->isColumnVisible($column)
            ? [...$this->hiddenColumns, $column]
            : array_values(array_diff($this->hiddenColumns, [$column]));
    }

    public function resetColumns(): void
    {
        $this->hiddenColumns = ['type', 'model', 'vendor'];
        $this->compact = false;
    }

    public function showStatus(string $status): void
    {
        $this->statusFilter = array_key_exists($status, $this->statusLabels()) ? $status : '';
        $this->applyFilterChange();
    }

    public function removeType(int $typeId): void
    {
        $this->typeIds = array_values(array_filter($this->typeIds, fn (int|string $id): bool => (int) $id !== $typeId));
        $this->applyFilterChange();
    }

    public function resetFilters(): void
    {
        $this->search = '';
        $this->typeIds = [];
        $this->statusFilter = '';
        $this->applyFilterChange();
    }

    /**
     * @return array<string, string>
     */
    public function statusLabels(): array
    {
        return [
            'missing' => 'Vermisst',
            'clarification' => 'In Klärung',
            'in_stock' => 'Auf Lager',
            'shared' => 'Gemeinschaftsgeräte',
            'handover_open' => 'Übergabe offen',
        ];
    }

    /**
     * Ansichten über dem Tabellenkopf mit Trefferzahl unter Suche und Typfilter.
     *
     * @return list<array{key: string, label: string, count: int}>
     */
    #[Computed]
    public function statusViews(): array
    {
        $counts = $this->filteredQuery(null)->toBase()->selectRaw(
            'count(*) as all_count,
            sum(case when is_missing = 1 then 1 else 0 end) as missing,
            sum(case when is_clarification = 1 then 1 else 0 end) as clarification,
            sum(case when is_in_stock = 1 then 1 else 0 end) as in_stock,
            sum(case when user_id is null and is_in_stock = 0 then 1 else 0 end) as shared'
        )->first();
        $counts->handover_open = $this->filteredQuery('handover_open')->count();

        $views = [['key' => '', 'label' => 'Alle', 'count' => (int) $counts->all_count]];
        foreach ($this->statusLabels() as $key => $label) {
            $views[] = ['key' => $key, 'label' => $label, 'count' => (int) ($counts->{$key} ?? 0)];
        }

        return $views;
    }

    /**
     * @return \Illuminate\Support\Collection<int, string>
     */
    #[Computed]
    public function activeTypeNames(): \Illuminate\Support\Collection
    {
        $ids = $this->validatedTypeIdsForQuery();

        return $this->assetTypes->whereIn('id', $ids)->pluck('name', 'id');
    }

    public function hasActiveFilters(): bool
    {
        return filled($this->search) || $this->validatedTypeIdsForQuery() !== [] || $this->statusFilter !== '';
    }

    /**
     * Suche, Typfilter und Status auf eine Asset-Abfrage anwenden.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<Asset>  $query
     * @return \Illuminate\Database\Eloquent\Builder<Asset>
     */
    private function applyListFilters(\Illuminate\Database\Eloquent\Builder $query, string $status): \Illuminate\Database\Eloquent\Builder
    {
        $typeIds = $this->validatedTypeIdsForQuery();

        return $query
            ->when(filled($this->search), fn ($q) => $q->matchingListeSearch($this->search))
            ->when($typeIds !== [], fn ($q) => $q->whereIn('asset_type_id', $typeIds))
            ->when($status === 'missing', fn ($q) => $q->where('is_missing', true))
            ->when($status === 'clarification', fn ($q) => $q->where('is_clarification', true))
            ->when($status === 'in_stock', fn ($q) => $q->where('is_in_stock', true))
            ->when($status === 'shared', fn ($q) => $q->whereNull('user_id')->where('is_in_stock', false))
            ->when($status === 'handover_open', fn ($q) => $q->whereHas('handovers', fn ($handovers) => $handovers->open()));
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<Asset>
     */
    private function filteredQuery(?string $status): \Illuminate\Database\Eloquent\Builder
    {
        return $this->applyListFilters(Asset::query(), $status ?? '');
    }

    public function submitBulkMarkReturn(): void
    {
        $this->authorize('manage-app-assets');

        $this->validate([
            'selectedAssetIds' => ['required', 'array', 'min:1'],
            'selectedAssetIds.*' => ['integer', 'min:1'],
            'bulkReason' => ['required', 'string', 'min:3', 'max:5000'],
        ]);

        $this->startBulkWorkflow(BulkAdminWorkflowSession::FLOW_RETURN_INITIATE, $this->bulkReturnEligibleIds);
    }

    public function submitBulkMarkClarification(): void
    {
        $this->authorize('manage-app-assets');

        $this->validate([
            'selectedAssetIds' => ['required', 'array', 'min:1'],
            'selectedAssetIds.*' => ['integer', 'min:1'],
            'bulkReason' => ['nullable', 'string', 'max:5000'],
        ]);

        $this->startBulkWorkflow(BulkAdminWorkflowSession::FLOW_MARK_CLARIFICATION, $this->bulkClarificationEligibleIds);
    }

    /**
     * Übergibt die passenden Assets an den gemeinsamen Prüfschritt (Liste prüfen, mit LDAP-Passwort bestätigen).
     * Danach kehrt der Ablauf zu dieser Liste zurück und leert ihre Auswahl.
     *
     * @param  list<int>  $ids
     */
    private function startBulkWorkflow(string $flow, array $ids): void
    {
        if ($ids === []) {
            Flux::toast('Keines der ausgewählten Assets kommt für diese Aktion in Frage.', variant: 'warning');

            return;
        }

        BulkAdminWorkflowSession::put($flow, $ids, [
            'bulk_reason' => trim($this->bulkReason),
            'return_route' => 'apps.assets.liste-standard',
            'selection_session_key' => self::SELECTION_SESSION_KEY,
        ]);

        $this->redirect(route('apps.assets.admin.bulk.review'), navigate: true);
    }

    /**
     * Ausgewählte Assets, für die eine Rückgabe eingeleitet werden kann.
     *
     * @return list<int>
     */
    #[Computed]
    public function bulkReturnEligibleIds(): array
    {
        return $this->returnEligibleIds($this->selectedAssetIds);
    }

    /**
     * Ausgewählte Assets, die noch nicht in Klärung sind.
     *
     * @return list<int>
     */
    #[Computed]
    public function bulkClarificationEligibleIds(): array
    {
        return $this->clarificationEligibleIds($this->selectedAssetIds);
    }

    public function markAsClarification(int $assetId): void
    {
        $this->authorize('manage-app-assets');

        $asset = Asset::query()->findOrFail($assetId);

        try {
            app(AssetAdminMarkClarificationService::class)->mark($asset, (int) auth()->id());
        } catch (\InvalidArgumentException $e) {
            Flux::toast($e->getMessage(), variant: 'danger');

            return;
        }

        unset($this->assets, $this->pendingReturnsByAssetId, $this->statusViews);

        Flux::toast('Asset wurde als „In Klärung“ markiert.', variant: 'success');
    }

    public function initiateReturn(int $assetId): void
    {
        $this->authorize('manage-app-assets');

        $asset = Asset::query()->findOrFail($assetId);
        $adminId = (int) auth()->id();

        $handover = app(\Hwkdo\IntranetAppAssets\Support\ReturnInitiatableHandoverResolver::class)
            ->forAsset($asset);

        if ($handover === null) {
            Flux::toast('Für dieses Asset ist keine rückgabefähige Übergabe im aktuellen Lifecycle vorhanden.', variant: 'danger');

            return;
        }

        DB::transaction(function () use ($handover, $asset, $adminId): void {
            $return = AssetReturn::query()->create([
                'handover_id' => $handover->id,
                'initiated_by_user_id' => $adminId,
                'schedule_type' => ReturnScheduleType::Immediate,
            ]);

            $asset->historyEntries()->create([
                'event' => AssetHistory::EventReturnInitiatedByHolder,
                'user_id' => $adminId,
                'reason' => 'Rückgabe eingeleitet (Alle Assets).',
                'meta' => [
                    'asset_return_id' => $return->id,
                    'handover_id' => $handover->id,
                    'initiated_by_admin' => true,
                    'schedule_type' => ReturnScheduleType::Immediate->value,
                    'from_liste' => true,
                ],
            ]);
        });

        unset(
            $this->assets,
            $this->returnInitiatableHandoversByAssetId,
            $this->pendingReturnsByAssetId,
            $this->openHandoversByAssetId,
            $this->rejectedHandoversByAssetId,
        );

        Flux::toast('Rückgabe wurde eingeleitet.', variant: 'success');
    }

    /**
     * @return list<int>
     */
    private function validatedTypeIdsForQuery(): array
    {
        $allowed = $this->assetTypes->pluck('id')->map(fn (int|string $id): int => (int) $id)->all();
        $selected = array_values(array_unique(array_filter(array_map('intval', $this->typeIds))));

        return array_values(array_intersect($selected, $allowed));
    }

    protected function baseQuery(): \Illuminate\Database\Eloquent\Builder
    {
        $query = Asset::query()
            ->with(['type', 'vendor', 'owner.standort']);

        return $this->applyAssetSort($query);
    }

    /**
     * Exporte bleiben stabil nach Modell sortiert, unabhängig von der Tabellensortierung.
     *
     * @return \Illuminate\Database\Eloquent\Builder<Asset>
     */
    protected function exportBaseQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return Asset::query()
            ->with(['type', 'vendor', 'owner.standort'])
            ->orderBy('model')
            ->orderBy('id');
    }

    #[Computed]
    public function allowAssetDirectCreate(): bool
    {
        return IntranetAppAssetsSettings::resolvedAppSettings()->allowAssetDirectCreate;
    }

    #[Computed]
    public function assets(): \Illuminate\Pagination\LengthAwarePaginator
    {
        return $this->applyListFilters($this->baseQuery(), $this->statusFilter)->paginate(in_array($this->perPage, $this->perPageOptions(), true) ? $this->perPage : $this->perPageOptions()[0]);
    }

    #[Computed]
    public function assetTypes(): \Illuminate\Database\Eloquent\Collection
    {
        return AssetType::allOrdered();
    }

    /** @return \Illuminate\Support\Collection<int, Handover> keyed by asset_id */
    #[Computed]
    public function returnInitiatableHandoversByAssetId(): \Illuminate\Support\Collection
    {
        $assetIds = $this->assets->getCollection()->pluck('id');
        if ($assetIds->isEmpty()) {
            return collect();
        }

        return app(\Hwkdo\IntranetAppAssets\Support\ReturnInitiatableHandoverResolver::class)
            ->forAssetIds($assetIds);
    }

    /** @return \Illuminate\Support\Collection<int, AssetReturn> keyed by asset_id */
    #[Computed]
    public function pendingReturnsByAssetId(): \Illuminate\Support\Collection
    {
        $assetIds = $this->assets->getCollection()->pluck('id');
        if ($assetIds->isEmpty()) {
            return collect();
        }

        return AssetReturn::query()
            ->open()
            ->whereHas('handover', fn ($q) => $q->whereIn('asset_id', $assetIds)->whereNull('superseded_at'))
            ->with('handover')
            ->orderByDesc('id')
            ->get()
            ->filter(fn (AssetReturn $assetReturn): bool => $assetReturn->handover !== null)
            ->unique(fn (AssetReturn $assetReturn): int => (int) $assetReturn->handover->asset_id)
            ->keyBy(fn (AssetReturn $assetReturn): int => (int) $assetReturn->handover->asset_id);
    }

    /** @return \Illuminate\Support\Collection<int, Handover> keyed by asset_id */
    #[Computed]
    public function openHandoversByAssetId(): \Illuminate\Support\Collection
    {
        $assetIds = $this->assets->getCollection()->pluck('id');
        if ($assetIds->isEmpty()) {
            return collect();
        }

        return Handover::query()
            ->open()
            ->whereIn('asset_id', $assetIds)
            ->orderByDesc('id')
            ->get()
            ->unique('asset_id')
            ->keyBy('asset_id');
    }

    /** @return \Illuminate\Support\Collection<int, Handover> keyed by asset_id */
    #[Computed]
    public function rejectedHandoversByAssetId(): \Illuminate\Support\Collection
    {
        $assetIds = $this->assets->getCollection()->pluck('id');
        if ($assetIds->isEmpty()) {
            return collect();
        }

        return Handover::query()
            ->rejectedPendingAdmin()
            ->whereIn('asset_id', $assetIds)
            ->orderByDesc('rejected_at')
            ->orderByDesc('id')
            ->get()
            ->unique('asset_id')
            ->keyBy('asset_id');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<Asset>
     */
    public function getExportQueryAll(): \Illuminate\Database\Eloquent\Builder
    {
        return $this->exportBaseQuery();
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<Asset>
     */
    public function getExportQueryFiltered(): \Illuminate\Database\Eloquent\Builder
    {
        return $this->applyListFilters($this->exportBaseQuery(), $this->statusFilter);
    }

    /**
     * @return array<int, array{heading: string, value: callable(Asset): string|int|null}>
     */
    public function getExportColumns(): array
    {
        $assetIdSet = static fn (\Illuminate\Support\Collection $ids): \Illuminate\Support\Collection => $ids
            ->map(static fn (mixed $id): int => (int) $id)
            ->filter()
            ->flip();
        $openHandoverAssetIds = $assetIdSet(Handover::query()->open()->pluck('asset_id'));
        $rejectedHandoverAssetIds = $assetIdSet(Handover::query()->rejectedPendingAdmin()->pluck('asset_id'));
        $pendingReturnAssetIds = $assetIdSet(AssetReturn::query()
            ->open()
            ->whereHas('handover', fn ($q) => $q->whereNull('superseded_at'))
            ->with('handover:id,asset_id')
            ->get()
            ->pluck('handover.asset_id'));

        return [
            ['heading' => 'Modell / Name', 'value' => fn (Asset $a) => $a->display_name.($a->itexia_id ? ' ('.$a->itexia_id.')' : '')],
            ['heading' => 'Modell', 'value' => fn (Asset $a) => $a->model],
            ['heading' => 'Seriennummer', 'value' => fn (Asset $a) => $a->serial_number],
            ['heading' => 'Typ', 'value' => fn (Asset $a) => $a->type?->name ?? '—'],
            ['heading' => 'Hersteller', 'value' => fn (Asset $a) => $a->vendor?->name ?? '—'],
            ['heading' => 'Besitzer', 'value' => fn (Asset $a) => $a->owner?->name ?? '—'],
            ['heading' => 'Standort', 'value' => fn (Asset $a) => AssetLocationDisplayResolver::resolve($a)['value'] ?? '—'],
            ['heading' => 'Status', 'value' => fn (Asset $a): string => implode(', ', $this->statusLabelsFor(
                $a,
                hasOpenHandover: $openHandoverAssetIds->has($a->id),
                hasRejectedHandover: $rejectedHandoverAssetIds->has($a->id),
                hasPendingReturn: $pendingReturnAssetIds->has($a->id),
            ))],
            ['heading' => 'Angelegt', 'value' => fn (Asset $a) => $a->created_at?->timezone((string) config('app.timezone'))->format('d.m.Y H:i') ?? '—'],
        ];
    }

    /** @var array<string, string> HWK-25-%-Töne der Status-Badges */
    private const STATUS_TONES = [
        'Vermisst' => 'bg-[#fbbfd2]!',
        'In Klärung' => 'bg-[#ffe2c8]!',
        'Übergabe abgelehnt' => 'bg-[#ffe2c8]!',
        'Übergabe offen' => 'bg-[#fff0c6]!',
        'Rückgabe offen' => 'bg-[#fff0c6]!',
        'Auf Lager' => 'bg-[#cfe3f2]!',
        'Gemeinschaftsgerät' => 'bg-[#c1cbdb]!',
        'OK' => 'bg-[#eaf5bf]!',
        'SN weicht ab' => 'bg-[#fff0c6]!',
    ];

    /**
     * Status eines Assets in Anzeigereihenfolge, gemeinsam für Tabelle und Excel-Export.
     * „OK“ erscheint nur, wenn kein Problem und kein offener Vorgang vorliegt, damit Status und
     * Primäraktion der Zeile übereinstimmen.
     *
     * @return list<string>
     */
    public function statusLabelsFor(Asset $asset, bool $hasOpenHandover, bool $hasRejectedHandover, bool $hasPendingReturn): array
    {
        $labels = [];
        if ($asset->is_missing) {
            $labels[] = 'Vermisst';
        }
        if ($asset->is_clarification) {
            $labels[] = 'In Klärung';
        }
        if ($hasRejectedHandover) {
            $labels[] = 'Übergabe abgelehnt';
        }
        if ($hasOpenHandover) {
            $labels[] = 'Übergabe offen';
        }
        if ($hasPendingReturn) {
            $labels[] = 'Rückgabe offen';
        }
        if ($asset->is_in_stock) {
            $labels[] = 'Auf Lager';
        } elseif ($asset->user_id === null) {
            $labels[] = 'Gemeinschaftsgerät';
        } elseif ($labels === []) {
            $labels[] = 'OK';
        }
        if ($asset->configmgrSerialMismatches()) {
            $labels[] = 'SN weicht ab';
        }

        return $labels;
    }

    public function statusTone(string $label): string
    {
        return self::STATUS_TONES[$label];
    }

    public function getExportFilename(string $mode): string
    {
        return $mode === 'all' ? 'assets-alle.xlsx' : 'assets-gefiltert.xlsx';
    }

    public function exportExcelAll(): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        return Excel::download(
            new AssetsTableExport($this->getExportQueryAll(), $this->getExportColumns()),
            $this->getExportFilename('all')
        );
    }

    public function exportExcelFiltered(): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        return Excel::download(
            new AssetsTableExport($this->getExportQueryFiltered(), $this->getExportColumns()),
            $this->getExportFilename('filtered')
        );
    }

    /**
     * @param  array<int|string>  $ids
     * @return list<int>
     */
    private function sanitizeIds(array $ids): array
    {
        $normalized = array_map(static fn ($id): int => (int) $id, $ids);
        $normalized = array_filter($normalized, static fn (int $id): bool => $id > 0);

        return array_values(array_unique($normalized));
    }

    /**
     * Asset-IDs der aktuellen Seite, für die die Bulk-Checkbox angezeigt wird
     * (Rückgabe einleitbar und/oder noch nicht in Klärung).
     *
     * @return list<int>
     */
    public function currentPageBulkSelectableAssetIds(): array
    {
        $handovers = $this->returnInitiatableHandoversByAssetId;
        $ids = [];
        foreach ($this->assets->getCollection() as $asset) {
            $isAdmin = auth()->user()?->can('manage-app-assets') ?? false;
            $canInitiate = (($asset->user_id !== null && (int) $asset->user_id === (int) auth()->id()) || $isAdmin);
            $returnHandover = $canInitiate ? $handovers->get($asset->id) : null;
            $clarificationEligible = $isAdmin && ! $asset->is_clarification;

            if ($returnHandover !== null || $clarificationEligible) {
                $ids[] = (int) $asset->id;
            }
        }

        return $ids;
    }

    private function areAllCurrentPageSelected(): bool
    {
        $currentIds = $this->currentPageBulkSelectableAssetIds();
        if ($currentIds === []) {
            return false;
        }

        return count(array_diff($currentIds, $this->selectedAssetIds)) === 0;
    }

    /**
     * Alle Treffer der aktuellen Suche, Filter und Ansicht, für die eine Sammelaktion möglich ist,
     * über alle Seiten hinweg.
     *
     * @return list<int>
     */
    #[Computed]
    public function matchingBulkSelectableAssetIds(): array
    {
        $matchingIds = $this->filteredQuery($this->statusFilter)
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        return $this->bulkEligibleIds($matchingIds);
    }

    /**
     * Anzahl für „Alle N auswählbaren Treffer auswählen“. Wird erst abgefragt, wenn die ganze Seite
     * ausgewählt ist, statt bei jedem Rendern alle passenden IDs zu laden.
     */
    #[Renderless]
    public function countMatchingSelectable(): int
    {
        return count($this->matchingBulkSelectableAssetIds);
    }

    /**
     * Öffnet einen Sammelaktions-Dialog mit frisch berechneter Anzahl betroffener Assets.
     */
    public function openBulkModal(string $name): void
    {
        if (! in_array($name, ['bulk-return', 'bulk-clarification'], true) || $this->selectedAssetIds === []) {
            return;
        }

        Flux::modal($name)->show();
    }

    public function selectAllMatching(): void
    {
        $this->selectedAssetIds = $this->matchingBulkSelectableAssetIds;
        Session::put(self::SELECTION_SESSION_KEY, $this->selectedAssetIds);
        $this->selectPage = $this->areAllCurrentPageSelected();
    }

    /**
     * Teilmenge der IDs, für die „Rückgabe einleiten“ oder „In Klärung setzen“ möglich ist.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function bulkEligibleIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $eligible = array_unique([...$this->returnEligibleIds($ids), ...$this->clarificationEligibleIds($ids)]);

        return array_values(array_intersect($ids, $eligible));
    }

    /**
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function returnEligibleIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $eligible = app(\Hwkdo\IntranetAppAssets\Support\ReturnInitiatableHandoverResolver::class)
            ->forAssetIds($ids)
            ->keys()
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        return array_values(array_intersect($ids, $eligible));
    }

    /**
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function clarificationEligibleIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $eligible = Asset::query()
            ->whereIn('id', $ids)
            ->where('is_clarification', false)
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        return array_values(array_intersect($ids, $eligible));
    }

    private function pruneStaleSelection(): void
    {
        if ($this->selectedAssetIds === []) {
            return;
        }

        $pruned = $this->bulkEligibleIds($this->selectedAssetIds);
        if ($pruned !== $this->selectedAssetIds) {
            $this->selectedAssetIds = $pruned;
            Session::put(self::SELECTION_SESSION_KEY, $this->selectedAssetIds);
            $this->selectPage = $this->areAllCurrentPageSelected();
        }
    }

}; ?>
<div class="hwk-std">
<x-intranet-app-assets::assets-layout heading="Alle Assets" subheading="Prototyp für den Tabellenstandard. Die bisherige Liste bleibt unverändert.">
    <x-slot:actions>
        <flux:dropdown position="bottom" align="end">
            <flux:button icon="arrow-down-tray" icon:trailing="chevron-down" class="bg-white/10! text-white! border-white/30! hover:bg-white/20!">Exportieren</flux:button>
            <flux:menu>
                <flux:menu.item wire:click="exportExcelFiltered" icon="funnel">Gefilterte Liste ({{ $this->assets->total() }})</flux:menu.item>
                <flux:menu.item wire:click="exportExcelAll" icon="document-duplicate">Alle Assets</flux:menu.item>
            </flux:menu>
        </flux:dropdown>
        @can('manage-app-assets')
            @if($this->allowAssetDirectCreate)
                <flux:dropdown position="bottom" align="end">
                    <flux:button icon="plus" icon:trailing="chevron-down" class="bg-white! text-[#073070]! border-white! hover:bg-[#e5f0fc]!">Neues Asset</flux:button>
                    <flux:menu>
                        <flux:menu.item href="{{ route('apps.assets.create.wizard') }}" icon="cursor-arrow-rays">Mit Assistent</flux:menu.item>
                        <flux:menu.item href="{{ route('apps.assets.create') }}" icon="pencil-square">Direkteingabe</flux:menu.item>
                    </flux:menu>
                </flux:dropdown>
            @else
                <flux:button href="{{ route('apps.assets.create.wizard') }}" icon="plus" class="bg-white! text-[#073070]! border-white! hover:bg-[#e5f0fc]!">Neues Asset</flux:button>
            @endif
        @endcan
    </x-slot:actions>

    <style>
        /* Datenflächen deckend, damit Kontrast unabhängig vom Hintergrundbild bleibt. */
        .hwk-std .hwk-std-surface { --glass-opacity: 0.96; }
        /* Kopfzeile ruhig und deckend: Logo-Blau mit Dunkelblau, dunkel Tiefblau mit Weiß. Deckend, weil sie beim Scrollen fixiert ist. */
        /* In @layer components, weil die globalen Glaskarten-Regeln dort mit !important liegen. */
        @layer components {
            /* Filter-Chips (flux:badge mit badge.close) in Auswahl-Blau. Das Schließen-X bleibt voll deckend, sonst fällt es unter 3:1. */
            .hwk-std [data-flux-badge].hwk-chip { background-color: #e5f0fc !important; color: #073070 !important; }
            .hwk-std [data-flux-badge].hwk-chip [data-flux-badge-close] { color: #073070 !important; opacity: 1 !important; }
            .dark .hwk-std [data-flux-badge].hwk-chip { background-color: rgb(255 255 255 / 0.1) !important; color: #ffffff !important; }
            .dark .hwk-std [data-flux-badge].hwk-chip [data-flux-badge-close] { color: #ffffff !important; }
            .hwk-std .glass-card [data-flux-columns],
            .hwk-std .glass-card [data-flux-column] { background-color: #d0e3f9 !important; }
            .dark .hwk-std .glass-card [data-flux-columns],
            .dark .hwk-std .glass-card [data-flux-column] { background-color: #04214e !important; }
            /* Zeilen deckend wie die fixierten Spalten. Mit Restdeckkraft der Glaskarte hätten fixierte und freie Zellen beim Hover zwei Töne. */
            .hwk-std .glass-card [data-flux-row] { background-color: #ffffff !important; }
            .hwk-std .glass-card [data-flux-row]:hover { background-color: #cfe3f8 !important; }
            .dark .hwk-std .glass-card [data-flux-row] { background-color: #073070 !important; }
            .dark .hwk-std .glass-card [data-flux-row]:hover { background-color: #456494 !important; }
            .hwk-std .glass-card [data-flux-row][data-selected],
            .hwk-std .glass-card [data-flux-row][data-selected] > :is(td, th)[data-sticky] { background-color: #e5f0fc !important; }
            .dark .hwk-std .glass-card [data-flux-row][data-selected],
            .dark .hwk-std .glass-card [data-flux-row][data-selected] > :is(td, th)[data-sticky] { background-color: #12407f !important; }
        }
        .hwk-std [data-flux-column],
        .hwk-std [data-flux-column] [data-flux-table-sortable] div { color: #073070 !important; border-bottom-color: transparent !important; font-weight: 600; }
        .dark .hwk-std .glass-card table thead th,
        .dark .hwk-std [data-flux-column] [data-flux-table-sortable] div { color: #ffffff !important; }
        /* Ganze Zeile öffnet den Datensatz (Maus); Tastatur nutzt den Link in der ersten Spalte. */
        .hwk-std [data-flux-row] { cursor: pointer; }
        /* Unterzeile auf dem dunklen Hover-Ton #456494 heller, sonst nur 3,9:1. */
        .dark .hwk-std [data-flux-row]:hover .hwk-sub { color: rgb(255 255 255 / 0.85); }
        /* Flux-Zusammenfassung ist unübersetzt („Showing … results“) und doppelt die deutsche Zeile links. */
        .hwk-std [data-flux-pagination] > div:first-child { display: none; }
        .hwk-std [data-flux-row] > :is(td, th)[data-sticky] { background-color: #ffffff; }
        .dark .hwk-std [data-flux-row] > :is(td, th)[data-sticky] { background-color: #073070; }
        .hwk-std [data-flux-row]:hover > :is(td, th)[data-sticky] { background-color: #cfe3f8; }
        .dark .hwk-std [data-flux-row]:hover > :is(td, th)[data-sticky] { background-color: #456494; }
        .hwk-std .is-compact [data-flux-cell] { padding-block: 0.375rem !important; }
        .hwk-std .hwk-num { font-variant-numeric: tabular-nums; }
        /* Spalten nach Inhalt breit, nicht gleichmäßig verteilt (Flux setzt table-fixed). */
        .hwk-std [data-flux-table] { table-layout: auto; }
        /* Fixierte Aktionsspalte immer sichtbar abgetrennt, auch ohne Scrollen. */
        .hwk-std [data-flux-row] > :is(td, th)[data-sticky]:last-child,
        .hwk-std [data-flux-column]:last-child { box-shadow: -1px 0 0 #d0e3f9; }
        .dark .hwk-std [data-flux-row] > :is(td, th)[data-sticky]:last-child,
        .dark .hwk-std [data-flux-column]:last-child { box-shadow: -1px 0 0 rgb(255 255 255 / 0.15); }
        /* Safari schneidet den Scrollbereich oben nicht ab: Zeilen ragen sonst in den Abstand unter der Werkzeugleiste. */
        .hwk-std ui-table-scroll-area { clip-path: inset(0); }
        /* Fixierte erste Spalte trennt dieselbe Linie, sobald Inhalt darunter liegt. Sonst wirken angeschnittene Badges wie durchscheinend. */
        .hwk-std [data-scrolled-right] [data-flux-row] > :is(td, th)[data-sticky]:first-child,
        .hwk-std [data-scrolled-right] [data-flux-column]:first-child { box-shadow: 1px 0 0 #d0e3f9; }
        .dark .hwk-std [data-scrolled-right] [data-flux-row] > :is(td, th)[data-sticky]:first-child,
        .dark .hwk-std [data-scrolled-right] [data-flux-column]:first-child { box-shadow: 1px 0 0 rgb(255 255 255 / 0.15); }
        /* Leiste für Mehrfachaktionen: hell in beiden Modi, damit sie sich von der Karte abhebt. */
        .hwk-std .hwk-bulkbar { background-color: #e5f0fc; color: #073070; }
        .hwk-std .hwk-bulkbar .hwk-bb-primary { background-color: #073070; color: #ffffff; border-color: #073070; }
        .hwk-std .hwk-bulkbar .hwk-bb-primary:hover { background-color: #456494; }
        .hwk-std .hwk-bulkbar .hwk-bb-secondary { background-color: #ffffff; color: #073070; border-color: #99c5f4; }
        .hwk-std .hwk-bulkbar .hwk-bb-secondary:hover { background-color: #cfe3f2; }
        .hwk-std .hwk-bulkbar .hwk-bb-ghost { background-color: transparent; color: #073070; }
        .hwk-std .hwk-bulkbar .hwk-bb-ghost:hover { background-color: #cfe3f2; }
        .hwk-std :focus-visible { outline: 2px solid #006de3; outline-offset: 2px; }
        .dark .hwk-std :focus-visible { outline-color: #66a7ee; }
    </style>

    @php
        $selectedCount = count($selectedAssetIds);
        $hiddenCount = count(array_intersect($hiddenColumns, array_keys($this->toggleableColumns())));
        $filterCount = count($this->activeTypeNames);
        $isAdmin = auth()->user()?->can('manage-app-assets') ?? false;
        // flux:badge kennt nur Tailwind-Farben; die HWK-25-%-Töne kommen deshalb als Klassen dazu, Text bleibt in beiden Modi #242930.
        $statusBadge = 'font-semibold text-[#242930]! dark:text-[#242930]!';
        $statusBadgesFor = fn ($asset): array => array_map(
            fn (string $label): array => [$label, $this->statusTone($label)],
            $this->statusLabelsFor(
                $asset,
                hasOpenHandover: $this->openHandoversByAssetId->has($asset->id),
                hasRejectedHandover: $this->rejectedHandoversByAssetId->has($asset->id),
                hasPendingReturn: $this->pendingReturnsByAssetId->has($asset->id),
            ),
        );
        // Die Primäraktion folgt der aktiven Ansicht, z. B. „Klärung bearbeiten“ in „In Klärung“.
        $preferredActionKey = ['clarification' => 'clarification', 'missing' => 'missing', 'handover_open' => 'open_handover'][$statusFilter] ?? null;
        // Kurzlabels für die sichtbare Primäraktion; der volle Name steht im aria-label.
        $shortLabels = [
            'pending_return' => 'Rückgabe prüfen',
            'open_handover' => 'Übergabe prüfen',
            'rejected_handover' => 'Ablehnung prüfen',
            'clarification' => 'Klärung bearbeiten',
            'missing' => 'Vermisst klären',
        ];
    @endphp

    {{-- Auswahl im Browser: liest $wire.selectedAssetIds, damit Auswahländerungen ohne Neurendern sichtbar werden. --}}
    <section
        @class(['glass-card hwk-std-surface', 'is-compact' => $compact])
        x-data="{
            matchingCount: null,
            get selected() { return ($wire.selectedAssetIds ?? []).map(String) },
            isSelected(id) { return this.selected.includes(String(id)) },
        }"
    >
        {{-- Ansichten nach Status --}}
        <nav aria-label="Ansichten" class="flex flex-wrap gap-x-5 border-b border-[#d0e3f9] px-4 dark:border-white/10">
            @foreach($this->statusViews as $view)
                @php $isActive = $statusFilter === $view['key']; @endphp
                <button
                    type="button"
                    wire:click="showStatus('{{ $view['key'] }}')"
                    aria-pressed="{{ $isActive ? 'true' : 'false' }}"
                    @class([
                        'border-b-[3px] py-3 text-sm font-semibold transition-colors',
                        'border-[#006de3] text-[#073070] dark:border-[#66a7ee] dark:text-white' => $isActive,
                        'border-transparent text-slate-600 hover:text-[#073070] dark:text-white/70 dark:hover:text-white' => ! $isActive,
                    ])
                >{{ $view['label'] }} <span class="hwk-num font-normal text-slate-600 dark:text-white/70">{{ $view['count'] }}</span></button>
            @endforeach
        </nav>

        {{-- Toolbar oder Leiste für Mehrfachaktionen --}}
        {{-- Auswahlstand für Screenreader, unabhängig davon, welche Leiste sichtbar ist. --}}
        <p class="sr-only" aria-live="polite" x-text="selected.length > 0 ? selected.length + ' ausgewählt' : ''">{{ $selectedCount > 0 ? $selectedCount.' ausgewählt' : '' }}</p>
            <div @class(['flex flex-wrap items-center gap-2 px-4 py-3', 'sm:hidden' => $selectedCount > 0]) x-bind:class="{ 'sm:hidden': selected.length > 0 }">
                <div class="min-w-64 max-w-md flex-1">
                    <flux:input
                        wire:model.live.debounce.300ms="search"
                        icon="magnifying-glass"
                        placeholder="Name, SN, Besitzer, Standort …"
                        aria-label="Assets durchsuchen"
                        clearable
                    />
                </div>
                <div class="w-48">
                    <flux:select
                        variant="listbox"
                        multiple
                        searchable
                        indicator="checkbox"
                        clear="close"
                        wire:model.live="typeIds"
                        placeholder="Alle Typen"
                        selected-suffix="Typen"
                        empty="Kein Typ gefunden."
                        options:class="min-w-64"
                    >
                        <x-slot name="trigger">
                            <flux:select.button placeholder="Alle Typen" suffix="Typen" aria-label="Nach Typ filtern" />
                        </x-slot>
                        <x-slot name="search">
                            <flux:select.search placeholder="Typ suchen …" />
                        </x-slot>
                        @foreach($this->assetTypes as $type)
                            <flux:select.option value="{{ $type->id }}">{{ $type->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>
                {{-- Nur in der Mobilliste. In der Tabelle sortieren die Spaltenköpfe. --}}
                <flux:dropdown position="bottom" align="start" class="sm:hidden">
                    <flux:button icon="arrows-up-down" icon:trailing="chevron-down" aria-label="Sortierung: {{ $this->sortOptions()[$this->activeSortColumn()] ?? '' }}, {{ $this->activeSortDirection() === 'asc' ? 'aufsteigend' : 'absteigend' }}">
                        <span class="inline-flex items-center gap-1 whitespace-nowrap">{{ $this->sortOptions()[$this->activeSortColumn()] ?? 'Sortieren' }}<flux:icon :icon="$this->activeSortDirection() === 'asc' ? 'arrow-up' : 'arrow-down'" variant="micro" /></span>
                    </flux:button>
                    <flux:menu keep-open>
                        <flux:menu.heading>Sortieren nach</flux:menu.heading>
                        <flux:menu.radio.group>
                            @foreach($this->sortOptions() as $key => $label)
                                <flux:menu.radio wire:click="setSort('{{ $key }}', '{{ $key === 'created_at' ? 'desc' : 'asc' }}')" :checked="$this->activeSortColumn() === $key">{{ $label }}</flux:menu.radio>
                            @endforeach
                        </flux:menu.radio.group>
                        <flux:menu.separator />
                        <flux:menu.radio.group>
                            <flux:menu.radio wire:click="setSort('{{ $this->activeSortColumn() }}', 'asc')" :checked="$this->activeSortDirection() === 'asc'">{{ $this->activeSortColumn() === 'created_at' ? 'Älteste zuerst' : 'Aufsteigend (A–Z)' }}</flux:menu.radio>
                            <flux:menu.radio wire:click="setSort('{{ $this->activeSortColumn() }}', 'desc')" :checked="$this->activeSortDirection() === 'desc'">{{ $this->activeSortColumn() === 'created_at' ? 'Neueste zuerst' : 'Absteigend (Z–A)' }}</flux:menu.radio>
                        </flux:menu.radio.group>
                    </flux:menu>
                </flux:dropdown>
                <div class="flex-1"></div>
                <flux:dropdown position="bottom" align="end" class="max-sm:hidden">
                    <flux:button icon="view-columns" icon:trailing="chevron-down">
                        Spalten
                        @if($hiddenCount > 0)
                            <span class="font-normal text-slate-600 dark:text-white/70">({{ $hiddenCount }} ausgeblendet)</span>
                        @endif
                    </flux:button>
                    <flux:menu keep-open>
                        <flux:menu.heading>Spalten anzeigen</flux:menu.heading>
                        @foreach($this->toggleableColumns() as $key => $label)
                            <flux:menu.checkbox wire:click="toggleColumn('{{ $key }}')" :checked="$this->isColumnVisible($key)">{{ $label }}</flux:menu.checkbox>
                        @endforeach
                        <flux:menu.separator />
                        <flux:menu.heading>Zeilenhöhe</flux:menu.heading>
                        <flux:menu.radio.group>
                            <flux:menu.radio wire:click="$set('compact', false)" :checked="! $compact">Normal</flux:menu.radio>
                            <flux:menu.radio wire:click="$set('compact', true)" :checked="$compact">Kompakt</flux:menu.radio>
                        </flux:menu.radio.group>
                        <flux:menu.separator />
                        <flux:menu.item wire:click="resetColumns" icon="arrow-uturn-left">Standard wiederherstellen</flux:menu.item>
                    </flux:menu>
                </flux:dropdown>
            </div>
            <div
                class="hwk-bulkbar hidden flex-wrap items-center gap-2 px-4 py-3 sm:flex"
                role="region"
                aria-label="Mehrfachaktionen"
                x-show="selected.length > 0"
                @if($selectedCount === 0) style="display: none" @endif
            >
                <p class="me-2 font-semibold hwk-num"><span x-text="selected.length">{{ $selectedCount }}</span> ausgewählt</p>
                {{-- Erst wenn die ganze Seite ausgewählt ist, wird die Gesamtzahl über alle Seiten abgefragt. --}}
                <span
                    class="contents"
                    data-has-pages="{{ $this->assets->hasPages() ? '1' : '0' }}"
                    x-effect="matchingCount = null; if ($wire.selectPage && $el.dataset.hasPages === '1') { $wire.countMatchingSelectable().then((count) => { matchingCount = count }) }"
                ></span>
                <flux:button
                    wire:click="selectAllMatching"
                    variant="ghost"
                    class="hwk-bb-ghost underline"
                    x-show="$wire.selectPage && matchingCount !== null && matchingCount > selected.length"
                    x-cloak
                >Alle <span x-text="matchingCount"></span> auswählbaren Treffer auswählen</flux:button>
                <flux:button wire:click="openBulkModal('bulk-return')" icon="arrow-uturn-left" class="hwk-bb-primary">Rückgabe einleiten</flux:button>
                <flux:button wire:click="openBulkModal('bulk-clarification')" icon="question-mark-circle" class="hwk-bb-secondary">In Klärung setzen</flux:button>
                <div class="flex-1"></div>
                {{-- Erst im Browser leeren, damit die Toolbar wieder sichtbar ist, bevor der Fokus in die Suche springt. --}}
                <flux:button
                    x-on:click="$wire.selectedAssetIds = []; $wire.clearSelection(); $nextTick(() => $root.querySelector('input[aria-label=&quot;Assets durchsuchen&quot;]')?.focus())"
                    variant="ghost"
                    class="hwk-bb-ghost"
                >Auswahl aufheben</flux:button>
            </div>

        {{-- Aktive Filter --}}
        @if($this->hasActiveFilters())
            <div class="flex flex-wrap items-center gap-2 px-4 pb-3" role="group" aria-label="Aktive Filter">
                                @if(filled($search))
                    <flux:badge rounded class="hwk-chip">Suche: „{{ $search }}“ <flux:badge.close wire:click="$set('search', '')" aria-label="Suche „{{ $search }}“ entfernen" /></flux:badge>
                @endif
                @if($statusFilter !== '')
                    <flux:badge rounded class="hwk-chip">Status: {{ $this->statusLabels()[$statusFilter] ?? $statusFilter }} <flux:badge.close wire:click="showStatus('')" aria-label="Status-Filter entfernen" /></flux:badge>
                @endif
                @foreach($this->activeTypeNames as $typeId => $typeName)
                    <flux:badge rounded class="hwk-chip">Typ: {{ $typeName }} <flux:badge.close wire:click="removeType({{ (int) $typeId }})" aria-label="Typ {{ $typeName }} entfernen" /></flux:badge>
                @endforeach
                <flux:button variant="ghost" size="sm" wire:click="resetFilters">Alle zurücksetzen</flux:button>
            </div>
        @endif

        <h2 id="hwk-results" tabindex="-1" class="sr-only">Ergebnisse</h2>
        <div
            wire:loading.class="opacity-60"
            wire:target="search,typeIds,statusFilter,showStatus,sortBy,setSort,perPage,toggleColumn,resetColumns,selectAllMatching,resetFilters,removeType,gotoPage,nextPage,previousPage"
            class="transition-opacity"
        >
            @if($this->assets->isEmpty())
                @if($this->hasActiveFilters())
                    <x-intranet-app-assets::hwk-empty bare icon="magnifying-glass" title="Keine Assets passen zu Ihrer Suche und den Filtern.">
                        Passen Sie die Suche an oder setzen Sie die Filter zurück.
                        <div class="mt-4"><flux:button wire:click="resetFilters">Filter zurücksetzen</flux:button></div>
                    </x-intranet-app-assets::hwk-empty>
                @else
                    <x-intranet-app-assets::hwk-empty bare icon="computer-desktop" title="Noch keine Assets erfasst.">
                        Neue Geräte legen Sie über „Neues Asset“ oben rechts an.
                    </x-intranet-app-assets::hwk-empty>
                @endif
            @else
                {{-- Ab 640px: Tabelle. Klick in eine Zeile folgt dem Link mit data-primary-link, außer auf Bedienelementen oder beim Markieren von Text. --}}
                {{-- Shift-Klick auf eine Checkbox wählt alle Zeilen seit dem letzten Klick aus oder ab (wie Polaris). Läuft in der Capture-Phase, damit Flux die angeklickte Checkbox nicht zusätzlich umschaltet. --}}
                <div
                    class="hidden sm:block"
                    x-data="{ lastSelectionId: null }"
                    x-on:mousedown="if ($event.shiftKey && $event.target.closest('tbody [data-row-click-ignore]')) $event.preventDefault()"
                    x-on:click.capture="
                        const checkbox = $event.target.closest('tbody [data-flux-checkbox]') ?? $event.target.closest('tbody [data-row-click-ignore]')?.querySelector('[data-flux-checkbox]');
                        if (! checkbox) return;
                        const id = checkbox.getAttribute('value');
                        const boxes = [...$el.querySelectorAll('tbody [data-flux-checkbox]')];
                        const from = boxes.findIndex((box) => box.getAttribute('value') === lastSelectionId);
                        if ($event.shiftKey && from !== -1 && lastSelectionId !== id) {
                            $event.preventDefault();
                            $event.stopPropagation();
                            const to = boxes.indexOf(checkbox);
                            const ids = boxes.slice(Math.min(from, to), Math.max(from, to) + 1).map((box) => box.getAttribute('value'));
                            $wire.selectRange(ids, checkbox.getAttribute('aria-checked') !== 'true');
                        }
                        lastSelectionId = id;
                    "
                    x-on:click="
                        if ($event.target.closest('a, button, input, label, [data-flux-checkbox], [data-flux-dropdown], [data-flux-menu], [data-row-click-ignore]')) return;
                        if (window.getSelection().toString() !== '') return;
                        const link = $event.target.closest('[data-flux-row]')?.querySelector('a[data-primary-link]');
                        if (! link) return;
                        ($event.metaKey || $event.ctrlKey) ? window.open(link.href, '_blank') : link.click();
                    "
                >
                <flux:table container:class="max-h-[70vh]" aria-label="Alle Assets">
                    <flux:table.columns sticky>
                        <flux:table.column sticky class="min-w-60" aria-label="Gerät" :aria-sort="$this->activeSortColumn() === 'display_name' ? ($this->activeSortDirection() === 'asc' ? 'ascending' : 'descending') : 'none'">
                            <div class="flex items-center gap-3">
                                <flux:checkbox wire:model.live="selectPage" aria-label="Alle auswählbaren Assets dieser Seite auswählen" />
                                <button type="button" wire:click="sortBy('display_name')" class="inline-flex items-center gap-1">
                                    Gerät
                                    @if($this->activeSortColumn() === 'display_name')
                                        <flux:icon :icon="$this->activeSortDirection() === 'asc' ? 'chevron-up' : 'chevron-down'" variant="micro" />
                                    @endif
                                </button>
                            </div>
                        </flux:table.column>
                        <flux:table.column sortable :sorted="$this->activeSortColumn() === 'status'" :direction="$this->activeSortDirection()" :aria-sort="$this->activeSortColumn() === 'status' ? ($this->activeSortDirection() === 'asc' ? 'ascending' : 'descending') : 'none'" wire:click="sortBy('status')">Status</flux:table.column>
                        @foreach(['type' => 'Typ', 'model' => 'Modell', 'vendor' => 'Hersteller', 'owner' => 'Besitzer', 'location' => 'Standort'] as $column => $label)
                            @if($this->isColumnVisible($column))
                                <flux:table.column
                                    sortable
                                    :sorted="$this->activeSortColumn() === $column"
                                    :direction="$this->activeSortDirection()"
                                    :aria-sort="$this->activeSortColumn() === $column ? ($this->activeSortDirection() === 'asc' ? 'ascending' : 'descending') : 'none'"
                                    wire:click="sortBy('{{ $column }}')"
                                >{{ $label }}</flux:table.column>
                            @endif
                        @endforeach
                        @if($this->isColumnVisible('created_at'))
                            <flux:table.column sortable align="end" :sorted="$this->activeSortColumn() === 'created_at'" :direction="$this->activeSortDirection()" :aria-sort="$this->activeSortColumn() === 'created_at' ? ($this->activeSortDirection() === 'asc' ? 'ascending' : 'descending') : 'none'" wire:click="sortBy('created_at')">Angelegt</flux:table.column>
                        @endif
                        <flux:table.column sticky><span class="sr-only">Aktionen</span></flux:table.column>
                    </flux:table.columns>

                    <flux:table.rows>
                        @foreach($this->assets as $asset)
                            @php
                                $canInitiateReturn = (($asset->user_id !== null && (int) $asset->user_id === (int) auth()->id()) || $isAdmin);
                                $returnHandover = $canInitiateReturn ? $this->returnInitiatableHandoversByAssetId->get($asset->id) : null;
                                $isBulkSelectable = $returnHandover !== null || ($isAdmin && ! $asset->is_clarification);
                                $isSelected = in_array((int) $asset->id, $selectedAssetIds, true);
                                $adminResolveActions = AssetListeAdminActions::resolveLinks($asset, [
                                    'pending_return' => $this->pendingReturnsByAssetId->get($asset->id),
                                    'open_handover' => $this->openHandoversByAssetId->get($asset->id),
                                    'rejected_handover' => $this->rejectedHandoversByAssetId->get($asset->id),
                                ]);
                                $canAdminHandover = \Hwkdo\IntranetAppAssets\Support\AdminHandoverEligibility::isEligibleForListeRow($asset, $this->pendingReturnsByAssetId, $this->openHandoversByAssetId);
                                $canLoan = $asset->is_in_stock && ! $asset->is_missing && ! $asset->trashed() && ! $this->pendingReturnsByAssetId->has($asset->id);
                                if ($preferredActionKey !== null) {
                                    usort($adminResolveActions, fn (array $a, array $b): int => ($b['key'] === $preferredActionKey) <=> ($a['key'] === $preferredActionKey));
                                }
                                $primaryAction = $adminResolveActions[0] ?? ($canAdminHandover
                                    ? ['label' => 'Übergeben', 'href' => route('apps.assets.admin.handover.start', $asset), 'icon' => 'hand-raised']
                                    : null);
                                $secondaryLinks = array_slice($adminResolveActions, $primaryAction !== null && $adminResolveActions !== [] ? 1 : 0);
                                $ownerName = $asset->owner?->name;
                                $locationValue = AssetLocationDisplayResolver::resolve($asset)['value'];
                            @endphp
                            <flux:table.row :key="$asset->id" :data-selected="$isSelected ? 'true' : null" x-bind:data-selected="isSelected({{ (int) $asset->id }}) ? 'true' : null">
                                {{-- Zeilenkopf: Flux rendert Zellen nur als <td>. Als <th scope="row"> liest ein Screenreader den Gerätenamen bei jeder Zelle der Zeile mit. Klassen entsprechen flux:table.cell sticky. --}}
                                <th scope="row" data-flux-cell data-sticky class="[:where(&)]:py-3 [:where(&)]:px-3 first:ps-0 text-start text-sm font-normal text-zinc-500 dark:text-zinc-300 z-10 first:sticky first:left-0 first:after:w-8 first:after:absolute first:after:inset-y-0 first:after:right-0 first:after:translate-x-full first:after:pointer-events-none in-data-scrolled-right:first:after:inset-shadow-[8px_0px_8px_-8px_rgba(0,0,0,0.05)] not-in-[tr:first-child]:border-t border-zinc-800/10 dark:border-white/20 whitespace-normal">
                                    <div class="flex items-start gap-3">
                                        {{-- Trefferfläche größer als die Checkbox: ein Klick knapp daneben wählt aus, statt die Detailseite zu öffnen. --}}
                                        <div
                                            class="-my-3 -ms-3 cursor-default self-stretch py-3 ps-3 pe-1 pt-3.5"
                                            data-row-click-ignore
                                            @if($isBulkSelectable) x-on:click="if (! $event.target.closest('[data-flux-checkbox]')) $el.querySelector('[data-flux-checkbox]')?.click()" @endif
                                        >
                                            @if($isBulkSelectable)
                                                <flux:checkbox wire:model.live="selectedAssetIds" value="{{ (int) $asset->id }}" aria-label="{{ $asset->display_name }} auswählen" />
                                            @else
                                                <span class="block size-[1.125rem]" aria-hidden="true"></span>
                                            @endif
                                        </div>
                                        <div class="min-w-0 max-w-64">
                                            <a href="{{ route('apps.assets.show', [$asset, 'from' => 'liste-standard']) }}" wire:navigate data-primary-link class="line-clamp-2 font-semibold text-[#073070] hover:underline dark:text-white">{{ $asset->display_name }}</a>
                                            <p class="hwk-sub mt-0.5 font-mono text-xs text-slate-600 dark:text-white/70">
                                                @if(! $this->isColumnVisible('type') && $asset->type)<span class="font-sans">{{ $asset->type->name }}</span> · @endif{{ filled($asset->serial_number) ? $asset->serial_number : 'Keine Seriennummer' }}@if($asset->itexia_id) · {{ $asset->itexia_id }}@endif
                                            </p>
                                        </div>
                                    </div>
                                </th>
                                <flux:table.cell>
                                    <div class="flex flex-wrap gap-1">
                                        @foreach($statusBadgesFor($asset) as [$badgeLabel, $badgeTone])<flux:badge size="sm" rounded class="{{ $statusBadge }} {{ $badgeTone }}">{{ $badgeLabel }}</flux:badge>@endforeach
                                    </div>
                                </flux:table.cell>
                                @if($this->isColumnVisible('type'))
                                    <flux:table.cell class="text-slate-700! dark:text-white/85!">{{ $asset->type?->name ?? '–' }}</flux:table.cell>
                                @endif
                                @if($this->isColumnVisible('model'))
                                    <flux:table.cell class="whitespace-normal text-slate-700! dark:text-white/85!"><span class="line-clamp-2 max-w-56">{{ $asset->model ?: '–' }}</span></flux:table.cell>
                                @endif
                                @if($this->isColumnVisible('vendor'))
                                    <flux:table.cell class="text-slate-700! dark:text-white/85!">{{ $asset->vendor?->name ?? '–' }}</flux:table.cell>
                                @endif
                                @if($this->isColumnVisible('owner'))
                                    <flux:table.cell class="whitespace-normal text-slate-700! dark:text-white/85!"><span class="line-clamp-2 block min-w-32 max-w-48">{{ filled($ownerName) ? $ownerName : 'Kein Besitzer' }}</span></flux:table.cell>
                                @endif
                                @if($this->isColumnVisible('location'))
                                    <flux:table.cell class="whitespace-normal text-slate-700! dark:text-white/85!"><span class="line-clamp-2 block min-w-32 max-w-52">{{ filled($locationValue) ? $locationValue : '–' }}</span></flux:table.cell>
                                @endif
                                @if($this->isColumnVisible('created_at'))
                                    <flux:table.cell align="end" class="hwk-num text-slate-700! dark:text-white/85!">{{ $asset->created_at?->timezone((string) config('app.timezone'))->format('d.m.Y') ?? '–' }}</flux:table.cell>
                                @endif
                                <flux:table.cell sticky data-sticky>
                                    <div class="flex items-center justify-end gap-1">
                                        @if($primaryAction !== null)
                                            <flux:button size="sm" :href="$primaryAction['href']" :icon="$primaryAction['icon']" aria-label="{{ $primaryAction['label'] }}: {{ $asset->display_name }}">{{ $shortLabels[$primaryAction['key'] ?? ''] ?? $primaryAction['label'] }}</flux:button>
                                        @endif
                                        <flux:dropdown position="bottom" align="end">
                                            <flux:button size="sm" variant="ghost" icon="ellipsis-horizontal" aria-label="Weitere Aktionen für {{ $asset->display_name }}" />
                                            <flux:menu>
                                                <flux:menu.item :href="route('apps.assets.show', [$asset, 'from' => 'liste-standard'])" icon="eye">Details ansehen</flux:menu.item>
                                                @foreach($secondaryLinks as $action)
                                                    <flux:menu.item :href="$action['href']" :icon="$action['icon']">{{ $action['label'] }}</flux:menu.item>
                                                @endforeach
                                                @if($canAdminHandover && ($primaryAction['label'] ?? '') !== 'Übergeben')
                                                    <flux:menu.item :href="route('apps.assets.admin.handover.start', $asset)" icon="hand-raised">Übergeben</flux:menu.item>
                                                @endif
                                                @if($canLoan)
                                                    <flux:menu.item :href="route('apps.assets.admin.loan.start', $asset)" icon="clock">Verleihen</flux:menu.item>
                                                @endif
                                                @if($returnHandover)
                                                    <flux:menu.item wire:click="initiateReturn({{ (int) $asset->id }})" wire:confirm="Rückgabe für „{{ $asset->display_name }}“ wirklich einleiten?" icon="arrow-uturn-left">Rückgabe einleiten</flux:menu.item>
                                                @endif
                                                @if($isAdmin && ! $asset->is_clarification)
                                                    <flux:menu.separator />
                                                    <flux:menu.item wire:click="markAsClarification({{ (int) $asset->id }})" wire:confirm="Asset „{{ $asset->display_name }}“ wirklich als In Klärung markieren?" icon="question-mark-circle">In Klärung setzen</flux:menu.item>
                                                @endif
                                            </flux:menu>
                                        </flux:dropdown>
                                    </div>
                                </flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
                </div>

                {{-- Unter 640px: gestapelte Liste ohne Mehrfachauswahl. Der Eintrag öffnet die Detailseite mit allen Aktionen. --}}
                <ul class="divide-y divide-[#d0e3f9] border-t border-[#d0e3f9] sm:hidden dark:divide-white/10 dark:border-white/10" aria-label="Alle Assets">
                    @foreach($this->assets as $asset)
                        @php
                            $ownerName = $asset->owner?->name;
                            $locationValue = AssetLocationDisplayResolver::resolve($asset)['value'];
                            $mobileResolveActions = AssetListeAdminActions::resolveLinks($asset, [
                                'pending_return' => $this->pendingReturnsByAssetId->get($asset->id),
                                'open_handover' => $this->openHandoversByAssetId->get($asset->id),
                                'rejected_handover' => $this->rejectedHandoversByAssetId->get($asset->id),
                            ]);
                        @endphp
                        <li wire:key="m-{{ $asset->id }}" class="relative px-4 py-3 hover:bg-[#cfe3f2] dark:hover:bg-[#456494]">
                            <div class="flex items-start justify-between gap-3">
                                <a href="{{ route('apps.assets.show', [$asset, 'from' => 'liste-standard']) }}" wire:navigate class="line-clamp-2 font-semibold text-[#073070] after:absolute after:inset-0 dark:text-white">{{ $asset->display_name }}</a>
                                <span class="hwk-num shrink-0 text-sm text-slate-600 dark:text-white/70">{{ $asset->created_at?->timezone((string) config('app.timezone'))->format('d.m.Y') }}</span>
                            </div>
                            <p class="mt-0.5 font-mono text-xs text-slate-600 dark:text-white/70">@if($asset->type)<span class="font-sans">{{ $asset->type->name }}</span> · @endif{{ filled($asset->serial_number) ? $asset->serial_number : 'Keine Seriennummer' }}</p>
                            <p class="mt-1 line-clamp-1 text-sm text-slate-700 dark:text-white/85">{{ filled($ownerName) ? $ownerName : 'Kein Besitzer' }}@if(filled($locationValue)) · {{ $locationValue }}@endif</p>
                            <div class="mt-2 flex flex-wrap gap-1">
                                @foreach($statusBadgesFor($asset) as [$badgeLabel, $badgeTone])<flux:badge size="sm" rounded class="{{ $statusBadge }} {{ $badgeTone }}">{{ $badgeLabel }}</flux:badge>@endforeach
                            </div>
                            @if($mobileResolveActions !== [])
                                {{-- Über dem Eintrags-Link, damit die Prüf-Links eigene Ziele bleiben. Die übrigen Aktionen liegen auf der Detailseite. --}}
                                <div class="relative z-10 mt-2 flex flex-wrap gap-2">
                                    @foreach($mobileResolveActions as $action)
                                        <flux:button size="sm" :href="$action['href']" :icon="$action['icon']" aria-label="{{ $action['label'] }}: {{ $asset->display_name }}">{{ $shortLabels[$action['key'] ?? ''] ?? $action['label'] }}</flux:button>
                                    @endforeach
                                </div>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>

        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-[#d0e3f9] px-4 py-3 dark:border-white/10">
            <p class="hwk-num text-sm text-slate-600 dark:text-white/70" aria-live="polite">
                @if($this->assets->total() > 0)
                    {{ $this->assets->firstItem() }}–{{ $this->assets->lastItem() }} von {{ $this->assets->total() }} Assets
                @else
                    0 Assets
                @endif
            </p>
            <div class="flex flex-1 flex-wrap items-center justify-end gap-4">
                <label class="flex items-center gap-2 text-sm text-slate-600 dark:text-white/70">
                    Pro Seite
                    <flux:select wire:model.live="perPage" size="sm" class="w-20">
                        @foreach($this->perPageOptions() as $option)
                            <flux:select.option value="{{ $option }}">{{ $option }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </label>
                <flux:pagination :paginator="$this->assets" scroll-to=".hwk-std-surface" class="min-w-40 flex-1 justify-end! border-0 pt-0" />
            </div>
        </div>
    </section>

    @if($selectedCount > 0)
        @php
            $returnCount = count($this->bulkReturnEligibleIds);
            $clarificationCount = count($this->bulkClarificationEligibleIds);
            $assetWord = fn (int $n): string => $n === 1 ? '1 Asset' : $n.' Assets';
        @endphp
        <flux:modal name="bulk-return" class="md:w-[32rem]">
            {{-- Flux reicht aria-labelledby nicht an das <dialog> weiter; der Dialog bekommt seinen Namen deshalb hier. --}}
            <form wire:submit="submitBulkMarkReturn" class="space-y-5" x-init="$el.closest('dialog')?.setAttribute('aria-labelledby', 'bulk-return-title')">
                <div>
                    <flux:heading level="2" size="lg" id="bulk-return-title">Rückgabe für {{ $assetWord($returnCount) }} einleiten</flux:heading>
                    <flux:text class="mt-2">Sie prüfen die Liste im nächsten Schritt und bestätigen mit Ihrem LDAP-Passwort.</flux:text>
                    @if($returnCount < $selectedCount)
                        <flux:text class="mt-2">{{ $assetWord($selectedCount - $returnCount) }} der Auswahl {{ $selectedCount - $returnCount === 1 ? 'hat' : 'haben' }} keine Übergabe, die zurückgegeben werden kann, und {{ $selectedCount - $returnCount === 1 ? 'wird' : 'werden' }} übersprungen.</flux:text>
                    @endif
                </div>
                <flux:textarea wire:model="bulkReason" label="Grund" description="Pflichtfeld, mindestens 3 Zeichen." rows="3" required autofocus />
                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button variant="ghost">Abbrechen</flux:button></flux:modal.close>
                    <flux:button type="submit" variant="primary" :disabled="$returnCount === 0">Weiter zur Prüfung</flux:button>
                </div>
            </form>
        </flux:modal>

        <flux:modal name="bulk-clarification" class="md:w-[32rem]">
            {{-- Flux reicht aria-labelledby nicht an das <dialog> weiter; der Dialog bekommt seinen Namen deshalb hier. --}}
            <form wire:submit="submitBulkMarkClarification" class="space-y-5" x-init="$el.closest('dialog')?.setAttribute('aria-labelledby', 'bulk-clarification-title')">
                <div>
                    <flux:heading level="2" size="lg" id="bulk-clarification-title">{{ $assetWord($clarificationCount) }} in Klärung setzen</flux:heading>
                    <flux:text class="mt-2">Sie prüfen die Liste im nächsten Schritt und bestätigen mit Ihrem LDAP-Passwort. Die Assets erscheinen danach unter „In Klärung“.</flux:text>
                    @if($clarificationCount < $selectedCount)
                        <flux:text class="mt-2">{{ $assetWord($selectedCount - $clarificationCount) }} der Auswahl {{ $selectedCount - $clarificationCount === 1 ? 'ist' : 'sind' }} bereits in Klärung und {{ $selectedCount - $clarificationCount === 1 ? 'wird' : 'werden' }} übersprungen.</flux:text>
                    @endif
                </div>
                <flux:textarea wire:model="bulkReason" label="Notiz" description="Optional." rows="3" autofocus />
                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button variant="ghost">Abbrechen</flux:button></flux:modal.close>
                    <flux:button type="submit" variant="primary" :disabled="$clarificationCount === 0">Weiter zur Prüfung</flux:button>
                </div>
            </form>
        </flux:modal>
    @endif
</x-intranet-app-assets::assets-layout>
</div>
