<?php

declare(strict_types=1);

namespace App\Domain\CardIssuance\Providers\Lepo;

use App\Models\User;

/**
 * What the card is, in our own words and the same shape for every card
 * provider: network, form, phone wallets, top-up assets and limits, and the
 * network fee of "Send to wallet". The fees for the card itself stay in
 * card_fees. The provider's card network is not reported by Lepo, so it is
 * configured per card type; the provider's name and card type id never
 * appear here.
 */
final class LepoCardProduct
{
    /**
     * @return array{id: string, name: string, network: string, form: string, currency: string, phone_wallets: list<string>, works_online: bool, atm: bool, topup_assets: list<string>, topup_limits: array{asset: string, min: string, max: string}, withdrawal_fees: list<array{network: string, asset: string, amount: string}>}
     */
    public static function describe(User $user): array
    {
        /** @var array<string, mixed> $config */
        $config = (array) config('cardissuance.issuers.lepo.product', []);

        return [
            'id'              => (string) ($config['id'] ?? 'zelta-virtual-visa'),
            'name'            => (string) ($config['name'] ?? 'Zelta Visa card'),
            'network'         => in_array($config['network'] ?? 'visa', ['visa', 'mastercard'], true) ? (string) ($config['network'] ?? 'visa') : 'visa',
            'form'            => ($config['form'] ?? 'virtual') === 'physical' ? 'physical' : 'virtual',
            'currency'        => 'USD',
            'phone_wallets'   => self::list((string) ($config['phone_wallets'] ?? 'google_pay')),
            'works_online'    => true,
            'atm'             => (bool) ($config['atm'] ?? false),
            'topup_assets'    => ['USDC'],
            'topup_limits'    => ['asset' => 'USDC', 'min' => LepoTopUps::minimum(), 'max' => LepoTopUps::maximum()],
            'withdrawal_fees' => LepoWithdrawals::availableFor($user) ? self::withdrawalFees((string) ($config['withdrawal_fees'] ?? '')) : [],
        ];
    }

    /**
     * "polygon:0.20,arbitrum:0.22" for the networks withdrawals can use.
     *
     * @return list<array{network: string, asset: string, amount: string}>
     */
    private static function withdrawalFees(string $configured): array
    {
        $fees = [];
        foreach (explode(',', $configured) as $pair) {
            [$network, $amount] = array_pad(array_map('trim', explode(':', $pair, 2)), 2, '');
            if ($network !== '' && preg_match('/^\d+(\.\d{1,6})?$/', $amount) === 1 && is_numeric($amount)) {
                $fees[strtolower($network)] = bcadd($amount, '0', 2);
            }
        }

        $listed = [];
        foreach (LepoWithdrawals::usableNetworks() as $network) {
            if (isset($fees[$network])) {
                $listed[] = ['network' => $network, 'asset' => 'USDC', 'amount' => $fees[$network]];
            }
        }

        return $listed;
    }

    /**
     * @return list<string>
     */
    private static function list(string $value): array
    {
        return array_values(array_filter(array_map(static fn (string $item): string => strtolower(trim($item)), explode(',', $value)), static fn (string $item): bool => $item !== ''));
    }
}
