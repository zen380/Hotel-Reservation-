<?php
/** Public review identity only. Stored account names remain unchanged. */
function publicReviewIdentity(?string $name): array {
    $parts = preg_split('/[\s\p{Z}]+/u', $name ?? '', -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $firstName = $parts[0] ?? 'Guest';
    // The account stores a full name, without separate given/family-name fields.
    // Show the first name and only the initial of everything after it.
    $familyInitial = isset($parts[1]) ? mb_strtoupper(mb_substr($parts[1], 0, 1, 'UTF-8'), 'UTF-8') : '';
    return [
        'name' => $firstName . ($familyInitial !== '' ? ' ' . $familyInitial . '****' : ''),
        'initials' => mb_strtoupper(mb_substr($firstName, 0, 1, 'UTF-8'), 'UTF-8') . $familyInitial,
    ];
}
