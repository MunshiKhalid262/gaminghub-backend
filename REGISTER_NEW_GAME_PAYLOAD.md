# Register New Game API - Sample Testing Payload

## Endpoint
```
POST /api/v1/app/games/register-new-game
```

## Headers
```
Authorization: Bearer {user_token}
Content-Type: multipart/form-data
Accept-Language: en (optional, for translations)
```

## Sample Payload (Multipart Form Data)

### Required Fields Only (Minimal)
```json
{
  "title": "My Awesome Game"
}
```

### Full Payload Example

**Note:** Since this endpoint accepts file uploads (images), use `multipart/form-data` format, not `application/json`.

#### Form Data Fields:

```
title: "Epic Adventure Quest"
tagline: "Embark on an epic journey through mystical lands"
description: "A thrilling RPG adventure where you explore vast worlds, battle fierce monsters, and uncover ancient secrets."
release_date: "2025-12-31"
developer: "Indie Game Studio"
download_link: "https://example.com/game/download"
website_link: "https://example.com/game"
age_rating: "12+"
in_app_purchases: "$0.99 - $49.99"
size: "2.5GB"
user_created_games_trailer_url: "https://www.youtube.com/watch?v=example"
user_created_games_support_contact_email: "support@example.com"
user_created_games_anti_cheat_notes: "Uses EasyAntiCheat for fair gameplay"
user_created_games_legal_rights_confirmation: true
user_created_games_category: "Action RPG"
genres[0]: "uuid-of-genre-1"
genres[1]: "uuid-of-genre-2"
networks[0]: "uuid-of-network-1"
platforms[0][id]: "uuid-of-platform-1"
platforms[0][url]: "https://store.example.com/game"
platforms[1][id]: "uuid-of-platform-2"
platforms[1][url]: "https://another-store.example.com/game"
socials[0][name]: "Twitter"
socials[0][url]: "https://twitter.com/game"
socials[1][name]: "Discord"
socials[1][url]: "https://discord.gg/game"
tags[0]: "action"
tags[1]: "rpg"
tags[2]: "adventure"
tags[3]: "multiplayer"
images[0][file]: (binary file - game screenshot)
images[0][is_primary]: true
images[1][file]: (binary file - another screenshot)
images[1][is_primary]: false
```

## cURL Example

```bash
curl -X POST "https://your-domain.com/api/v1/app/games/register-new-game" \
  -H "Authorization: Bearer YOUR_USER_TOKEN" \
  -H "Accept-Language: en" \
  -F "title=Epic Adventure Quest" \
  -F "tagline=Embark on an epic journey through mystical lands" \
  -F "description=A thrilling RPG adventure where you explore vast worlds, battle fierce monsters, and uncover ancient secrets." \
  -F "release_date=2025-12-31" \
  -F "developer=Indie Game Studio" \
  -F "download_link=https://example.com/game/download" \
  -F "website_link=https://example.com/game" \
  -F "age_rating=12+" \
  -F "in_app_purchases=$0.99 - $49.99" \
  -F "size=2.5GB" \
  -F "user_created_games_trailer_url=https://www.youtube.com/watch?v=example" \
  -F "user_created_games_support_contact_email=support@example.com" \
  -F "user_created_games_anti_cheat_notes=Uses EasyAntiCheat for fair gameplay" \
  -F "user_created_games_legal_rights_confirmation=true" \
  -F "user_created_games_category=Action RPG" \
  -F "genres[0]=uuid-of-genre-1" \
  -F "genres[1]=uuid-of-genre-2" \
  -F "networks[0]=uuid-of-network-1" \
  -F "platforms[0][id]=uuid-of-platform-1" \
  -F "platforms[0][url]=https://store.example.com/game" \
  -F "platforms[1][id]=uuid-of-platform-2" \
  -F "platforms[1][url]=https://another-store.example.com/game" \
  -F "socials[0][name]=Twitter" \
  -F "socials[0][url]=https://twitter.com/game" \
  -F "socials[1][name]=Discord" \
  -F "socials[1][url]=https://discord.gg/game" \
  -F "tags[0]=action" \
  -F "tags[1]=rpg" \
  -F "tags[2]=adventure" \
  -F "tags[3]=multiplayer" \
  -F "images[0][file]=@/path/to/screenshot1.png" \
  -F "images[0][is_primary]=true" \
  -F "images[1][file]=@/path/to/screenshot2.jpg" \
  -F "images[1][is_primary]=false"
```

