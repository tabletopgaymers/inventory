<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class ItemMetadata extends Model
{
    protected $table = 'item_metadata';

    protected $primaryKey = 'item_id';

    public $incrementing = false;

    public $timestamps = false;

    public function supplierItemUrl(): ?string
    {
        return Str::isUrl($this->supplier_item_url, ['http', 'https']) ? $this->supplier_item_url : null;
    }

    public function shortSupplierUrl(): string
    {
        $parts = parse_url($this->supplier_item_url);
        $domain = strtolower(rtrim($parts['host'], '.'));
        if (! filter_var(trim($domain, '[]'), FILTER_VALIDATE_IP)) {
            // Keep common two-part country suffixes such as co.uk and com.au.
            $labels = preg_match('/\.(?:ac|co|com|edu|gov|net|org)\.[a-z]{2}$/', $domain) ? 3 : 2;
            $domain = implode('.', array_slice(explode('.', $domain), -$labels));
        }

        $tail = trim($parts['path'] ?? '', '/');
        if (isset($parts['query'])) {
            $tail .= '?'.$parts['query'];
        }
        if (isset($parts['fragment'])) {
            $tail .= '#'.$parts['fragment'];
        }
        $tail = rtrim($tail, '/');
        $prefix = $domain.'/';
        if (mb_strlen($prefix.$tail) <= 30) {
            return $prefix.$tail;
        }

        $remaining = 30 - mb_strlen($prefix) - 3;
        if ($remaining < 1) {
            return mb_substr($domain, 0, 26).'.../';
        }

        return $prefix.'...'.mb_substr($tail, -$remaining);
    }
}
