<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Form definitions
|--------------------------------------------------------------------------
|
| The installer seeds the standard forms, runtime code reads the table rather
| than the theme manifest, and malformed definitions are caught by validation
| and Health.
|
*/

require __DIR__ . '/bootstrap.php';
test_fresh_database();

/**
 * @param array<string, mixed> $fields
 */
function form_definition_insert(
    string $slug,
    string $label,
    array $fields,
    string $notificationEmails = '',
    bool $storeSubmission = true,
    bool $notificationsEnabled = true
): void {
    $now = time();

    db()->prepare("
        INSERT INTO form_definitions
            (slug, label, fields, notification_emails, notifications_enabled, store_submission, created_at, updated_at)
        VALUES
            (:slug, :label, :fields, :notification_emails, :notifications_enabled, :store_submission, :created_at, :updated_at)
    ")->execute([
        'slug'                  => $slug,
        'label'                 => $label,
        'fields'                => json_encode($fields, JSON_THROW_ON_ERROR),
        'notification_emails'   => $notificationEmails,
        'notifications_enabled' => $notificationsEnabled ? 1 : 0,
        'store_submission'      => $storeSubmission ? 1 : 0,
        'created_at'            => $now,
        'updated_at'            => $now,
    ]);
}

t('a fresh install seeds the theme forms into the database', function () {
    $definitions = form_definition_map();

    assert_true(isset($definitions['contact']), 'contact is seeded');
    assert_true(isset($definitions['newsletter']), 'newsletter is seeded');
    assert_eq('Contact', $definitions['contact']['label'] ?? null);
    assert_true(isset($definitions['contact']['fields']['email']), 'the contact fields are seeded');
    assert_eq('Email address', $definitions['contact']['fields']['email']['label'] ?? null);
    assert_true(($definitions['contact']['notifications_enabled'] ?? false) === true, 'the contact form sends notifications by default');
    assert_true(($definitions['contact']['store_submission'] ?? false) === true, 'the contact form stores submissions');
    assert_true(($definitions['contact']['auto_reply_enabled'] ?? true) === false, 'auto-replies are off by default');

    $options = form_type_options();
    assert_eq('Contact', $options['contact'] ?? null);
    assert_eq('Newsletter', $options['newsletter'] ?? null);
});

t('the database definition is what runtime form code reads', function () {
    form_definition_insert('event-signup', 'Event signup', [
        'email' => [
            'type'     => 'email',
            'label'    => 'Work email',
            'required' => true,
            'help'     => 'We will send the details.',
        ],
        'note'  => ['type' => 'textarea', 'label' => 'Anything else', 'required' => false],
    ]);

    try {
        $definition = form_definition('event-signup');

        assert_true($definition !== null, 'the saved form is found');
        assert_eq('Event signup', $definition['label'] ?? null);
        assert_eq('Work email', $definition['fields']['email']['label'] ?? null);
        assert_eq('Event signup', form_type_options()['event-signup'] ?? null);

        $js  = [];
        $css = [];
        $page = ['id' => 0];
        ob_start();
        component('contact-section', ['form_type' => 'event-signup', 'title' => 'Event signup'], $page, $js, $css);
        $html = (string) ob_get_clean();

        assert_contains('name="form_type" value="event-signup"', $html, 'the public form uses the saved slug');
        assert_contains('name="email"', $html, 'and renders the saved fields');
        assert_contains('Work email', $html, 'with the saved label');
        assert_contains('We will send the details.', $html, 'and the saved help text');

        $component = content_component_definition('contact-section');
        assert_true(isset($component['schema']['form_type']['options']['event-signup']), 'the form selector offers the saved form');
    } finally {
        db()->prepare('DELETE FROM form_definitions WHERE slug = :slug')->execute(['slug' => 'event-signup']);
    }

    assert_eq(null, form_definition('event-signup'), 'a deleted definition is no longer available');
});

