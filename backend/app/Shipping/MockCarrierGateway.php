<?php

namespace App\Shipping;

use App\Models\Order;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Local/test simulation only. Never selected in a deployed environment. */
class MockCarrierGateway implements ShippingGateway
{
    public function __construct(private string $carrier) {}

    public function provider(): string
    {
        return $this->carrier;
    }

    public function quote(array $toAddress, array $items = [], array $context = []): array
    {
        return [[
            'provider' => $this->carrier,
            'carrier' => $this->name(),
            'service' => $this->name().' Test Delivery',
            'service_code' => 'test_delivery',
            'rate' => ($this->carrier === 'palletways' ? 100 : 10) * count($context['parcels']),
            'vat_rate' => 0, 'vat_amount' => 0,
            'currency' => 'GBP',
            'mode' => 'mock',
            'estimated_delivery_date' => now()->addWeekdays(2)->toDateString(),
            'parcels' => $context['parcels'],
            'parcel_summary' => $context['parcel_summary'],
        ]];
    }

    public function createLabel(Order $order, array $context = []): array
    {
        $shipments = [];
        foreach ($context['parcels'] as $parcel) {
            $id = 'test_'.$this->carrier.'_'.Str::uuid();
            $path = 'shipping/labels/'.$id.'.txt';
            Storage::disk('local')->put($path, "TEST LABEL — NOT VALID FOR SHIPPING\n".$order->order_number."\n".$this->name());
            $shipments[] = [
                'provider' => $this->carrier,
                'carrier' => $this->name(),
                'service' => $this->name().' Test Delivery',
                'shipment_id' => $id,
                'tracking_number' => 'TEST-'.strtoupper($this->carrier).'-'.Str::random(8),
                'parcel_reference' => $parcel['reference'],
                'status' => 'pre_transit',
                'label_path' => $path,
                'label_disk' => 'local',
            ];
        }

        return ['shipping_metadata' => ['mode' => 'mock', 'shipments' => $shipments]];
    }

    public function track(Order $order): array
    {
        return ['shipping_metadata' => ['shipments' => $this->shipments($order)]];
    }

    public function voidShipment(Order $order): array
    {
        return ['shipping_metadata' => ['shipments' => array_map(fn ($shipment) => array_merge($shipment, ['status' => 'voided']), $this->shipments($order))]];
    }

    public function validateAddress(array $address): array
    {
        return ['valid' => false, 'messages' => ['Test mode does not verify addresses.'], 'verified_address' => null];
    }

    private function shipments(Order $order): array
    {
        return array_values(array_filter(data_get($order->shipping_metadata, 'shipments', []), fn ($shipment) => ($shipment['provider'] ?? '') === $this->carrier));
    }

    private function name(): string
    {
        return ['dpd' => 'DPD', 'palletways' => 'Palletways', 'tuffnells' => 'Tuffnells'][$this->carrier];
    }
}
