<?php
/**
 * Shape templates and idea generation.
 * Port of the LLM-driven generation — deterministic templates that produce
 * shape ideas for any area, mimicking what the LLM backend would return.
 */

/**
 * Generate shape ideas for a given area.
 * Returns array of ShapeIdea objects.
 */
function generate_shape_ideas(float $lng, float $lat, string $areaName, int $count = 3): array {
    $templates = shape_templates();
    shuffle($templates);
    $selected = array_slice($templates, 0, $count);
    
    $ideas = [];
    foreach ($selected as $tpl) {
        $ideas[] = [
            'name' => $tpl['name'],
            'description' => $tpl['description'],
            'emoji' => $tpl['emoji'],
            'estimated_distance_km' => $tpl['distance'],
            'difficulty' => $tpl['difficulty'],
            'shape_key' => $tpl['shape_key'],
            'target_area' => $areaName,
        ];
    }
    return $ideas;
}

/**
 * Map a free-text description to a shape key.
 * This is the "LLM-lite" — keyword matching against known shapes.
 */
function description_to_shape_key(string $desc): string {
    $desc = strtolower($desc);
    
    $map = [
        'heart' => ['heart', 'love', 'valentine', 'romance'],
        'star' => ['star', 'stars', 'stellar', 'shine'],
        'circle' => ['circle', 'round', 'loop', 'ring', 'oval'],
        'letter-m' => ['letter m', 'm shape', 'mountain', 'mountains'],
        'cat' => ['cat', 'kitty', 'feline', 'kitten', 'animal'],
        'spiral' => ['spiral', 'swirl', 'curl', 'vortex'],
    ];
    
    foreach ($map as $key => $keywords) {
        foreach ($keywords as $kw) {
            if (str_contains($desc, $kw)) return $key;
        }
    }
    
    // Default: pick a pseudo-random one based on desc length
    $defaults = ['heart', 'star', 'circle', 'letter-m', 'cat', 'spiral'];
    return $defaults[crc32($desc) % count($defaults)];
}

/**
 * Get a human-readable name for a shape key.
 */
function shape_key_to_name(string $key): string {
    return [
        'heart' => 'Heart Shape',
        'star' => 'Star Pattern',
        'circle' => 'Circle Loop',
        'letter-m' => 'Letter M',
        'cat' => 'Cat Silhouette',
        'spiral' => 'Spiral Path',
    ][$key] ?? 'Custom Shape';
}

/**
 * Get a description for a shape key.
 */
function shape_key_to_description(string $key): string {
    return [
        'heart' => 'A romantic heart shape traced through the streets',
        'star' => 'A five-pointed star pattern with sharp turns',
        'circle' => 'A clean circular loop — perfect for intervals',
        'letter-m' => 'The letter M drawn across the neighborhood',
        'cat' => 'A playful cat silhouette with pointy ears',
        'spiral' => 'An inward-spiraling path that tightens to a center',
    ][$key] ?? 'A custom shape crafted from your description';
}

function shape_key_to_emoji(string $key): string {
    return [
        'heart' => '💖',
        'star' => '⭐',
        'circle' => '⭕',
        'letter-m' => '🔤',
        'cat' => '🐱',
        'spiral' => '🌀',
    ][$key] ?? '👻';
}

/**
 * Full template library.
 */
function shape_templates(): array {
    return [
        ['name' => 'Heart of the City', 'description' => 'A romantic heart traced through the neighborhood', 'emoji' => '💖', 'distance' => 5.2, 'difficulty' => 'moderate', 'shape_key' => 'heart'],
        ['name' => 'Star Runner', 'description' => 'A five-pointed star with sharp turns', 'emoji' => '⭐', 'distance' => 4.8, 'difficulty' => 'hard', 'shape_key' => 'star'],
        ['name' => 'Circle Loop', 'description' => 'A clean circular route — great for tempo runs', 'emoji' => '⭕', 'distance' => 3.5, 'difficulty' => 'easy', 'shape_key' => 'circle'],
        ['name' => 'Mountain Letter', 'description' => 'The letter M drawn across the hills', 'emoji' => '🔤', 'distance' => 6.1, 'difficulty' => 'moderate', 'shape_key' => 'letter-m'],
        ['name' => 'Cat Walker', 'description' => 'A playful cat silhouette with pointy ears', 'emoji' => '🐱', 'distance' => 5.5, 'difficulty' => 'moderate', 'shape_key' => 'cat'],
        ['name' => 'Spiral In', 'description' => 'An inward spiral tightening to a center point', 'emoji' => '🌀', 'distance' => 7.2, 'difficulty' => 'hard', 'shape_key' => 'spiral'],
    ];
}
