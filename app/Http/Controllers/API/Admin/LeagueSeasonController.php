<?php

namespace App\Http\Controllers\API\Admin;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Services\League\LeagueSeasonService;
use Illuminate\Validation\ValidationException;

class LeagueSeasonController extends Controller
{
    public function __construct(
        protected LeagueSeasonService $service
    ) {}

    /*
    |--------------------------------------------------------------------------
    | List
    |--------------------------------------------------------------------------
    */

    public function index(Request $request)
    {
        try {

            $seasons = $this->service->list(
                $request->all()
            );

            return ApiResponse::success($seasons);

        } catch (\Throwable $e) {

            Log::error(__METHOD__ . ': Failed to fetch seasons', [
                'error' => $e->getMessage()
            ]);

            return ApiResponse::error(
                'Failed to fetch seasons',
                500
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | View
    |--------------------------------------------------------------------------
    */

    public function show($id)
    {
        try {

            $season = $this->service
                ->findOrFail($id);

            return ApiResponse::success($season);

        } catch (\Throwable $e) {

            Log::error(__METHOD__ . ': Failed to fetch season', [
                'error' => $e->getMessage()
            ]);

            return ApiResponse::error(
                'Season not found',
                404
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Create
    |--------------------------------------------------------------------------
    */

    public function store(Request $request)
    {
        try {

            $request->validate([
                'name' => 'required|string|max:255',
                'type' => 'required|in:weekly,monthly,custom',
                'start_at' => 'required|date',
                'end_at' => 'required|date',
                'auto_reset' => 'nullable|boolean',
                'is_active' => 'nullable|boolean',
            ]);

            $season = $this->service
                ->create($request->all());

            return ApiResponse::success(
                $season,
                'Season created successfully'
            );

        } catch (ValidationException $e) {

            return ApiResponse::error(
                'Validation failed',
                422,
                $e->errors()
            );

        } catch (\Throwable $e) {

            Log::error(__METHOD__ . ': Failed to create season', [
                'error' => $e->getMessage()
            ]);

            return ApiResponse::error(
                'Failed to create season',
                500
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Update
    |--------------------------------------------------------------------------
    */

    public function update(
        Request $request,
        $id
    ) {

        try {

            $season = $this->service
                ->findOrFail($id);

            $season = $this->service
                ->update(
                    $season,
                    $request->all()
                );

            return ApiResponse::success(
                $season,
                'Season updated successfully'
            );

        } catch (ValidationException $e) {

            return ApiResponse::error(
                'Validation failed',
                422,
                $e->errors()
            );

        } catch (\Throwable $e) {

            Log::error(__METHOD__ . ': Failed to update season', [
                'error' => $e->getMessage()
            ]);

            return ApiResponse::error(
                'Failed to update season',
                500
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Activate
    |--------------------------------------------------------------------------
    */

    public function activate($id)
    {
        try {

            $season = $this->service
                ->findOrFail($id);

            $season = $this->service
                ->activate($season);

            return ApiResponse::success(
                $season,
                'Season activated successfully'
            );

        } catch (ValidationException $e) {

            return ApiResponse::error(
                'Validation failed',
                422,
                $e->errors()
            );

        } catch (\Throwable $e) {

            Log::error(__METHOD__ . ': Failed to activate season', [
                'error' => $e->getMessage()
            ]);

            return ApiResponse::error(
                'Failed to activate season',
                500
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Deactivate
    |--------------------------------------------------------------------------
    */

    public function deactivate($id)
    {
        try {

            $season = $this->service
                ->findOrFail($id);

            $season = $this->service
                ->deactivate($season);

            return ApiResponse::success(
                $season,
                'Season deactivated successfully'
            );

        } catch (\Throwable $e) {

            Log::error(__METHOD__ . ': Failed to deactivate season', [
                'error' => $e->getMessage()
            ]);

            return ApiResponse::error(
                'Failed to deactivate season',
                500
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Close
    |--------------------------------------------------------------------------
    */

    public function close($id)
    {
        try {

            $season = $this->service
                ->findOrFail($id);

            $season = $this->service
                ->close($season);

            return ApiResponse::success(
                $season,
                'Season closed successfully'
            );

        } catch (\Throwable $e) {

            Log::error(__METHOD__ . ': Failed to close season', [
                'error' => $e->getMessage()
            ]);

            return ApiResponse::error(
                'Failed to close season',
                500
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Archive
    |--------------------------------------------------------------------------
    */

    public function archive($id)
    {
        try {

            $season = $this->service
                ->findOrFail($id);

            $season = $this->service
                ->archive($season);

            return ApiResponse::success(
                $season,
                'Season archived successfully'
            );

        } catch (ValidationException $e) {

            return ApiResponse::error(
                'Validation failed',
                422,
                $e->errors()
            );

        } catch (\Throwable $e) {

            Log::error(__METHOD__ . ': Failed to archive season', [
                'error' => $e->getMessage()
            ]);

            return ApiResponse::error(
                'Failed to archive season',
                500
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Delete
    |--------------------------------------------------------------------------
    */

    public function destroy($id)
    {
        try {

            $season = $this->service
                ->findOrFail($id);

            $this->service->delete($season);

            return ApiResponse::success(
                null,
                'Season deleted successfully'
            );

        } catch (ValidationException $e) {

            return ApiResponse::error(
                'Validation failed',
                422,
                $e->errors()
            );

        } catch (\Throwable $e) {

            Log::error(__METHOD__ . ': Failed to delete season', [
                'error' => $e->getMessage()
            ]);

            return ApiResponse::error(
                'Failed to delete season',
                500
            );
        }
    }
}
