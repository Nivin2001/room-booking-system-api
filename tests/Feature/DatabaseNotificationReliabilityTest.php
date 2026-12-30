<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\User;
use App\Notifications\BookingCreatedNotification;
use App\Notifications\BookingRejectedNotification;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

class DatabaseNotificationReliabilityTest extends TestCase
{
    public function createApplication()
    {
        $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
        $app->afterBootstrapping(LoadConfiguration::class, function ($app): void {
            $app['config']->set([
                'app.key' => 'base64:'.base64_encode(str_repeat('t', 32)),
                'database.default' => 'sqlite',
                'database.connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']],
                'cache.default' => 'array',
                'session.driver' => 'array',
                'mail.default' => 'array',
                'queue.default' => 'database',
            ]);
        });
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        DB::statement('CREATE TABLE users (id INTEGER PRIMARY KEY)');
        DB::statement('CREATE TABLE bookings (id INTEGER PRIMARY KEY, space_id INTEGER, status TEXT, start_time TEXT, end_time TEXT)');
        DB::statement('CREATE TABLE notifications (id TEXT PRIMARY KEY, type TEXT, notifiable_type TEXT, notifiable_id INTEGER, data TEXT, read_at TEXT, created_at TEXT, updated_at TEXT)');
        DB::table('users')->insert(['id' => 1]);
        DB::table('bookings')->insert([
            'id' => 10, 'space_id' => 4, 'status' => 'rejected',
            'start_time' => '2026-12-20 10:00:00', 'end_time' => '2026-12-20 12:00:00',
        ]);
    }

    public static function notifications(): array
    {
        return [
            [BookingCreatedNotification::class, 'Booking Created'],
            [BookingRejectedNotification::class, 'Booking Rejected'],
        ];
    }

    private function notification(string $class): mixed
    {
        $booking = Booking::findOrFail(10);

        return $class === BookingRejectedNotification::class
            ? new $class($booking, 'Unavailable') : new $class($booking);
    }

    #[DataProvider('notifications')]
    public function test_database_payload_and_retry_after_mail_failure(string $class, string $title): void
    {
        $user = User::findOrFail(1);
        $attempts = 0;
        $mail = $this->mock(MailChannel::class);
        $mail->shouldReceive('send')->twice()->andReturnUsing(function () use (&$attempts) {
            if (++$attempts === 1) {
                throw new RuntimeException('Simulated mail failure');
            }
        });

        try {
            Notification::sendNow($user, $this->notification($class), ['database', 'mail']);
            $this->fail('Expected the simulated mail failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated mail failure', $exception->getMessage());
        }

        $record = $user->notifications()->sole();
        $this->assertSame(10, $record->data['booking_id']);
        $this->assertSame($title, $record->data['title']);
        $booking = Booking::findOrFail(10);
        $this->assertSame($booking->start_time->toJSON(), $record->data['start_time']);
        $this->assertSame($booking->end_time->toJSON(), $record->data['end_time']);
        $record->markAsRead();

        Notification::sendNow($user, $this->notification($class), ['database', 'mail']);
        $this->assertSame(2, $attempts);
        $this->assertSame(1, $user->notifications()->count());
        $this->assertNotNull($record->fresh()->read_at);
    }

    #[DataProvider('notifications')]
    public function test_mail_and_database_are_queued_as_separate_jobs(string $class, string $title): void
    {
        Bus::fake();
        User::findOrFail(1)->notify($this->notification($class));
        Bus::assertDispatchedTimes(SendQueuedNotifications::class, 2);
        foreach (['mail', 'database'] as $channel) {
            Bus::assertDispatched(SendQueuedNotifications::class, fn ($job) => $job->channels === [$channel]);
        }
    }

    #[DataProvider('notifications')]
    public function test_queued_mail_retry_does_not_duplicate_database_record(string $class, string $title): void
    {
        $user = User::findOrFail(1);
        $attempts = 0;
        $mail = $this->mock(MailChannel::class);
        $mail->shouldReceive('send')->twice()->andReturnUsing(function () use (&$attempts) {
            if (++$attempts === 1) {
                throw new RuntimeException('Simulated mail failure');
            }
        });
        $manager = app(ChannelManager::class);
        $databaseJob = new SendQueuedNotifications($user, $this->notification($class), ['database']);
        $mailJob = new SendQueuedNotifications($user, $this->notification($class), ['mail']);
        $this->assertSame(3, $mailJob->tries);
        $this->assertSame(5, $mailJob->backoff());
        $databaseJob->handle($manager);
        try {
            $mailJob->handle($manager);
            $this->fail('Expected the simulated mail failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated mail failure', $exception->getMessage());
        }
        $databaseJob->handle($manager);
        $mailJob->handle($manager);
        $this->assertSame(2, $attempts);
        $this->assertSame(1, $user->notifications()->count());
    }
}
