<?php

namespace App\Http\Controllers\API\Staff;

use App\Http\Controllers\Controller;
use App\Services\SpaceService;
use App\Http\Resources\SpaceResource;
use App\Models\Space;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class SpaceController extends Controller
{
     use AuthorizesRequests, ValidatesRequests;
    protected $service;

    public function __construct(SpaceService $service)
    {
        $this->service = $service;
    }

    public function index(Request $request)
{
    $spaces = $request->user()->role === 'staff'
        ? $this->service->listForStaff($request->user(), $request->all())
        : $this->service->list($request->all());

    return SpaceResource::collection($spaces);
}

      public function store(Request $request)
{
    $this->authorize('create', Space::class);

    $request->validate([
        'title' => 'required|string',
        'description' => 'nullable|string',
        'location' => 'required|string',
        'price_per_hour' => 'required|numeric',
        'capacity' => 'required|integer',
        'status' => 'required|in:available,unavailable',
        'categories' => 'required|array',
        'categories.*' => 'exists:categories,id',
    ]);

    // 📦 إنشاء space عبر service
    $space = $this->service->create($request->all(), $request->user());

    // 🔗 ربط categories (many-to-many)
    $space->categories()->sync($request->categories);

    return response()->json([
        'success' => true,
        'message' => 'Space created successfully',
        'data' => $space->load('categories')
    ], 201);
}


    /**
     * 🏢 Get all spaces (with filters)
     */
    // public function index(Request $request)
    // {
    //     $spaces = $this->service->getCustomerSpaces($request->all());

    //     return SpaceResource::collection($spaces);
    // }

    /**
     * 🔍 Show single space
     */
    public function show(Request $request, $id)
    {
        $query = Space::query()->whereKey($id);
        if ($request->user()?->role === 'staff') {
            $query->where('staff_id', $request->user()->id);
        }
        $space = $query->firstOrFail();

        return new SpaceResource($space);
    }

    /**
     * 📅 Availability calendar
     */
 public function availability($spaceId, Request $request)
{
    $validated = $request->validate([
        'date' => ['nullable', 'date_format:Y-m-d'],
    ]);

    $query = Space::query()->whereKey($spaceId);
    if ($request->user()?->role === 'staff') {
        $query->where('staff_id', $request->user()->id);
    }
    $space = $query->first();

    if (!$space) {
        return response()->json([
            'success' => false,
            'message' => 'Space not found'
        ], 404);
    }

    $date = $validated['date'] ?? now()->toDateString();

    $availability = $this->service->getAvailability($space, $date);

    return response()->json([
        'success' => true,
        'data' => $availability
    ]);
}

public function update(Request $request, Space $space)
{
    $this->authorize('update', $space);

    $request->validate([
        'title' => 'required|string',
        'description' => 'nullable|string',
        'location' => 'required|string',
        'price_per_hour' => 'required|numeric',
        'capacity' => 'required|integer',
        'status' => 'in:available,unavailable',
        'categories' => 'array',
        'categories.*' => 'exists:categories,id'
    ]);

    $space = $this->service->update($space->id, $request->all(), $request->user());

    return new SpaceResource($space);
}

public function destroy($id)
{
    $space = Space::findOrFail($id);

    // 🔐 policy check
    $this->authorize('delete', $space);

    $this->service->delete($id);

    return response()->json([
        'message' => 'Deleted successfully'
    ]);
}

public function syncCategories(Request $request, $id)
{
    $space = Space::findOrFail($id);
    $this->authorize('update', $space);

    $request->validate([
        'categories' => 'required|array',
        'categories.*' => 'exists:categories,id'
    ]);

    // 🔥 الربط
    $space->categories()->sync($request->categories);

    return response()->json([
        'message' => 'Categories synced successfully',
        'data' => $space->load('categories')
    ]);
}
public function uploadImage(Request $request, Space $space)
{
    $request->validate([
        'image' => 'required|image|mimes:jpg,jpeg,png|max:2048'
    ]);

    $this->authorize('update', $space);

    $space->addMediaFromRequest('image')
          ->toMediaCollection('images');

    return response()->json([
        'message' => 'Image uploaded successfully'
    ]);
}

public function uploadMultipleImages(Request $request, Space $space)
{
    $request->validate([
        'images' => 'required|array',
        'images.*' => 'image|mimes:jpg,jpeg,png|max:2048'
    ]);

    $this->authorize('update', $space);

    foreach ($request->file('images') as $image) {
        $space->addMedia($image)->toMediaCollection('images');
    }

    return response()->json([
        'message' => 'Images uploaded successfully'
    ]);
}
public function downloadImage($id)
{
    $media = Media::query()->findOrFail($id);
    $modelClass = Relation::getMorphedModel($media->model_type) ?? $media->model_type;

    // Space images in this exact collection and disk are the only public media
    // currently supported by the application.
    if ($modelClass === Space::class
        && $media->collection_name === 'images'
        && $media->disk === 'public') {
        Space::query()->findOrFail($media->model_id);

        return $this->streamMedia($media);
    }

    // Anything else on the public disk would also be reachable through
    // /storage when the public storage link is enabled, so fail closed.
    if ($media->disk === 'public') {
        abort(404);
    }

    if (! is_array(config('filesystems.disks.'.$media->disk))) {
        abort(404);
    }

    if ($modelClass === Space::class) {
        $space = Space::query()->findOrFail($media->model_id);
        $this->authorize('view', $space);
    } elseif ($modelClass === User::class) {
        $owner = User::query()->findOrFail($media->model_id);
        $actor = Auth::guard('sanctum')->user() ?? Auth::guard('web')->user();

        abort_unless($actor && ($actor->is($owner) || $actor->role === 'admin'), 403);
    } else {
        // Unknown or unsupported model types are private by default.
        abort(404);
    }

    return $this->streamMedia($media);
}

private function streamMedia(Media $media)
{
    // Reject malformed metadata rather than allowing a stored filename to
    // escape the media library's per-record directory.
    if (! is_string($media->file_name)
        || $media->file_name === ''
        || basename($media->file_name) !== $media->file_name
        || in_array($media->file_name, ['.', '..'], true)) {
        abort(404);
    }

    $disk = Storage::disk($media->disk);
    $path = $media->getPathRelativeToRoot();

    if (! $disk->exists($path)) {
        abort(404);
    }

    $mimeType = is_string($media->mime_type)
        && preg_match('/\A[a-zA-Z0-9!#$&^_.+-]+\/[a-zA-Z0-9!#$&^_.+-]+\z/', $media->mime_type)
            ? $media->mime_type
            : 'application/octet-stream';

    return $disk->download($path, basename($media->file_name), [
        'Content-Type' => $mimeType,
    ]);
}


public function deleteImage($id)
{
    $media = Media::findOrFail($id);

    $this->authorize('update', $media->model);

    $media->delete();

    return response()->json([
        'message' => 'Image deleted successfully'
    ]);
}

public function setMainImage($id)
{
    $media = Media::findOrFail($id);

    $model = $media->model;

    $this->authorize('update', $model);

    $model->media()
        ->where('collection_name', 'images')
        ->update(['order_column' => 999]);

    $media->update(['order_column' => 1]);

    return response()->json([
        'message' => 'Main image set successfully'
    ]);
}

}
