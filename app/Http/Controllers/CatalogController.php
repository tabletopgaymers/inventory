<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Collection;
use App\Models\ItemMetadata;
use App\Support\BaselineProbe;
use App\Support\CatalogRecords;
use App\Support\InventorySearch;
use App\Support\PurchaseSupplierReturn;
use App\Support\StockNumbers;
use App\Support\StockPosting;
use App\View\Components\App\ItemsTable;
use Illuminate\Database\QueryException;
use Illuminate\Database\RecordNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CatalogController
{
    private function canMaintain(Request $request, string $kind, ?int $record): bool
    {
        return $request->user()->hasRole('admin') || $request->user()->hasRole('manager')
            || ($kind === 'suppliers' && $record && \App\Support\RequestValues::manages($request->user(), 'procurement')
                && DB::table('catalog_references')->where('id', $record)->where('kind', 'suppliers')->where('state', 'unverified')->exists());
    }

    private function ready(): void
    {
        abort_unless(app(BaselineProbe::class)->runtimeState(DB::connection())['catalogReady'], 503, 'Catalog is not ready.');
    }

    private function lockedClassification(string $kind, int $id): Category|Collection
    {
        $query = $kind === 'categories' ? Category::query() : Collection::query();

        return $query->lockForUpdate()->find($id)
            ?? throw new RecordNotFoundException('No record found for the given query.');
    }

    public function index(Request $request, string $kind = 'categories')
    {
        $this->ready();
        $service = app(CatalogRecords::class);
        $records = $service->records($kind);
        $statusOptions = ['active', 'inactive', 'archived'];
        if ($kind === 'suppliers') $statusOptions[] = 'unverified';
        $selectedStatuses = $statusOptions;
        if ($request->has('status_filter')) {
            $filter = $request->validate([
                'status_filter' => ['required', 'in:1'],
                'statuses' => ['nullable', 'array'],
                'statuses.*' => ['string', \Illuminate\Validation\Rule::in($statusOptions)],
            ]);
            $selectedStatuses = array_values(array_unique($filter['statuses'] ?? []));
            $records = $records->whereIn('state', $selectedStatuses)->values();
        }
        if ($kind === 'collections') {
            $records = $records->sort(fn ($left, $right) =>
                strcasecmp($left->category_name, $right->category_name)
                ?: strcasecmp($left->name, $right->name)
                ?: ($left->id <=> $right->id)
            )->values();
        }
        if ($kind === 'items') {
            $classifications = DB::table('collections')
                ->join('categories', 'categories.id', '=', 'collections.category_id')
                ->select('collections.id', 'collections.name as collection_name', 'categories.id as category_id', 'categories.name as category_name')
                ->get()->keyBy('id');
            foreach ($records as $record) {
                $classification = $classifications[$record->collection_id];
                $record->category_name = $classification->category_name;
                $record->category_id = $classification->category_id;
                $record->collection_name = $classification->collection_name;
            }
            $records = $records->sort(fn ($left, $right) =>
                strcasecmp($left->category_name, $right->category_name)
                ?: strcasecmp($left->collection_name, $right->collection_name)
                ?: strnatcasecmp($left->name, $right->name)
                ?: ($left->id <=> $right->id)
            )->values();
        }
        $category = null;
        $collection = null;
        if ($kind === 'collections' && $request->filled('category')) {
            $filter = $request->validate(['category' => ['required', 'integer', 'exists:categories,id']]);
            return redirect('/catalog/categories/'.$filter['category']);
        }
        if ($kind === 'items' && $request->filled('collection')) {
            $filter = $request->validate(['collection' => ['required', 'integer', 'exists:collections,id']]);
            $collection = $service->record('collections', (int) $filter['collection']);
            $category = $service->record('categories', (int) $collection->category_id);
            $records = $records->where('collection_id', (int) $filter['collection'])->values();
        }

        return view('catalog.index', ['kind' => $kind, 'kinds' => CatalogRecords::KINDS, 'records' => $records, 'category' => $category, 'collection' => $collection, 'categories' => $service->records('categories'), 'statusOptions' => $statusOptions, 'selectedStatuses' => $selectedStatuses, 'canManage' => $request->user()->hasRole('admin') || $request->user()->hasRole('manager')]);
    }

    public function show(Request $request, string $kind, int $record)
    {
        $this->ready();
        abort_unless(isset(CatalogRecords::KINDS[$kind]), 404);
        if ($kind === 'items') {
            return app(InventoryController::class)->show($request, $record);
        }
        if ($kind === 'storage_locations') {
            app(CatalogRecords::class)->record($kind, $record);
            return redirect(CatalogRecords::viewUrl($kind, $record));
        }
        $service = app(CatalogRecords::class);
        $row = $service->record($kind, $record);
        $category = $row instanceof Collection ? ($row->category ?? abort(404)) : null;
        $children = $kind === 'categories'
            ? $service->records('collections')->where('category_id', $record)->values()
            : collect();
        $collectionItemRows = $kind === 'collections'
            ? $service->records('items', naturalNames: true)->where('collection_id', $record)->map(fn ($item) => [
                'item' => ['name' => $item->name, 'sku' => $item->sku, 'link' => ['href' => CatalogRecords::viewUrl('items', $item->id)]],
                'values' => ['status' => ucfirst($item->state)],
            ])->values()
            : collect();

        $classification = $kind === 'collections' ? $service->collectionClassification($row) : [];
        return view('catalog.show', PurchaseSupplierReturn::context($request, $kind) + $classification + [
            'kind' => $kind, 'record' => $row, 'category' => $category, 'children' => $children,
            'collectionItemRows' => $collectionItemRows,
            'relatedItemTable' => match ($kind) {
                'purposes', 'programs' => $this->classificationItemTable($service, $kind, $record),
                'suppliers' => $this->supplierItemTable($record),
                default => null,
            },
            'canManage' => $this->canMaintain($request, $kind, $record),
        ]);
    }

    private function supplierItemTable(int $id): array
    {
        $columns = [
            ...ItemsTable::DEFAULT_COLUMNS,
            ['key' => 'supplier_sku', 'label' => 'Supplier SKU'],
            ['key' => 'unit_cost', 'label' => 'Unit cost', 'role' => 'number'],
            ['key' => 'status', 'label' => 'Status', 'role' => 'status'],
        ];
        $rows = ItemMetadata::query()
            ->join('items', 'items.id', '=', 'item_metadata.item_id')
            ->join('collections', 'collections.id', '=', 'items.collection_id')
            ->join('categories', 'categories.id', '=', 'collections.category_id')
            ->where('item_metadata.supplier_id', $id)
            ->orderBy('categories.name')->orderBy('collections.name')->orderBy('collections.id')
            ->orderByRaw('NATURAL_SORT_KEY(items.name)')->orderBy('items.name')->orderBy('items.id')
            ->get(['item_metadata.item_id', 'item_metadata.supplier_item_number', 'item_metadata.supplier_item_url',
                'items.name', 'items.sku', 'items.unit_cost', 'items.state', 'items.collection_id',
                'categories.name as category_name', 'collections.name as collection_name'])
            ->map(fn ($metadata) => [
                'item' => ['name' => $metadata->name, 'sku' => $metadata->sku,
                    'link' => ['href' => CatalogRecords::viewUrl('items', $metadata->item_id)]],
                'group' => ['key' => $metadata->collection_id, 'category' => $metadata->category_name, 'collection' => $metadata->collection_name],
                'values' => ['supplier_sku' => view('catalog.supplier-sku', ['metadata' => $metadata, 'compact' => true]),
                    'unit_cost' => StockNumbers::displayCost($metadata->unit_cost),
                    'status' => ucfirst($metadata->state)],
            ]);

        return compact('columns', 'rows');
    }

    private function classificationItemTable(CatalogRecords $catalog, string $kind, int $id): array
    {
        $items = $catalog->itemsForClassification($kind, $id);
        $locations = $catalog->records('storage_locations');
        $balances = app(InventorySearch::class)->storageBalances($items->pluck('id')->all());

        $columns = [
            ...ItemsTable::DEFAULT_COLUMNS,
            ['key' => 'total', 'label' => 'Total', 'role' => 'number'],
            ...$locations->map(fn ($location) => [
                'key' => 'storage:'.$location->id,
                'label' => $location->name,
                'role' => 'number',
                'link' => ['href' => CatalogRecords::viewUrl('storage_locations', $location->id)],
                'nullDisplay' => '0',
            ]),
        ];

        $rows = $items->map(function ($item) use ($balances) {
            $stock = $balances->get($item->id, collect())->mapWithKeys(fn ($balance) => [
                'storage:'.$balance->storage_location_id => (int) $balance->quantity,
            ])->all();

            return [
                'key' => $item->id,
                'item' => ['name' => $item->name, 'sku' => $item->sku, 'link' => ['href' => CatalogRecords::viewUrl('items', $item->id)]],
                'group' => ['key' => $item->collection_id, 'category' => $item->category_name, 'collection' => $item->collection_name],
                'values' => ['total' => array_sum($stock)] + $stock,
            ];
        });

        return compact('columns', 'rows');
    }

    public function archive(Request $request, string $kind, int $record)
    {
        $this->ready();
        abort_unless($this->canMaintain($request, $kind, $record), 403);
        $row = app(CatalogRecords::class)->record($kind, $record);

        $inventoryContext = $kind === 'items' && $request->is('inventory/*');
        $actionBase = $inventoryContext ? '/inventory/items/'.$record.'/details' : '/catalog/'.$kind.'/'.$record;
        return view('catalog.archive', PurchaseSupplierReturn::context($request, $kind) + ['kind' => $kind, 'record' => $row, 'label' => CatalogRecords::KINDS[$kind], 'actionBase' => $actionBase, 'indexUrl' => $inventoryContext ? '/inventory' : '/catalog/'.$kind]);
    }

    public function form(Request $request, string $kind, ?int $record = null)
    {
        $this->ready();
        abort_unless($this->canMaintain($request, $kind, $record), 403);
        abort_unless(isset(CatalogRecords::KINDS[$kind]), 404);
        $service = app(CatalogRecords::class);
        $row = $record ? $service->record($kind, $record) : null;
        $selectedCategory = null;
        $selectedCollection = null;
        if ($kind === 'collections' && ! $record && $request->filled('category')) {
            $filter = $request->validate(['category' => ['required', 'integer', 'exists:categories,id']]);
            $selectedCategory = $service->record('categories', (int) $filter['category']);
        }
        if ($kind === 'items' && ! $record && $request->filled('collection')) {
            $filter = $request->validate(['collection' => ['required', 'integer', 'exists:collections,id']]);
            $selectedCollection = $service->record('collections', (int) $filter['collection']);
        }
        $metadata = $kind === 'items' && $record ? DB::table('item_metadata')->where('item_id', $record)->first() : null;

        $inventoryContext = $kind === 'items' && $request->is('inventory/*');
        $recordBase = $inventoryContext ? '/inventory/items/' : CatalogRecords::viewBase($kind);
        $context = PurchaseSupplierReturn::context($request, $kind) + ['recordBase' => $recordBase, 'actionBase' => $inventoryContext ? $recordBase.$record.'/details' : '/catalog/'.$kind.'/'.$record, 'indexUrl' => $inventoryContext ? '/inventory' : '/catalog/'.$kind];
        if (! $inventoryContext && $selectedCategory) {
            $context['indexUrl'] = CatalogRecords::viewUrl('categories', $selectedCategory->id);
        } elseif (! $inventoryContext && $selectedCollection) {
            $context['indexUrl'] = CatalogRecords::viewUrl('collections', $selectedCollection->id);
        }
        $context['startingLocations'] = $kind === 'items' && !$record ? $service->records('storage_locations')->where('state', 'active')->values() : collect();
        $context['selectedCollection'] = $selectedCollection;
        if ($kind === 'items') {
            $context['suppliers'] = $service->records('suppliers')->filter(
                fn ($supplier) => $supplier->state === 'active' || $supplier->id === $metadata?->supplier_id
            );
        }
        return view('catalog.form', $context + ['kind' => $kind, 'label' => CatalogRecords::KINDS[$kind], 'record' => $row, 'metadata' => $metadata, 'selectedCategory' => $selectedCategory, 'categories' => $service->records('categories'), 'collections' => $service->records('collections'), 'purposes' => $kind === 'collections' ? $service->records('purposes') : collect(), 'programs' => $kind === 'collections' ? $service->records('programs') : collect()]);
    }

    public function itemForm(Request $request, ?int $record = null)
    {
        return $this->form($request, 'items', $record);
    }

    public function itemSave(Request $request, ?int $record = null)
    {
        return $this->save($request, 'items', $record);
    }

    public function itemLifecycle(Request $request, int $record)
    {
        return $this->lifecycle($request, 'items', $record);
    }

    public function itemArchive(Request $request, int $record)
    {
        return $this->archive($request, 'items', $record);
    }

    private function text(bool $required = false, int $max = 255): array
    {
        return [$required ? 'required' : 'nullable', 'string', 'max:'.$max, 'not_regex:/[\x00-\x1F\x7F]/u'];
    }

    private function multilineText(): array
    {
        return ['nullable', 'string', 'max:5000', 'not_regex:/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u'];
    }

    public function save(Request $request, string $kind, ?int $record = null)
    {
        $this->ready();
        abort_unless(isset(CatalogRecords::KINDS[$kind]), 404);
        abort_unless($this->canMaintain($request, $kind, $record), 403);
        $rules = ['name' => $this->text(true)];
        if (in_array($kind, ['categories', 'collections', 'storage_locations'], true)) {
            $rules['description'] = $this->text(false, 5000);
        }
        if ($kind === 'storage_locations') {
            $rules['mailing_address'] = array_replace($this->multilineText(), [0 => 'required']);
        }
        if (in_array($kind, ['purposes', 'programs'], true)) {
            $rules['description'] = $this->multilineText();
        }
        if ($kind === 'purposes') {
            $rules['examples'] = $this->multilineText();
        }
        if ($kind === 'collections') {
            if (is_string($request->input('sku_prefix'))) {
                $request->merge(['sku_prefix' => rtrim($request->input('sku_prefix'), '-')]);
            }
            $rules += ['category_id' => ['required', 'integer', 'min:1'], 'sku_prefix' => ['required', 'string', 'max:50', 'regex:/\A[A-Za-z0-9_-]+\z/D']];
            $rules += ['purpose_id' => ['required', 'integer', 'min:1'], 'program_id' => ['nullable', 'integer', 'min:1']];
        }
        if ($kind === 'items') {
            $rules += ['collection_id' => ['required', 'integer', 'min:1'], 'sku_suffix' => ['required', 'string', 'max:50', 'regex:/\A[A-Za-z0-9_-]+\z/D'], 'variety' => $this->text(), 'bundle_type' => $this->text(), 'bundle_quantity' => ['nullable', 'integer', 'min:1', 'max:1000000000']];
            if (!$record && is_string($request->input('unit_cost')) && preg_match('/\A\.\d{1,12}\z/D', $request->input('unit_cost'))) {
                $request->merge(['unit_cost' => '0'.$request->input('unit_cost')]);
            }
            $rules['supplier_id'] = ['nullable', 'integer', 'min:1'];
            $rules['supplier_item_number'] = $this->text();
            $rules['supplier_item_url'] = [
                'bail', 'nullable', 'string', 'max:2048',
                static function (string $attribute, string $value, \Closure $fail): void {
                    if (ItemMetadata::parseSupplierItemUrl($value) === null) {
                        $fail('Enter a valid HTTP or HTTPS item link.');
                    }
                },
            ];
            $rules['bundle_type'][] = 'required_with:bundle_quantity';
            $rules['notes'] = $this->multilineText();
            foreach (['irs_fmv', 'in_person_ask', 'online_ask'] as $field) {
                if (is_string($request->input($field)) && preg_match('/\A\.\d{1,12}\z/D', $request->input($field))) {
                    $request->merge([$field => '0'.$request->input($field)]);
                }
                $rules[$field] = ['nullable', 'string', 'regex:/\A\d{1,12}(?:\.\d{1,12})?\z/D'];
            }
            $rules['unit_cost'] = $record ? ['prohibited'] : ['nullable', 'string', 'regex:/\A\d{1,12}(?:\.\d{1,12})?\z/D'];
            $rules['starting_inventory'] = $record ? ['prohibited'] : ['nullable', 'array'];
            if (!$record) {
                $rules['starting_inventory.*'] = ['nullable', 'integer', 'between:-1000000000,1000000000'];
            }
        }
        if ($kind === 'suppliers') {
            $rules += ['contact_name' => $this->text(), 'email' => ['nullable', 'string', 'max:255', 'email'], 'phone' => $this->text(), 'website' => ['nullable', 'string', 'max:255', 'url:http,https'], 'address' => $this->multilineText()];
            $rules['notes'] = $this->multilineText();
        }
        $data = $request->validate($rules, [
            'starting_inventory.*.integer' => 'Enter a whole-number starting quantity.',
            'starting_inventory.*.between' => 'Enter a starting quantity between −1,000,000,000 and 1,000,000,000.',
        ]);
        try {
            $id = DB::transaction(function () use ($request, $kind, $record, $data) {
                $service = app(CatalogRecords::class);
                $service->authorize((int) $request->user()->id, $kind, $record);
                $reference = in_array($kind, ['suppliers', 'purposes', 'programs'], true);
                $table = $reference ? 'catalog_references' : $kind;
                $classification = in_array($kind, ['categories', 'collections'], true);
                $old = $record ? ($classification
                    ? $this->lockedClassification($kind, $record)
                    : DB::table($table)->where('id', $record)->lockForUpdate()->firstOrFail()) : null;
                if ($reference && $old) {
                    abort_unless($old->kind === $kind, 404);
                }
                $values = ['name' => trim($data['name']), 'updated_at' => now('UTC')];
                if ($values['name'] === '') {
                    throw ValidationException::withMessages(['name' => 'Enter a nonblank name.']);
                }
                if (in_array($kind, ['categories', 'collections', 'storage_locations'], true)) {
                    $values['description'] = $data['description'] ?? null;
                }
                if ($kind === 'storage_locations') {
                    $values['mailing_address'] = $data['mailing_address'];
                }
                if ($kind === 'collections') {
                    DB::table('categories')->where('id', $data['category_id'])->lockForUpdate()->firstOrFail();
                    $service->activeAssociation('categories', (int) $data['category_id'], $old ? (int) $old->category_id : null);
                    $service->validateCollectionClassification($data, $old);
                    if ($old && $old->sku_prefix !== $data['sku_prefix']) {
                        $items = DB::table('items')->where('collection_id', $old->id)->orderBy('id')->lockForUpdate()->get(['id', 'sku_suffix']);
                        $finalSkus = $items->mapWithKeys(fn ($item) => [$item->id => CatalogRecords::itemSku($data['sku_prefix'], $item->sku_suffix)]);
                        if ($finalSkus->map(fn ($sku) => strtolower($sku))->unique()->count() !== $finalSkus->count()
                            || DB::table('items')->where('collection_id', '!=', $old->id)->whereIn('sku', $finalSkus->values()->all())->exists()) {
                            throw ValidationException::withMessages(['sku_prefix' => 'This prefix would create duplicate item SKUs. Choose a unique prefix.']);
                        }
                        // Vacate every old SKU before assigning the final set: a final
                        // SKU may legitimately equal a sibling's current SKU.
                        if ($items->isNotEmpty()) {
                            do {
                                $temporaryPrefix = ':prefix-change:'.bin2hex(random_bytes(16)).':';
                                $temporarySkus = $items->mapWithKeys(fn ($item) => [$item->id => $temporaryPrefix.$item->id]);
                            } while (DB::table('items')->whereIn('sku', $temporarySkus->values()->all())->exists());
                            foreach ($temporarySkus as $itemId => $sku) {
                                DB::table('items')->where('id', $itemId)->update(['sku' => $sku]);
                            }
                        }
                        foreach ($items as $item) {
                            DB::table('items')->where('id', $item->id)->update([
                                'sku' => $finalSkus[$item->id],
                                'updated_at' => now('UTC'),
                            ]);
                        }
                    }
                    $values += ['category_id' => $data['category_id'], 'sku_prefix' => $data['sku_prefix'], 'purpose_id' => $data['purpose_id'], 'program_id' => $data['program_id'] ?? null];
                }
                if ($kind === 'items') {
                    $collection = DB::table('collections')->where('id', $data['collection_id'])->lockForUpdate()->firstOrFail();
                    $service->activeAssociation('collections', (int) $collection->id, $old ? (int) $old->collection_id : null);
                    $values += ['collection_id' => $collection->id, 'sku_suffix' => $data['sku_suffix'], 'sku' => CatalogRecords::itemSku($collection->sku_prefix, $data['sku_suffix'])];
                    if (! $old) {
                        $values['unit_cost'] = isset($data['unit_cost']) ? StockNumbers::cost($data['unit_cost']) : '0';
                    }
                }
                if ($reference) {
                    $values['kind'] = $kind;
                    $fields = match ($kind) {
                        'purposes' => ['description', 'examples'],
                        'programs' => ['description'],
                        'suppliers' => ['contact_name', 'email', 'phone', 'website', 'address', 'notes'],
                    };
                    foreach ($fields as $field) {
                        $values[$field] = $data[$field] ?? null;
                    }
                }
                if ($classification) {
                    $model = $old ?? ($kind === 'categories' ? new Category : new Collection);
                    if (! $old) {
                        $values['created_at'] = now('UTC');
                    }
                    $model->forceFill($values)->save();
                    $id = (int) $model->getKey();
                } elseif ($old) {
                    DB::table($table)->where('id', $record)->update($values);
                    $id = $record;
                } else {
                    $values['created_at'] = now('UTC');
                    $id = DB::table($table)->insertGetId($values);
                }
                if (! $reference && $kind !== 'items') {
                    DB::table('catalog_names')->updateOrInsert(['kind' => $kind, 'record_id' => $id], ['parent_id' => $kind === 'collections' ? $values['category_id'] : 0, 'name' => $values['name']]);
                }
                if ($kind === 'items') {
                    $meta = ['updated_at' => now('UTC')];
                    $meta += Arr::only($data, ['supplier_item_number', 'supplier_item_url']);
                    if (array_key_exists('supplier_id', $data)) {
                        $meta['supplier_id'] = $data['supplier_id'];
                        if ($data['supplier_id'] !== null) {
                            $existing = DB::table('item_metadata')->where('item_id', $id)->lockForUpdate()->value('supplier_id');
                            $service->activeAssociation('suppliers', (int) $data['supplier_id'], $existing);
                        }
                    }
                    foreach (['variety', 'bundle_type', 'bundle_quantity', 'notes', 'irs_fmv', 'in_person_ask', 'online_ask'] as $field) {
                        $meta[$field] = $data[$field] ?? null;
                        if (in_array($field, ['irs_fmv', 'in_person_ask', 'online_ask']) && $meta[$field] !== null) {
                            $meta[$field] = StockNumbers::cost($meta[$field]);
                        }
                    }
                    DB::table('item_metadata')->updateOrInsert(['item_id' => $id], $meta);
                    if (!$old) {
                        $startingRows = [];
                        foreach ($data['starting_inventory'] ?? [] as $locationId => $quantity) {
                            if ($quantity !== null && $quantity !== '') {
                                $startingRows[$locationId] = ['set' => (string) $quantity];
                            }
                        }
                        if ($startingRows !== []) {
                            app(StockPosting::class)->post((int) $request->user()->id, $id, (string) Str::uuid(), $startingRows, true);
                        }
                    }
                }

                return $id;
            }, 3);
        } catch (QueryException $exception) {
            $message = (int) ($exception->errorInfo[1] ?? 0) === 1062 ? 'That name or SKU already exists. Choose a unique value.' : 'The record could not be saved. Your inputs are retained; try again.';

            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 422);
            }

            return back()->withInput()->with('error', $message);
        }

        $message = ucfirst(CatalogRecords::SINGULAR[$kind]).($record ? ' saved.' : ' created.');
        if ($request->expectsJson()) {
            $request->session()->flash('success', $message);
            $returnQuery = PurchaseSupplierReturn::context($request, $kind)['purchaseReturnQuery'];
            return response()->json(['id' => (int) $id] + ($returnQuery !== ''
                ? ['redirect' => CatalogRecords::viewUrl($kind, (int)$id).$returnQuery] : []));
        }
        $destination = $kind === 'items' && $request->is('inventory/*') ? '/inventory/items/'.$id : CatalogRecords::viewUrl($kind, (int) $id);
        return redirect($destination.PurchaseSupplierReturn::context($request, $kind)['purchaseReturnQuery'])->with('success', $message);
    }

    public function lifecycle(Request $request, string $kind, int $record)
    {
        $this->ready();
        abort_unless(isset(CatalogRecords::KINDS[$kind]), 404);
        $data = $request->validate(['action' => ['required', 'in:activate,inactivate,archive,restore'], 'confirm' => ['required_if:action,archive', 'accepted_if:action,archive']]);
        DB::transaction(function () use ($request, $kind, $record, $data) {
            $service = app(CatalogRecords::class);
            $service->authorize((int) $request->user()->id, $kind, $record);
            $reference = in_array($kind, ['suppliers', 'purposes', 'programs'], true);
            $query = DB::table($reference ? 'catalog_references' : $kind)->where('id', $record);
            if ($reference) {
                $query->where('kind', $kind);
            }
            $row = in_array($kind, ['categories', 'collections'], true)
                ? $this->lockedClassification($kind, $record)
                : $query->lockForUpdate()->firstOrFail();
            if ($kind === 'storage_locations' && $row->is_central && $data['action'] !== 'activate') {
                throw ValidationException::withMessages(['action' => 'Central must remain the distinguished active storage location.']);
            }
            abort_if(($row->state === 'archived') !== ($data['action'] === 'restore'), 422, 'Restore archived records to Inactive before activating.');
            $state = match ($data['action']) {
                'activate' => 'active', 'archive' => 'archived', default => 'inactive'
            };
            $values = ['state' => $state, 'updated_at' => now('UTC')];
            if ($row instanceof Category || $row instanceof Collection) {
                $row->forceFill($values)->save();
            } else {
                $query->update($values);
            }
        }, 3);

        if ($kind === 'suppliers') return redirect(CatalogRecords::viewUrl($kind, $record).PurchaseSupplierReturn::context($request, $kind)['purchaseReturnQuery'])->with('success', 'Supplier status updated; request history retained.');

        return back()->with('success', 'Lifecycle updated; associated records and inventory retained.');
    }
}
