<?php
// admin/settings.php

declare(strict_types=1);

$pageTitle = admin_trans('nav_settings');

$pdo = db();

// ----------------------------
// Load current settings & data
// ----------------------------
$settings = load_settings();
$pages    = list_content('page');
$theme    = theme_config();
$defaultLocaleCode = default_locale();
$defaultLocaleLabel = (string) (site_locales()[$defaultLocaleCode] ?? $defaultLocaleCode);

$availableLayouts = $theme['layouts'] ?? [];
$availableHeaders = $theme['headers'] ?? [];
$availableFooters = $theme['footers'] ?? [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['settings_action'] ?? '') === 'mail_test') {
    require_capability('settings.manage');

    $recipient = trim((string) ($_POST['mail_test_recipient'] ?? ''));

    if (!validate_email($recipient)) {
        redirect_with_toast('settings', 'error', admin_trans('settings_mail_test_invalid'));
    }

    $sent = mail_send(
        $recipient,
        admin_trans('settings_mail_test_subject'),
        admin_trans('settings_mail_test_body', ['site' => (string) get_setting('site_title', 'Micro CMS')]),
        ['Content-Type: text/plain; charset=UTF-8']
    );

    if ($sent) {
        redirect_with_toast('settings', 'success', admin_trans('settings_mail_test_sent', ['email' => $recipient]));
    }

    $error = mail_last_error();

    redirect_with_toast('settings', 'error', admin_trans('settings_mail_test_failed', [
        'error' => $error !== '' ? $error : admin_trans('settings_mail_test_unknown_error'),
    ]));
}

