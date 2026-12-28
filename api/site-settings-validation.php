<?php
declare(strict_types=1);

/**
 * Pure validation for the native Site Manager settings payload.
 * No database, session, request globals or output side effects.
 */
function bh_site_manager_default_settings(): array {
    return [
        'primary' => '#416651',
        'accent' => '#3c8e96',
        'surface' => '#f4f8f7',
        'text' => '#17221c',
        'heading_font' => 'Quicksand',
        'body_font' => 'Quicksand',
        'card_radius' => 16,
        'button_radius' => 999,
        'section_gap' => 24,
        'homepage_sections' => [
            'ticker' => true,
            'categories' => true,
            'quick_links' => true,
            'latest' => true,
            'regions' => true,
            'cta' => true,
        ],
        'homepage_order' => ['ticker', 'categories', 'quick_links', 'latest', 'regions', 'cta'],
    ];
}

/**
 * Compare a browser Origin header with the current request origin, including
 * scheme and effective port. The request host must come from HTTP_HOST.
 */
function bh_site_manager_origin_matches_request(string $origin, string $requestScheme, string $requestHost): bool {
    $requestScheme = strtolower($requestScheme);
    if (!in_array($requestScheme, ['http', 'https'], true)) {
        return false;
    }

    $originParts = parse_url($origin);
    $requestParts = parse_url($requestScheme . '://' . $requestHost);
    if (!is_array($originParts) || !is_array($requestParts)) {
        return false;
    }
    if (isset($originParts['user']) || isset($originParts['pass']) || isset($originParts['query']) || isset($originParts['fragment'])) {
        return false;
    }
    if (isset($originParts['path']) && !in_array($originParts['path'], ['', '/'], true)) {
        return false;
    }

    $originScheme = strtolower((string) ($originParts['scheme'] ?? ''));
    $originHost = strtolower(rtrim((string) ($originParts['host'] ?? ''), '.'));
    $currentHost = strtolower(rtrim((string) ($requestParts['host'] ?? ''), '.'));
    if ($originScheme !== $requestScheme || $originHost === '' || $originHost !== $currentHost) {
        return false;
    }

    $defaultPort = $requestScheme === 'https' ? 443 : 80;
    $originPort = $originParts['port'] ?? $defaultPort;
    $requestPort = $requestParts['port'] ?? $defaultPort;
    return $originPort === $requestPort;
}

/**
 * @return array{ok:bool,settings?:array,error?:string}
 */
function bh_site_manager_validate_settings(mixed $input): array {
    $defaults = bh_site_manager_default_settings();
    if (!is_array($input) || array_is_list($input)) {
        return ['ok' => false, 'error' => 'Design settings must be an object.'];
    }

    $unknown = array_diff(array_keys($input), array_keys($defaults));
    if ($unknown !== []) {
        return ['ok' => false, 'error' => 'Design settings contain unsupported fields.'];
    }

    $settings = $defaults;
    foreach (['primary', 'accent', 'surface', 'text'] as $key) {
        $value = $input[$key] ?? null;
        if (!is_string($value) || !preg_match('/^#[0-9a-fA-F]{6}$/D', $value)) {
            return ['ok' => false, 'error' => 'Choose a valid six-digit colour for ' . $key . '.'];
        }
        $settings[$key] = strtolower($value);
    }

    $allowedFonts = ['Quicksand', 'Arial', 'Calibri', 'Georgia', 'Verdana'];
    foreach (['heading_font', 'body_font'] as $key) {
        $value = $input[$key] ?? null;
        if (!is_string($value) || !in_array($value, $allowedFonts, true)) {
            return ['ok' => false, 'error' => 'Choose a supported font.'];
        }
        $settings[$key] = $value;
    }

    $allowedNumbers = [
        'card_radius' => [0, 4, 8, 12, 16, 20, 24, 28],
        'button_radius' => [4, 8, 12, 16, 20, 999],
        'section_gap' => [8, 12, 16, 20, 24, 32, 40, 48],
    ];
    foreach ($allowedNumbers as $key => $allowed) {
        $raw = $input[$key] ?? null;
        if (is_int($raw)) {
            $value = $raw;
        } elseif (is_string($raw) && preg_match('/^(0|[1-9][0-9]*)$/D', $raw)) {
            $value = (int) $raw;
        } else {
            return ['ok' => false, 'error' => 'Choose an available ' . $key . ' value.'];
        }
        if (!in_array($value, $allowed, true)) {
            return ['ok' => false, 'error' => 'Choose an available ' . $key . ' value.'];
        }
        $settings[$key] = $value;
    }

    $sectionDefaults = $defaults['homepage_sections'];
    $sectionInput = $input['homepage_sections'] ?? [];
    if (!is_array($sectionInput) || ($sectionInput !== [] && array_is_list($sectionInput))) {
        return ['ok' => false, 'error' => 'Homepage section settings are invalid.'];
    }
    if (array_diff(array_keys($sectionInput), array_keys($sectionDefaults)) !== []) {
        return ['ok' => false, 'error' => 'Homepage section settings contain unsupported sections.'];
    }
    $settings['homepage_sections'] = [];
    foreach ($sectionDefaults as $key => $default) {
        $value = array_key_exists($key, $sectionInput) ? $sectionInput[$key] : $default;
        if (!is_bool($value)) {
            return ['ok' => false, 'error' => 'Choose whether each homepage section should be shown.'];
        }
        $settings['homepage_sections'][$key] = $value;
    }

    $orderDefaults = $defaults['homepage_order'];
    $orderInput = $input['homepage_order'] ?? $orderDefaults;
    if (!is_array($orderInput) || !array_is_list($orderInput) || count($orderInput) !== count($orderDefaults)) {
        return ['ok' => false, 'error' => 'Homepage section order is invalid.'];
    }
    foreach ($orderInput as $key) {
        if (!is_string($key) || !in_array($key, $orderDefaults, true)) {
            return ['ok' => false, 'error' => 'Homepage section order is invalid.'];
        }
    }
    if (count(array_unique($orderInput)) !== count($orderDefaults)) {
        return ['ok' => false, 'error' => 'Homepage section order is invalid.'];
    }
    $settings['homepage_order'] = $orderInput;

    return ['ok' => true, 'settings' => $settings];
}
