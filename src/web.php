<?php
declare(strict_types=1);
// Copyright (C) 2026 Rózsár Gábor – Kernel Pánik YouTube csatorna
// SPDX-License-Identifier: GPL-2.0-only
require_once __DIR__ . '/core.php';

function kp_web_init(): void {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('X-Frame-Options: DENY');
    header("Content-Security-Policy: default-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'; object-src 'none'");
    header('Cache-Control: no-store, private');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');
    if (!$https && PHP_SAPI !== 'cli') { http_response_code(403); exit('A KP Helpdesk kizárólag HTTPS-en érhető el.'); }
    session_name('KPHELPDESK');
    session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$https,'httponly'=>true,'samesite'=>'Lax']);
    session_start();
}
function kp_csrf(): string {
    if (empty($_SESSION['csrf'])) { $_SESSION['csrf'] = bin2hex(random_bytes(32)); }
    return $_SESSION['csrf'];
}
function kp_csrf_input(): string {
    return '<input type="hidden" name="csrf" value="' . kp_h(kp_csrf()) . '">';
}
function kp_verify_csrf(): void {
    if (!isset($_POST['csrf']) || !is_string($_POST['csrf']) || !hash_equals(kp_csrf(), $_POST['csrf'])) {
        http_response_code(403);
        exit('Érvénytelen űrlapazonosító. Frissítsd az oldalt.');
    }
}
function kp_current_user(): ?array {
    $id = (int) ($_SESSION['uid'] ?? 0);
    if ($id < 1) { return null; }
    $user = kp_query('SELECT id,username,display_name,role,active,email,notify_changes,notify_daily,must_change_password FROM users WHERE id=?', [$id])->fetch();
    if (!$user || !$user['active']) { unset($_SESSION['uid']); return null; }
    return $user;
}
function kp_require_login(): array {
    $user = kp_current_user();
    if (!$user) { kp_redirect('?page=login'); }
    return $user;
}
function kp_require_admin(): array {
    $user = kp_require_login();
    if ($user['role'] !== 'admin') { http_response_code(403); exit('Nincs jogosultság.'); }
    return $user;
}
function kp_redirect(string $to): never {
    header('Location: /' . ltrim($to, '/'), true, 303);
    exit;
}
function kp_flash(string $type, string $message): void {
    $_SESSION['flash'] = ['type'=>$type,'message'=>$message];
}
function kp_page_start(string $title, ?array $user): void {
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    echo '<!doctype html><html lang="hu"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<title>' . kp_h($title) . ' | ' . kp_h(kp_title()) . '</title><link rel="stylesheet" href="/assets/style.css"><link rel="stylesheet" href="/assets/theme.css"><script src="/assets/form.js" defer></script></head><body>';
    echo '<header class="top"><div class="container top-inner"><a class="brand" href="/">' . kp_h(kp_title()) . '</a>';
    if ($user) {
        echo '<nav><a href="/">Hibajegyek</a>';
        if ($user['role'] === 'admin') { echo '<a href="/?page=users">Felhasználók</a><a href="/?page=api-key">API-kulcs</a><a href="/?page=activity">Tevékenység</a>'; }
        echo '<a href="/?page=profile">Profil</a><span class="nav-user">' . kp_h($user['display_name']) . '</span>';
        echo '<form method="post" action="/"><input type="hidden" name="action" value="logout">' . kp_csrf_input() . '<button class="btn btn-small ghost" type="submit">Kilépés</button></form></nav>';
    }
    echo '</div></header><main class="container"><div class="page-title"><h1>' . kp_h($title) . '</h1></div>';
    if ($flash) { echo '<div class="flash ' . ($flash['type'] === 'error' ? 'flash-error' : 'flash-ok') . '">' . kp_h($flash['message']) . '</div>'; }
}
function kp_page_end(): void {
    echo '</main><footer class="container foot">' . kp_h(kp_title()) . ' 1.1 · Debian 13 · SQLite · GPL-2.0-only</footer></body></html>';
}
function kp_badge(string $status): string {
    $safe = array_key_exists($status, KP_STATUSES) ? $status : 'uj';
    return '<span class="badge ' . kp_h($safe) . '">' . kp_h(kp_status($safe)) . '</span>';
}
function kp_ticket_access(int $id, array $user): array {
    $ticket = kp_ticket($id);
    if (!$ticket || ($user['role'] !== 'admin' && (int) $ticket['user_id'] !== (int) $user['id'])) {
        http_response_code(404);
        exit('A hibajegy nem található.');
    }
    return $ticket;
}
