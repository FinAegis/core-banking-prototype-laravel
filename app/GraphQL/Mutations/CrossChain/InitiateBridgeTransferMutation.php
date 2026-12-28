<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations\CrossChain;

use App\Domain\CrossChain\Enums\CrossChainNetwork;
use App\Domain\CrossChain\Exceptions\BridgeOutcomeUnknownException;
use App\Domain\CrossChain\Exceptions\BridgeTransactionFailedException;
use App\Domain\CrossChain\Exceptions\UnsupportedBridgeRouteException;
use App\Domain\CrossChain\Models\BridgeTransaction;
use App\Domain\CrossChain\Services\BridgeOrchestratorService;
use App\Support\DecimalString;
use GraphQL\Error\Error;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

class InitiateBridgeTransferMutation
{
    public function __construct(
        private readonly BridgeOrchestratorService $bridgeService,
    ) {
    }

    /**
     * A record is created only for a transfer the bridge accepted. A refusal is
     * an error, and so is an unclear answer.
     *
     * @param  array<string, mixed>  $args
     *
     * @throws Error
     */
    public function __invoke(mixed $rootValue, array $args): BridgeTransaction
    {
        $user = Auth::user();

        if (! $user) {
            throw new AuthenticationException('Unauthenticated.');
        }

        $sourceChain = CrossChainNetwork::tryFrom((string) $args['source_chain']);
        $destChain = CrossChainNetwork::tryFrom((string) $args['dest_chain']);
        $amount = DecimalString::fromNumeric($args['amount'], 18);

        if ($sourceChain === null || $destChain === null) {
            throw new Error('Unknown source or destination chain.');
        }

        if ($amount === null || bccomp($amount, '0', 18) <= 0) {
            throw new Error('The amount must be greater than zero.');
        }

        try {
            $quote = $this->bridgeService->getBestQuote(
                sourceChain: $sourceChain,
                destChain: $destChain,
                token: (string) $args['token'],
                amount: $amount,
            );

            $result = $this->bridgeService->initiateBridge(
                quoteId: $quote->quoteId,
                senderAddress: (string) $args['sender_address'],
                recipientAddress: (string) $args['recipient_address'],
                userUuid: $user->uuid,
            );
        } catch (BridgeOutcomeUnknownException $e) {
            throw new Error($e->getMessage());
        } catch (BridgeTransactionFailedException | UnsupportedBridgeRouteException | RuntimeException $e) {
            throw new Error('The bridge transfer was not started: ' . $e->getMessage());
        }

        return BridgeTransaction::create([
            'user_id'           => $user->id,
            'source_chain'      => $sourceChain,
            'dest_chain'        => $destChain,
            'token'             => $args['token'],
            'amount'            => $amount,
            'provider'          => $quote->getProvider(),
            'status'            => $result['status'],
            'sender_address'    => $args['sender_address'],
            'recipient_address' => $args['recipient_address'],
            'fee_amount'        => $quote->fee,
            'fee_currency'      => $quote->feeCurrency,
            'metadata'          => ['transaction_id' => $result['transaction_id']],
        ]);
    }
}
