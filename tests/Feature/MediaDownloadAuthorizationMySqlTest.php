<?php

namespace Tests\Feature;

use App\Models\Space;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\TestCase as LaravelTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class MediaDownloadAuthorizationMySqlTest extends LaravelTestCase
{
    private bool $transactionStarted = false;

    public function createApplication()
    {
        $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        if ($this->app->configurationIsCached()) {
            throw new RuntimeException('Config cache prevents verifying the isolated test database.');
        }

        $mysql = config('database.connections.mysql');
        if (! is_array($mysql) || empty($mysql['port'])) {
            throw new RuntimeException('Configured MySQL port is unavailable.');
        }

        config([
            'database.default' => 'mysql',
            'database.connections.mysql.driver' => 'mysql',
            'database.connections.mysql.host' => 'localhost',
            'database.connections.mysql.database' => 'room_booking_refund_test',
            'database.connections.mysql.url' => null,
            'cache.default' => 'array',
            'session.driver' => 'array',
        ]);
        DB::purge('mysql');

        $connection = DB::connection('mysql');
        if ($connection->getDriverName() !== 'mysql'
            || $connection->selectOne('SELECT DATABASE() AS db')->db !== 'room_booking_refund_test') {
            throw new RuntimeException('The active test connection is not room_booking_refund_test.');
        }

        foreach (['users', 'spaces', 'media', 'personal_access_tokens'] as $table) {
            if (! Schema::connection('mysql')->hasTable($table)) {
                throw new RuntimeException("Required test table is missing: {$table}.");
            }
        }
        if (! Schema::connection('mysql')->hasColumn('spaces', 'staff_id')) {
            throw new RuntimeException('The test spaces table is missing staff_id.');
        }

        $connection->beginTransaction();
        $this->transactionStarted = true;

        Storage::fake('public');
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        if ($this->transactionStarted && DB::connection('mysql')->transactionLevel() > 0) {
            DB::connection('mysql')->rollBack();
        }

        DB::disconnect('mysql');
        parent::tearDown();
    }

    public function test_guest_can_download_only_an_image_in_the_public_space_collection(): void
    {
        $space = $this->makeSpace($this->makeUser('admin'));
        $media = $this->makeMedia($space, 'images', 'public');

        $response = $this->get('/api/v1/media/'.$media->id.'/download')
            ->assertOk()
            ->assertHeader('content-disposition')
            ->assertDownload('test-image.jpg');

        $this->assertSame('test', $response->streamedContent());

        $this->assertTrue(Storage::disk('public')->exists($media->getPathRelativeToRoot()));
    }

    public function test_space_api_resource_points_to_the_versioned_public_media_route(): void
    {
        $customer = $this->makeUser('customer');
        $space = $this->makeSpace($this->makeUser('admin'));
        $media = $this->makeMedia($space, 'images', 'public');
        $token = $customer->createToken('space-media-test')->plainTextToken;

        $payload = $this->withToken($token)
            ->getJson('/api/v1/customer/spaces/'.$space->id)
            ->assertOk()
            ->json();

        $downloadUrl = $payload['data']['images'][0]['download'] ?? null;

        $this->assertSame('/api/v1/media/'.$media->id.'/download', parse_url($downloadUrl, PHP_URL_PATH));
    }

    public function test_guest_cannot_download_private_media(): void
    {
        $owner = $this->makeUser('customer');
        $media = $this->makeMedia($owner, 'private-documents', 'local');

        $this->get('/api/v1/media/'.$media->id.'/download')->assertForbidden();
    }

    public function test_private_user_media_is_available_to_its_owner_but_not_another_customer(): void
    {
        $owner = $this->makeUser('customer');
        $otherCustomer = $this->makeUser('customer');
        $media = $this->makeMedia($owner, 'private-documents', 'local');
        $token = $owner->createToken('media-test')->plainTextToken;

        $this->withToken($token)
            ->get('/api/v1/media/'.$media->id.'/download')
            ->assertOk();

        $this->actingAs($otherCustomer, 'sanctum')
            ->get('/api/v1/media/'.$media->id.'/download')
            ->assertForbidden();
    }

    public function test_private_user_media_is_available_through_a_real_web_session(): void
    {
        $owner = $this->makeUser('customer');
        $media = $this->makeMedia($owner, 'private-documents', 'local');

        $this->post('/login', [
            'email' => $owner->email,
            'password' => 'VerySecure123!',
        ])->assertRedirect();

        $this->assertAuthenticatedAs($owner, 'web');
        $this->get('/api/v1/media/'.$media->id.'/download')->assertOk();
    }

    public function test_changing_media_id_does_not_allow_a_customer_to_read_another_users_file(): void
    {
        $owner = $this->makeUser('customer');
        $requester = $this->makeUser('customer');
        $victimMedia = $this->makeMedia($owner, 'private-documents', 'local');

        $this->actingAs($requester, 'sanctum')
            ->get('/api/v1/media/'.$victimMedia->id.'/download')
            ->assertForbidden();
    }

    public function test_unclassified_public_disk_media_is_not_downloadable(): void
    {
        $owner = $this->makeUser('customer');
        $media = $this->makeMedia($owner, 'private-documents', 'public');

        $this->actingAs($owner, 'sanctum')
            ->get('/api/v1/media/'.$media->id.'/download')
            ->assertNotFound();
    }

    public function test_staff_and_admin_access_private_space_media_only_under_existing_space_policy(): void
    {
        $admin = $this->makeUser('admin');
        $assignedStaff = $this->makeUser('staff');
        $unassignedStaff = $this->makeUser('staff');
        $customer = $this->makeUser('customer');
        $space = $this->makeSpace($admin, $assignedStaff);
        $media = $this->makeMedia($space, 'private-documents', 'local');

        $this->actingAs($assignedStaff, 'sanctum')
            ->get('/api/v1/media/'.$media->id.'/download')
            ->assertOk();

        auth()->guard('sanctum')->forgetUser();
        $this->actingAs($admin, 'sanctum')
            ->get('/api/v1/media/'.$media->id.'/download')
            ->assertOk();

        auth()->guard('sanctum')->forgetUser();
        $this->actingAs($unassignedStaff, 'sanctum')
            ->get('/api/v1/media/'.$media->id.'/download')
            ->assertForbidden();

        auth()->guard('sanctum')->forgetUser();
        $this->actingAs($customer, 'sanctum')
            ->get('/api/v1/media/'.$media->id.'/download')
            ->assertForbidden();
    }

    public function test_unknown_model_media_is_denied_by_default(): void
    {
        $media = $this->makeUnclassifiedMedia();

        $this->get('/api/v1/media/'.$media->id.'/download')->assertNotFound();
    }

    public function test_missing_media_record_or_storage_file_returns_not_found(): void
    {
        $space = $this->makeSpace($this->makeUser('admin'));
        $media = $this->makeMedia($space, 'images', 'public', writeFile: false);

        $this->get('/api/v1/media/999999999/download')->assertNotFound();
        $this->get('/api/v1/media/'.$media->id.'/download')->assertNotFound();
    }

    public function test_malformed_media_filename_cannot_escape_its_storage_directory(): void
    {
        $space = $this->makeSpace($this->makeUser('admin'));
        $media = $this->makeMedia($space, 'images', 'public', writeFile: false, fileName: '../outside.jpg');

        $this->get('/api/v1/media/'.$media->id.'/download')->assertNotFound();
    }

    private function makeUser(string $role): User
    {
        return User::query()->create([
            'name' => ucfirst($role).' media test user',
            'email' => $role.'-media-'.bin2hex(random_bytes(6)).'@example.test',
            'password' => Hash::make('VerySecure123!'),
            'role' => $role,
            'email_verified_at' => now(),
        ]);
    }

    private function makeSpace(User $creator, ?User $staff = null): Space
    {
        return Space::query()->create([
            'title' => 'Media authorization test space '.bin2hex(random_bytes(4)),
            'description' => 'Isolated media authorization fixture',
            'location' => 'Test location',
            'price_per_hour' => 25,
            'capacity' => 8,
            'status' => 'available',
            'created_by' => $creator->id,
            'staff_id' => $staff?->id,
        ]);
    }

    private function makeMedia(
        object $model,
        string $collection,
        string $disk,
        bool $writeFile = true,
        string $fileName = 'test-image.jpg',
    ): Media
    {
        $media = Media::query()->create([
            'model_type' => $model->getMorphClass(),
            'model_id' => $model->getKey(),
            'uuid' => (string) Str::uuid(),
            'collection_name' => $collection,
            'name' => 'test image',
            'file_name' => $fileName,
            'mime_type' => 'image/jpeg',
            'disk' => $disk,
            'conversions_disk' => $disk,
            'size' => 4,
            'manipulations' => [],
            'custom_properties' => [],
            'generated_conversions' => [],
            'responsive_images' => [],
        ]);

        if ($writeFile) {
            Storage::disk($disk)->put($media->getPathRelativeToRoot(), 'test');
        }

        return $media;
    }

    private function makeUnclassifiedMedia(): Media
    {
        $media = Media::query()->create([
            'model_type' => 'App\\Models\\UnsupportedMediaOwner',
            'model_id' => 1,
            'uuid' => (string) Str::uuid(),
            'collection_name' => 'unknown',
            'name' => 'unknown',
            'file_name' => 'unknown.bin',
            'mime_type' => 'application/octet-stream',
            'disk' => 'local',
            'conversions_disk' => 'local',
            'size' => 4,
            'manipulations' => [],
            'custom_properties' => [],
            'generated_conversions' => [],
            'responsive_images' => [],
        ]);

        Storage::disk('local')->put($media->getPathRelativeToRoot(), 'test');

        return $media;
    }
}
