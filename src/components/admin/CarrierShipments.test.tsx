import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vitest';
import CarrierShipments from './CarrierShipments';

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});

it('renders each Tuffnells package sharing a master shipment without duplicate keys', () => {
  const errors = vi.spyOn(console, 'error').mockImplementation(() => undefined);
  render(<CarrierShipments orderId={123} shipments={[
    { provider: 'tuffnells', shipment_id: 'master-123', tracking_number: 'package-1', label_path: 'shipping-labels/first.pdf' },
    { provider: 'tuffnells', shipment_id: 'master-123', tracking_number: 'package-2', label_path: 'shipping-labels/second.pdf' },
  ]} />);
  expect(screen.getByText('Tracking: package-1')).toBeInTheDocument();
  expect(screen.getByText('Tracking: package-2')).toBeInTheDocument();
  const labels = screen.getAllByRole('link', { name: 'Download Tuffnells label' });
  expect(labels).toHaveLength(2);
  expect(labels[0]).toHaveAttribute('href', '/api/admin/orders/123/shipping/label/download?shipment=0');
  expect(labels[1]).toHaveAttribute('href', '/api/admin/orders/123/shipping/label/download?shipment=1');
  expect(errors).not.toHaveBeenCalled();
});

it('keeps each carrier label and tracking number available for a mixed order', () => {
  render(<CarrierShipments orderId={123} shipments={[
    { provider: 'dpd', shipment_id: 'dpd-1', carrier: 'DPD', service: 'Next Day', status: 'in_transit', tracking_number: 'DPD123', label_path: 'shipping-labels/dpd.pdf', label_disk: 'local', tracking_url: 'https://www.dpd.co.uk/tracking/DPD123' },
    { provider: 'palletways', shipment_id: 'pallet-1', carrier: 'Palletways', status: 'pre_transit', tracking_number: 'PALLET123', label_url: '/storage/pallet.pdf' },
    { provider: 'tuffnells', shipment_id: 'tuffnells-1', carrier: 'Tuffnells', service: 'Tuffnells Priority', status: 'delivered', tracking_number: 'TN0123456789', label_url: '/storage/tuffnells.pdf', tracking_url: 'https://www.tuffnells.co.uk/track/TN0123456789' },
  ]} />);
  expect(screen.getByText('Tracking: DPD123')).toBeInTheDocument();
  expect(screen.getByText('Tracking: PALLET123')).toBeInTheDocument();
  expect(screen.getByText('Tracking: TN0123456789')).toBeInTheDocument();
  expect(screen.getByText('Status: in transit')).toBeInTheDocument();
  expect(screen.getByText('Status: delivered')).toBeInTheDocument();
  expect(screen.getByRole('link', { name: 'Download DPD label' })).toHaveAttribute('href', '/api/admin/orders/123/shipping/label/download?shipment=0');
  expect(screen.getByRole('link', { name: 'Download Palletways label' })).toHaveAttribute('href', '/api/admin/orders/123/shipping/label/download?shipment=1');
  expect(screen.getByRole('link', { name: 'Download Tuffnells label' })).toHaveAttribute('href', '/api/admin/orders/123/shipping/label/download?shipment=2');
  expect(screen.getByRole('link', { name: 'Track Tuffnells shipment' })).toHaveAttribute('href', 'https://www.tuffnells.co.uk/track/TN0123456789');
});

it('does not turn unsafe carrier response URLs into active links', () => {
  render(<CarrierShipments orderId={123} shipments={[
    { carrier: 'Tuffnells', tracking_number: '123', label_url: 'javascript:alert(1)', tracking_url: 'data:text/html,bad' },
  ]} />);
  expect(screen.getByText('Tracking: 123')).toBeInTheDocument();
  expect(screen.queryAllByRole('link')).toHaveLength(0);
});

it('shows depot notes, label review and manual cancellation while distinguishing pallets sharing a consignment', () => {
  const errors = vi.spyOn(console, 'error').mockImplementation(() => undefined);
  render(<CarrierShipments orderId={123} shipments={[
    { provider: 'palletways', parcel_reference: 'pallet-1', shipment_id: '12345', tracking_number: '3000000001', status: 'in_transit', carrier_status_code: 'CUSTOM', tracking_detail: 'Arrived at depot', label_path: 'shipping-labels/palletways/a.pdf', label_review_required: true },
    { provider: 'palletways', parcel_reference: 'pallet-2', shipment_id: '12345', tracking_number: '3000000001', status: 'in_transit', label_path: 'shipping-labels/palletways/a.pdf' },
  ]} />);
  expect(screen.getByText('Carrier status code: CUSTOM')).toBeInTheDocument();
  expect(screen.getByText('Carrier update: Arrived at depot')).toBeInTheDocument();
  expect(screen.getByText(/Open and check this PDF before printing/)).toBeInTheDocument();
  expect(screen.getAllByText(/To cancel, contact your Palletways depot/)).toHaveLength(2);
  expect(errors).not.toHaveBeenCalled();
});
