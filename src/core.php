<?php
declare(strict_types=1);
// Copyright (C) 2026 Rózsár Gábor – Kernel Pánik YouTube csatorna
// SPDX-License-Identifier: GPL-2.0-only

const KP_STATUSES = [
    'uj' => 'Új',
    'folyamatban' => 'Folyamatban',
    'valaszra_var' => 'Válaszra vár',
    'lezart' => 'Lezárt',
];

function kp_config(): array {
    static $config = null;
    if ($config === null) {
        $path = getenv('KP_CONFIG') ?: '/etc/kp-helpdesk/config.php';
        if (!is_file($path)) { throw new RuntimeException('Hiányzó KP konfiguráció'); }
        $config = require $path;
        if (!is_array($config) || empty($config['db_path']) ) {
            throw new RuntimeException('Hibás KP konfiguráció');
        }
        date_default_timezone_set($config['timezone'] ?? 'Europe/Budapest');
    }
    return $config;
}

function kp_db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $config = kp_config();
        $pdo = new PDO('sqlite:' . $config['db_path'], null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 8,
        ]);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 8000');
    }
    return $pdo;
}

function kp_h(string|int|null $value): string {
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function kp_now(): int { return time(); }
function kp_app_url(): string { return rtrim((string)(kp_config()['app']['url'] ?? ''), '/'); }
function kp_appearance(): array { return kp_config()['appearance'] ?? []; }
function kp_title(): string { return (string)(kp_appearance()['site_title'] ?? 'KP Helpdesk'); }
function kp_password_valid(string $password, string $confirm): void {
    if (strlen($password)<10 || strlen($password)>256) { throw new InvalidArgumentException('A jelszó 10–256 karakter legyen.'); }
    if (!hash_equals($password,$confirm)) { throw new InvalidArgumentException('A két új jelszó nem egyezik.'); }
}
function kp_email_valid(string $email): string {
    $email=trim($email);
    if ($email !== '' && (strlen($email)>254 || filter_var($email,FILTER_VALIDATE_EMAIL)===false || preg_match('/[\r\n]/',$email))) {
        throw new InvalidArgumentException('Érvénytelen e-mail-cím.');
    }
    return $email;
}
function kp_internal_notes(int $id): array {
    return kp_query('SELECT n.*,u.display_name AS author_name FROM internal_notes n LEFT JOIN users u ON n.author_user_id=u.id WHERE n.ticket_id=? ORDER BY n.id',[$id])->fetchAll();
}
function kp_queue_email(string $recipient,string $subject,string $body): void {
    if (empty(kp_config()['smtp']['enabled']) || $recipient === '') { return; }
    kp_query('INSERT INTO mail_queue(recipient,subject,body,next_attempt_at,created_at) VALUES (?,?,?,?,?)',
        [$recipient,mb_substr(str_replace(["\r","\n"],' ',$subject),0,180),$body,kp_now(),kp_now()]);
}
// Minden értesítés a hibajegy adatbázis-tranzakciójában kerül a sorba.
function kp_notify_ticket(int $ticketId, string $event, ?int $actorId): void {
    if (empty(kp_config()['smtp']['enabled'])) { return; }
    $ticket=kp_ticket($ticketId);
    if (!$ticket) { return; }
    $subject=kp_title().' – #'.$ticketId.' '.($event==='created'?'új hibajegy':'hibajegy változás');
    $body="A hibajegy frissült.\n\n#{$ticketId}: {$ticket['title']}\nÁllapot: ".kp_status($ticket['status'])
        ."\nMegtekintés: ".kp_app_url().'/?page=ticket&id='.$ticketId."\n\nA részletekhez jelentkezz be a hibajegykezelőbe.\n";
    // Az admin minden publikus jegyváltozásról, az ügyfél a saját jegyéhez
    // érkező admin/agent válaszról vagy admin státuszmódosításról kap levelet.
    $people=kp_query("SELECT id,email FROM users WHERE role='admin' AND active=1 AND notify_changes=1 AND email<>''")->fetchAll();
    if (in_array($event,['agent_reply','admin_message','admin_change'],true)) {
        $owner=kp_query("SELECT id,email FROM users WHERE id=? AND active=1 AND notify_changes=1 AND email<>''",[$ticket['user_id']])->fetch();
        if ($owner) { $people[]=$owner; }
    }
    $seen=[];
    foreach ($people as $person) {
        $id=(int)$person['id'];
        if (($actorId !== null && $id===$actorId) || isset($seen[$id])) { continue; }
        $seen[$id]=true;
        kp_queue_email($person['email'],$subject,$body);
    }
}

function kp_date(?int $when): string { return $when ? date('Y.m.d. H:i', $when) : '–'; }
function kp_status(string $key): string { return KP_STATUSES[$key] ?? $key; }
function kp_query(string $sql, array $params = []): PDOStatement {
    $stmt = kp_db()->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}
function kp_audit(string $actor, string $action, ?int $ticket = null, string $details = '', ?int $user = null): void {
    kp_query('INSERT INTO audit_log(actor_type,actor_user_id,action,ticket_id,details,created_at) VALUES (?,?,?,?,?,?)',
        [$actor, $user, $action, $ticket, mb_substr($details, 0, 250), kp_now()]);
}
function kp_text(string $text, int $max = 5000): string {
    $text = trim($text);
    if ($text === '' || mb_strlen($text) > $max) { throw new InvalidArgumentException('Üres vagy túl hosszú szöveg (max. ' . $max . ' karakter).'); }
    return $text;
}
function kp_ticket(int $id): ?array {
    $stmt = kp_query('SELECT t.*,u.display_name AS owner_name,u.username AS owner_username FROM tickets t JOIN users u ON u.id=t.user_id WHERE t.id=?', [$id]);
    $result = $stmt->fetch();
    return $result ?: null;
}
function kp_messages(int $id): array {
    return kp_query('SELECT m.*, u.display_name AS author_name FROM messages m LEFT JOIN users u ON u.id=m.author_user_id WHERE m.ticket_id=? ORDER BY m.id', [$id])->fetchAll();
}
function kp_pending_condition(): string {
    // Lejárt agent-lease esetén a feladat újra felvehető.
    return "(status='uj' AND (claim_hash IS NULL OR claimed_until < :now1)) OR (status='folyamatban' AND claim_hash IS NOT NULL AND claimed_until < :now2)";
}
function kp_pending_rows(int $limit = 50): array {
    return kp_query('SELECT t.id,t.title,t.status,t.updated_at,t.revision,u.display_name AS user_name FROM tickets t JOIN users u ON u.id=t.user_id WHERE (' . kp_pending_condition() . ') ORDER BY t.created_at ASC LIMIT ' . max(1,min(100,$limit)),
        ['now1'=>kp_now(),'now2'=>kp_now()])->fetchAll();
}
function kp_request_id(mixed $value): int {
    if (!is_scalar($value) || filter_var((string) $value, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) === false) {
        throw new InvalidArgumentException('Hibás hibajegy-azonosító.');
    }
    return (int) $value;
}
function kp_api_key(): ?array {
    $entry = kp_query('SELECT token_hash,created_at FROM api_credentials WHERE id=1')->fetch();
    return $entry ?: null;
}
function kp_api_key_generate(): string {
    // Kizárólag egyszer megjelenített token; SQLite-ban csak SHA-256 lenyomat tárolódik.
    $token = bin2hex(random_bytes(32));
    $db = kp_db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        kp_query('INSERT INTO api_credentials(id,token_hash,created_at) VALUES (1,?,?) '
            . 'ON CONFLICT(id) DO UPDATE SET token_hash=excluded.token_hash, created_at=excluded.created_at',
            [hash('sha256', $token), kp_now()]);
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
    return $token;
}
function kp_api_key_revoke(): void {
    kp_query('DELETE FROM api_credentials WHERE id=1');
}

function kp_api_activity(string $action, ?int $count = null): void {
    if ($action === 'pending') {
        kp_query('UPDATE api_activity SET last_seen_at=?,last_pending_count=? WHERE id=1', [kp_now(),$count ?? 0]);
    } else {
        kp_query('UPDATE api_activity SET last_action_at=?,last_action=? WHERE id=1', [kp_now(),$action]);
    }
}