// ----------------------------
// Define configurable fields
// ----------------------------
$settingFields = [
    'site_title' => [
        'type'    => 'text',
        'label'   => 'settings_site_title',
        'help'    => 'settings_site_title_help',
        'default' => 'My Site',
    ],
    'homepage_id' => [
        'type'    => 'select',
        'label'   => 'settings_homepage',
        'help'    => 'settings_homepage_help',
        'options' => array_combine(
            array_column($pages, 'id'),
            array_column($pages, 'title')
        ),
        'default' => $pages[0]['id'] ?? null,
    ],
    'locales' => [
        'type'    => 'textarea',
        'label'   => 'settings_locales',
        'help'    => 'settings_locales_help',
        'default' => locale_setting_entries($settings),
    ],
    'site_url' => [
        'type'    => 'text',
        'label'   => 'settings_site_url',
        'help'    => 'settings_site_url_help',
        'default' => '',
    ],
    'seo_title_suffix' => [
        'type'    => 'text',
        'label'   => 'settings_title_suffix',
        'help'    => 'settings_title_suffix_help',
        'default' => '',
    ],
    'default_og_image' => [
        'type'    => 'text',
        'label'   => 'settings_og_image',
        'help'    => 'settings_og_image_help',
        'default' => '',
    ],
    'twitter_site' => [
        'type'    => 'text',
        'label'   => 'settings_twitter',
        'help'    => 'settings_twitter_help',
        'default' => '',
    ],
    'theme_color' => [
        'type'    => 'text',
        'label'   => 'settings_theme_color',
        'help'    => 'settings_theme_color_help',
        'default' => '',
    ],
    'robots_extra' => [
        'type'    => 'textarea',
        'label'   => 'settings_robots_extra',
        'help'    => 'settings_robots_extra_help',
        'default' => '',
    ],
    'admin_default_language' => [
        'type'    => 'select',
        'label'   => 'settings_admin_language',
        'help'    => 'settings_admin_language_help',
        'options' => admin_languages(),
        'default' => 'en',
    ],
    'default_layout' => [
        'type'    => 'select',
        'label'   => 'settings_default_layout',
        'help'    => 'settings_default_layout_help',
        'options' => $availableLayouts,
        'default' => $settings['default_layout'] ?? $theme['defaults']['layout'],
    ],
    'default_header' => [
        'type'    => 'select',
        'label'   => 'settings_default_header',
        'help'    => 'settings_default_header_help',
        'options' => $availableHeaders,
        'default' => $settings['default_header'] ?? $theme['defaults']['header'],
    ],
    'default_footer' => [
        'type'    => 'select',
        'label'   => 'settings_default_footer',
        'help'    => 'settings_default_footer_help',
        'options' => $availableFooters,
        'default' => $settings['default_footer'] ?? $theme['defaults']['footer'],
    ],
    'logo' => [
        'type'    => 'text',
        'label'   => 'settings_logo',
        'help'    => 'settings_logo_help',
        'default' => '',
    ],
    'favicon' => [
        'type'    => 'text',
        'label'   => 'settings_favicon',
        'help'    => 'settings_favicon_help',
        'default' => '',
    ],
    'contact_email' => [
        'type'    => 'text',
        'label'   => 'settings_contact_email',
        'help'    => 'settings_contact_email_help',
        'default' => '',
    ],
    'site_description' => [
        'type'    => 'textarea',
        'label'   => 'settings_site_description',
        'help'    => 'settings_site_description_help',
        'default' => '',
    ],
    'business_phone' => [
        'type'    => 'text',
        'label'   => 'settings_business_phone',
        'help'    => 'settings_business_phone_help',
        'default' => '',
    ],
    'business_street' => [
        'type'    => 'text',
        'label'   => 'settings_business_street',
        'help'    => 'settings_business_street_help',
        'default' => '',
    ],
    'business_locality' => [
        'type'    => 'text',
        'label'   => 'settings_business_locality',
        'help'    => 'settings_business_locality_help',
        'default' => '',
    ],
    'business_region' => [
        'type'    => 'text',
        'label'   => 'settings_business_region',
        'help'    => 'settings_business_region_help',
        'default' => '',
    ],
    'business_postal_code' => [
        'type'    => 'text',
        'label'   => 'settings_business_postal_code',
        'help'    => 'settings_business_postal_code_help',
        'default' => '',
    ],
    'business_country' => [
        'type'    => 'text',
        'label'   => 'settings_business_country',
        'help'    => 'settings_business_country_help',
        'default' => '',
    ],
    'business_same_as' => [
        'type'    => 'textarea',
        'label'   => 'settings_business_same_as',
        'help'    => 'settings_business_same_as_help',
        'default' => '',
    ],
    'business_opening_hours' => [
        'type'    => 'textarea',
        'label'   => 'settings_business_opening_hours',
        'help'    => 'settings_business_opening_hours_help',
        'default' => '',
    ],
    'timezone' => [
        'type'    => 'text',
        'label'   => 'settings_timezone',
        'help'    => 'settings_timezone_help',
        'default' => 'Europe/Stockholm',
    ],
    'date_format' => [
        'type'    => 'text',
        'label'   => 'settings_date_format',
        'help'    => 'settings_date_format_help',
        'default' => 'F j, Y',
    ],
    'mail_transport' => [
        'type'    => 'select',
        'label'   => 'settings_mail_transport',
        'help'    => 'settings_mail_transport_help',
        'options' => [
            'mail' => admin_trans('settings_mail_transport_mail'),
            'smtp' => admin_trans('settings_mail_transport_smtp'),
        ],
        'default' => 'mail',
    ],
    'mail_host' => [
        'type'    => 'text',
        'label'   => 'settings_mail_host',
        'help'    => 'settings_mail_host_help',
        'default' => '',
    ],
    'mail_port' => [
        'type'    => 'number',
        'label'   => 'settings_mail_port',
        'help'    => 'settings_mail_port_help',
        'default' => 587,
        'min'     => 1,
        'max'     => 65535,
    ],
    'mail_encryption' => [
        'type'    => 'select',
        'label'   => 'settings_mail_encryption',
        'help'    => 'settings_mail_encryption_help',
        'options' => [
            'none'     => admin_trans('settings_mail_encryption_none'),
            'starttls' => admin_trans('settings_mail_encryption_starttls'),
            'tls'      => admin_trans('settings_mail_encryption_tls'),
        ],
        'default' => 'starttls',
    ],
    'mail_username' => [
        'type'    => 'text',
        'label'   => 'settings_mail_username',
        'help'    => 'settings_mail_username_help',
        'default' => '',
    ],
    'mail_password' => [
        'type'    => 'password',
        'label'   => 'settings_mail_password',
        'help'    => 'settings_mail_password_help',
        'default' => '',
    ],
    'mail_from_address' => [
        'type'    => 'text',
        'label'   => 'settings_mail_from_address',
        'help'    => 'settings_mail_from_address_help',
        'default' => '',
    ],
    'mail_from_name' => [
        'type'    => 'text',
        'label'   => 'settings_mail_from_name',
        'help'    => 'settings_mail_from_name_help',
        'default' => '',
    ],

    // ----------------------------
    // Media upload settings
    'generate_webp' => [
        'type'    => 'checkbox',
        'label'   => 'settings_webp',
        'help'    => 'settings_webp_help',
        'default' => true,
    ],
    'quality_webp' => [
        'type'    => 'number',
        'label'   => 'settings_webp_quality',
        'help'    => 'settings_webp_quality_help',
        'default' => 80,
        'min'     => 1,
        'max'     => 100,
    ],
    'strip_metadata' => [
        'type'    => 'checkbox',
        'label'   => 'settings_strip_metadata',
        'help'    => 'settings_strip_metadata_help',
        'default' => true,
    ],
    'media_sizes' => [
        'type'    => 'text',
        'label'   => 'settings_media_sizes',
        'help'    => 'settings_media_sizes_help',
        'default' => '320,640,1280',
    ],
    'allow_svg' => [
        'type'    => 'checkbox',
        'label'   => 'settings_allow_svg',
        'help'    => 'settings_allow_svg_help',
        'default' => false,
    ],

    // ----------------------------
    // Backups
    'backup_schedule' => [
        'type'    => 'select',
        'label'   => 'settings_backup_schedule',
        'help'    => 'settings_backup_schedule_help',
        'options' => [
            'off'    => admin_trans('settings_backup_schedule_off'),
            'daily'  => admin_trans('settings_backup_schedule_daily'),
            'weekly' => admin_trans('settings_backup_schedule_weekly'),
        ],
        'default' => 'off',
    ],
    'backup_keep' => [
        'type'    => 'number',
        'label'   => 'settings_backup_keep',
        'help'    => 'settings_backup_keep_help',
        'default' => 7,
        'min'     => 1,
        'max'     => 30,
    ],

    // ----------------------------
    // Header/footer code
    // Written raw into every public page, so this is trusted-admin-only input
    // (the page already requires settings.manage).
    'header_scripts' => [
        'type'    => 'textarea',
        'label'   => 'settings_header_scripts',
        'help'    => 'settings_header_scripts_help',
        'default' => '',
    ],
    'footer_scripts' => [
        'type'    => 'textarea',
        'label'   => 'settings_footer_scripts',
        'help'    => 'settings_footer_scripts_help',
        'default' => '',
    ],

    // ----------------------------
    // Consent-gated code and banner
    'consent_header_scripts' => [
        'type'    => 'textarea',
        'label'   => 'settings_consent_header_scripts',
        'help'    => 'settings_consent_header_scripts_help',
        'default' => '',
    ],
    'consent_footer_scripts' => [
        'type'    => 'textarea',
        'label'   => 'settings_consent_footer_scripts',
        'help'    => 'settings_consent_footer_scripts_help',
        'default' => '',
    ],
    'consent_banner_text' => [
        'type'    => 'textarea',
        'label'   => 'settings_consent_banner_text',
        'help'    => 'settings_consent_banner_text_help',
        'default' => consent_default_banner_text(),
    ],
    'consent_accept_label' => [
        'type'    => 'text',
        'label'   => 'settings_consent_accept_label',
        'help'    => 'settings_consent_accept_label_help',
        'default' => consent_default_accept_label(),
    ],
    'consent_decline_label' => [
        'type'    => 'text',
        'label'   => 'settings_consent_decline_label',
        'help'    => 'settings_consent_decline_label_help',
        'default' => consent_default_decline_label(),
    ],
    'consent_policy_label' => [
        'type'    => 'text',
        'label'   => 'settings_consent_policy_label',
        'help'    => 'settings_consent_policy_label_help',
        'default' => consent_default_policy_label(),
    ],
    'consent_policy_url' => [
        'type'    => 'text',
        'label'   => 'settings_consent_policy_url',
        'help'    => 'settings_consent_policy_url_help',
        'default' => '',
    ],
    'consent_settings_label' => [
        'type'    => 'text',
        'label'   => 'settings_consent_settings_label',
        'help'    => 'settings_consent_settings_label_help',
        'default' => consent_default_settings_label(),
    ],
    'consent_bar_enabled' => [
        'type'    => 'checkbox',
        'label'   => 'settings_consent_bar_enabled',
        'help'    => 'settings_consent_bar_enabled_help',
        'default' => true,
    ],

    // ----------------------------
    // Maintenance
    'maintenance_mode' => [
        'type'    => 'checkbox',
        'label'   => 'settings_maintenance_mode',
        'help'    => 'settings_maintenance_mode_help',
        'default' => false,
    ],
    'maintenance_message' => [
        'type'    => 'textarea',
        'label'   => 'settings_maintenance_message',
        'help'    => 'settings_maintenance_message_help',
        'default' => 'We are doing a bit of maintenance and will be back shortly.',
    ],

    // ----------------------------
    // Site CSS
    'custom_css' => [
        'type'    => 'textarea',
        'label'   => 'settings_custom_css',
        'help'    => 'settings_custom_css_help',
        'default' => '',
    ],
];

