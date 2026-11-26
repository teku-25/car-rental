<?php
declare(strict_types=1);

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function csrfToken(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function verifyCsrf(): void
{
    if (!isset($_POST['_csrf'], $_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], (string) $_POST['_csrf'])) {
        http_response_code(419);
        exit('Session expired. Go back, refresh, and try again.');
    }
}

function currentUser(): ?array
{
    return $_SESSION['user'] ?? null;
}

function requireLogin(): void
{
    if (!currentUser()) {
        flash('Please sign in first.', 'warning');
        redirect('?page=login');
    }
}

function requireRole(array $roles): void
{
    requireLogin();
    if (!in_array(currentUser()['role'] ?? '', $roles, true)) {
        http_response_code(403);
        exit('You do not have permission to view this page.');
    }
}

function flash(string $message, string $type = 'success'): void
{
    $_SESSION['flash'] = ['message' => $message, 'type' => $type];
}

function redirect(string $to = './'): never
{
    header('Location: ' . $to);
    exit;
}

function bootstrapAdmin(): void
{
    $email = strtolower(trim((string) getenv('ADMIN_EMAIL')));
    $password = (string) getenv('ADMIN_PASSWORD');
    $passwordHash = (string) getenv('ADMIN_PASSWORD_HASH');
    if ($email === '' || ($passwordHash === '' && strlen($password) < 12)) {
        return;
    }
    $existing = dbList('users', ['email' => 'eq.' . $email, 'select' => 'id,role', 'limit' => '1']);
    if ($existing) {
        return;
    }
    dbInsert('users', [
        'full_name' => 'TEKU Administrator',
        'email' => $email,
        'password_hash' => $passwordHash !== '' ? $passwordHash : password_hash($password, PASSWORD_DEFAULT),
        'role' => 'admin',
        'is_active' => true,
    ]);
    if ($password !== '') {
        putenv('ADMIN_PASSWORD=');
        unset($_ENV['ADMIN_PASSWORD']);
    }
}

