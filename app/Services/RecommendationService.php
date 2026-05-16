<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\App;
use InvalidArgumentException;

class RecommendationService
{
    protected array $config;
    protected array $weights;
    protected bool $tagsAreTranslatable;
    protected bool $debug;

    public function __construct()
    {
        $this->config = config('recommendations.modules');
        $this->weights = config('recommendations.weights');
        $this->tagsAreTranslatable = config('recommendations.tags_are_translatable');
        $this->debug = config('app.debug') && env('RECOMMENDATION_DEBUG', false);
    }

    /**
     * Applies recommendation scoring and ordering to a query builder instance.
     *
     * @param Builder $query The initial Eloquent query builder.
     * @param string $module The key of the module from the recommendations config file (e.g., 'games').
     * @param array $userTags An array of tag strings selected by the user.
     * @return Builder The modified query builder with scoring and ordering.
     */
    public function apply(Builder $query, string $module, array $userTags): Builder
    {
        // 1. Validate inputs
        if (empty($userTags)) {
            return $query; // No tags, no recommendations, return original query.
        }

        $moduleConfig = $this->getModuleConfig($module);
        $model = new $moduleConfig['model'];
        $table = $model->getTable();
        $primaryKey = $model->getKeyName();
        $tagCount = count($userTags);

        // 2. Build the components of the relevance score calculation
        $tagScore = $this->buildTagScoreSql($table, $primaryKey, $userTags, $moduleConfig);
        $tagScoreSql = $tagScore['sql'];
        $tagBindings = $tagScore['bindings'];
        $relationScore = $this->buildRelationScoreSql($moduleConfig, $userTags);
        $relationScoreSql = $relationScore['sql'];
        $relationBindings = $relationScore['bindings'];
        $textScore = $this->buildTextScoreSql($table, $moduleConfig, $userTags);
        $textScoreSql = $textScore['sql'];
        $textBindings = $textScore['bindings'];
        $popularityScoreSql = $this->buildPopularityScoreSql($table, $moduleConfig);

        // 3. Combine scores using configured weights into a final relevance score
        $relevanceScoreSql = "
            (COALESCE(({$tagScoreSql}), 0) * {$this->weights['tag']}) +
            (COALESCE(({$relationScoreSql}), 0) * {$this->weights['relation']}) +
            (COALESCE(({$textScoreSql}), 0) * {$this->weights['text']}) +
            (COALESCE(({$popularityScoreSql}), 0) * {$this->weights['popularity']})
        ";

        // 4. Build the match percentage calculation
        $placeholders = implode(',', array_fill(0, $tagCount, '?'));
        $matchPercentageSql = "((
            SELECT COUNT(DISTINCT tags.id)
            FROM tag_mappings
            INNER JOIN tags ON tags.id = tag_mappings.tag_id
            WHERE tag_mappings.taggable_type = ?
              AND tag_mappings.taggable_id = {$table}.{$primaryKey}
              AND tags.name IN ({$placeholders})
        ) / {$tagCount} * 100)";
        $matchBindings = array_merge([$moduleConfig['model']], $userTags);

        // 5. Build the initial filtering clause to ensure performance.
        // This clause filters out items that have NO matches at all, preventing
        // the heavy scoring logic from running on the entire table.
        $this->applyRelevanceFilter($query, $table, $primaryKey, $moduleConfig, $userTags);

        // 6. Add the calculated score and percentage to the select statement
        $query->select("{$table}.*")
            ->selectRaw("({$relevanceScoreSql}) as relevance_score", array_merge($tagBindings, $relationBindings, $textBindings))
            ->selectRaw("({$matchPercentageSql}) as match_percentage", $matchBindings);

        // 7. Order the results by the new relevance score.
        // We also order by the primary key as a final tie-breaker for consistent pagination.
        $query->orderByDesc('relevance_score')->orderByDesc("{$table}.created_at");

        $sql = $query->toSql();
        $bindings = $query->getBindings();

        // Replace ? placeholders with actual values safely
        foreach ($bindings as $binding) {
            $value = is_numeric($binding) ? $binding : "'{$binding}'";
            $sql = preg_replace('/\?/', $value, $sql, 1);
        }


        $this->debugLog("apply(): Final SQL and Bindings", [
            'sql' => $sql,
            'data' => [
                'bindings' => $bindings,
                'module' => $module,
                'userTags' => $userTags,
            ],
        ]);
        $result = $query->get();

        if ($this->debug) {
            $topRecords = $result->take(15);
            \Log::info("[RecommendationService] Top 15 ranked results", [
                'TID' => request()->header('X-Request-ID') ?? uniqid('TID_', true),
                'data' => $topRecords->map(fn($r) => [
                    'id' => $r->id,
                    'name' => $r->name ?? null,
                    'relevance' => $r->relevance_score ?? null,
                    'tag' => $r->tag_score ?? null,
                    'relation' => $r->relation_score ?? null,
                    'text' => $r->text_score ?? null,
                    'popularity' => $r->popularity_score ?? null,
                ]),
            ]);
        }

        return $query;
    }

    private function debugLog(string $message, array $context = []): void
    {
        if (!$this->debug) {
            return;
        }

        $context = array_merge([
            'TID' => request()->header('X-Request-ID') ?? uniqid('TID_', true),
            'data' => null,
            'extra' => null,
            'sql' => null,
            'error' => null,
            'exception' => null,
        ], $context);

        \Log::debug("[RecommendationService] {$message}", $context);
    }


    /**
     * Retrieves and validates the configuration for a given module.
     */
    private function getModuleConfig(string $module): array
    {
        if (!isset($this->config[$module])) {
            throw new InvalidArgumentException("Recommendation module '{$module}' is not configured.");
        }
        return $this->config[$module];
    }

    /**
     * Constructs the SQL for calculating the direct tag match score.
     * This is the highest priority score component.
     */
    private function buildTagScoreSql(string $table, string $primaryKey, array $userTags, array $moduleConfig): array
    {
        $taggableType = $moduleConfig['model'];
        $placeholders = implode(',', array_fill(0, count($userTags), '?'));

        $sql = "(SELECT COUNT(DISTINCT tags.id)
                FROM tag_mappings
                INNER JOIN tags ON tags.id = tag_mappings.tag_id
                WHERE tag_mappings.taggable_type = ?
                AND tag_mappings.taggable_id = {$table}.{$primaryKey}
                AND tags.name IN ($placeholders))";

        $bindings = array_merge([$taggableType], $userTags);

        return ['sql' => $sql, 'bindings' => $bindings];
    }

    /**
     * Constructs the SQL for calculating the score from keyword matches in related models.
     * Handles HasOne, HasMany, BelongsTo, and BelongsToMany relations.
     */
    private function buildRelationScoreSql(array $moduleConfig, array $userTags): array
    {
        $scoreParts = [];
        $bindings = [];

        if (empty($moduleConfig['relations'])) {
            return ['sql' => '0', 'bindings' => []];
        }

        foreach ($moduleConfig['relations'] as $relationName => $field) {
            $modelInstance = new $moduleConfig['model'];
            $relation = $modelInstance->$relationName();

            $relatedTable = $relation->getRelated()->getTable();
            $relatedKey = $relation->getRelated()->getKeyName();

            $caseStatements = [];
            foreach ($userTags as $tag) {
                $caseStatements[] = "`{$relatedTable}`.`{$field}` LIKE ?";
                $bindings[] = "%{$tag}%";
            }
            $caseSql = implode(' OR ', $caseStatements);

            if ($relation instanceof \Illuminate\Database\Eloquent\Relations\BelongsToMany) {
                $pivotTable = $relation->getTable();
                $foreignPivotKey = $relation->getQualifiedForeignPivotKeyName();
                $relatedPivotKey = $relation->getQualifiedRelatedPivotKeyName();

                $scoreParts[] = "EXISTS (
                SELECT 1 FROM `{$pivotTable}`
                INNER JOIN `{$relatedTable}` 
                    ON `{$relatedTable}`.`{$relatedKey}` = {$relatedPivotKey}
                WHERE {$foreignPivotKey} = {$modelInstance->getTable()}.{$modelInstance->getKeyName()}
                  AND ({$caseSql})
            )";
            } elseif ($relation instanceof \Illuminate\Database\Eloquent\Relations\BelongsTo) {
                $foreignKey = $relation->getQualifiedForeignKeyName();

                $scoreParts[] = "EXISTS (
                SELECT 1 FROM `{$relatedTable}`
                WHERE `{$relatedTable}`.`{$relatedKey}` = {$foreignKey}
                  AND ({$caseSql})
            )";
            } elseif (
                $relation instanceof \Illuminate\Database\Eloquent\Relations\HasOne ||
                $relation instanceof \Illuminate\Database\Eloquent\Relations\HasMany
            ) {
                $foreignKey = $relation->getQualifiedForeignKeyName();
                $localKey = $relation->getQualifiedParentKeyName();

                $scoreParts[] = "EXISTS (
                SELECT 1 FROM `{$relatedTable}`
                WHERE {$foreignKey} = {$localKey}
                  AND ({$caseSql})
            )";
            } else {
                continue;
            }
        }

        return [
            'sql' => !empty($scoreParts) ? implode(' + ', $scoreParts) : '0',
            'bindings' => $bindings,
        ];
    }




    /**
     * Constructs the SQL for calculating the score from keyword matches in the model's text fields.
     */
    private function buildTextScoreSql(string $table, array $moduleConfig, array $userTags): array
    {
        \Log::debug("[RecommendationService] buildTextScoreSql(): Entering", [
            "extra" => [
                'table' => $table,
                'moduleConfig_keys' => array_keys($moduleConfig),
                'userTags' => $userTags,
            ]
        ]);

        $scoreParts = [];
        $bindings = [];

        $textFields = $moduleConfig['text_fields'] ?? [];
        if (!is_array($textFields) || empty($textFields)) {
            \Log::debug("[RecommendationService] buildTextScoreSql(): No text_fields defined or empty.");
            return ['sql' => "0", 'bindings' => []];
        }

        try {
            $modelInstance = new $moduleConfig['model'];
        } catch (\Throwable $e) {
            \Log::error("[RecommendationService] buildTextScoreSql(): Failed to instantiate model", [
                'model' => $moduleConfig['model'],
                'exception' => $e->getMessage(),
            ]);
            return ['sql' => "0", 'bindings' => []];
        }

        $translatableFields = property_exists($modelInstance, 'translatable') ? $modelInstance->translatable : [];
        if (!is_array($translatableFields)) {
            $translatableFields = [];
        }
        $currentLocale = App::getLocale();

        $directFields = array_diff($textFields, $translatableFields);
        $fieldsToTranslate = array_intersect($textFields, $translatableFields);

        \Log::debug("[RecommendationService] buildTextScoreSql(): Fields separated", [
            'directFields' => $directFields,
            'fieldsToTranslate' => $fieldsToTranslate,
            'translatableFields' => $translatableFields
        ]);

        // Direct fields
        foreach ($directFields as $field) {
            $cases = [];
            foreach ($userTags as $tag) {
                $cases[] = "WHEN `{$table}`.`{$field}` LIKE ? THEN 1";
                $bindings[] = "%{$tag}%";
            }
            if (!empty($cases)) {
                $scoreParts[] = "(CASE " . implode(" ", $cases) . " ELSE 0 END)";
            }
        }

        // Translatable fields
        if (!empty($fieldsToTranslate)) {
            $cases = [];
            foreach ($fieldsToTranslate as $field) {
                foreach ($userTags as $tag) {
                    $cases[] = "translations.field = '{$field}' AND translations.value LIKE ?";
                    $bindings[] = "%{$tag}%";
                }
            }

            if (!empty($cases)) {
                $scoreParts[] = "(
                SELECT 1 FROM translations
                WHERE translations.translatable_id = `{$table}`.id
                  AND translations.locale = '{$currentLocale}'
                  AND (" . implode(" OR ", $cases) . ")
                LIMIT 1
            )";
            }
        }

        $finalSql = !empty($scoreParts) ? implode(' + ', $scoreParts) : "0";

        \Log::debug("[RecommendationService] buildTextScoreSql(): Generated SQL", [
            'sql' => $finalSql,
            'bindings' => $bindings
        ]);

        // Add bindings to the query when you call selectRaw
        $this->currentBindings = $bindings;

        return ['sql' => $finalSql, 'bindings' => $bindings];
    }


    /**
     * Constructs the SQL for the popularity score.
     * This is a simple value retrieval used as a tie-breaker.
     * Supports multiple numeric fields and safely falls back to 0 if missing.
     */
    private function buildPopularityScoreSql(string $table, array $moduleConfig): string
    {
        $fields = $moduleConfig['popularity_fields'] ?? [];

        if (empty($fields)) {
            return "0";
        }

        $builder = DB::getSchemaBuilder();
        $validFields = [];

        foreach ($fields as $field) {
            try {
                if ($builder->hasColumn($table, $field)) {
                    $validFields[] = $field;
                }
            } catch (\Throwable $e) {
                continue;
            }
        }

        if (empty($validFields)) {
            return "0";
        }

        $normalizedScores = [];
        foreach ($validFields as $field) {
            $normalizedScores[] = "(COALESCE(`{$table}`.`{$field}`, 0) / NULLIF((SELECT MAX(`{$field}`) FROM `{$table}`), 0)) * 100";
        }

        // Average if multiple fields, else return single
        if (count($normalizedScores) > 1) {
            return "(" . implode(' + ', $normalizedScores) . ") / " . count($normalizedScores);
        }

        return $normalizedScores[0];
    }


    /**
     * Adds a top-level WHERE clause to the query.
     * This is a critical performance optimization that filters the dataset down
     * to only relevant items before the complex scoring is calculated.
     */
    private function applyRelevanceFilter(Builder $query, string $table, string $primaryKey, array $moduleConfig, array $userTags): void
    {
        $modelClass = str_replace('\\', '\\\\', $moduleConfig['model']);
        $taggableType = $moduleConfig['model'];

        $query->where(function (Builder $q) use ($table, $primaryKey, $taggableType, $moduleConfig, $userTags) {
            // 1. Has at least one direct tag match
            $q->orWhereExists(function ($subQuery) use ($table, $primaryKey, $taggableType, $userTags) {
                $subQuery->selectRaw(1)
                    ->from('tag_mappings')
                    ->join('tags', 'tags.id', '=', 'tag_mappings.tag_id')
                    ->where('tag_mappings.taggable_type', $taggableType)
                    ->whereColumn('tag_mappings.taggable_id', "{$table}.{$primaryKey}")
                    ->whereIn('tags.name', $userTags);
            });

            // 2. Or has at least one keyword match in text fields
            if (!empty($moduleConfig['text_fields'])) {
                foreach ($moduleConfig['text_fields'] as $field) {
                    foreach ($userTags as $tag) {
                        $q->orWhere("{$table}.{$field}", 'LIKE', "%{$tag}%");
                    }
                }
            }

            // 3. Or has at least one keyword match in relational fields
            if (!empty($moduleConfig['relations'])) {
                foreach ($moduleConfig['relations'] as $relationName => $field) {
                    $q->orWhereHas($relationName, function (Builder $relationQuery) use ($field, $userTags) {
                        $relationQuery->where(function (Builder $nested) use ($field, $userTags) {
                            foreach ($userTags as $tag) {
                                $nested->orWhere($field, 'LIKE', "%{$tag}%");
                            }
                        });
                    });
                }
            }
        });
    }
}