// ----------------------------
// Field groups
// ----------------------------
// `columns` is the number of tracks the group's grid has; a field either takes
// one track or spans the whole row. Tracks are the only thing that decides a
// field's width, so no input needs a max-width of its own.
$settingGroups = [
    'general' => [
        'label'   => 'settings_group_general',
        'icon'    => 'settings',
        'columns' => 2,
        'fields'  => ['homepage_id', 'site_url', 'contact_email', 'timezone', 'date_format'],
    ],
    'email' => [
        'label'   => 'settings_group_email',
        'icon'    => 'mail-in',
        'columns' => 2,
        'fields'  => ['mail_transport', 'mail_host', 'mail_port', 'mail_encryption', 'mail_username', 'mail_password', 'mail_from_address', 'mail_from_name'],
    ],
    'languages' => [
        'label'   => 'settings_group_languages',
        'icon'    => 'group',
        'columns' => 2,
        'fields'  => ['locales'],
    ],
    'identity' => [
        'label'   => 'settings_group_site_identity',
        'icon'    => 'settings',
        'columns' => 2,
        'fields'  => ['site_title', 'site_description', 'seo_title_suffix', 'default_og_image'],
        'language_tabs' => true,
    ],
    'account' => [
        'label'   => 'settings_group_account',
        'icon'    => 'profile-circle',
        'columns' => 2,
        'fields'  => ['admin_default_language'],
    ],
    'design' => [
        'label'   => 'settings_group_design',
        'icon'    => 'book',
        'columns' => 3,
        'fields'  => ['default_layout', 'default_header', 'default_footer', 'logo', 'favicon'],
    ],
    'seo' => [
        'label'   => 'settings_group_seo',
        'icon'    => 'open-in-browser',
        'columns' => 2,
        'fields'  => ['twitter_site', 'theme_color', 'robots_extra'],
    ],
    'business' => [
        'label'   => 'settings_group_business',
        'icon'    => 'building',
        'columns' => 2,
        'fields'  => [
            'business_phone',
            'business_locality',
            'business_region',
            'business_postal_code',
            'business_country',
            'business_street',
            'business_same_as',
            'business_opening_hours',
        ],
    ],
    'media' => [
        'label'   => 'settings_group_media',
        'icon'    => 'media-image',
        'columns' => 2,
        'fields'  => ['generate_webp', 'quality_webp', 'strip_metadata', 'allow_svg', 'media_sizes'],
    ],
    'backups' => [
        'label'   => 'settings_group_backups',
        'icon'    => 'download',
        'columns' => 2,
        'fields'  => ['backup_schedule', 'backup_keep'],
    ],
    'code' => [
        'label'   => 'settings_group_code',
        'icon'    => 'wrench',
        'columns' => 2,
        'fields'  => ['header_scripts', 'footer_scripts', 'custom_css'],
    ],
    'consent' => [
        'label'   => 'settings_group_consent',
        'icon'    => 'eye-slash',
        'columns' => 2,
        'fields'  => [
            'consent_header_scripts',
            'consent_footer_scripts',
            'consent_banner_text',
            'consent_accept_label',
            'consent_decline_label',
            'consent_policy_label',
            'consent_policy_url',
            'consent_settings_label',
            'consent_bar_enabled',
        ],
        'language_tabs' => true,
    ],
    'maintenance' => [
        'label'   => 'settings_group_maintenance',
        'icon'    => 'warning-triangle',
        'columns' => 2,
        'fields'  => ['maintenance_mode', 'maintenance_message'],
        'language_tabs' => true,
    ],
    'urls' => [
        'label'   => 'settings_group_urls',
        'icon'    => 'label',
        'columns' => 3,
        'fields'  => [], // filled with the prefix_* fields below
        'language_tabs' => true,
    ],
];

// Fields that take the whole row rather than one track: the long ones, and the
// comma list that would otherwise sit under a checkbox column.
$settingSpanFields = [
    'locales',
    'media_sizes',
    'robots_extra',
    'maintenance_message',
    'site_description',
    'business_street',
    'business_same_as',
    'business_opening_hours',
    'custom_css',
    'consent_header_scripts',
    'consent_footer_scripts',
    'consent_banner_text',
];

// ----------------------------
// Dynamic prefix fields
// ----------------------------
$localizedContentPrefixes = is_array($settings['localized_content_prefixes'] ?? null)
    ? $settings['localized_content_prefixes']
    : [];
$localizedContentPrefixLocales = [];

foreach (array_keys(site_locales()) as $localeCode) {
    $localeCode = (string) $localeCode;

    if ($localeCode !== $defaultLocaleCode) {
        $localizedContentPrefixLocales[$localeCode] = true;
    }
}

foreach ($localizedContentPrefixes as $typePrefixes) {
    if (!is_array($typePrefixes)) {
        continue;
    }

    foreach (array_keys($typePrefixes) as $localeCode) {
        $localeCode = (string) $localeCode;

        if ($localeCode !== $defaultLocaleCode) {
            $localizedContentPrefixLocales[$localeCode] = true;
        }
    }
}

$contentTypeLabels = [];
$contentTypeSharedPrefixes = [];

foreach ($theme['content_types'] ?? [] as $type => $config) {
    $label = $config['label'] ?? ucfirst($type);
    $key = "prefix_$type";
    $contentTypeLabels[(string) $type] = (string) $label;
    $contentTypeSharedPrefixes[(string) $type] = content_prefix_default_for_settings((string) $type, $settings);
    $settingFields[$key] = [
        'type'          => 'text',
        'label'         => 'settings_prefix_label',
        'label_replace' => ['type' => $label],
        'help'          => 'settings_prefix_help',
        'default'       => $settings['content_prefixes'][$type]
            ?? $config['url_prefix']
            ?? '',
    ];
    $settingGroups['urls']['fields'][] = $key;
}

foreach (array_keys($localizedContentPrefixLocales) as $localeCode) {
    $localeCode = (string) $localeCode;

    foreach ($theme['content_types'] ?? [] as $type => $config) {
        $type      = (string) $type;
        $stored    = $localizedContentPrefixes[$type] ?? null;
        $hasStored = is_array($stored) && array_key_exists($localeCode, $stored);
        $key       = 'localized_prefix_' . $type . '_' . $localeCode;

        $settingFields[$key] = [
            'type'          => 'text',
            'label'         => 'settings_prefix_label',
            'label_replace' => ['type' => $contentTypeLabels[$type] ?? $type],
            'help'          => 'settings_prefix_help',
            'default'       => $hasStored && is_scalar($stored[$localeCode])
                ? trim((string) $stored[$localeCode], '/')
                : ($contentTypeSharedPrefixes[$type] ?? ''),
            'content_type'  => $type,
            'locale'        => $localeCode,
        ];
        $settingGroups['urls']['fields'][] = $key;
    }
}

foreach (array_keys(theme_taxonomies()) as $taxonomyName) {
    $storedPrefixes = is_array($settings['taxonomy_prefixes'][$taxonomyName] ?? null)
        ? $settings['taxonomy_prefixes'][$taxonomyName]
        : [];
    $taxonomyLocales = array_unique(array_merge(
        array_map('strval', array_keys(site_locales())),
        array_map('strval', array_keys($storedPrefixes))
    ));

    foreach ($taxonomyLocales as $localeCode) {
        $localeCode  = (string) $localeCode;
        $key         = 'taxonomy_prefix_' . $taxonomyName . '_' . $localeCode;

        $settingFields[$key] = [
            'type'          => 'text',
            'label'         => 'settings_taxonomy_prefix_label',
            'label_replace' => [
                'taxonomy' => taxonomy_label((string) $taxonomyName, true),
            ],
            'help'          => 'settings_taxonomy_prefix_help',
            'help_replace'  => [
                'default' => taxonomy_theme_prefix((string) $taxonomyName, $localeCode),
            ],
            'default'       => $storedPrefixes[$localeCode] ?? '',
            'taxonomy'      => (string) $taxonomyName,
            'locale'        => $localeCode,
        ];
        $settingGroups['urls']['fields'][] = $key;
    }
}

$localizedSiteSettingKeys = localized_site_setting_keys();
$localizedSiteFieldGroups = [];

// Find which settings group owns each localized field, so its translations
// appear in that group's language tabs.
foreach ($settingGroups as $groupKey => $group) {
    foreach ($group['fields'] as $fieldKey) {
        if (in_array($fieldKey, $localizedSiteSettingKeys, true)) {
            $localizedSiteFieldGroups[$fieldKey] = $groupKey;
        }
    }
}

$storedLocalizedSite = is_array($settings['localized_site_settings'] ?? null)
    ? $settings['localized_site_settings']
    : [];
$storedLocalizedImages = is_array($settings['localized_default_og_images'] ?? null)
    ? $settings['localized_default_og_images']
    : [];
$localizedLocaleCodes = array_unique(array_merge(
    array_map('strval', array_keys(site_locales())),
    array_map('strval', array_keys($storedLocalizedSite)),
    array_map('strval', array_keys($storedLocalizedImages))
));

