<?php

namespace App\Http\Controllers\Admin;

use App\Channels\AmazonSandbox;
use App\Channels\ChannelPreparation;
use App\Inventory\ProductCodes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class ProductListingMatchesController
{
    public function __invoke(Request $request, ProductCodes $codes, ChannelPreparation $preparation): JsonResponse
    {
        abort_unless(AmazonSandbox::available(), 404);

        $data = $request->validate([
            'code' => ['required', 'string', 'regex:'.ProductCodes::FORMAT.'i'],
            'selection' => 'required|string|max:4096',
            'multiple' => 'required|boolean',
            'gtin' => 'nullable|string|max:32',
        ]);
        $options = json_decode($data['selection'], false, 4);
        $multiple = $request->boolean('multiple');
        if (! is_object($options) || ($multiple && ! (array) $options)) {
            throw ValidationException::withMessages(['selection' => 'Supply the options for this size.']);
        }
        $selection = [];
        foreach ($options as $key => $value) {
            $name = trim($key);
            if ($name === '' || isset($selection[$name]) || ! is_string($value) || trim($value) === '') {
                throw ValidationException::withMessages(['selection' => 'Complete each option for this size.']);
            }
            $selection[$name] = trim($value);
        }
        $sku = $codes->item(strtoupper($data['code']), $selection, $multiple);

        return response()->json([
            'sku' => $sku,
            'matches' => $preparation->previewMatches($sku, $data['gtin'] ?? null),
        ])->header('Cache-Control', 'private, no-store');
    }
}
