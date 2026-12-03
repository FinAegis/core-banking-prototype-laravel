<?php

declare(strict_types=1);

namespace App\Domain\CardIssuance\Providers\Lepo;

use App\Models\User;

/**
 * What each card on offer is, in our own words and the same shape for every
 * card provider: network, form, phone wallets, where it is issued, top-up
 * assets and limits, and the network fee of "Send to wallet". The fees for
 * the card itself stay in card_fees. The provider's card network is not
 * reported by Lepo, so it is configured per card type; the provider's name
 * and card type id never appear here. The first product is the default: a
 * card row without a product id belongs to it.
 */
final class LepoCardProduct
{
    /**
     * The default card, as the app shows it.
     *
     * @return array{id: string, name: string, network: string, form: string, currency: string, phone_wallets: list<string>, works_online: bool, atm: bool, issued_in: string|null, topup_assets: list<string>, topup_limits: array{asset: string, min: string, max: string}, withdrawal_fees: list<array{network: string, asset: string, amount: string}>}
     */
    public static function describe(User $user): array
    {
        return self::all($user)[0];
    }

    /**
     * Every card on offer, the default first.
     *
     * @return non-empty-list<array{id: string, name: string, network: string, form: string, currency: string, phone_wallets: list<string>, works_online: bool, atm: bool, issued_in: string|null, topup_assets: list<string>, topup_limits: array{asset: string, min: string, max: string}, withdrawal_fees: list<array{network: string, asset: string, amount: string}>}>
     */
    public static function all(User $user): array
    {
        /** @var array<string, mixed> $first */
        $first = (array) config('cardissuance.issuers.lepo.product', []);
        $fees = LepoWithdrawals::availableFor($user) ? self::withdrawalFees((string) ($first['withdrawal_fees'] ?? '')) : [];

        $products = [];
        foreach (self::configured() as $config) {
            $products[] = [
                'id'              => $config['id'],
                'name'            => $config['name'],
                'network'         => in_array($config['network'], ['visa', 'mastercard'], true) ? $config['network'] : 'visa',
                'form'            => $config['form'] === 'physical' ? 'physical' : 'virtual',
                'currency'        => 'USD',
                'phone_wallets'   => self::list($config['phone_wallets']),
                'works_online'    => true,
                'atm'             => $config['atm'],
                'issued_in'       => $config['issued_in'],
                'topup_assets'    => ['USDC'],
                'topup_limits'    => ['asset' => 'USDC', 'min' => LepoTopUps::minimum(), 'max' => LepoTopUps::maximum()],
                'withdrawal_fees' => $fees,
            ];
        }

        return $products;
    }

    public static function defaultId(): string
    {
        return self::configured()[0]['id'];
    }

    /**
     * Whether a new card of this product can be made.
     */
    public static function isOffered(mixed $productId): bool
    {
        return is_string($productId) && self::find($productId) !== null;
    }

    /**
     * The provider card type that opens a card of this product (null is the
     * default product); 0 when the product or its card type is not set.
     */
    public static function cardTypeIdFor(?string $productId): int
    {
        return self::find($productId ?? self::defaultId())['card_type_id'] ?? 0;
    }

    /**
     * @return array{id: string, name: string, network: string, form: string, phone_wallets: string, atm: bool, issued_in: string|null, card_type_id: int}|null
     */
    private static function find(string $productId): ?array
    {
        foreach (self::configured() as $config) {
            if ($config['id'] === $productId && $config['card_type_id'] > 0) {
                return $config;
            }
        }

        return null;
    }

    /**
     * The default product always; the second only when it is complete and
     * has an id of its own.
     *
     * @return non-empty-list<array{id: string, name: string, network: string, form: string, phone_wallets: string, atm: bool, issued_in: string|null, card_type_id: int}>
     */
    private static function configured(): array
    {
        /** @var array<string, mixed> $first */
        $first = (array) config('cardissuance.issuers.lepo.product', []);
        $products = [self::normalise($first, 'zelta-virtual-visa', 'Zelta Visa card', 'google_pay', config('cardissuance.issuers.lepo.card_type_id_virtual'))];

        /** @var array<string, mixed> $second */
        $second = (array) config('cardissuance.issuers.lepo.product_2', []);
        $next = self::normalise($second, '', '', '', $second['card_type_id'] ?? null);
        if ($next['id'] !== '' && $next['name'] !== '' && $next['card_type_id'] > 0 && $next['id'] !== $products[0]['id']) {
            $products[] = $next;
        }

        return $products;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{id: string, name: string, network: string, form: string, phone_wallets: string, atm: bool, issued_in: string|null, card_type_id: int}
     */
    private static function normalise(array $config, string $id, string $name, string $wallets, mixed $cardTypeId): array
    {
        $text = static fn (string $key, string $default): string => is_scalar($config[$key] ?? null) && trim((string) $config[$key]) !== '' ? trim((string) $config[$key]) : $default;
        $country = strtoupper($text('issued_in', ''));

        return [
            'id'            => $text('id', $id),
            'name'          => $text('name', $name),
            'network'       => strtolower($text('network', 'visa')),
            'form'          => strtolower($text('form', 'virtual')),
            'phone_wallets' => is_scalar($config['phone_wallets'] ?? null) ? (string) $config['phone_wallets'] : $wallets,
            'atm'           => (bool) ($config['atm'] ?? false),
            'issued_in'     => preg_match('/^[A-Z]{2}$/', $country) === 1 ? $country : null,
            'card_type_id'  => is_numeric($cardTypeId) ? max(0, (int) $cardTypeId) : 0,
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
