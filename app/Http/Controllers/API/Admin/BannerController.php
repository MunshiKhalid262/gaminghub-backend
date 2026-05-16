<?php

namespace App\Http\Controllers\API\Admin;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Banner;
use App\Services\Storage\S3StorageService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BannerController extends Controller
{
    public function __construct(
        protected S3StorageService $storage,
    ) {}

    /**
     * List banners
     */
    public function index(Request $request)
    {
        try {
            $banners = Banner::query()
                ->when($request->module, function ($query) use ($request) {
                    $query->where('module', $request->module);
                })
                ->latest()
                ->paginate($request->get('per_page', 20));

            return ApiResponse::success(
                $banners,
                'Banner list fetched successfully'
            );
        } catch (\Exception $e) {
            Log::error('Banner list fetch failed', [
                'error' => $e->getMessage(),
            ]);

            return ApiResponse::error(
                'Unable to fetch banners',
                500
            );
        }
    }

    /**
     * Store banner
     */
    public function store(Request $request)
    {
        Log::info('Banner creation started');

        try {
            DB::beginTransaction();

            $data = $request->validate([
                'module' => 'required|in:games,tournaments,podcast,creator,news,community,missions,leaderboard',
                'image' => 'required|file',
            ]);

            $file = $data['image'];

            $extension = $file->getClientOriginalExtension();

            $filename = 'banners/' . Str::uuid() . '.' . $extension;

            $uploadSuccess = $this->storage->put(
                $filename,
                file_get_contents($file),
                [
                    'ContentType' => $file->getMimeType(),
                ]
            );

            if (!$uploadSuccess) {
                throw new \Exception('Failed to upload banner image');
            }

            $banner = Banner::create([
                'module' => $data['module'],
                'image' => $this->storage->publicUrl($filename),
            ]);

            DB::commit();

            Log::info('Banner created successfully', [
                'banner_id' => $banner->id,
            ]);

            return ApiResponse::success(
                $banner,
                'Banner created successfully'
            );
        } catch (ValidationException $e) {
            DB::rollBack();

            return ApiResponse::error(
                $e->errors(),
                422
            );
        } catch (\Exception $e) {
            DB::rollBack();

            Log::error('Banner creation failed', [
                'error' => $e->getMessage(),
            ]);

            return ApiResponse::error(
                'Something went wrong',
                500
            );
        }
    }

    /**
     * Update banner
     */
    public function update(Request $request, string $id)
    {
        Log::info('Banner update started', [
            'banner_id' => $id,
        ]);

        try {
            DB::beginTransaction();

            $banner = Banner::findOrFail($id);

            $data = $request->validate([
                'module' => 'sometimes|in:games,tournaments,podcast,creator,news,community,missions,leaderboard',
                'image' => 'nullable|file',
            ]);

            $updateData = [];

            if (!empty($data['module'])) {
                $updateData['module'] = $data['module'];
            }

            if ($request->hasFile('image')) {

                // Delete old image
                $this->deleteFromS3UsingUrl($banner->image);

                $file = $request->file('image');

                $extension = $file->getClientOriginalExtension();

                $filename = 'banners/' . Str::uuid() . '.' . $extension;

                $uploadSuccess = $this->storage->put(
                    $filename,
                    file_get_contents($file),
                    [
                        'ContentType' => $file->getMimeType(),
                    ]
                );

                if (!$uploadSuccess) {
                    throw new \Exception('Failed to upload banner image');
                }

                $updateData['image'] = $this->storage->publicUrl($filename);
            }

            $banner->update($updateData);

            DB::commit();

            Log::info('Banner updated successfully', [
                'banner_id' => $banner->id,
            ]);

            return ApiResponse::success(
                $banner,
                'Banner updated successfully'
            );
        } catch (ValidationException $e) {
            DB::rollBack();

            return ApiResponse::error(
                $e->errors(),
                422
            );
        } catch (\Exception $e) {
            DB::rollBack();

            Log::error('Banner update failed', [
                'banner_id' => $id,
                'error' => $e->getMessage(),
            ]);

            return ApiResponse::error(
                'Something went wrong',
                500
            );
        }
    }

    /**
     * Delete banner image from S3 using CDN URL
     */
    private function deleteFromS3UsingUrl(?string $url): void
    {
        if (empty($url)) {
            return;
        }

        try {
            $parsed = parse_url($url);

            if (!isset($parsed['path'])) {
                return;
            }

            $key = ltrim($parsed['path'], '/');

            $this->storage->delete($key);

        } catch (\Throwable $e) {
            Log::warning('Banner image delete failed', [
                'url' => $url,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
