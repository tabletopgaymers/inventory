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

    public static function parseSupplierItemUrl(?string $url): ?array
    {
        if (! Str::isUrl($url, ['http', 'https'])) {
            return null;
        }

        // The URL pattern alone accepts numeric ports that parse_url rejects.
        $parts = parse_url($url);
        if (blank($parts['host'] ?? null) || ($parts['port'] ?? null) === 0) {
            return null;
        }

        return $parts;
    }

    public function supplierItemUrl(): ?string
    {
        return self::parseSupplierItemUrl($this->supplier_item_url) ? $this->supplier_item_url : null;
    }

    public function shortSupplierUrl(bool $compact = false): string
    {
        $parts = self::parseSupplierItemUrl($this->supplier_item_url);
        if ($parts === null) {
            return '';
        }

        $domain = strtolower(rtrim($parts['host'], '.'));
        if (! filter_var(trim($domain, '[]'), FILTER_VALIDATE_IP)) {
            // Keep common two-part country suffixes such as co.uk and com.au.
            $labels = preg_match('/\.(?:ac|co|com|edu|gov|net|org)\.[a-z]{2}$/', $domain) ? 3 : 2;
            $domain = implode('.', array_slice(explode('.', $domain), -$labels));
        }

        $limit = 50;
        if ($compact) {
            return mb_substr($domain, 0, $limit - 2).'/…';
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
        if (mb_strlen($prefix.$tail) <= $limit) {
            return $prefix.$tail;
        }

        $remaining = $limit - mb_strlen($prefix) - 1;
        if ($remaining < 1) {
            return mb_substr($domain, 0, $limit - 2).'/…';
        }

        return $prefix.'…'.mb_substr($tail, -$remaining);
    }
}
