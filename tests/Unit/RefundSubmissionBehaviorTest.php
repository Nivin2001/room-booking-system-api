<?php

namespace Tests\Unit;

use App\Enums\RefundOperationEvidence;
use App\Enums\RefundOperationStatus;
use App\Models\Payment;
use App\Models\RefundOperation;
use App\Services\RefundOperationService;
use App\Services\RefundOutcomeService;
use App\Services\RefundSubmissionService;
use App\Services\stripe\StripeRefundService;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

class RefundSubmissionBehaviorTest extends TestCase
{
    private function operationWithPayment(Payment $payment): RefundOperation
    {
        return new class($payment) extends RefundOperation {
            public function __construct(private ?Payment $fixturePayment = null)
            {
                parent::__construct();
            }

            public function payment()
            {
                return new class($this->fixturePayment) {
                    public function __construct(private Payment $payment) {}

                    public function firstOrFail(): Payment
                    {
                        return $this->payment;
                    }
                };
            }
        };
    }

    public function test_provider_exception_records_unknown_without_resubmission(): void
    {
        $payment = new Payment;
        $operation = $this->operationWithPayment($payment);
        $outcome = new RefundOperation;
        $operations = $this->createMock(RefundOperationService::class);
        $operations->expects($this->once())->method('beginSubmission')->with(7)->willReturn($operation);
        $stripe = $this->createMock(StripeRefundService::class);
        $stripe->expects($this->once())->method('refund')->with($payment, $operation)
            ->willThrowException(new RuntimeException('Synthetic transport failure'));
        $outcomes = $this->createMock(RefundOutcomeService::class);
        $outcomes->expects($this->once())->method('record')
            ->with($operation, RefundOperationStatus::Unknown, null, 'RuntimeException', RefundOperationEvidence::ProviderResponse)
            ->willReturn($outcome);
        Log::swap($this->createMock(LoggerInterface::class));

        try {
            $this->assertSame($outcome, (new RefundSubmissionService($operations, $stripe, $outcomes))->submit(7));
        } finally {
            Log::clearResolvedInstance('log');
        }
    }

    public static function providerStatuses(): array
    {
        return [['pending'], ['failed'], ['succeeded']];
    }

    #[DataProvider('providerStatuses')]
    public function test_provider_response_is_forwarded_to_outcome_handler(string $status): void
    {
        $payment = new Payment;
        $operation = $this->operationWithPayment($payment);
        $refund = (object) ['status' => $status];
        $outcome = new RefundOperation;
        $operations = $this->createMock(RefundOperationService::class);
        $operations->expects($this->once())->method('beginSubmission')->with(7)->willReturn($operation);
        $stripe = $this->createMock(StripeRefundService::class);
        $stripe->expects($this->once())->method('refund')->with($payment, $operation)->willReturn($refund);
        $outcomes = $this->createMock(RefundOutcomeService::class);
        $outcomes->expects($this->once())->method('recordStripeRefundObject')
            ->with($operation, $refund, RefundOperationEvidence::ProviderResponse)->willReturn($outcome);

        $this->assertSame($outcome, (new RefundSubmissionService($operations, $stripe, $outcomes))->submit(7));
    }
}
