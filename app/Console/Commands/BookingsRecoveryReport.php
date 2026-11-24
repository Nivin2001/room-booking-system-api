<?php

namespace App\Console\Commands;

use App\Enums\CheckoutAttemptStatus;
use App\Enums\PaymentStatus;
use App\Enums\RefundOperationStatus;
use App\Services\PendingBookingExpiryService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BookingsRecoveryReport extends Command
{
    protected $signature = 'bookings:recovery-report {--limit=100 : Maximum rows per section}';

    protected $description = 'List stuck booking and payment recovery cases without changing data or contacting providers';

    public function handle(): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 1 || $limit > 1000) {
            $this->error('The --limit value must be between 1 and 1000.');

            return self::INVALID;
        }

        $this->info('Read-only recovery report. No provider requests or database updates are performed.');

        $this->renderSection('Expired bookings held for recovery/review', ['Booking', 'Payment status', 'Attempt status', 'Age', 'Reason'], $this->expiredBookings($limit));
        $this->renderSection('Active Checkout attempts', ['Attempt', 'Booking', 'Payment', 'Status', 'Session ID?', 'Reason/code', 'Age'], $this->checkoutAttempts($limit));
        $this->renderSection('Processing or overdue pending payments', ['Payment', 'Booking', 'Status', 'Reason', 'Age'], $this->payments($limit));
        $this->renderSection('Payment conflict evidence', ['Transaction', 'Booking', 'Payment', 'Type', 'Reason', 'Disposition', 'Age'], $this->paymentConflicts($limit));
        $this->renderSection('Active Refund operations', ['Refund op', 'Booking', 'Payment', 'Status', 'Source', 'Reason', 'Age'], $this->refundOperations($limit));

        $this->comment('The report contains internal record IDs and state evidence only; it omits customer details, provider IDs, secrets, and raw error messages.');

        return self::SUCCESS;
    }

    /** @return list<array{int,string,string,string,string}> */
    private function expiredBookings(int $limit): array
    {
        return app(PendingBookingExpiryService::class)
            ->dueBookingsNeedingReview($limit)
            ->map(fn (array $row): array => [
                $row['booking_id'],
                $row['payment_status'] ?? 'none',
                $row['attempt_status'] ?? 'none',
                $this->age($row['expires_at'] ?? null),
                $row['reason'],
            ])
            ->all();
    }

    /** @return list<array{int,int,string,string,string,string}> */
    private function checkoutAttempts(int $limit): array
    {
        $statuses = array_map(
            static fn (CheckoutAttemptStatus $status): string => $status->value,
            array_filter(CheckoutAttemptStatus::cases(), static fn (CheckoutAttemptStatus $status): bool => $status->holdsPaymentSlot()),
        );

        return DB::table('checkout_attempts as ca')
            ->join('payments as p', 'p.id', '=', 'ca.payment_id')
            ->join('bookings as b', 'b.id', '=', 'p.booking_id')
            ->whereIn('ca.status', $statuses)
            ->orderByRaw('COALESCE(ca.last_checked_at, ca.created_at) ASC')
            ->orderBy('ca.id')
            ->limit($limit)
            ->get([
                'ca.id', 'ca.payment_id', 'p.booking_id', 'ca.status', 'ca.stripe_session_id',
                'ca.created_at', 'ca.last_checked_at', 'ca.last_error_code', 'ca.expires_at',
            ])
            ->map(function (object $row): array {
                $reason = match ($row->status) {
                    CheckoutAttemptStatus::Unknown->value => $row->stripe_session_id
                        ? 'unknown_outcome_session_id_present'
                        : 'unknown_outcome_session_id_missing',
                    CheckoutAttemptStatus::Creating->value => 'checkout_creation_not_confirmed',
                    CheckoutAttemptStatus::Complete->value => 'awaiting_signed_payment_webhook',
                    default => $row->expires_at !== null && Carbon::parse($row->expires_at)->isPast()
                        ? 'provider_session_expiry_requires_confirmation'
                        : 'provider_session_open',
                };
                $safeCode = is_string($row->last_error_code)
                    && preg_match('/^[A-Za-z0-9_.-]{1,100}$/', $row->last_error_code) === 1
                        ? $row->last_error_code
                        : null;

                return [
                    (int) $row->id,
                    (int) $row->booking_id,
                    (int) $row->payment_id,
                    $row->status,
                    $row->stripe_session_id ? 'yes' : 'no',
                    $safeCode === null ? $reason : $reason.':'.$safeCode,
                    $this->age($row->last_checked_at ?? $row->created_at),
                ];
            })
            ->all();
    }

    /** @return list<array{int,int,string,string,string}> */
    private function payments(int $limit): array
    {
        return DB::table('payments as p')
            ->join('bookings as b', 'b.id', '=', 'p.booking_id')
            ->where(function ($query): void {
                $query->where('p.status', PaymentStatus::Processing->value)
                    ->orWhere(function ($query): void {
                        $query->where('p.status', PaymentStatus::Pending->value)
                            ->where('b.status', 'pending_payment')
                            ->whereNotNull('b.expires_at')
                            ->where('b.expires_at', '<=', now());
                    });
            })
            ->orderBy('p.updated_at')
            ->orderBy('p.id')
            ->limit($limit)
            ->get(['p.id', 'p.booking_id', 'p.status', 'p.updated_at', 'b.status as booking_status', 'b.expires_at'])
            ->map(fn (object $row): array => [
                (int) $row->id,
                (int) $row->booking_id,
                $row->status,
                $row->booking_status === 'pending_payment' && $row->expires_at !== null && Carbon::parse($row->expires_at)->isPast()
                    ? 'booking_deadline_passed_review_required'
                    : 'payment_processing_requires_reconciliation',
                $this->age($row->updated_at),
            ])
            ->all();
    }

    /** @return list<array{int,int,int,string,string,string,string}> */
    private function paymentConflicts(int $limit): array
    {
        $latestRefundStatus = DB::table('refund_operations as ro2')
            ->select('ro2.status')
            ->whereColumn('ro2.payment_id', 'p.id')
            ->orderByDesc('ro2.id')
            ->limit(1);

        $rows = DB::table('payment_transactions as pt')
            ->join('payments as p', 'p.id', '=', 'pt.payment_id')
            ->join('bookings as b', 'b.id', '=', 'p.booking_id')
            ->where(function ($query): void {
                $query->where('pt.type', 'payment_conflict')
                    ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(pt.meta, '$.stripe_success_timing.classification')) = ?", ['requires_review']);
            })
            ->orderBy('pt.created_at')
            ->orderBy('pt.id')
            ->limit($limit)
            ->addSelect([
                'pt.id', 'pt.payment_id', 'p.booking_id', 'pt.type', 'pt.meta', 'pt.created_at',
                'p.status as payment_status',
                'latest_refund_status' => $latestRefundStatus,
            ])
            ->get();

        return $rows->map(function (object $row): array {
            $meta = is_array($row->meta) ? $row->meta : (json_decode((string) $row->meta, true) ?: []);
            $timing = data_get($meta, 'stripe_success_timing.classification');
            $reason = data_get($meta, 'conflict_reason') ?? data_get($meta, 'stripe_success_timing.reason');
            $safeReason = is_string($reason) && preg_match('/^[A-Za-z0-9_.-]{1,100}$/', $reason) === 1
                ? $reason
                : ($timing === 'requires_review' ? 'timing_evidence_requires_review' : 'payment_conflict_evidence');
            $refundState = $row->latest_refund_status;

            $classification = $refundState === RefundOperationStatus::Succeeded->value
                || $row->payment_status === PaymentStatus::Refunded->value
                    ? 'refund_already_confirmed'
                    : (in_array($refundState, array_map(static fn (RefundOperationStatus $status): string => $status->value, [
                        RefundOperationStatus::Requested,
                        RefundOperationStatus::Processing,
                        RefundOperationStatus::Unknown,
                        RefundOperationStatus::Pending,
                        RefundOperationStatus::RequiresAction,
                    ]), true)
                        ? 'refund_operation_still_active'
                        : 'manual_financial_review_required');

            return [
                (int) $row->id,
                (int) $row->booking_id,
                (int) $row->payment_id,
                $row->type,
                $safeReason,
                $classification,
                $this->age($row->created_at),
            ];
        })->all();
    }

    /** @return list<array{int,int,string,string,string,string,string}> */
    private function refundOperations(int $limit): array
    {
        return DB::table('refund_operations as ro')
            ->join('payments as p', 'p.id', '=', 'ro.payment_id')
            ->join('bookings as b', 'b.id', '=', 'p.booking_id')
            ->whereIn('ro.status', array_map(
                static fn (RefundOperationStatus $status): string => $status->value,
                [RefundOperationStatus::Requested, RefundOperationStatus::Processing, RefundOperationStatus::Unknown, RefundOperationStatus::Pending, RefundOperationStatus::RequiresAction],
            ))
            ->orderByRaw('COALESCE(ro.last_checked_at, ro.requested_at) ASC')
            ->orderBy('ro.id')
            ->limit($limit)
            ->get([
                'ro.id', 'ro.payment_id', 'p.booking_id', 'ro.status', 'ro.source', 'ro.requested_at',
                'ro.recovery_eligible_at', 'ro.submission_started_at', 'ro.last_checked_at',
                'ro.stripe_refund_id', 'p.payment_intent_id',
            ])
            ->map(function (object $row): array {
                $reason = match (true) {
                    $row->status === RefundOperationStatus::Requested->value
                        && $row->recovery_eligible_at !== null
                        && $row->submission_started_at === null => 'eligible_unsent_locally_only',
                    $row->status === RefundOperationStatus::Requested->value => 'legacy_or_submission_uncertain_manual_review',
                    $row->payment_intent_id === null || $row->payment_intent_id === '' => 'missing_payment_intent_manual_review',
                    default => 'provider_outcome_requires_reconciliation',
                };

                return [
                    (int) $row->id,
                    (int) $row->booking_id,
                    (int) $row->payment_id,
                    $row->status,
                    $row->source,
                    $reason,
                    $this->age($row->last_checked_at ?? $row->requested_at),
                ];
            })
            ->all();
    }

    /** @param list<string> $headers @param list<array<int, mixed>> $rows */
    private function renderSection(string $title, array $headers, array $rows): void
    {
        $this->newLine();
        $this->line($title.' ('.count($rows).')');
        $this->table($headers, $rows);
    }

    private function age(?string $timestamp): string
    {
        if ($timestamp === null || $timestamp === '') {
            return 'unknown';
        }

        $minutes = max(0, (int) floor(Carbon::parse($timestamp)->diffInSeconds(now()) / 60));

        return $minutes >= 60
            ? intdiv($minutes, 60).'h '.($minutes % 60).'m'
            : $minutes.'m';
    }
}
