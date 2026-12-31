<?php

namespace App\Channels;

use App\Channels\ListingResponse as Result;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use SimpleXMLElement;

/** The Trading API also sees listings created outside the Inventory API. Never mutate those. */
final class EbayActiveListings
{
    public function read(PendingRequest $inventory): array
    {
        $bearer = $inventory->getOptions()['headers']['Authorization'];
        Result::check(str_starts_with($bearer, 'Bearer '));
        $rows = [];
        $total = $pages = null;
        $seen = 0;
        $page = 1;
        do {
            $response = Http::withoutRedirecting()->connectTimeout(4)->timeout(12)->withHeaders([
                'X-EBAY-API-IAF-TOKEN' => substr($bearer, 7),
                'X-EBAY-API-COMPATIBILITY-LEVEL' => config('seller_listings.ebay.trading_version'),
                'X-EBAY-API-SITEID' => '3', 'X-EBAY-API-CALL-NAME' => 'GetMyeBaySelling',
            ])->withBody(<<<XML
                <?xml version="1.0" encoding="utf-8"?>
                <GetMyeBaySellingRequest xmlns="urn:ebay:apis:eBLBaseComponents">
                    <DetailLevel>ReturnAll</DetailLevel>
                    <ActiveList><Include>true</Include><Pagination>
                        <EntriesPerPage>100</EntriesPerPage><PageNumber>$page</PageNumber>
                    </Pagination></ActiveList>
                    <HideVariations>false</HideVariations>
                </GetMyeBaySellingRequest>
                XML, 'text/xml')->post(EbayEnvironment::api().'/ws/api.dll');
            Result::check($response->ok() && stripos($response->body(), '<!DOCTYPE') === false);
            $xml = simplexml_load_string($response->body(), SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            Result::check($xml !== false && $xml->getName() === 'GetMyeBaySellingResponse' && (string) $xml->Ack === 'Success');
            // A new sandbox seller gets only Summary, without an ActiveList or pagination.
            // Never discard a partial page or treat an ambiguous response as an empty shop.
            if ($page === 1 && EbayEnvironment::sandbox() && ! isset($xml->ActiveList) && ! isset($xml->Errors)
                && (string) $xml->Summary->ActiveAuctionCount === '0'
                && (string) $xml->Summary->AuctionSellingCount === '0'
                && (string) $xml->Summary->ClassifiedAdCount === '0'
                && preg_match('/^0(?:\.0+)?$/D', (string) $xml->Summary->TotalAuctionSellingValue)) {
                return [];
            }
            $list = $xml->ActiveList;
            $count = (string) $list->PaginationResult->TotalNumberOfEntries;
            $last = (string) $list->PaginationResult->TotalNumberOfPages;
            $total ??= (int) $count;
            $pages ??= (int) $last;
            Result::check(ctype_digit($count) && ctype_digit($last) && (int) $count === $total && (int) $last === $pages
                && $pages <= 1000 && ($total === 0 || isset($list->ItemArray->Item)));
            foreach ($list->ItemArray->Item ?? [] as $item) {
                $seen++;
                $id = Result::id((string) $item->ItemID);
                Result::check(! isset($rows[$id]) && ctype_digit($id));
                $rows[$id] = [];
                foreach ($item->Variations->Variation ?? [] as $variation) {
                    $sku = Result::id((string) $variation->SKU);
                    Result::check(! isset($rows[$id][$sku]));
                    $rows[$id][$sku] = $this->item($item, $variation, 'legacy-'.$id.'-'.hash('sha256', $sku));
                }
                if (! $rows[$id]) {
                    $rows[$id][] = $this->item($item, $item, 'legacy-'.$id);
                }
            }
            $page++;
        } while ($page <= $pages);
        Result::check($seen === $total);

        return $rows;
    }

    private function item(SimpleXMLElement $item, SimpleXMLElement $variant, string $id): array
    {
        $sku = (string) $variant->SKU;
        $codes = $variant->VariationProductListingDetails ?? $variant->ProductListingDetails;
        $gtin = Result::gtin((string) ($codes->EAN ?? $codes->UPC ?? ''));
        $price = $variant->SellingStatus->CurrentPrice ?? $variant->StartPrice;
        $qty = (string) $variant->QuantityAvailable;

        return [
            'listing_id' => $id, 'sku' => $sku === '' ? null : Result::id($sku),
            'title' => mb_substr((string) $item->Title, 0, 255), 'gtin' => $gtin, 'live' => true, 'manageable' => false,
            'price_pence' => Result::price((string) ($price['currencyID'] ?? ''), (string) $price),
            'quantity' => ctype_digit($qty) ? Result::quantity((int) $qty) : null,
        ];
    }
}