## Postman/Insomnia Example

### Body Type: form-data

| Key | Type | Value |
|-----|------|-------|
| title | Text | Epic Adventure Quest |
| tagline | Text | Embark on an epic journey through mystical lands |
| description | Text | A thrilling RPG adventure... |
| release_date | Text | 2025-12-31 |
| developer | Text | Indie Game Studio |
| download_link | Text | https://example.com/game/download |
| website_link | Text | https://example.com/game |
| age_rating | Text | 12+ |
| in_app_purchases | Text | $0.99 - $49.99 |
| size | Text | 2.5GB |
| user_created_games_trailer_url | Text | https://www.youtube.com/watch?v=example |
| user_created_games_support_contact_email | Text | support@example.com |
| user_created_games_anti_cheat_notes | Text | Uses EasyAntiCheat for fair gameplay |
| user_created_games_legal_rights_confirmation | Text | true |
| user_created_games_category | Text | Action RPG |
| genres[0] | Text | {uuid-of-genre-1} |
| genres[1] | Text | {uuid-of-genre-2} |
| networks[0] | Text | {uuid-of-network-1} |
| platforms[0][id] | Text | {uuid-of-platform-1} |
| platforms[0][url] | Text | https://store.example.com/game |
| platforms[1][id] | Text | {uuid-of-platform-2} |
| platforms[1][url] | Text | https://another-store.example.com/game |
| socials[0][name] | Text | Twitter |
| socials[0][url] | Text | https://twitter.com/game |
| socials[1][name] | Text | Discord |
| socials[1][url] | Text | https://discord.gg/game |
| tags[0] | Text | action |
| tags[1] | Text | rpg |
| tags[2] | Text | adventure |
| tags[3] | Text | multiplayer |
| images[0][file] | File | screenshot1.png |
| images[0][is_primary] | Text | true |
| images[1][file] | File | screenshot2.jpg |
| images[1][is_primary] | Text | false |

## JavaScript/Fetch Example

```javascript
const formData = new FormData();

// Required
formData.append('title', 'Epic Adventure Quest');

// Optional fields
formData.append('tagline', 'Embark on an epic journey through mystical lands');
formData.append('description', 'A thrilling RPG adventure...');
formData.append('release_date', '2025-12-31');
formData.append('developer', 'Indie Game Studio');
formData.append('download_link', 'https://example.com/game/download');
formData.append('website_link', 'https://example.com/game');
formData.append('age_rating', '12+');
formData.append('in_app_purchases', '$0.99 - $49.99');
formData.append('size', '2.5GB');

// User Created Games Fields
formData.append('user_created_games_trailer_url', 'https://www.youtube.com/watch?v=example');
formData.append('user_created_games_support_contact_email', 'support@example.com');
formData.append('user_created_games_anti_cheat_notes', 'Uses EasyAntiCheat for fair gameplay');
formData.append('user_created_games_legal_rights_confirmation', 'true');
formData.append('user_created_games_category', 'Action RPG');

// Genres (UUIDs from genres table)
formData.append('genres[0]', 'uuid-of-genre-1');
formData.append('genres[1]', 'uuid-of-genre-2');

// Networks (UUIDs from networks table)
formData.append('networks[0]', 'uuid-of-network-1');

// Platforms (with optional URLs)
formData.append('platforms[0][id]', 'uuid-of-platform-1');
formData.append('platforms[0][url]', 'https://store.example.com/game');
formData.append('platforms[1][id]', 'uuid-of-platform-2');
formData.append('platforms[1][url]', 'https://another-store.example.com/game');

// Social Links
formData.append('socials[0][name]', 'Twitter');
formData.append('socials[0][url]', 'https://twitter.com/game');
formData.append('socials[1][name]', 'Discord');
formData.append('socials[1][url]', 'https://discord.gg/game');

// Tags (strings - will be created if not exists)
formData.append('tags[0]', 'action');
formData.append('tags[1]', 'rpg');
formData.append('tags[2]', 'adventure');
formData.append('tags[3]', 'multiplayer');

// Images (File objects)
const image1 = document.querySelector('#image1').files[0]; // or from File input
const image2 = document.querySelector('#image2').files[0];
formData.append('images[0][file]', image1);
formData.append('images[0][is_primary]', 'true');
formData.append('images[1][file]', image2);
formData.append('images[1][is_primary]', 'false');

// Send request
fetch('/api/v1/app/games/register-new-game', {
  method: 'POST',
  headers: {
    'Authorization': 'Bearer YOUR_USER_TOKEN',
    'Accept-Language': 'en'
  },
  body: formData
})
.then(response => response.json())
.then(data => console.log(data))
.catch(error => console.error('Error:', error));
```