foreach ($localizedLocaleCodes as $localeCode) {
    $localeCode = (string) $localeCode;

    if ($localeCode === default_locale()) {
        continue;
    }

    foreach ($localizedSiteSettingKeys as $field) {
        $baseMeta = $settingFields[$field] ?? null;

        if ($baseMeta === null) {
            continue;
        }

        $key = 'localized_' . $field . '_' . $localeCode;
        $stored = $field === 'default_og_image'
            ? ($storedLocalizedImages[$localeCode] ?? '')
            : ($storedLocalizedSite[$localeCode][$field] ?? '');

        $settingFields[$key] = [
            'type'          => $baseMeta['type'],
            'label'         => $baseMeta['label'],
            'label_replace' => $baseMeta['label_replace'] ?? [],
            'help'          => 'settings_localized_help',
            'default'       => $stored,
            'localized_key' => $field,
            'locale'        => $localeCode,
        ];
        $settingGroups[$localizedSiteFieldGroups[$field] ?? 'identity']['fields'][] = $key;

        if (($baseMeta['type'] ?? '') === 'textarea') {
            $settingSpanFields[] = $key;
        }
    }
}

$settingGroupTabs = [];

foreach (array_unique(array_values($localizedSiteFieldGroups)) as $groupKey) {
    $baseFields = [];

    foreach ($settingGroups[$groupKey]['fields'] as $fieldKey) {
        if (!isset($settingFields[$fieldKey]) || isset($settingFields[$fieldKey]['localized_key'])) {
            continue;
        }

        $baseFields[] = $fieldKey;
    }

    if ($baseFields === []) {
        continue;
    }

    $groupTabs = [
        $defaultLocaleCode => [
            'label'  => $defaultLocaleLabel,
            'fields' => $baseFields,
        ],
    ];

    foreach ($localizedLocaleCodes as $localeCode) {
        $localeCode = (string) $localeCode;

        if ($localeCode === $defaultLocaleCode) {
            continue;
        }

        $fields = [];

        foreach ($baseFields as $fieldKey) {
            if (!in_array($fieldKey, $localizedSiteSettingKeys, true)) {
                continue;
            }

            $key = 'localized_' . $fieldKey . '_' . $localeCode;

            if (isset($settingFields[$key])) {
                $fields[] = $key;
            }
        }

        $groupTabs[$localeCode] = [
            'label'  => (string) (site_locales()[$localeCode] ?? $localeCode),
            'fields' => $fields,
        ];
    }

    $settingGroupTabs[$groupKey] = $groupTabs;
}

// URL prefixes put the shared content-type prefixes in the default-language
// tab and each locale's content-type and taxonomy prefixes in its own tab. A
// single-language site renders the group flat.
$urlPrefixLanguageTabs = [];
$urlPrefixLocaleCodes = [
    $defaultLocaleCode => $defaultLocaleLabel,
];

foreach (array_keys(site_locales()) as $localeCode) {
    $localeCode = (string) $localeCode;
    $urlPrefixLocaleCodes[$localeCode] = (string) (site_locales()[$localeCode] ?? $localeCode);
}

foreach ($settingGroups['urls']['fields'] as $fieldKey) {
    $meta = $settingFields[$fieldKey] ?? null;

    if ($meta === null) {
        continue;
    }

    if (!isset($meta['locale'])) {
        continue;
    }

    $localeCode = (string) $meta['locale'];
    $urlPrefixLocaleCodes[$localeCode] = (string) (site_locales()[$localeCode] ?? $localeCode);
}

foreach ($urlPrefixLocaleCodes as $localeCode => $localeLabel) {
    $localeCode = (string) $localeCode;
    $fields = [];

    foreach ($settingGroups['urls']['fields'] as $fieldKey) {
        $meta = $settingFields[$fieldKey] ?? null;

        if ($meta === null) {
            continue;
        }

        if (isset($meta['locale']) && (string) $meta['locale'] === $localeCode) {
            $fields[] = $fieldKey;
        } elseif (!isset($meta['locale']) && $localeCode === $defaultLocaleCode) {
            $fields[] = $fieldKey;
        }
    }

    if ($fields) {
        $urlPrefixLanguageTabs[$localeCode] = [
            'label'  => $localeLabel,
            'fields' => $fields,
        ];
    }
}

$settingGroupTabs['urls'] = $urlPrefixLanguageTabs;

