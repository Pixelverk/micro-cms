<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Promote a local site to production
|--------------------------------------------------------------------------
|
| The local development profile uses the three known demo accounts. Promotion
| switches the same install to production, creates real editor and
| administrator accounts, removes the demo accounts, reassigns their content,
| regenerates the signing secrets and rebuilds the derived data.
|
*/

/**
 * Demo accounts that still use their default password.
 *
 * @return list<array{id: int, username: string}>
 */
function promote_demo_accounts(PDO $pdo): array
{
    $rows = $pdo->query(
        "SELECT id, username, password_hash
         FROM users
         WHERE username IN ('admin', 'editor', 'author')"
    )->fetchAll(PDO::FETCH_ASSOC);

    $demo = [];

    foreach ($rows as $row) {
        $username = (string) ($row['username'] ?? '');

        if ($username !== '' && password_verify($username, (string) ($row['password_hash'] ?? ''))) {
            $demo[] = ['id' => (int) $row['id'], 'username' => $username];
        }
    }

    return $demo;
}


/**
 * Demo accounts to remove, after checking the new accounts do not collide
 * with accounts that stay.
 *
 * @return list<int>
 */
function promote_check_accounts(
    PDO $pdo,
    string $editorUser,
    string $editorEmail,
    string $adminUser,
    string $adminEmail
): array {
    $demoIds = array_map(
        static fn(array $row): int => (int) $row['id'],
        promote_demo_accounts($pdo)
    );
    $existing = $pdo->query('SELECT id, username, email FROM users')->fetchAll(PDO::FETCH_ASSOC);

    foreach ($existing as $row) {
        if (in_array((int) $row['id'], $demoIds, true)) {
            continue;
        }

        $takenUsername = strtolower((string) $row['username']);
        $takenEmail    = strtolower((string) $row['email']);

        if ($takenUsername === strtolower($adminUser) || $takenUsername === strtolower($editorUser)) {
            throw new RuntimeException('That username is already used by another account.');
        }

        if ($takenEmail === strtolower($adminEmail) || $takenEmail === strtolower($editorEmail)) {
            throw new RuntimeException('That email is already used by another account.');
        }
    }

    return $demoIds;
}


/**
 * @param array{site_url?: string, editor_user?: string, editor_email?: string, admin_user?: string, admin_email?: string} $input
 * @return list<string>
 */
function promote_problems(array $input): array
{
    $errors = [];
    $siteUrl = trim((string) ($input['site_url'] ?? ''));
    $editorUser = trim((string) ($input['editor_user'] ?? ''));
    $editorEmail = trim((string) ($input['editor_email'] ?? ''));
    $adminUser = trim((string) ($input['admin_user'] ?? ''));
    $adminEmail = trim((string) ($input['admin_email'] ?? ''));

    if (!validate_site_url($siteUrl)) {
        $errors[] = 'Site URL must be an absolute origin such as https://example.com.';
    }

    if (!preg_match('/^[a-z0-9._-]{3,32}$/', $editorUser)
        || !preg_match('/^[a-z0-9._-]{3,32}$/', $adminUser)
    ) {
        $errors[] = 'Usernames must be 3-32 characters of a-z, 0-9, dot, underscore or dash.';
    }

    if ($editorUser === $adminUser) {
        $errors[] = 'The editor and administrator usernames must differ.';
    }

    if (!validate_email($editorEmail) || !validate_email($adminEmail)) {
        $errors[] = 'Enter valid editor and administrator email addresses.';
    }

    if (strtolower($editorEmail) === strtolower($adminEmail)) {
        $errors[] = 'The editor and administrator emails must differ.';
    }

    return $errors;
}


/**
 * Convert the current local install into a production install.
 *
 * @param array{site_url: string, editor_user: string, editor_email: string, admin_user: string, admin_email: string} $input
 * @return array{ok: bool, site_url: string, safety: string, users: list<array{username: string, role: string, password: string}>, demo_removed: int, warnings: list<string>}
 */
