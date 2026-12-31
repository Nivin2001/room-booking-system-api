<?php
namespace App\Http\Controllers\Web;

use App\Models\Booking;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class NotificationController
{
    /**
     * Display the authenticated user's notifications.
     */
  public function index(Request $request)
{
    $user = Auth::guard('web')->user();

    abort_unless($user, 401);

    $notifications = $user
        ->notifications()
        ->latest()
        ->paginate(15);

    $unreadCount = $user
        ->unreadNotifications()
        ->count();

    return view('notifications.index', compact(
        'notifications',
        'unreadCount',
    ));
}

    /**
     * Open a notification and its related booking when accessible.
     */
    public function open(Request $request, string $notification)
    {
        $user = Auth::guard('web')->user();

abort_unless($user, 401);

        $notification = $user->notifications()
            ->whereKey($notification)
            ->firstOrFail();

        $notification->markAsRead();

        $bookingId = $notification->data['booking_id'] ?? null;

        if (! is_numeric($bookingId)) {
            return redirect()
                ->route('notifications.index')
                ->with('auth_notice', 'لا يوجد حجز مرتبط بهذا الإشعار.');
        }

        $booking = Booking::query()
            ->with('space')
            ->find($bookingId);

        if (! $booking || ! $user->can('view', $booking)) {
            return redirect()
                ->route('notifications.index')
                ->with('auth_notice', 'لا يمكنك الوصول إلى الحجز المرتبط بهذا الإشعار.');
        }

        $route = match ($user->role) {
            'customer' => 'customer.bookings.show',
            'staff' => 'staff.bookings.show',
            'admin' => 'admin.bookings.show',
            default => null,
        };

        abort_if($route === null, 403);

        return redirect()->route($route, $booking->id);
    }

    /**
     * Mark one of the authenticated user's notifications as read.
     */
   public function markAsRead(Request $request, string $notification)
{
    $user = Auth::guard('web')->user();

    abort_unless($user, 401);

    $user->notifications()
        ->whereKey($notification)
        ->firstOrFail()
        ->markAsRead();

    return redirect()
        ->route('notifications.index')
        ->with('auth_notice', 'تم تحديد الإشعار كمقروء.');
}

    /**
     * Mark all of the authenticated user's unread notifications as read.
     */
 public function markAllAsRead(Request $request)
{
    $user = Auth::guard('web')->user();

    abort_unless($user, 401);

    $user->unreadNotifications()
        ->update(['read_at' => now()]);

    return redirect()
        ->route('notifications.index')
        ->with('auth_notice', 'تم تحديد جميع الإشعارات كمقروءة.');
}
}
