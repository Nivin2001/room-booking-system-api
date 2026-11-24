<?php

namespace App\Services;

use App\Enums\RefundOperationEvidence;
use App\Enums\RefundOperationStatus;
use App\Models\RefundOperation;
use App\Services\stripe\StripeRefundService;
use Illuminate\Support\Facades\Log;
use Throwable;

class RefundSubmissionService
{
    public function __construct(
        private RefundOperationService $operations,
        private StripeRefundService $stripe,
        private RefundOutcomeService $outcomes,
    ) {}

    public function submit(int|RefundOperation $operation): RefundOperation
    {
        $operationId = $operation instanceof RefundOperation ? (int) $operation->getKey() : $operation;
        $claimed = $this->operations->beginSubmission($operationId);

        if ($claimed === null) {
            return RefundOperation::query()->with('payment')->findOrFail($operationId);
        }

        // beginSubmission commits before this network request. Once its marker
        // exists, other workers must reconcile instead of submitting again.
        $payment = $claimed->payment()->firstOrFail();

        try {
            $refund = $this->stripe->refund($payment, $claimed);
        } catch (Throwable $exception) {
            Log::warning('Stripe refund submission outcome is unknown.', [
                'refund_operation_id' => $claimed->getKey(),
                'exception' => class_basename($exception),
            ]);

            return $this->outcomes->record(
                $claimed,
                RefundOperationStatus::Unknown,
                null,
                class_basename($exception),
                RefundOperationEvidence::ProviderResponse,
            );
        }

        return $this->outcomes->recordStripeRefundObject(
            $claimed,
            $refund,
            RefundOperationEvidence::ProviderResponse,
        );
    }
}
