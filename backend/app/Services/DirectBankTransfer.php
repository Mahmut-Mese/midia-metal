<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

final class DirectBankTransfer
{
    /** A snapshot for this order. Never take a payment destination from checkout input. */
    public function instructions(string $orderNumber, int $amountInPence): array
    {
        $account = $this->account();
        if (! $account) {
            throw ValidationException::withMessages([
                'payment_method' => 'Bank transfer is currently unavailable. Please choose card payment or contact us.',
            ]);
        }

        return $account + [
            'provider' => 'manual',
            'reference' => $orderNumber,
            'amount_remaining' => $amountInPence,
            'currency' => 'gbp',
        ];
    }

    public function status(): array
    {
        $account = $this->account();
        if (! $account) {
            return ['configured' => false, 'test_only' => false];
        }

        return [
            'configured' => true,
            'test_only' => $account['test_only'],
            'bank_name' => $account['bank_name'],
            'account_name' => $account['account_name'],
            'account_last_four' => substr($account['account_number'], -4),
        ];
    }

    private function account(): ?array
    {
        if (app()->environment('local', 'testing')) {
            return [
                'test_only' => true,
                'bank_name' => 'Test bank',
                'account_name' => 'Test account',
                'sort_code' => '00-00-00',
                'account_number' => '00000000',
            ];
        }

        $name = trim((string) config('services.bank_transfer.account_name'));
        $sort = trim((string) config('services.bank_transfer.sort_code'));
        $number = trim((string) config('services.bank_transfer.account_number'));
        $testOnly = app()->environment('qa');
        if ($name === '' || ! preg_match('/^(?:[0-9]{6}|[0-9]{2}-[0-9]{2}-[0-9]{2})$/D', $sort)
            || ! preg_match('/^[0-9]{8}$/D', $number)) {
            return null;
        }
        $sort = str_replace('-', '', $sort);
        // QA reads the same fields as production, but only accepts dummy numbers.
        if (($sort === '000000') !== $testOnly || ($number === '00000000') !== $testOnly) {
            return null;
        }

        return [
            'test_only' => $testOnly,
            'bank_name' => trim((string) config('services.bank_transfer.bank_name')),
            'account_name' => $name,
            'sort_code' => implode('-', str_split($sort, 2)),
            'account_number' => $number,
        ];
    }
}