function promote_site(array $input): array
{
    if (config('env') !== 'local') {
        throw new RuntimeException('This site is already configured for production.');
    }

    $problems = promote_problems($input);

    if ($problems) {
        throw new RuntimeException(implode(' ', $problems));
    }

    if (!config_file_writable()) {
        throw new RuntimeException('The config file is not writable: ' . config_file_path());
    }

    if (!is_file(STORAGE_PATH . '/data.sqlite')) {
        throw new RuntimeException('The database is missing. Set the site up first.');
    }

    $lock = restore_lock_acquire();

    if ($lock === false) {
        throw new RuntimeException('Another update or restore is already running. Try again when it finishes.');
    }

    $safety = '';
    $warnings = [];

    try {
        $editorPassword = bin2hex(random_bytes(16));
        $adminPassword = bin2hex(random_bytes(16));
        $siteUrl = trim((string) $input['site_url']);
        $editorUser = trim((string) $input['editor_user']);
        $editorEmail = trim((string) $input['editor_email']);
        $adminUser = trim((string) $input['admin_user']);
        $adminEmail = trim((string) $input['admin_email']);

        $pdo = db();

        // Fail before writing a safety backup when the new accounts collide
        // with accounts that will stay. Check again inside the transaction.
        promote_check_accounts($pdo, $editorUser, $editorEmail, $adminUser, $adminEmail);

        $safety = backup_local_create();

        $pdo->beginTransaction();

        try {
            $demoIds = promote_check_accounts($pdo, $editorUser, $editorEmail, $adminUser, $adminEmail);

            foreach ($demoIds as $demoId) {
                $pdo->prepare('DELETE FROM password_resets WHERE user_id = :id')
                    ->execute(['id' => $demoId]);
                $pdo->prepare('DELETE FROM users WHERE id = :id')
                    ->execute(['id' => $demoId]);
            }

            $editorId = promote_create_account($pdo, $editorUser, $editorEmail, 'editor', $editorPassword);
            $adminId = promote_create_account($pdo, $adminUser, $adminEmail, 'admin', $adminPassword);

            foreach ($demoIds as $demoId) {
                $pdo->prepare('UPDATE content SET created_by = :new WHERE created_by = :old')
                    ->execute(['new' => $adminId, 'old' => $demoId]);
                $pdo->prepare('UPDATE content SET updated_by = :new WHERE updated_by = :old')
                    ->execute(['new' => $adminId, 'old' => $demoId]);
                $pdo->prepare('UPDATE content_versions SET created_by = :new WHERE created_by = :old')
                    ->execute(['new' => $adminId, 'old' => $demoId]);
            }

            set_setting('site_url', $siteUrl);

            config_file_update([
                'env'             => 'production',
                'setup_completed' => true,
                'force_secrets'   => true,
            ]);

            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $exception;
        }

        try {
            site_origin(true);
            save_sitemap();
        } catch (Throwable $exception) {
            $warnings[] = 'The sitemap could not be regenerated: ' . $exception->getMessage();
        }

        try {
            search_reindex_all();
        } catch (Throwable $exception) {
            $warnings[] = 'The search index could not be rebuilt: ' . $exception->getMessage();
        }

        invalidate_cache();

        log_activity('site.promoted', 'site', null, 'Promoted the site to production', [
            'site_url'     => $siteUrl,
            'safety'       => $safety,
            'demo_removed' => count($demoIds),
        ]);

        return [
            'ok'           => true,
            'site_url'     => $siteUrl,
            'safety'       => $safety,
            'users'        => [
                ['username' => $editorUser, 'role' => 'editor', 'password' => $editorPassword],
                ['username' => $adminUser, 'role' => 'admin', 'password' => $adminPassword],
            ],
            'demo_removed' => count($demoIds),
            'warnings'     => $warnings,
        ];
    } finally {
        restore_lock_release($lock);
    }
}


function promote_create_account(PDO $pdo, string $username, string $email, string $role, string $password): int
{
    $pdo->prepare("
        INSERT INTO users (username, first_name, last_name, email, password_hash, role, created_at, last_login)
        VALUES (:username, NULL, NULL, :email, :password_hash, :role, :created_at, NULL)
    ")->execute([
        'username'      => $username,
        'email'         => $email,
        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        'role'          => $role,
        'created_at'    => time(),
    ]);

    return (int) $pdo->lastInsertId();
}
