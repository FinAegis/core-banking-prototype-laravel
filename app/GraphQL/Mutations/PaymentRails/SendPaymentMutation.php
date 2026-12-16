<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations\PaymentRails;

use App\Domain\PaymentRails\Services\PaymentRailRouter;
use App\Domain\Sepa\Exceptions\PayeeCheckLimitReached;
use App\Domain\Sepa\Exceptions\SepaPaymentRefused;
use App\Models\User;
use GraphQL\Error\Error;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\Auth;

final class SendPaymentMutation
{
    public function __construct(
        private readonly PaymentRailRouter $router,
    ) {
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function __invoke(mixed $rootValue, array $args): array
    {
        /** @var User|null $user */
        $user = Auth::user();

        if ($user === null) {
            throw new AuthenticationException('Unauthenticated.');
        }

        /** @var array{name: string, account_number?: string, routing_number?: string, iban?: string, bic?: string} $beneficiary */
        $beneficiary = $args['beneficiary'];

        try {
            return $this->router->route(
                userId: $user->id,
                amount: (string) $args['amount'],
                currency: (string) $args['currency'],
                country: (string) $args['country'],
                urgency: isset($args['urgency']) ? (string) $args['urgency'] : 'normal',
                beneficiary: $beneficiary,
                accountUuid: isset($args['accountUuid']) ? (string) $args['accountUuid'] : null,
                idempotencyKey: isset($args['idempotencyKey']) ? (string) $args['idempotencyKey'] : null,
                payeeCheckAccepted: (bool) ($args['payeeCheckAccepted'] ?? false),
            );
        } catch (SepaPaymentRefused $refused) {
            // A plain message the client may show; the code is in extensions.
            throw new Error($refused->getMessage(), extensions: ['code' => $refused->errorCode] + $refused->context);
        } catch (PayeeCheckLimitReached $limit) {
            throw new Error("Too many payee name checks. Try again in {$limit->retryAfter} seconds.", extensions: ['code' => 'RATE_LIMITED', 'retry_after' => $limit->retryAfter]);
        }
    }
}
