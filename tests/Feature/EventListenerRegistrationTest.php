<?php

namespace Tests\Feature;

use App\Events\BookingApproved;
use App\Events\BookingCancelled;
use App\Events\BookingCreated;
use App\Events\BookingRejected;
use App\Events\PaymentFailed;
use App\Events\PaymentSucceeded;
use App\Events\RefundCompleted;
use App\Listeners\SendBookingApprovedEmail;
use App\Listeners\SendBookingCancelledEmail;
use App\Listeners\SendBookingCreatedEmail;
use App\Listeners\SendBookingRejectedEmail;
use App\Listeners\SendPaymentFailedEmail;
use App\Listeners\SendPaymentSuccessEmail;
use App\Listeners\SendRefundCompletedEmail;
use App\Models\Booking;
use App\Models\User;
use App\Notifications\BookingApprovedNotification;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\TestCase as LaravelTestCase;
use Illuminate\Foundation\Support\Providers\EventServiceProvider;
use Illuminate\Support\Facades\Event;

class EventListenerRegistrationTest extends LaravelTestCase
{
    public function createApplication()
    {
        $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    public function test_booking_and_payment_notification_listeners_are_registered_once(): void
    {
        $expected = [
            BookingCreated::class => SendBookingCreatedEmail::class,
            BookingApproved::class => SendBookingApprovedEmail::class,
            BookingRejected::class => SendBookingRejectedEmail::class,
            BookingCancelled::class => SendBookingCancelledEmail::class,
            PaymentSucceeded::class => SendPaymentSuccessEmail::class,
            PaymentFailed::class => SendPaymentFailedEmail::class,
            RefundCompleted::class => SendRefundCompletedEmail::class,
        ];

        $providers = $this->app->getProviders(EventServiceProvider::class);

        foreach ($expected as $event => $listener) {
            $registered = [];

            foreach ($providers as $provider) {
                foreach ($provider->getEvents()[$event] ?? [] as $configuredListener) {
                    $registered[] = explode('@', $configuredListener, 2)[0];
                }
            }

            $this->assertSame(
                [$listener],
                $registered,
                "Expected exactly one discovered registration for {$event}."
            );
            $this->assertTrue(
                is_subclass_of($listener, ShouldQueue::class),
                "Expected {$listener} to remain queued."
            );
            $this->assertCount(
                1,
                Event::getFacadeRoot()->getListeners($event),
                "Expected exactly one runtime listener for {$event}."
            );
        }

        $this->assertCount(
            1,
            Event::getFacadeRoot()->getListeners(\Illuminate\Auth\Events\Registered::class),
            'Laravel email verification must not be registered twice.'
        );

        $notification = new BookingApprovedNotification(new Booking());
        $this->assertSame(['mail', 'database'], $notification->via(new User()));
        $this->assertInstanceOf(ShouldQueue::class, $notification);
    }
}
