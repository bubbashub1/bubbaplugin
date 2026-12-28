<?php
declare(strict_types=1);

require __DIR__ . '/../api/site-settings-validation.php';

function assert_site_settings_test(bool $pass, string $name): void {
    if (!$pass) {
        fwrite(STDERR, "FAIL: " . $name . "\n");
        exit(1);
    }
    echo "PASS: " . $name . "\n";
}

$defaults = bh_site_manager_default_settings();
assert_site_settings_test(
    bh_site_manager_origin_matches_request('https://staging.example.test', 'https', 'staging.example.test'),
    'same HTTPS origin with default port accepted'
);
assert_site_settings_test(
    bh_site_manager_origin_matches_request('https://staging.example.test:443', 'https', 'staging.example.test'),
    'same HTTPS origin with explicit default port accepted'
);
assert_site_settings_test(
    !bh_site_manager_origin_matches_request('http://staging.example.test', 'https', 'staging.example.test'),
    'different origin scheme rejected'
);
assert_site_settings_test(
    !bh_site_manager_origin_matches_request('https://staging.example.test:8443', 'https', 'staging.example.test'),
    'different origin port rejected'
);
assert_site_settings_test(
    !bh_site_manager_origin_matches_request('https://other.example.test', 'https', 'staging.example.test'),
    'different origin host rejected'
);
assert_site_settings_test(
    !bh_site_manager_origin_matches_request('https://staging.example.test/admin', 'https', 'staging.example.test'),
    'Origin header containing a path rejected'
);
$valid = bh_site_manager_validate_settings($defaults);
assert_site_settings_test($valid['ok'] === true, 'default settings are valid');
assert_site_settings_test(($valid['settings'] ?? null) === $defaults, 'default settings are preserved');

$custom = $defaults;
$custom['primary'] = '#123ABC';
$custom['card_radius'] = 0;
$custom['button_radius'] = 12;
$custom['section_gap'] = 48;
$custom['homepage_sections']['ticker'] = false;
$custom['homepage_order'] = ['cta', 'regions', 'latest', 'quick_links', 'categories', 'ticker'];
$result = bh_site_manager_validate_settings($custom);
assert_site_settings_test($result['ok'] === true, 'valid custom design and homepage settings');
assert_site_settings_test($result['settings']['primary'] === '#123abc', 'colours are normalised to lowercase');
assert_site_settings_test($result['settings']['homepage_order'] === $custom['homepage_order'], 'custom homepage order is retained');
assert_site_settings_test($result['settings']['homepage_sections']['ticker'] === false, 'explicit hidden section is retained');

$partial = $defaults;
unset($partial['homepage_sections'], $partial['homepage_order']);
$result = bh_site_manager_validate_settings($partial);
assert_site_settings_test($result['ok'] === true, 'legacy settings without homepage controls remain valid');
assert_site_settings_test($result['settings']['homepage_sections'] === $defaults['homepage_sections'], 'omitted visibility uses safe defaults');
assert_site_settings_test($result['settings']['homepage_order'] === $defaults['homepage_order'], 'omitted order uses safe defaults');

$bad = $defaults;
$bad['primary'] = 'red';
assert_site_settings_test(!bh_site_manager_validate_settings($bad)['ok'], 'non-hex colour rejected');
$bad = $defaults;
$bad['accent'] = ['#ffffff'];
assert_site_settings_test(!bh_site_manager_validate_settings($bad)['ok'], 'non-string colour rejected');
$bad = $defaults;
$bad['heading_font'] = 'Comic Sans';
assert_site_settings_test(!bh_site_manager_validate_settings($bad)['ok'], 'unsupported heading font rejected');
$bad = $defaults;
$bad['body_font'] = ['Arial'];
assert_site_settings_test(!bh_site_manager_validate_settings($bad)['ok'], 'non-string body font rejected');
$bad = $defaults;
$bad['card_radius'] = 16.5;
assert_site_settings_test(!bh_site_manager_validate_settings($bad)['ok'], 'fractional radius rejected');
$bad = $defaults;
$bad['button_radius'] = true;
assert_site_settings_test(!bh_site_manager_validate_settings($bad)['ok'], 'boolean radius rejected');
$bad = $defaults;
$bad['section_gap'] = 999;
assert_site_settings_test(!bh_site_manager_validate_settings($bad)['ok'], 'unsupported section gap rejected');
$bad = $defaults;
$bad['unknown_token'] = '#ffffff';
assert_site_settings_test(!bh_site_manager_validate_settings($bad)['ok'], 'unknown top-level setting rejected');
$bad = $defaults;
$bad['homepage_sections']['unknown'] = true;
assert_site_settings_test(!bh_site_manager_validate_settings($bad)['ok'], 'unknown homepage section rejected');
$bad = $defaults;
$bad['homepage_sections']['ticker'] = 'false';
assert_site_settings_test(!bh_site_manager_validate_settings($bad)['ok'], 'non-boolean section visibility rejected');
$bad = $defaults;
$bad['homepage_sections'] = ['ticker', 'categories'];
assert_site_settings_test(!bh_site_manager_validate_settings($bad)['ok'], 'list-shaped section settings rejected');
$bad = $defaults;
$bad['homepage_order'] = ['ticker', 'categories', 'quick_links', 'latest', 'regions', 'regions'];
assert_site_settings_test(!bh_site_manager_validate_settings($bad)['ok'], 'duplicate homepage order key rejected');
$bad = $defaults;
$bad['homepage_order'] = ['ticker', 'categories'];
assert_site_settings_test(!bh_site_manager_validate_settings($bad)['ok'], 'incomplete homepage order rejected');
$bad = $defaults;
$bad['homepage_order'][0] = 'unknown';
assert_site_settings_test(!bh_site_manager_validate_settings($bad)['ok'], 'unknown homepage order key rejected');
$bad = $defaults;
$bad['homepage_order'] = ['ticker' => 'ticker', 'categories' => 'categories'];
assert_site_settings_test(!bh_site_manager_validate_settings($bad)['ok'], 'object-shaped homepage order rejected');
assert_site_settings_test(!bh_site_manager_validate_settings(null)['ok'], 'non-object settings payload rejected');
assert_site_settings_test(!bh_site_manager_validate_settings([])['ok'], 'empty settings object rejected');

echo "All Site Manager settings validation tests passed.\n";