// ----------------------------
// Handle save
// ----------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $errors      = [];
    $newValues   = [];
    $newPrefixes = [];
    $newTaxonomyPrefixes = [];
    $newLocalizedContentPrefixes = [];
    $postedLocalizedContentPrefixes = [];
    $newLocalizedSiteSettings = [];
    $newLocalizedOgImages = [];
    $postedLocalizedSiteSettings = [];
    $postedLocalizedOgImages = [];
    $oldValues   = $settings;
    $localesDefaultCode = null;
    $oldDefaultLocale   = default_locale();
    $localeSettings     = $settings;

    // Prefix fields are processed later in the loop; use the posted values for
    // locale collision checks so a new locale and a new prefix cannot pass
    // together while still colliding.
    foreach ($theme['content_types'] ?? [] as $type => $config) {
        $prefixKey = 'prefix_' . $type;

        if (isset($_POST[$prefixKey]) && is_string($_POST[$prefixKey])) {
            $localeSettings['content_prefixes'][$type] = trim($_POST[$prefixKey]);
        }
    }

    foreach ($settingFields as $key => $meta) {
        if (!isset($meta['taxonomy'], $meta['locale']) || !isset($_POST[$key]) || !is_string($_POST[$key])) {
            continue;
        }

        $localeSettings['taxonomy_prefixes'][(string) $meta['taxonomy']][(string) $meta['locale']] = trim($_POST[$key]);
    }

    foreach ($settingFields as $key => $meta) {
        if (!isset($meta['content_type'], $meta['locale']) || !isset($_POST[$key]) || !is_string($_POST[$key])) {
            continue;
        }

        $type   = (string) $meta['content_type'];
        $locale = (string) $meta['locale'];
        $value  = trim($_POST[$key]);

        if ($locale !== $defaultLocaleCode
            && $value !== content_prefix_default_for_settings($type, $localeSettings)
        ) {
            $postedLocalizedContentPrefixes[$type][$locale] = $value;
        }
    }

    foreach ($settingFields as $key => $meta) {
        if (!isset($meta['localized_key'], $meta['locale']) || !isset($_POST[$key]) || !is_string($_POST[$key])) {
            continue;
        }

        $value = trim($_POST[$key]);

        if ($value === '') {
            continue;
        }

        if ((string) $meta['localized_key'] === 'default_og_image') {
            $postedLocalizedOgImages[(string) $meta['locale']] = $value;
        } else {
            $postedLocalizedSiteSettings[(string) $meta['locale']][(string) $meta['localized_key']] = $value;
        }
    }

    foreach ($settingFields as $key => $meta) {
        $raw = $_POST[$key] ?? null;

        // ----------------------------
        // Normalise
        // ----------------------------
        if ($meta['type'] === 'checkbox') {
            $value = !empty($raw);
        } elseif ($key === 'locales') {
            $value = locale_parse_lines(is_string($raw) ? $raw : '');
        } elseif ($meta['type'] === 'number') {
            $value = $raw === '' || $raw === null ? null : (int) $raw;
        } elseif ($key === 'media_sizes') {
            $parsed = validate_sizes_csv($raw);

            if ($parsed === null) {
                $errors[$key] = admin_trans('settings_error_media_sizes', ['label' => admin_trans((string) $meta['label'])]);
                continue;
            }

            $value = $parsed;
        } elseif ($meta['type'] === 'password') {
            $value = is_string($raw) ? $raw : '';
        } else {
            $value = is_string($raw) ? trim($raw) : $raw;
        }

        if ($meta['type'] === 'password' && $value === '') {
            continue;
        }

        // ----------------------------
        // Validate
        // ----------------------------
        $label = admin_trans((string) ($meta['label'] ?? $key), $meta['label_replace'] ?? []);

        if (isset($meta['localized_key'], $meta['locale'])) {
            if ($value !== '') {
                if (!is_string($value)) {
                    $errors[$key] = admin_trans('settings_error_selection', ['label' => $label]);
                    continue;
                }

                $field  = (string) $meta['localized_key'];
                $locale = (string) $meta['locale'];

                if ($field === 'default_og_image') {
                    if (!validate_image_reference($value)) {
                        $errors[$key] = admin_trans('settings_error_og_image');
                        continue;
                    }

                    $newLocalizedOgImages[$locale] = $value;
                } else {
                    if ($field === 'date_format' && mb_strlen($value) > 40) {
                        $errors[$key] = admin_trans('settings_error_date_format');
                        continue;
                    }

                    $newLocalizedSiteSettings[$locale][$field] = $value;
                }
            }

            continue;
        }

        if (isset($meta['taxonomy'], $meta['locale'])) {
            if ($value !== '' && (!is_string($value) || !taxonomy_prefix_valid((string) $value))) {
                $errors[$key] = admin_trans('settings_error_taxonomy_prefix', ['label' => $label]);
                continue;
            }

            if ($value !== '') {
                $newTaxonomyPrefixes[(string) $meta['taxonomy']][(string) $meta['locale']] = (string) $value;
            }

            continue;
        }

        if (isset($meta['content_type'], $meta['locale'])) {
            if (!is_string($value) || !validate_url_prefix((string) $value)) {
                $errors[$key] = admin_trans('settings_error_prefix', ['label' => $label]);
                continue;
            }

            $type   = (string) $meta['content_type'];
            $locale = (string) $meta['locale'];

            if ($locale !== $defaultLocaleCode) {
                $fallback = content_prefix_default_for_settings($type, $localeSettings);

                if ((string) $value !== $fallback) {
                    $newLocalizedContentPrefixes[$type][$locale] = (string) $value;
                }
            }

            continue;
        }

        if ($key === 'locales') {
            $localeEntries = is_array($value) ? $value : [];
            $localeCheckSettings = $localeSettings;
            $localeCheckSettings['locales'] = $localeEntries;
            $problems      = locale_problems($localeEntries, $localeCheckSettings);
            $defaultLocale = (string) ($localeEntries[0]['code'] ?? '');

            if ($problems === [] && $defaultLocale !== $oldDefaultLocale) {
                $hasTranslations = (int) db()->query("SELECT COUNT(*) FROM content_translations")->fetchColumn() > 0
                    || (int) db()->query("SELECT COUNT(*) FROM taxonomy_translations")->fetchColumn() > 0
                    || (int) db()->query("SELECT COUNT(*) FROM media_translations")->fetchColumn() > 0
                    || menus_have_label_translations()
                    || !empty($settings['localized_site_settings'])
                    || !empty($settings['localized_default_og_images'])
                    || !empty($settings['localized_content_prefixes'])
                    || $postedLocalizedSiteSettings !== []
                    || $postedLocalizedOgImages !== []
                    || $postedLocalizedContentPrefixes !== [];

                if ($hasTranslations) {
                    $problems[] = ['problem' => 'default_changed', 'code' => $defaultLocale];
                }
            }

            if ($problems === []) {
                foreach (array_slice($localeEntries, 1) as $entry) {
                    $row = content_locale_root_collision((string) ($entry['code'] ?? ''), $localeSettings);

                    if ($row !== null) {
                        $problems[] = ['problem' => 'collision', 'code' => (string) ($entry['code'] ?? '')];
                        break;
                    }
                }
            }

            if ($problems !== []) {
                $problem = $problems[0];
                $code    = (string) ($problem['code'] ?? '');

                if ($problem['problem'] === 'empty') {
                    $errors[$key] = admin_trans('settings_error_locales');
                } elseif ($problem['problem'] === 'invalid') {
                    $errors[$key] = admin_trans('settings_error_language');
                } elseif ($problem['problem'] === 'duplicate') {
                    $errors[$key] = admin_trans('settings_error_locale_duplicate', ['code' => $code]);
                } elseif ($problem['problem'] === 'default_changed') {
                    $errors[$key] = admin_trans('settings_error_locale_default');
                } else {
                    $errors[$key] = admin_trans('settings_error_locale_collision', ['code' => $code]);
                }

                continue;
            }

            $localesDefaultCode = $defaultLocale;
        } elseif (str_starts_with($key, 'prefix_')) {
            if (!is_string($value) || !validate_url_prefix($value)) {
                $errors[$key] = admin_trans('settings_error_prefix', ['label' => $label]);
                continue;
            }
        } elseif ($meta['type'] === 'select') {
            if (!validate_enum((string) $value, array_map('strval', array_keys($meta['options'] ?? [])))) {
                $errors[$key] = admin_trans('settings_error_selection', ['label' => $label]);
                continue;
            }
        } elseif ($key === 'contact_email') {
            if (!validate_email_list((string) $value)) {
                $errors[$key] = admin_trans('settings_error_email');
                continue;
            }
        } elseif ($key === 'business_phone') {
            if ($value !== '' && !preg_match('/^[0-9+()\-.\s]{3,40}$/', (string) $value)) {
                $errors[$key] = admin_trans('settings_error_phone');
                continue;
            }
        } elseif ($key === 'business_same_as') {
            $urls = validate_url_lines((string) $value);

            if ($urls === null) {
                $errors[$key] = admin_trans('settings_error_profile_urls');
                continue;
            }

            $value = implode("\n", $urls);
        } elseif ($key === 'business_opening_hours') {
            if (opening_hours_parse((string) $value) === null) {
                $errors[$key] = admin_trans('settings_error_opening_hours');
                continue;
            }

            $lines = [];

            foreach (preg_split('/\R/', (string) $value) ?: [] as $line) {
                $line = trim($line);

                if ($line !== '') {
                    $lines[] = $line;
                }
            }

            $value = implode("\n", $lines);
        } elseif ($key === 'homepage_id') {
            if ($value === null || $value === '' || $value === 0) {
                $errors[$key] = admin_trans('settings_error_homepage');
                continue;
            }

            if (!load_content_by_id((int) $value)) {
                $errors[$key] = admin_trans('settings_error_homepage_missing');
                continue;
            }
        } elseif ($key === 'site_url') {
            // Blank means "work it out from the request"; otherwise it must be
            // an absolute origin so canonical URLs are trustworthy.
            if (!validate_site_url((string) $value, true)) {
                $errors[$key] = admin_trans('settings_error_site_url');
                continue;
            }

            $value = rtrim((string) $value, '/');
        } elseif ($key === 'default_og_image') {
            $value = trim((string) $value);

            if (!validate_image_reference($value)) {
                $errors[$key] = admin_trans('settings_error_og_image');
                continue;
            }
        } elseif (in_array($key, ['logo', 'favicon'], true)) {
            $value = trim((string) $value);

            if (!validate_image_reference($value)) {
                $errors[$key] = admin_trans('settings_error_image');
                continue;
            }
        } elseif ($key === 'timezone') {
            if (!in_array((string) $value, timezone_identifiers_list(), true)) {
                $errors[$key] = admin_trans('settings_error_timezone');
                continue;
            }
        } elseif ($key === 'date_format') {
            if ($value === '' || mb_strlen((string) $value) > 40) {
                $errors[$key] = admin_trans('settings_error_date_format');
                continue;
            }
        } elseif ($key === 'twitter_site') {
            $value = trim((string) $value);

            if ($value !== '' && !preg_match('/^@?[A-Za-z0-9_]{1,30}$/', $value)) {
                $errors[$key] = admin_trans('settings_error_twitter');
                continue;
            }
        } elseif ($key === 'mail_port') {
            if ($value === null || !validate_int_range($value, 1, 65535)) {
                $errors[$key] = admin_trans('settings_error_mail_port');
                continue;
            }
        } elseif ($meta['type'] === 'number') {
            $min = (int) ($meta['min'] ?? 0);
            $max = (int) ($meta['max'] ?? PHP_INT_MAX);

            if ($value === null || !validate_int_range($value, $min, $max)) {
                $errors[$key] = "$label must be between $min and $max.";
                continue;
            }
        } elseif ($meta['type'] === 'text' && ($meta['required'] ?? false)) {
            if (!validate_required($value)) {
                $errors[$key] = "$label cannot be empty.";
                continue;
            }
        }

        // ----------------------------
        // Stage
        // ----------------------------
        if (str_starts_with($key, 'prefix_')) {
            $newPrefixes[substr($key, strlen('prefix_'))] = (string) $value;
        } else {
            $newValues[$key] = $value;
        }
    }

    $taxonomyCheckSettings = $localeSettings;
    $taxonomyCheckSettings['taxonomy_prefixes'] = $newTaxonomyPrefixes;
    $taxonomyCheckSettings['localized_content_prefixes'] = $newLocalizedContentPrefixes;

    if (array_key_exists('locales', $newValues)) {
        $taxonomyCheckSettings['locales'] = $newValues['locales'];
    }

    $taxonomyProblems = taxonomy_prefix_problems($taxonomyCheckSettings);

    if ($taxonomyProblems !== []) {
        $errors['taxonomy_prefixes'] = implode(' ', $taxonomyProblems);
    }

    $contentPrefixProblems = content_prefix_problems($taxonomyCheckSettings);

    if ($contentPrefixProblems !== []) {
        $errors['content_prefixes'] = implode(' ', $contentPrefixProblems);
    }

    $mailSettings = array_merge($oldValues, $newValues);

    foreach (mail_config_problems($mailSettings) as $problem) {
        $errors['mail_' . $problem] = admin_trans('settings_error_mail_' . $problem);
    }

    if ($errors) {
        admin_form_fail($errors, $_POST, 'settings');
    }

    // The form posts every field, so compare against the stored values and
    // record only what actually changed. A setting with no row yet is compared
    // against the field's default, or an untouched checkbox would look edited.
    $changedLabels = [];

    foreach ($newValues as $key => $value) {
        $before = array_key_exists($key, $oldValues)
            ? $oldValues[$key]
            : ($settingFields[$key]['default'] ?? null);

        if (setting_value_changed($before, $value)) {
            $label = admin_trans((string) ($settingFields[$key]['label'] ?? $key), $settingFields[$key]['label_replace'] ?? []);
            if (!empty($settingFields[$key]['locale'])) {
                $label .= ' (' . locale_label((string) $settingFields[$key]['locale']) . ')';
            }
            $changedLabels[] = $label;
        }
    }

    // Prefix fields are collected separately, so compare each against the
    // stored content_prefixes entry and log it under its own label.
    foreach ($newPrefixes as $type => $prefix) {
        $key = "prefix_$type";

        if (setting_value_changed($oldValues['content_prefixes'][$type] ?? null, $prefix)) {
            $changedLabels[] = admin_trans((string) ($settingFields[$key]['label'] ?? $key), $settingFields[$key]['label_replace'] ?? []);
        }
    }

    $taxonomyPrefixesChanged = setting_value_changed(
        $oldValues['taxonomy_prefixes'] ?? [],
        $newTaxonomyPrefixes
    );

    if ($taxonomyPrefixesChanged) {
        $changedLabels[] = admin_trans('settings_taxonomy_prefixes_changed');
    }

    $localizedContentPrefixesChanged = setting_value_changed(
        $oldValues['localized_content_prefixes'] ?? [],
        $newLocalizedContentPrefixes
    );

    if ($localizedContentPrefixesChanged) {
        $changedLabels[] = admin_trans('settings_localized_content_prefixes_changed');
    }

    $contentPrefixesChanged = setting_value_changed(
        $oldValues['content_prefixes'] ?? [],
        $newPrefixes
    ) || $localizedContentPrefixesChanged;

    $oldLocalizedSite = is_array($oldValues['localized_site_settings'] ?? null)
        ? $oldValues['localized_site_settings']
        : [];
    $oldLocalizedImages = is_array($oldValues['localized_default_og_images'] ?? null)
        ? $oldValues['localized_default_og_images']
        : [];
    $changedLocalizedGroups = [];

    foreach ($localizedSiteSettingKeys as $field) {
        $groupKey = $localizedSiteFieldGroups[$field] ?? 'identity';

        if ($field === 'default_og_image') {
            $oldField = $oldLocalizedImages;
            $newField = $newLocalizedOgImages;
        } else {
            $oldField = [];

            foreach ($oldLocalizedSite as $localeCode => $localeValues) {
                if (is_array($localeValues) && array_key_exists($field, $localeValues)) {
                    $oldField[(string) $localeCode] = $localeValues[$field];
                }
            }

            $newField = [];

            foreach ($newLocalizedSiteSettings as $localeCode => $localeValues) {
                if (is_array($localeValues) && array_key_exists($field, $localeValues)) {
                    $newField[(string) $localeCode] = $localeValues[$field];
                }
            }
        }

        if (setting_value_changed($oldField, $newField)) {
            $changedLocalizedGroups[$groupKey] = true;
        }
    }

    foreach (array_keys($changedLocalizedGroups) as $groupKey) {
        $changedLabels[] = admin_trans((string) ($settingGroups[$groupKey]['label'] ?? 'settings_group_site_identity'));
    }

    $localesChanged = array_key_exists('locales', $newValues)
        && setting_value_changed(
            $oldValues['locales'] ?? ($settingFields['locales']['default'] ?? null),
            $newValues['locales']
        );

    if ($localesDefaultCode !== null) {
        $newValues['site_language'] = $localesDefaultCode;
    }

    $changedKeys = implode(', ', $changedLabels);

    if ($newPrefixes) {
        $newValues['content_prefixes'] = $newPrefixes;
    }

    $newValues['taxonomy_prefixes'] = $newTaxonomyPrefixes;

    if ($newLocalizedContentPrefixes !== [] || array_key_exists('localized_content_prefixes', $oldValues)) {
        $newValues['localized_content_prefixes'] = $newLocalizedContentPrefixes;
    }

    if ($newLocalizedSiteSettings !== [] || array_key_exists('localized_site_settings', $oldValues)) {
        $newValues['localized_site_settings'] = $newLocalizedSiteSettings;
    }

    if ($newLocalizedOgImages !== [] || array_key_exists('localized_default_og_images', $oldValues)) {
        $newValues['localized_default_og_images'] = $newLocalizedOgImages;
    }

    $siteUrlChanged = array_key_exists('site_url', $newValues)
        && setting_value_changed($oldValues['site_url'] ?? null, $newValues['site_url']);

    try {
        save_settings($newValues);

        // The sitemap embeds absolute URLs; refresh it with the canonical
        // origin now that the setting is saved.
        if ($siteUrlChanged) {
            site_origin(true);
        }

        if ($siteUrlChanged || $localesChanged || $taxonomyPrefixesChanged || $contentPrefixesChanged) {
            save_sitemap();
        }

        if ($changedKeys !== '') {
            log_activity('settings.updated', 'settings', null, $changedKeys, []);
        }

        redirect_with_toast('settings', 'success', admin_trans('settings_saved'));
    } catch (Throwable $e) {
        redirect_with_toast('settings', 'error', $e->getMessage());
    }
}