t('form translations overlay public strings and fall back', function () {
    $defaultLocale = default_locale();
    $otherLocale   = $defaultLocale === 'en' ? 'sv' : 'en';
    $definition    = [
        'label' => 'Contact',
        'fields' => [
            'name'  => ['type' => 'text', 'label' => 'Name', 'required' => true, 'help' => 'Base help'],
            'topic' => ['type' => 'select', 'label' => 'Topic', 'options' => ['general' => 'General', 'support' => 'Support']],
        ],
        'auto_reply_subject' => 'Thanks',
        'auto_reply_body'    => 'We received it.',
        'translations' => [
            $otherLocale => [
                'label'               => 'Translated contact',
                'auto_reply_subject'  => 'Tack',
                'auto_reply_body'     => 'Vi har tagit emot det.',
                'fields' => [
                    'name'  => ['label' => 'Namn', 'help' => 'Ditt namn'],
                    'topic' => ['label' => 'Ämne', 'options' => ['general' => 'Allmänt']],
                ],
            ],
        ],
    ];

    $localized = form_definition_localized($definition, $otherLocale);

    assert_eq('Translated contact', $localized['label'] ?? null);
    assert_eq('Tack', $localized['auto_reply_subject'] ?? null);
    assert_eq('Vi har tagit emot det.', $localized['auto_reply_body'] ?? null);
    assert_eq('Namn', $localized['fields']['name']['label'] ?? null);
    assert_eq('Ditt namn', $localized['fields']['name']['help'] ?? null);
    assert_eq('Ämne', $localized['fields']['topic']['label'] ?? null);
    assert_eq([
        'general' => 'Allmänt',
        'support' => 'Support',
    ], $localized['fields']['topic']['options'] ?? null, 'untranslated options keep the base label');

    assert_eq(
        $definition,
        form_definition_localized($definition, $defaultLocale),
        'the default language uses the base values'
    );

    $blank = $definition;
    $blank['translations'][$otherLocale] = [
        'label'  => '',
        'fields' => ['name' => ['label' => '']],
    ];
    $fallback = form_definition_localized($blank, $otherLocale);

    assert_eq('Contact', $fallback['label'] ?? null, 'a blank label falls back');
    assert_eq('Name', $fallback['fields']['name']['label'] ?? null, 'a blank field label falls back');
    assert_eq(
        $definition['translations'][$otherLocale],
        form_definition_locale_translations($definition, $otherLocale),
        'the locale map can be read directly'
    );
    assert_eq([], form_definition_locale_translations($definition, $defaultLocale));
});

t('the public form uses saved translations for the current locale', function () {
    $oldLocales    = get_setting('locales');
    $oldLocale     = current_locale();
    $localeWasSet  = array_key_exists('cms_current_locale', $GLOBALS);
    $oldContact    = form_definition('contact')['translations'] ?? [];
    $slug          = 'translated-form';

    set_setting('locales', [
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'sv', 'label' => 'Svenska'],
    ]);
    locale_set_current('sv');

    form_definition_insert($slug, 'Translated form', [
        'name'  => ['type' => 'text', 'label' => 'Name', 'required' => true, 'help' => 'Base help'],
        'topic' => ['type' => 'select', 'label' => 'Topic', 'required' => false, 'options' => ['general' => 'General']],
    ]);

    try {
        db()->prepare('UPDATE form_definitions SET translations = :translations WHERE slug = :slug')
            ->execute([
                'translations' => json_encode([
                    'sv' => [
                        'fields' => [
                            'name'  => ['label' => 'Namn', 'help' => 'Svensk hjälp'],
                            'topic' => ['label' => 'Ämne', 'options' => ['general' => 'Allmänt']],
                        ],
                    ],
                ], JSON_THROW_ON_ERROR),
                'slug' => $slug,
            ]);

        $render = static function (string $formType): string {
            $js   = [];
            $css  = [];
            $page = ['id' => 0];
            ob_start();
            component('contact-section', ['form_type' => $formType], $page, $js, $css);

            return (string) ob_get_clean();
        };

        $html = $render($slug);

        assert_contains('Namn', $html, 'the translated field label is used');
        assert_contains('Svensk hjälp', $html, 'the translated help text is used');
        assert_contains('Ämne', $html, 'the translated field label for a dropdown is used');
        assert_contains('Allmänt', $html, 'the translated option label is used');
        assert_not_contains('Base help', $html, 'the base help text is not shown when translated');

        db()->prepare('UPDATE form_definitions SET translations = :translations WHERE slug = :slug')
            ->execute([
                'translations' => json_encode([
                    'sv' => [
                        'fields' => [
                            'name'  => ['label' => 'Admin namn'],
                            'email' => ['label' => 'Admin e-post'],
                        ],
                    ],
                ], JSON_THROW_ON_ERROR),
                'slug' => 'contact',
            ]);

        $html = $render('contact');

        assert_contains('Admin namn', $html, 'a saved translation replaces a theme language override');
        assert_contains('Admin e-post', $html, 'the same applies to another field of the shipped form');
        assert_contains('Ämne', $html, 'fields without a saved translation still use the theme language');
    } finally {
        db()->prepare('DELETE FROM form_definitions WHERE slug = :slug')->execute(['slug' => $slug]);
        db()->prepare('UPDATE form_definitions SET translations = :translations WHERE slug = :slug')
            ->execute([
                'translations' => json_encode($oldContact, JSON_THROW_ON_ERROR),
                'slug' => 'contact',
            ]);

        if ($oldLocales === null) {
            db()->prepare("DELETE FROM settings WHERE `key` = 'locales'")->execute();
        } else {
            set_setting('locales', $oldLocales);
        }

        if ($localeWasSet) {
            locale_set_current($oldLocale);
        } else {
            unset($GLOBALS['cms_current_locale']);
        }

        settings_cache_clear();
        test_clear_cache_files();
    }
});

