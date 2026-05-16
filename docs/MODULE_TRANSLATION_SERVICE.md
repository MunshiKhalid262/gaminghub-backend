# ModuleTranslationService – Re-usable Translation for All Modules

সব module (Blog, Tournament, Game, etc.) এর জন্য একটি common translation service।  
একটি `syncTranslations()` function দিয়ে create ও update দুটোই handle হয়।

---

## Usage

### Constructor Injection

```php
use App\Services\ModuleTranslationService;

public function __construct(
    protected ModuleTranslationService $moduleTranslationService,
) {}
```

---

## Main Method: `syncTranslations()`

```php
$this->moduleTranslationService->syncTranslations(
    $model,              // Blog|Tournament|Game|যেকোনো Translatable model
    $sourceFields,       // ['title'=>'...','description'=>'...']
    $targetLocales,      // ['en','es','ro','it']
    $originalFields,     // UPDATE এর জন্য। CREATE এ null
    $options             // optional
);
```

| Parameter | Description |
|-----------|-------------|
| `$model` | `translations()` morphOne আছে এমন যেকোনো model |
| `$sourceFields` | Field name => value |
| `$targetLocales` | সব locale সহ (source সহ) |
| `$originalFields` | Update এ আগের values। null = create (সব translate) |
| `$options` | `preserve_html`, `context`, `source_locale` |

---

## Examples

### Blog (Create)

```php
$this->moduleTranslationService->syncTranslations($blog, [
    'title' => $blog->title,
    'summary' => $blog->summary,
    'content' => $blog->content,
], ['en','es','ro','it'], null, [
    'preserve_html' => true,
    'context' => 'blog',
]);
```

### Blog (Update)

```php
$this->moduleTranslationService->syncTranslations($blog, [
    'title' => $data['title'],
    'summary' => $data['summary'],
    'content' => $data['content'],
], $publishLanguages, [
    'title' => $blog->title,
    'summary' => $blog->summary,
    'content' => $blog->content,
], [
    'preserve_html' => true,
    'context' => 'blog',
]);
```

### Tournament (Plain text, no HTML)

```php
$this->moduleTranslationService->syncTranslations($tournament, [
    'name' => $tournament->name,
    'tagline' => $tournament->tagline,
    'description' => $tournament->description,
], ['en','es','ro'], $originalFields, [
    'preserve_html' => false,
    'context' => 'tournament',
]);
```

### Game

```php
$this->moduleTranslationService->syncTranslations($game, [
    'name' => $game->name,
    'description' => $game->description,
], $locales, $originalFields ?? null, [
    'preserve_html' => false,
    'context' => 'game',
]);
```

---

## BlogTranslationService

Blog এর জন্য thin wrapper – `syncTranslations()` একই pattern follow করে:

```php
// Create
$this->blogTranslationService->syncTranslations($blog, $publishLanguages);

// Update
$this->blogTranslationService->syncTranslations($blog, $publishLanguages, $originalFields, $updatedFields);
```

---

## Requirements

- Model এ `translations()` morphOne (Translatable trait)
- OpenAI API key configured
- Translation model এর `literals` JSON: `{ "en": {...}, "es": {...} }`