// ----------------------------
// Render page
// ----------------------------
$formState  = admin_form_state_from_request();
$formErrors = $formState['errors'];
$formValues = $formState['values'];

// Resolve the groups once so the group navigation and the form use the same
// sections, including the language-tab groups and the dynamic URL prefixes.
$settingSections = [];

foreach ($settingGroups as $groupKey => $group) {
    $groupFields = array_filter(
        array_map(fn($name) => isset($settingFields[$name]) ? [$name, $settingFields[$name]] : null, $group['fields'])
    );
    $groupTabs = $settingGroupTabs[$groupKey] ?? [];
    $useLanguageTabs = !empty($group['language_tabs']) && count($groupTabs) > 1;

    if (!$groupFields && !$useLanguageTabs) {
        continue;
    }

    $settingSections[$groupKey] = [
        'group'             => $group,
        'fields'            => $groupFields,
        'tabs'              => $groupTabs,
        'use_language_tabs' => $useLanguageTabs,
    ];
}

// The toolbar links to these groups rather than to every section. Their order
// also decides the order of the form, with the most frequently used sections
// first. Sections that are not listed fall into the last group so adding a
// group cannot make it disappear from the page.
$settingNavGroups = [
    'site' => [
        'label'    => 'settings_nav_site',
        'sections' => ['identity', 'general', 'design', 'seo', 'business', 'languages', 'urls'],
    ],
    'email' => [
        'label'    => 'settings_nav_email',
        'sections' => ['email'],
    ],
    'media' => [
        'label'    => 'settings_nav_media',
        'sections' => ['media'],
    ],
    'advanced' => [
        'label'    => 'settings_nav_advanced',
        'sections' => ['backups', 'maintenance', 'code', 'consent', 'account'],
    ],
];