## PHP/Laravel Testing Example

```php
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

$response = $this->actingAs($user, 'sanctum')
    ->postJson('/api/v1/app/games/register-new-game', [
        'title' => 'Epic Adventure Quest',
        'tagline' => 'Embark on an epic journey',
        'description' => 'A thrilling RPG adventure...',
        'release_date' => '2025-12-31',
        'developer' => 'Indie Game Studio',
        'download_link' => 'https://example.com/game/download',
        'website_link' => 'https://example.com/game',
        'age_rating' => '12+',
        'in_app_purchases' => '$0.99 - $49.99',
        'size' => '2.5GB',
        'user_created_games_trailer_url' => 'https://www.youtube.com/watch?v=example',
        'user_created_games_support_contact_email' => 'support@example.com',
        'user_created_games_anti_cheat_notes' => 'Uses EasyAntiCheat',
        'user_created_games_legal_rights_confirmation' => true,
        'user_created_games_category' => 'Action RPG',
        'genres' => [$genre1Id, $genre2Id],
        'networks' => [$networkId],
        'platforms' => [
            ['id' => $platform1Id, 'url' => 'https://store.example.com/game'],
            ['id' => $platform2Id, 'url' => 'https://another-store.example.com/game'],
        ],
        'socials' => [
            ['name' => 'Twitter', 'url' => 'https://twitter.com/game'],
            ['name' => 'Discord', 'url' => 'https://discord.gg/game'],
        ],
        'tags' => ['action', 'rpg', 'adventure', 'multiplayer'],
        'images' => [
            [
                'file' => UploadedFile::fake()->image('screenshot1.png'),
                'is_primary' => true,
            ],
            [
                'file' => UploadedFile::fake()->image('screenshot2.jpg'),
                'is_primary' => false,
            ],
        ],
    ]);
```

## Field Validation Rules Summary

- **title**: Required, string, max 255 chars, must be unique
- **tagline**: Optional, string
- **description**: Optional, string
- **release_date**: Optional, date format (YYYY-MM-DD)
- **developer**: Optional, string
- **download_link**: Optional, string
- **website_link**: Optional, string
- **age_rating**: Optional, string, max 20 chars
- **in_app_purchases**: Optional, string, max 50 chars
- **size**: Optional, string, max 50 chars
- **user_created_games_trailer_url**: Optional, valid URL
- **user_created_games_support_contact_email**: Optional, valid email
- **user_created_games_anti_cheat_notes**: Optional, string
- **user_created_games_legal_rights_confirmation**: Optional, boolean
- **user_created_games_category**: Optional, string, max 255 chars
- **images**: Optional array, each with:
  - `file`: Required if images array exists, must be image file, max 10MB
  - `is_primary`: Optional boolean
- **genres**: Optional array of UUIDs, must exist in genres table
- **networks**: Optional array of UUIDs, must exist in networks table
- **platforms**: Optional array, each with:
  - `id`: Required if platforms array exists, UUID, must exist in platforms table
  - `url`: Optional, valid URL
- **socials**: Optional array, each with:
  - `name`: Required if socials array exists, string, max 255 chars
  - `url`: Optional, valid URL
- **tags**: Optional array of strings (tag names), max 255 chars each

## Expected Response

### Success (201 Created)
```json
{
  "success": true,
  "message": "Game registered successfully. Awaiting admin approval.",
  "data": {
    "id": "uuid",
    "title": "Epic Adventure Quest",
    "status_id": "approval-required-status-uuid",
    "user_created_games_submitted_date": "2025-11-27",
    "user_created_games_request_status": "pending_review",
    // ... other game fields
  }
}
```

### Error (422 Validation Error)
```json
{
  "success": false,
  "message": "Validation failed",
  "errors": {
    "title": ["The title field is required."],
    "title": ["The title has already been taken."]
  }
}
```