t('authoring helpers derive stable keys and parse option lines', function () {
    assert_eq('event-signup', form_slug_from_label('Event signup'));
    assert_eq('kontaktformular', form_slug_from_label('Kontaktformulär'));
    assert_eq('work_email', form_identifier_from_label('Work email'));
    assert_eq('fornamn', form_identifier_from_label('Förnamn'));
    assert_eq('field_2026', form_identifier_from_label('2026'));
    assert_eq('company_2', form_unique_identifier('Company', [], 'field', form_reserved_field_names()));
    assert_eq('option_2', form_unique_identifier('Option', ['option' => true], 'option'));

    $options = form_field_options_from_text("general: General question\ntravel: Travel plans\nMaybe");

    assert_eq([
        'general' => 'General question',
        'travel'  => 'Travel plans',
        'maybe'   => 'Maybe',
    ], $options);
    assert_eq("general: General question\ntravel: Travel plans\nmaybe: Maybe", form_field_options_text($options));
});

t('form definition validation catches malformed slugs, fields and options', function () {
    $good = [
        'label' => 'Contact',
        'fields' => [
            'name'  => ['type' => 'text', 'label' => 'Name', 'required' => true],
            'topic' => ['type' => 'select', 'label' => 'Topic', 'options' => ['general' => 'General']],
        ],
    ];

    assert_eq([], form_definition_problems('contact', $good));

    $problems = implode(' | ', form_definition_problems('Bad Slug', ['label' => '', 'fields' => []]));
    assert_contains('slug', $problems);
    assert_contains('no label', $problems);
    assert_contains('no fields', $problems);

    $problems = implode(' | ', form_definition_problems('contact', [
        'label' => 'Contact',
        'fields' => [
            'company' => ['type' => 'text', 'label' => 'Company'],
            'Bad-Name' => ['type' => 'text', 'label' => 'Bad name'],
            'colour' => ['type' => 'wibble', 'label' => 'Colour'],
            'subject' => ['type' => 'select', 'label' => 'Subject'],
            'reply' => ['type' => 'radio', 'label' => 'Reply', 'options' => ['email' => 'Email', 'phone' => '']],
            'empty' => ['type' => 'text', 'label' => ''],
        ],
        'notification_emails' => 'not-an-email',
    ]));

    assert_contains("field 'company' is reserved", $problems);
    assert_contains("field name 'Bad-Name'", $problems);
    assert_contains("unknown type 'wibble'", $problems);
    assert_contains("field 'subject' has no options", $problems);
    assert_contains("field 'reply' has an invalid option", $problems);
    assert_contains("field 'empty' has no label", $problems);
    assert_contains('invalid notification address list', $problems);

    $problems = implode(' | ', form_definition_problems('contact', $good + [
        'auto_reply_enabled' => true,
        'auto_reply_subject' => '',
        'auto_reply_body'    => '',
    ]));

    assert_contains('no auto-reply subject', $problems);
    assert_contains('no auto-reply message', $problems);

    $problems = implode(' | ', form_definition_problems('contact', $good + [
        'auto_reply_enabled' => true,
        'auto_reply_subject' => "Thanks\nBcc: someone@example.com",
        'auto_reply_body'    => 'Thanks for your message.',
    ]));

    assert_contains('auto-reply subject with a line break', $problems);

    assert_eq([], form_definition_problems('contact', $good + [
        'translations' => [
            'sv' => [
                'label'  => 'Kontakt',
                'fields' => [
                    'topic' => ['label' => 'Ämne', 'options' => ['general' => 'Allmänt']],
                ],
            ],
        ],
    ]), 'valid translations keep the definition healthy');

    $problems = implode(' | ', form_definition_problems('contact', $good + [
        'translations' => [
            'sv' => [
                'auto_reply_subject' => "Tack\nBcc: someone@example.com",
                'fields' => [
                    'topic' => ['options' => ['missing' => 'Missing']],
                    'ghost' => ['label' => 'Ghost'],
                ],
            ],
        ],
    ]));

    assert_contains('auto-reply subject with a line break', $problems);
    assert_contains("unknown option 'missing'", $problems);
    assert_contains("unknown field 'ghost'", $problems);
});

t('Health reports a malformed saved form definition', function () {
    $status = static function (array $checks): ?array {
        foreach ($checks as $check) {
            if (($check['label'] ?? '') === 'Form definitions') {
                return $check;
            }
        }

        return null;
    };

    $check = $status(health_checks());
    assert_eq('ok', $check['status'] ?? null, 'the seeded forms are healthy');

    form_definition_insert('broken-form', 'Broken', [
        'company' => ['type' => 'wibble', 'label' => ''],
    ]);

    try {
        $check = $status(health_checks());
        assert_eq('warn', $check['status'] ?? null, 'the broken form is reported');
        assert_contains("field 'company' is reserved", (string) ($check['detail'] ?? ''));
        assert_contains("unknown type 'wibble'", (string) ($check['detail'] ?? ''));
    } finally {
        db()->prepare('DELETE FROM form_definitions WHERE slug = :slug')->execute(['slug' => 'broken-form']);
    }
});

exit(test_summary());