$groupedSettingKeys = [];

foreach ($settingNavGroups as $navKey => $navGroup) {
    $sectionKeys = [];

    foreach ($navGroup['sections'] as $sectionKey) {
        if (isset($settingSections[$sectionKey])) {
            $sectionKeys[] = $sectionKey;
            $groupedSettingKeys[$sectionKey] = true;
        }
    }

    $settingNavGroups[$navKey]['sections'] = $sectionKeys;
}

$remainingSections = array_values(array_diff(array_keys($settingSections), array_keys($groupedSettingKeys)));

if ($remainingSections !== []) {
    $settingNavGroups['advanced']['sections'] = array_merge(
        $settingNavGroups['advanced']['sections'],
        $remainingSections
    );
}

$settingNavGroups = array_filter(
    $settingNavGroups,
    static fn(array $navGroup): bool => $navGroup['sections'] !== []
);

$testEmail = '';
$currentAccount = current_user();

if (is_array($currentAccount)) {
    $testEmail = (string) ($currentAccount['email'] ?? '');
}

ob_start();
?>

<div class="page-header">
    <div class="page-title">
        <p><?= e(admin_trans('settings_intro')) ?></p>
    </div>
</div>

<?php include CMS_PATH . '/admin/partials/form-errors.php'; ?>

<div class="settings-toolbar">
    <nav class="settings-toolbar-links" aria-label="<?= e(admin_trans('settings_nav_label')) ?>">
        <?php foreach ($settingNavGroups as $navKey => $navGroup): ?>
            <a href="#settings-group-<?= e($navKey) ?>"><?= e(admin_trans($navGroup['label'])) ?></a>
        <?php endforeach; ?>
    </nav>
    <button type="submit" form="settings" class="btn-primary"><?= e(admin_trans('common_save')) ?></button>
</div>

<?php
$renderSettingField = static function (string $key, array $meta) use ($settings, $settingSpanFields, $formValues, $formErrors): void {
    $value = null;
    $usedPosted = false;

    if ($meta['type'] !== 'password' && $formValues !== []) {
        if ($meta['type'] === 'checkbox') {
            $value      = !empty($formValues[$key] ?? null);
            $usedPosted = true;
        } elseif (array_key_exists($key, $formValues)) {
            $value      = $formValues[$key];
            $usedPosted = true;
        }
    }

    if (!$usedPosted) {
        if ($key === 'locales') {
            $value = locale_lines(locale_setting_entries($settings));
        } elseif ($key === 'homepage_id') {
            $value = $settings['homepage_id'] ?? $meta['default'] ?? '';
        } elseif (str_starts_with($key, 'prefix_')) {
            $type  = substr($key, strlen('prefix_'));
            $value = $settings['content_prefixes'][$type] ?? $meta['default'] ?? '';
        } elseif (isset($meta['content_type'], $meta['locale'])) {
            $stored = $settings['localized_content_prefixes'][$meta['content_type']][$meta['locale']] ?? null;
            $value  = is_scalar($stored) ? (string) $stored : ($meta['default'] ?? '');
        } elseif ($meta['type'] === 'password') {
            $value = '';
        } else {
            $value = $settings[$key] ?? $meta['default'] ?? '';
        }
    }

    $fieldId = 'setting-' . str_replace('_', '-', $key);
    $label   = admin_trans($meta['label'], $meta['label_replace'] ?? []);
    $help    = !empty($meta['help'])
        ? admin_trans($meta['help'], $meta['help_replace'] ?? [])
        : '';

    $classes = ['field'];
    if (in_array($key, $settingSpanFields, true)) {
        $classes[] = 'field-span';
    }
    $isPrefixField = str_starts_with($key, 'prefix_')
        || isset($meta['taxonomy'], $meta['locale'])
        || isset($meta['content_type'], $meta['locale']);
    $fieldError = (string) ($formErrors[$key] ?? '');
    $invalidClass = $fieldError !== '' ? ' invalid' : '';
    $invalidAttr = $fieldError !== '' ? ' aria-invalid="true"' : '';
    ?>

    <?php if ($meta['type'] === 'checkbox'): ?>
        <div class="<?= e(implode(' ', $classes)) ?> field-check">
            <input type="checkbox" id="<?= e($fieldId) ?>" name="<?= e($key) ?>" value="1" <?= $value ? 'checked' : '' ?><?= $invalidAttr ?>>
            <label class="field-label" for="<?= e($fieldId) ?>"><?= e($label) ?></label>
            <?php if ($help !== ''): ?>
                <small><?= e($help) ?></small>
            <?php endif; ?>
            <?php if ($fieldError !== ''): ?>
                <p class="field-error"><?= e($fieldError) ?></p>
            <?php endif; ?>
        </div>

    <?php elseif ($meta['type'] === 'textarea'): ?>
        <div class="<?= e(implode(' ', $classes)) ?>">
            <label class="field-label" for="<?= e($fieldId) ?>"><?= e($label) ?></label>
            <textarea class="field-input<?= $invalidClass ?>" id="<?= e($fieldId) ?>" name="<?= e($key) ?>" rows="6"<?= $invalidAttr ?>><?= e((string) $value) ?></textarea>
            <?php if ($help !== ''): ?>
                <small><?= e($help) ?></small>
            <?php endif; ?>
            <?php if ($fieldError !== ''): ?>
                <p class="field-error"><?= e($fieldError) ?></p>
            <?php endif; ?>
        </div>

    <?php elseif ($meta['type'] === 'select'): ?>
        <div class="<?= e(implode(' ', $classes)) ?>">
            <label class="field-label" for="<?= e($fieldId) ?>"><?= e($label) ?></label>
            <select class="field-input<?= $invalidClass ?>" id="<?= e($fieldId) ?>" name="<?= e($key) ?>"<?= $invalidAttr ?>>
                <?php foreach ($meta['options'] as $optionValue => $optionLabel): ?>
                    <option value="<?= e($optionValue) ?>" <?= ((string) $optionValue === (string) $value) ? 'selected' : '' ?>>
                        <?= e($optionLabel) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <?php if ($help !== ''): ?>
                <small><?= e($help) ?></small>
            <?php endif; ?>
            <?php if ($fieldError !== ''): ?>
                <p class="field-error"><?= e($fieldError) ?></p>
            <?php endif; ?>
        </div>

    <?php else: ?>
        <div class="<?= e(implode(' ', $classes)) ?>">
            <label class="field-label" for="<?= e($fieldId) ?>"><?= e($label) ?></label>
            <input
                class="field-input<?= $isPrefixField ? ' content-prefix' : '' ?><?= $invalidClass ?>"
                type="<?= $meta['type'] === 'number' ? 'number' : ($meta['type'] === 'password' ? 'password' : 'text') ?>"
                id="<?= e($fieldId) ?>"
                name="<?= e($key) ?>"
                value="<?= is_array($value) ? e(implode(',', $value)) : e($value) ?>"
                <?= $invalidAttr ?>
                <?= $meta['type'] === 'password' ? 'autocomplete="new-password"' : '' ?>
                <?= $meta['min'] ?? '' ? "min=\"{$meta['min']}\"" : '' ?>
                <?= $meta['max'] ?? '' ? "max=\"{$meta['max']}\"" : '' ?>
            >
            <?php if ($help !== ''): ?>
                <small><?= e($help) ?></small>
            <?php endif; ?>
            <?php if ($fieldError !== ''): ?>
                <p class="field-error"><?= e($fieldError) ?></p>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <?php
};
?>

