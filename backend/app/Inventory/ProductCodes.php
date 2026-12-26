<?php

namespace App\Inventory;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ProductCodes
{
    public const FORMAT = '/^[A-Z0-9][A-Z0-9._-]{0,39}$/D';

    /** Include inactive products and all historical item codes when suggesting a free code. */
    public function recommend(string $name, ?int $productId = null, array $planned = []): string
    {
        $base = $this->base($name);
        for ($i = 1; ; $i++) {
            $suffix = $i === 1 ? '' : '-'.$i;
            $code = rtrim(substr($base, 0, 40 - strlen($suffix)), '-.').$suffix;
            if (! isset($planned[$code]) && $this->available($code, $productId)) {
                return $code;
            }
        }
    }

    public function available(string $code, ?int $productId, bool $lock = false): bool
    {
        $products = DB::table('products')->whereRaw('UPPER(product_code) = ?', [$code]);
        if ($productId) {
            $products->where('id', '!=', $productId);
        }
        if ($lock) {
            $products->lockForUpdate();
        }
        if ($products->first(['id'])) {
            return false;
        }

        $owner = DB::table('inventory_skus as codes')->join('catalog_items as items', 'items.id', '=', 'codes.item_id')
            ->where('codes.sku', $code)->first(['items.product_id', 'items.sku', 'items.retired_at']);

        return ! $owner || ($productId && $owner->product_id === $productId && ! $owner->retired_at && $owner->sku === $code);
    }

    private function base(string $name): string
    {
        $title = strtoupper(Str::ascii(str_replace(['×', '–', '—'], ['X', '-', '-'], $name)));
        $title = preg_replace('/\s+/', ' ', trim($title));
        if (preg_match('/\b((?:WX|DX|EJ|EQ|WJ|PK|EA)\d{6})(?:\s?(F)\b|\b)/', $title, $m)) {
            return $m[1].($m[2] ?? '');
        }
        if (preg_match('/\b(GB[WD])\s*(\d{3})(?:\/(\d)(?:\/(\d))?)?/', $title, $m)) {
            return $m[1].$m[2].(isset($m[3]) ? '-'.$m[3] : '').(isset($m[4]) ? '-'.$m[4] : '').(str_contains($title, 'T120') ? '-T120' : '');
        }
        if (preg_match('/\b([A-Z]{2,}\d+[A-Z0-9]*(?:-[A-Z0-9]+)*)\b/', $title, $m)) {
            return $m[1];
        }
        $ref = preg_match('/\bREF\.?\s*(\d+)/', $title, $m) ? '-'.$m[1] : '';
        $dims = '';
        if (preg_match('/(\d+(?:\.\d+)?)\s*X\s*(\d+(?:\.\d+)?)(?:\s*X\s*(\d+(?:\.\d+)?))?\s*MM\b/', $title, $m)) {
            $dims = '-'.implode('X', array_slice($m, 1));
        } elseif (preg_match('/\b(\d+(?:\.\d+)?)\s*MM\b/', $title, $m)) {
            $dims = '-'.$m[1];
        }
        if (str_contains($title, 'SINK')) {
            if (str_contains($title, 'INSET')) {
                return 'BOWL-INSET'.($ref ?: $dims);
            }
            if (str_contains($title, 'RIMLESS') || str_contains($title, 'WELD-IN')) {
                return 'BOWL-WELD'.$dims.$ref;
            }
            $hand = match (true) {
                str_contains($title, 'TWIN END'), str_contains($title, 'DOUBLE DRAIN') => '-LR',
                str_contains($title, 'RIGHT') => '-RH',
                str_contains($title, 'LEFT') => '-LH',
                default => '',
            };
            $type = str_contains($title, 'CABINET') ? '-CAB' : (str_contains($title, 'ROUND') ? '-ROUND' : '');

            return 'SINK'.$type.$dims.$hand.$ref;
        }
        if (str_contains($title, 'SHEET')) {
            $grade = preg_match('/\bGRADE (304|430|316)\b/', $title, $m) ? '-'.$m[1] : '';
            $finish = str_contains($title, 'CIRCLE') ? '-CP' : (str_contains($title, 'BRUSH') ? '-BR' : '');

            return 'SHEET'.$grade.$finish.$dims.$ref;
        }
        foreach (['BAFFLE' => 'BF', 'MESH FILTER' => 'MF', 'DIVIDER BAR' => 'DIV', 'BARBECUE' => 'BBQ-MANGAL',
            'GIGABOX T120' => 'HELIOS-T120', 'AXIAL EXTRACT FAN' => 'FAN-AXIAL', 'WORKTABLE' => 'TABLE',
            'CANOPY' => 'CANOPY', 'DUCT REDUCER' => 'DUCT-RED', 'RADIUS BEND' => 'DUCT-BEND',
            'DUCT TRANSITION' => 'DUCT-TRANS', 'DUCT OFFSET' => 'DUCT-OFFSET', 'FIRE PROTECTION COATING' => 'FIRE-COAT'] as $term => $prefix) {
            if (str_contains($title, $term)) {
                if ($prefix === 'BF' && str_contains($title, 'COPY')) {
                    return 'BF-COPY';
                }
                if ($prefix === 'BF' && str_contains($title, 'MM DEEP') && ! str_contains($dims, 'X')) {
                    return 'BF'.$ref;
                }

                return $prefix.$dims.$ref;
            }
        }
        $words = preg_split('/[^A-Z0-9]+/', $title, flags: PREG_SPLIT_NO_EMPTY);
        $words = array_diff($words, ['THE', 'A', 'AN', 'AND', 'FOR', 'WITH', 'STAINLESS', 'STEEL', 'MM']);

        return implode('-', array_slice($words, 0, 5)) ?: 'MM';
    }

    /** One stock item uses the exact product code. Options only distinguish different items. */
    public function item(string $code, array $selection, bool $multiple): string
    {
        if (! $multiple) {
            return $code;
        }
        ksort($selection);
        $parts = [];
        foreach ($selection as $value) {
            $value = strtoupper(Str::ascii(str_replace('×', 'X', (string) $value)));
            if (preg_match('/^SIZE\s*:\s*H\s*([\d.]+)\s*X\s*W\s*([\d.]+)\s*X\s*D\s*([\d.]+)\s*MM/', $value, $m)) {
                $value = implode('X', array_slice($m, 1));
            }
            $value = preg_replace('/(?<=\d)\s*X\s*(?=\d)/', 'X', $value);
            $parts[] = trim(preg_replace('/[^A-Z0-9.]+/', '-', $value), '-.');
        }
        $suffix = implode('-', $parts);
        if ($suffix === '' || strlen($code.'-'.$suffix) > 40) {
            $suffix = substr($suffix, 0, 10).'-'.strtoupper(substr(hash('sha256', json_encode([$code, $selection], JSON_THROW_ON_ERROR)), 0, 10));
        }

        return rtrim(substr($code, 0, 39 - strlen($suffix)), '-.').'-'.ltrim($suffix, '-');
    }
}
