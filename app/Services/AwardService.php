<?php

namespace App\Services;

use App\Models\AwardCategory;
use App\Models\AwardNominee;
use App\Models\AwardVote;
use Illuminate\Support\Facades\DB;
use Exception;
use Illuminate\Support\Str;
use LogicException;

class AwardService
{
    /**
     * Creates a new award category.
     */
    public function createCategory(array $data): AwardCategory
    {
        return AwardCategory::create($data);
    }

    /**
     * Updates an existing award category with the provided data.
     */
    public function updateCategory(string $id, array $data): AwardCategory
    {
        $category = AwardCategory::findOrFail($id);
        $category->update($data);

        return $category->refresh();
    }

    /**
     * Deletes an award category and optionally its related nominees and votes.
     */
    public function deleteCategory(string $id): void
    {
        $category = AwardCategory::findOrFail($id);

        DB::transaction(function () use ($category) {
            // Optional: delete related nominees & votes (recommended for integrity)
            AwardNominee::where('category_id', $category->id)->delete();
            AwardVote::where('category_id', $category->id)->delete();

            $category->delete();
        });
    }

    /**
     * Attaches the selected items to the category as nominees.
     */
    public function assignNominees(string $categoryId, string $reference_type, array $referenceIds): void
    {
        DB::transaction(function () use ($categoryId, $reference_type, $referenceIds) {

            // 1. Get existing nominees for this category + type
            $existingNominees = AwardNominee::where('category_id', $categoryId)
                ->where('reference_type', $reference_type)
                ->get()
                ->keyBy('reference_id');

            $newReferenceIds = collect($referenceIds);

            // 2. DELETE nominees that are removed
            $toDelete = $existingNominees->keys()->diff($newReferenceIds);

            if ($toDelete->isNotEmpty()) {
                AwardNominee::where('category_id', $categoryId)
                    ->where('reference_type', $reference_type)
                    ->whereIn('reference_id', $toDelete)
                    ->delete();
            }

            // 3. INSERT only new nominees
            $toInsert = $newReferenceIds->diff($existingNominees->keys());

            if ($toInsert->isNotEmpty()) {
                $nomineesData = $toInsert->map(function ($referenceId) use ($categoryId, $reference_type) {
                    return [
                        'id'             => (string) \Illuminate\Support\Str::uuid(),
                        'category_id'    => $categoryId,
                        'reference_id'   => $referenceId,
                        'reference_type' => $reference_type,
                        'vote_count'     => 0,
                        'is_winner'      => false,
                        'created_at'     => now(),
                        'updated_at'     => now(),
                    ];
                })->toArray();

                AwardNominee::insert($nomineesData);
            }

            // 4. Keep existing nominees as-is (votes preserved)
        });
    }

    /**
     * Handles the voting logic with strict validation and deadlock-proof transactions.
     */
    public function castVote(string $userId, string $categoryId, string $nomineeId): void
    {
        $category = AwardCategory::findOrFail($categoryId);

        // 1. Validate Timeframe
        if (! now()->between($category->voting_start_date, $category->voting_end_date)) {
            throw new LogicException('Voting is currently closed for this category.');
        }

        // 2. Prevent Double Voting
        $hasVoted = AwardVote::where('user_id', $userId)
            ->where('category_id', $categoryId)
            ->exists();

        if ($hasVoted) {
            throw new LogicException('You have already cast your vote in this category.');
        }

        // 3. Execute Transaction (The '5' argument retries the transaction up to 5 times if a deadlock occurs)
        DB::transaction(function () use ($userId, $categoryId, $nomineeId) {

            // Create the vote record
            AwardVote::create([
                'user_id'     => $userId,
                'category_id' => $categoryId,
                'nominee_id'  => $nomineeId,
            ]);

            // Lock the nominee row and increment the vote count securely
            AwardNominee::where('id', $nomineeId)
                ->where('category_id', $categoryId)
                ->lockForUpdate()
                ->increment('vote_count');
        }, 5);
    }

    /**
     * Updates the specific nominee's is_winner flag to true.
     */
    public function declareWinner(string $categoryId, string $nomineeId, string $action = 'declare'): void
    {
        DB::transaction(function () use ($categoryId, $nomineeId, $action) {

            $category = AwardCategory::findOrFail($categoryId);

            $nominee = AwardNominee::with([
                'reference',
                'reference.translations',
            ])
                ->where('id', $nomineeId)
                ->where('category_id', $categoryId)
                ->firstOrFail();

            // REMOVE WINNER
            if ($action === 'remove') {
                $nominee->update(['is_winner' => false]);

                DB::table('award_winner_histories')
                    ->where('nominee_id', $nomineeId)
                    ->whereNull('removed_at')
                    ->update(['removed_at' => now()]);

                return;
            }

            // DECLARE WINNER

            $currentWinner = AwardNominee::where('category_id', $categoryId)
                ->where('is_winner', true)
                ->first();
            if ($currentWinner && $currentWinner->id === $nomineeId) {
                // Same winner already declared → DO NOTHING
                return;
            }

            // Reset old winners
            AwardNominee::where('category_id', $categoryId)
                ->where('is_winner', true)
                ->update(['is_winner' => false]);

            // Set new winner
            $nominee->update(['is_winner' => true]);

            // INSERT HISTORY SNAPSHOT
            DB::table('award_winner_histories')->insert([
                'id' => (string) Str::uuid(),

                'category_id' => $category->id,
                'category_name' => $category->name,
                'module_type' => $category->module_type,

                'nominee_id' => $nominee->id,
                'nominee_title' => $nominee->display_data['title'] ?? 'N/A',

                'reference_type' => $nominee->reference_type,
                'reference_id' => $nominee->reference_id,

                'declared_at' => now(),
                'declared_by' => auth('sanctum')->user()->id ?? null,

                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
    }
}