<form id="settings" method="post">
    <?= csrf_field() ?>
    <?php foreach ($settingNavGroups as $navKey => $navGroup): ?>
        <div class="settings-cluster" id="settings-group-<?= e($navKey) ?>">
        <?php foreach ($navGroup['sections'] as $groupKey): ?>
            <?php
            $section = $settingSections[$groupKey];
            $group = $section['group'];
            $groupFields = $section['fields'];
            $groupTabs = $section['tabs'];
            $useLanguageTabs = $section['use_language_tabs'];
            $groupColumns = max(1, (int) ($group['columns'] ?? 2));
            // The column count is expressed as a class so no inline style is
            // needed; the stylesheet owns the widths.
            $gridClass = 'field-grid' . ($groupColumns === 2 ? '' : ' field-grid-' . $groupColumns);
            ?>
            <fieldset class="settings-group settings-section" id="settings-section-<?= e($groupKey) ?>">
            <legend>
                <?= icon($group['icon'], 18) ?>
                <?= e(admin_trans($group['label'])) ?>
            </legend>

            <?php if ($useLanguageTabs): ?>
                <?php
                $tabLocales = [];
                foreach ($groupTabs as $localeCode => $languageTab) {
                    $tabLocales[(string) $localeCode] = (string) $languageTab['label'];
                }

                $tabId = 'settings-' . $groupKey;
                $languageTabs = [
                    'locales' => $tabLocales,
                    'default' => $defaultLocaleCode,
                    'active'  => $defaultLocaleCode,
                    'id'      => $tabId,
                    'label'   => admin_trans($group['label']),
                ];
                ?>
                <div data-language-tabs data-language-storage-key="settings-<?= e($groupKey) ?>-language">
                    <?php include CMS_PATH . '/admin/partials/language-tabs.php'; ?>

                    <?php foreach ($groupTabs as $localeCode => $languageTab): ?>
                        <div class="language-panel"
                             id="<?= e($tabId) ?>-panel-<?= e($localeCode) ?>"
                             data-language-panel="<?= e($localeCode) ?>"
                             role="tabpanel"
                             aria-labelledby="<?= e($tabId) ?>-tab-<?= e($localeCode) ?>"<?= $localeCode === $defaultLocaleCode ? '' : ' hidden' ?>>
                            <div class="<?= e($gridClass) ?> card">
                                <?php foreach ($languageTab['fields'] as $fieldKey): ?>
                                    <?php if (isset($settingFields[$fieldKey])): ?>
                                        <?php $renderSettingField($fieldKey, $settingFields[$fieldKey]); ?>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="<?= e($gridClass) ?> card">
                    <?php foreach ($groupFields as [$key, $meta]): ?>
                        <?php $renderSettingField($key, $meta); ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            </fieldset>
        <?php endforeach; ?>

        <?php if ($navKey === 'email'): ?>
            <?php // The controls point at the separate form below so this test
                  // section can sit with the Email settings without nesting forms. ?>
            <fieldset class="settings-group settings-section" id="settings-mail-test" form="mail-test-form">
                <legend>
                    <?= icon('mail-in', 18) ?>
                    <?= e(admin_trans('settings_mail_test_title')) ?>
                </legend>
                <div class="card">
                    <p class="text-muted"><?= e(admin_trans('settings_mail_test_help')) ?></p>
                    <div class="field-grid field-grid-inline">
                        <div class="field">
                            <label class="field-label" for="mail-test-recipient"><?= e(admin_trans('settings_mail_test_recipient')) ?></label>
                            <input class="field-input" type="email" id="mail-test-recipient" name="mail_test_recipient" value="<?= e($testEmail) ?>" required form="mail-test-form">
                        </div>
                        <div class="field field-btn">
                            <div class="form-actions">
                                <button type="submit" class="btn-primary" form="mail-test-form"><?= e(admin_trans('settings_mail_test_submit')) ?></button>
                            </div>
                        </div>
                    </div>
                </div>
            </fieldset>
        <?php endif; ?>
        </div>
    <?php endforeach; ?>
</form>

<?php // This form owns the visible test-email controls inside the Email group. ?>
<form id="mail-test-form" method="post" action="<?= e(url('admin/settings')) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="settings_action" value="mail_test">
</form>

<?php
$content = ob_get_clean();

ob_start();
?>
<h3><?= e(admin_trans('nav_settings')) ?></h3>
<p><?= e(admin_trans('settings_help')) ?></p>
<ul>
    <li><?= e(admin_trans('settings_help_site')) ?></li>
    <li><?= e(admin_trans('settings_help_email')) ?></li>
    <li><?= e(admin_trans('settings_help_languages')) ?></li>
    <li><?= e(admin_trans('settings_help_media')) ?></li>
    <li><?= e(admin_trans('settings_help_seo')) ?></li>
    <li><?= e(admin_trans('settings_help_business')) ?></li>
    <li><?= e(admin_trans('settings_help_code')) ?></li>
    <li><?= e(admin_trans('settings_help_consent')) ?></li>
    <li><?= e(admin_trans('settings_help_maintenance')) ?></li>
</ul>
<?php
$pageHelp = ob_get_clean();
$docsLink = ['tab' => 'reference', 'section' => 'configuration'];

include CMS_PATH . '/admin/partials/layout.php';
