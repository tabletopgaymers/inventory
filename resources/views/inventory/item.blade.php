@extends('layout')
@section('title', $item->name)
@section('title-status')
@if($catalogReady)<x-app.status-badge :status="ucfirst($state)" />@endif
@endsection
@section('page-actions')
@if($catalogReady && $canCorrect)<x-app.action  href="{{ $itemEditUrl }}">Edit</x-app.action>@endif
@endsection
@section('content-sections')
<div class="app-content app-record-content">

@php($historyContext = is_string($browse) && \Illuminate\Support\Str::isUuid($browse) ? ['browse' => $browse] : [])
@if($catalogReady)
<div class="app-columns app-columns-wide app-columns-trim">
<div><x-app.detail-list variant="content" >
<dt>Name</dt><dd>{{ $item->name }}</dd>
<dt>Collection</dt><dd><a href="/catalog/categories/{{ $item->collection->category->id }}">{{ $item->collection->category->name }}</a> : <a href="/catalog/collections/{{ $item->collection->id }}">{{ $item->collection->name }}</a></dd>
<dt>SKU</dt><dd>{{ $item->sku }}</dd>
@if(filled($metadata?->variety))
<dt>Variety</dt><dd>{{ $metadata->variety }}</dd>
@endif
@if(filled($purpose?->name))
<dt>Purpose</dt><dd>{{ $purpose->name }}</dd>
@endif
@if(filled($program?->name))
<dt>Program</dt><dd>{{ $program->name }}</dd>
@endif
@if($supplier)
<dt>Supplier</dt><dd><a href="{{ \App\Support\CatalogRecords::viewUrl('suppliers', $supplier->id) }}">{{ $supplier->name }}</a></dd>
@endif
@if(filled($metadata?->supplier_item_number) || $metadata?->supplierItemUrl())
<dt>{{ filled($metadata->supplier_item_number) ? 'Supplier SKU' : 'Item link' }}</dt>
<dd>@include('catalog.supplier-sku', ['metadata' => $metadata])</dd>
@endif
</x-app.detail-list></div>
<div><x-app.detail-list variant="content" >
<dt>Unit cost</dt><dd>{{ \App\Support\StockNumbers::displayCost($item->unit_cost) }}@if($dailyReady && $canCost) (<a href="{{ $itemBase }}{{ $item->id }}/cost">adjust</a>)@endif</dd>
@foreach(['in_person_ask'=>'In-person ask','online_ask'=>'Online ask','irs_fmv'=>'IRS Fair Market Value'] as $field=>$label)
    @if(filled($metadata?->$field))
    <dt>{{ $label }}</dt><dd>{{ '$'.\Brick\Math\BigDecimal::of($metadata->$field)->toScale(2, \Brick\Math\RoundingMode::HalfUp) }}</dd>
    @endif
@endforeach
@if(filled($metadata?->bundle_type))
<dt>Bundle type</dt><dd>{{ $metadata->bundle_type }}</dd>
@endif
@if(filled($metadata?->bundle_quantity))
<dt>Bundle quantity</dt><dd>{{ number_format($metadata->bundle_quantity) }}</dd>
@endif
@if(filled($metadata?->notes))
<dt>Notes</dt><dd class="plain-text">{{ $metadata->notes }}</dd>
@endif
</x-app.detail-list></div>
</div>
@else
<p>{{ $item->sku }} · {{ $item->collection->category->name }} · {{ $item->collection->name }}</p>
<p>Unit cost: {{ \App\Support\StockNumbers::displayCost($item->unit_cost) }}</p>
@endif
</div>
<x-app.table-region label="Item quantities by location">
<x-slot:header>
<x-app.heading-row variant="table" class="app-table-panel-toolbar">
<h2 class="app-heading-flush">Locations</h2>
@if($canCorrect)<div class="app-actions"><x-app.action  href="/inventory/items/{{ $item->id }}/edit">Edit inventory</x-app.action></div>@endif
</x-app.heading-row>
</x-slot:header>
<table><thead><tr><th>Location</th><th class="number">Available</th></tr></thead><tbody>

@foreach($locations as $location)<tr><td>@if($catalogReady)<a href="/inventory/locations/{{ $location->id }}@if(is_string($browse) && \Illuminate\Support\Str::isUuid($browse))?browse={{ $browse }}@endif">{{ $location->name }}</a>@else{{ $location->name }}@endif</td><td class="number">{{ number_format($location->quantity) }}</td></tr>
@endforeach
</tbody><tfoot><tr><th>Total available</th><td class="number">{{ number_format($locations->sum('quantity')) }}</td></tr></tfoot></table></x-app.table-region>
@if($catalogReady)
<x-app.table-region label="Events and pending inventory">
<x-slot:header>
<h2 class="app-heading-flush">Events and pending inventory</h2>
<p class="app-field-help">These read-only balances are excluded from Available. Purchase and relocation history links open their source requests.</p>
</x-slot:header>
<table><thead><tr><th>Source</th><th class="number">Quantity</th></tr></thead><tbody>@foreach($extraBalances as $balance)<tr><td>{{ $balance['name'] }}</td><td class="number">{{ number_format($balance['quantity']) }}</td></tr>@endforeach</tbody></table>
</x-app.table-region>
@endif
@include('inventory.history', ['entries' => $history, 'preview' => false, 'historyHeader' => true])
@if($catalogReady && is_string($browse) && \Illuminate\Support\Str::isUuid($browse))<p><a href="/inventory/results/{{ $browse }}">Back to results</a></p>@endif
@endsection
