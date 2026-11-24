<?php

namespace App\Console\Commands;

use App\Enums\RefundOperationStatus;
use App\Models\RefundOperation;
use App\Services\RefundReconciliationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class ReconcileRefundOperations extends Command
{
    protected $signature = 'refunds:reconcile {--limit=100 : Maximum number of unresolved operations to inspect} {--dry-run : Classify local candidates without Stripe requests or database writes}';

    protected $description = 'Recover eligible unsent refunds and reconcile unresolved Stripe refund operations';

    public function handle(): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 1 || $limit > 1000) {
            $this->error('The --limit value must be between 1 and 1000.');

            return self::INVALID;
        }

        $candidateStatuses = [
            RefundOperationStatus::Requested,
            RefundOperationStatus::Processing,
            RefundOperationStatus::Unknown,
            RefundOperationStatus::Pending,
            RefundOperationStatus::RequiresAction,
        ];

        $operations = RefundOperation::query()
            ->with('payment:id,payment_intent_id')
            ->whereIn('status', array_map(static fn (RefundOperationStatus $status) => $status->value, $candidateStatuses))
            ->orderByRaw('COALESCE(last_checked_at, requested_at) ASC')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        if ($this->option('dry-run')) {
            $rows = $operations->map(function (RefundOperation $operation): array {
                $localSubmissionEligible = $operation->status === RefundOperationStatus::Requested
                    && $operation->recovery_eligible_at !== null
                    && $operation->submission_started_at === null;

                $classification = match (true) {
                    $localSubmissionEligible => 'would_submit_if_executed',
                    $operation->status === RefundOperationStatus::Requested => 'manual_review_no_safe_submission_proof',
                    blank($operation->payment?->payment_intent_id) => 'manual_review_missing_payment_intent',
                    default => 'provider_lookup_only_if_executed',
                };

                return [
                    (int) $operation->getKey(),
                    $operation->status->value,
                    $operation->requested_at?->diffForHumans() ?? 'unknown',
                    $classification,
                    $operation->payment?->payment_intent_id ? 'yes' : 'no',
                    $operation->stripe_refund_id ? 'yes' : 'no',
                ];
            });

            $this->table(
                ['Refund Operation', 'Status', 'Age', 'Local classification', 'PaymentIntent recorded', 'Refund ID recorded'],
                $rows->all(),
            );
            $this->info(sprintf('Dry run inspected %d operation(s); no Stripe calls or database writes were made.', $operations->count()));
            $this->comment('Local eligibility is not proof that an actual Stripe submission is safe; this command did not attempt one.');

            return self::SUCCESS;
        }

        $reconciliation = app(RefundReconciliationService::class);

        $resolved = 0;
        $unresolved = 0;
        $errors = 0;

        foreach ($operations as $operation) {
            try {
                $result = $reconciliation->reconcile($operation);
                if ($result->status->isTerminal()) {
                    $resolved++;
                } else {
                    $unresolved++;
                }
            } catch (Throwable $exception) {
                $errors++;
                Log::warning('Refund reconciliation pass failed for an operation.', [
                    'refund_operation_id' => $operation->getKey(),
                    'exception' => class_basename($exception),
                ]);
            }
        }

        $this->info(sprintf(
            'Refund reconciliation inspected %d operation(s): %d final, %d unresolved, %d error(s).',
            $operations->count(),
            $resolved,
            $unresolved,
            $errors,
        ));

        return $errors === 0 ? self::SUCCESS : self::FAILURE;
    }
}
