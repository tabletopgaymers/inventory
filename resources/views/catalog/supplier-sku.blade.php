@if($url = $metadata->supplierItemUrl())
    <a href="{{ $url }}" title="{{ $url }}" target="_blank" rel="noopener noreferrer">{{ filled($metadata->supplier_item_number) ? $metadata->supplier_item_number : $metadata->shortSupplierUrl($compact ?? false) }}</a>
@else
    {{ $metadata->supplier_item_number }}
@endif
