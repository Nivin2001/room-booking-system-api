<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Space;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class RoomBookingDemoSeeder extends Seeder
{
    /**
     * This non-login catalog owner satisfies the required spaces.created_by
     * foreign key when no project-owner Admin is provisioned. Its address is
     * non-deliverable and its password is generated only for first creation.
     */
    private const CATALOG_OWNER_EMAIL = 'catalog-owner@room-booking.invalid';

    public function run(): void
    {
        $projectOwner = $this->optionalProjectOwner();
        $creator = $projectOwner ?? $this->catalogOwner();

        $categories = [
            'اجتماعات' => 'مساحات مناسبة للاجتماعات المهنية.',
            'تدريب' => 'قاعات مجهزة للدورات وورش العمل.',
            'عمل مشترك' => 'مساحات مرنة للعمل الفردي والجماعي.',
        ];

        $categoryModels = [];
        foreach ($categories as $name => $description) {
            $categoryModels[$name] = Category::query()->updateOrCreate(
                ['name' => $name],
                ['description' => $description],
            );
        }

        foreach ([
            [
                'title' => 'قاعة اجتماعات النخيل',
                'description' => 'قاعة هادئة للاجتماعات ومقابلات العمل، مع ترتيب مرن للطاولات.',
                'location' => 'رام الله، مركز المدينة',
                'price_per_hour' => 45.00,
                'capacity' => 8,
                'categories' => ['اجتماعات'],
            ],
            [
                'title' => 'قاعة التدريب الرئيسية',
                'description' => 'مساحة واسعة للدورات وورش العمل والاجتماعات الجماعية.',
                'location' => 'البيرة، شارع الإرسال',
                'price_per_hour' => 80.00,
                'capacity' => 24,
                'categories' => ['تدريب', 'اجتماعات'],
            ],
            [
                'title' => 'مساحة العمل المشتركة',
                'description' => 'مساحة مرنة للعمل والتركيز أو لقاء فريق صغير.',
                'location' => 'رام الله، حي المصايف',
                'price_per_hour' => 25.00,
                'capacity' => 6,
                'categories' => ['عمل مشترك'],
            ],
            [
                'title' => 'استوديو ورش العمل',
                'description' => 'استوديو متعدد الاستخدامات للورش الإبداعية واللقاءات الصغيرة.',
                'location' => 'رام الله، الطيرة',
                'price_per_hour' => 60.00,
                'capacity' => 12,
                'categories' => ['تدريب', 'عمل مشترك'],
            ],
        ] as $attributes) {
            $space = Space::query()->updateOrCreate(
                ['title' => $attributes['title']],
                [
                    'description' => $attributes['description'],
                    'location' => $attributes['location'],
                    'price_per_hour' => $attributes['price_per_hour'],
                    'capacity' => $attributes['capacity'],
                    'status' => 'available',
                    'opening_hour' => '08:00',
                    'closing_hour' => '23:00',
                    'created_by' => $creator->id,
                ],
            );

            $space->categories()->syncWithoutDetaching(
                collect($attributes['categories'])->map(fn (string $name) => $categoryModels[$name]->id)->all(),
            );
        }

        // No shared Customer/Staff credentials and no synthetic booking or
        // provider=demo payment snapshots: visitors create isolated bookings.
    }

    private function catalogOwner(): User
    {
        $user = User::query()->firstOrNew(['email' => self::CATALOG_OWNER_EMAIL]);

        if (! $user->exists) {
            $user->name = 'مالك فهرس العرض';
            $user->role = 'customer';
            $user->email_verified_at = now();
            $user->password = Hash::make(Str::random(64));
            $user->save();
        } elseif ($user->role !== 'customer') {
            throw new RuntimeException('The catalog owner email is already assigned to a different role.');
        }

        return $user;
    }

    private function optionalProjectOwner(): ?User
    {
        $email = $this->environmentValue('ROOM_BOOKING_DEMO_ADMIN_EMAIL');
        $password = $this->environmentValue('ROOM_BOOKING_DEMO_ADMIN_PASSWORD');

        if (($email === null) !== ($password === null)) {
            throw new InvalidArgumentException('Set both ROOM_BOOKING_DEMO_ADMIN_EMAIL and ROOM_BOOKING_DEMO_ADMIN_PASSWORD to provision the project owner.');
        }

        if ($email === null || $password === null) {
            return null;
        }

        $email = strtolower(trim($email));
        $configuredOwner = strtolower(trim((string) $this->environmentValue('DEMO_OWNER_EMAIL')));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('ROOM_BOOKING_DEMO_ADMIN_EMAIL must be a valid email address.');
        }
        if (! hash_equals($configuredOwner, $email)) {
            throw new InvalidArgumentException('ROOM_BOOKING_DEMO_ADMIN_EMAIL must match DEMO_OWNER_EMAIL.');
        }
        if (Str::length($password) < 16) {
            throw new InvalidArgumentException('ROOM_BOOKING_DEMO_ADMIN_PASSWORD must contain at least 16 characters.');
        }

        $user = User::query()->firstOrNew(['email' => $email]);
        if (! $user->exists) {
            $user->name = 'مالك المشروع';
            $user->role = 'admin';
            $user->email_verified_at = now();
            $user->password = Hash::make($password);
            $user->save();
        } elseif ($user->role !== 'admin') {
            throw new RuntimeException('The configured project owner email is already assigned to a different role.');
        }

        return $user;
    }

    private function environmentValue(string $key): ?string
    {
        $value = getenv($key);

        return $value === false || trim($value) === '' ? null : $value;
    }
}
