<?php
declare(strict_types=1);
// Copyright (C) 2026 Rózsár Gábor – Kernel Pánik YouTube csatorna
// SPDX-License-Identifier: GPL-2.0-only
require_once __DIR__ . '/../src/core.php';

final class ApiProblem extends RuntimeException {
    public function __construct(string $message, public readonly int $httpCode=400) { parent::__construct($message); }
}
function api_send(array $data, int $code=200): never {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    exit;
}
function api_require_token(): void {
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!is_string($auth) || !preg_match('/^Bearer\s+([A-Za-z0-9._~+\/-]+)$/iD', $auth, $match)) {
        header('WWW-Authenticate: Bearer');
        throw new ApiProblem('API-kulcs szükséges.',401);
    }
    $current=kp_api_key();
    if (!$current || !hash_equals((string)$current['token_hash'],hash('sha256',$match[1]))) {
        throw new ApiProblem('Érvénytelen API-kulcs.',401);
    }
}
function api_json(): array {
    if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 32768) { throw new ApiProblem('Túl nagy kérés.',413); }
    $raw=file_get_contents('php://input',false,null,0,32769);
    if ($raw===false || strlen($raw)>32768) { throw new ApiProblem('Túl nagy kérés.',413); }
    $json=json_decode($raw,true);
    if (!is_array($json) || array_is_list($json)) { throw new ApiProblem('JSON objektum szükséges.'); }
    return $json;
}
function api_id(mixed $value): int {
    try { return kp_request_id($value); }
    catch (InvalidArgumentException $e) { throw new ApiProblem($e->getMessage()); }
}
function api_claim_valid(array $row, mixed $token): void {
    if (!is_string($token) || strlen($token)!==64 || !ctype_xdigit($token) || $row['claim_hash']===null ||
        !hash_equals((string)$row['claim_hash'],hash('sha256',$token))) {
        throw new ApiProblem('Hiányzó vagy lejárt foglalási jogosultság.',409);
    }
    if ((int)$row['claimed_until'] < kp_now()) {
        throw new ApiProblem('Lejárt a foglalás. A jegyet újra le kell foglalni.',409);
    }
}
function api_ticket_or_404(int $id): array {
    $t=kp_ticket($id);
    if (!$t) { throw new ApiProblem('Nem létező hibajegy.',404); }
    return $t;
}
function api_public_ticket(array $row): array {
    return [
        'id'=>(int)$row['id'], 'title'=>$row['title'], 'status'=>$row['status'],
        'user'=>['id'=>(int)$row['user_id'],'name'=>$row['owner_name'],'username'=>$row['owner_username']],
        'revision'=>(int)$row['revision'], 'created_at'=>(int)$row['created_at'],
        'updated_at'=>(int)$row['updated_at'],
        'internal_notes'=>array_map(static fn(array $n): array => ['id'=>(int)$n['id'],'body'=>$n['body'],'created_at'=>(int)$n['created_at']],kp_internal_notes((int)$row['id'])),
        'messages'=>array_map(static function (array $m): array {
            return ['id'=>(int)$m['id'], 'author_type'=>$m['author_type'],
                'author_name'=>$m['author_type']==='agent'?'Hermes AI':$m['author_name'],
                'author_user_id'=>$m['author_user_id'] === null ? null : (int)$m['author_user_id'],
                'message'=>$m['body'], 'created_at'=>(int)$m['created_at']];
        }, kp_messages((int)$row['id'])),
    ];
}

try {
    kp_config();
    if (PHP_SAPI !== 'cli' && (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS']==='off')) {
        throw new ApiProblem('Az API kizárólag HTTPS-en használható.',403);
    }
    api_require_token();
    $action=(string)($_GET['action'] ?? '');
    $method=$_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method==='GET' && $action==='pending') {
        $rows=kp_pending_rows();
        kp_api_activity('pending',count($rows));
        api_send(['tickets'=>$rows,'count'=>count($rows)]);
    }
    if ($method==='GET' && $action==='get') {
        $t=api_ticket_or_404(api_id($_GET['id'] ?? null));
        api_send(['ticket'=>api_public_ticket($t)]);
    }
    if ($method!=='POST' || !in_array($action,['claim','renew','reply','release','note'],true)) {
        header('Allow: GET, POST');
        throw new ApiProblem('Ismeretlen művelet vagy HTTP-metódus.',405);
    }
    $in=api_json();
    $id=api_id($in['id'] ?? null);
    $db=kp_db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $row=api_ticket_or_404($id);
        if ($action==='claim') {
            $claimable=($row['status']==='uj' && ($row['claim_hash']===null || (int)$row['claimed_until']<kp_now())) ||
                ($row['status']==='folyamatban' && $row['claim_hash']!==null && (int)$row['claimed_until']<kp_now());
            if (!$claimable) { throw new ApiProblem('A hibajegy már foglalt vagy nem feldolgozandó.',409); }
            $token=bin2hex(random_bytes(32));
            $expires=kp_now()+900;
            kp_query("UPDATE tickets SET status='folyamatban',claim_hash=?,claimed_until=?,claimed_by='hermes',updated_at=? WHERE id=?",
                [hash('sha256',$token),$expires,kp_now(),$id]);
            kp_audit('agent','ticket_claimed',$id);
            $ticket=api_public_ticket(api_ticket_or_404($id));
            $db->commit();
            kp_api_activity('claim');
            api_send(['claim_token'=>$token,'lease_expires_at'=>$expires,'ticket'=>$ticket]);
        }
        api_claim_valid($row,$in['claim_token'] ?? null);
        if ($action==='renew') {
            $expires=kp_now()+900;
            kp_query('UPDATE tickets SET claimed_until=? WHERE id=?',[$expires,$id]);
            $db->commit();
            kp_api_activity('renew');
            api_send(['ok'=>true,'lease_expires_at'=>$expires]);
        }
        if ($action==='release') {
            kp_query("UPDATE tickets SET status='uj',claim_hash=NULL,claimed_until=NULL,claimed_by=NULL,updated_at=? WHERE id=?",[kp_now(),$id]);
            kp_audit('agent','ticket_released',$id);
            $db->commit();
            kp_api_activity('release');
            api_send(['ok'=>true,'status'=>'uj']);
        }
        if ($action==='note') {
            if (!isset($in['expected_revision']) || !is_int($in['expected_revision']) || $in['expected_revision'] !== (int)$row['revision']) {
                throw new ApiProblem('Elavult jegyverzió.',409);
            }
            try { $note=kp_text(is_string($in['note'] ?? null)?$in['note']:'',2000); }
            catch (InvalidArgumentException $e) { throw new ApiProblem($e->getMessage()); }
            kp_query('INSERT INTO internal_notes(ticket_id,author_type,author_user_id,body,created_at) VALUES (?, ?, NULL, ?, ?)',
                [$id,'agent',$note,kp_now()]);
            kp_audit('agent','internal_note_added',$id);
            $db->commit();
            kp_api_activity('note');
            api_send(['ok'=>true,'id'=>$id]);
        }
        if (!isset($in['expected_revision']) || !is_int($in['expected_revision']) || $in['expected_revision'] !== (int)$row['revision']) {
            throw new ApiProblem('A hibajegy időközben változott. Olvasd újra, majd engedd fel a foglalást.',409);
        }
        try { $message=kp_text(is_string($in['message'] ?? null)?$in['message']:''); }
        catch (InvalidArgumentException $e) { throw new ApiProblem($e->getMessage()); }
        $status=$in['status'] ?? 'valaszra_var';
        if (!in_array($status,['lezart','valaszra_var','uj'],true)) { throw new ApiProblem('Érvénytelen célállapot.'); }
        kp_query('INSERT INTO messages(ticket_id,author_type,author_user_id,body,created_at) VALUES (?, ?, NULL, ?, ?)',
            [$id,'agent',$message,kp_now()]);
        kp_query('UPDATE tickets SET status=?,revision=revision+1,claim_hash=NULL,claimed_until=NULL,claimed_by=NULL,updated_at=?,closed_at=? WHERE id=?',
            [$status,kp_now(),$status==='lezart' ? kp_now() : null,$id]);
        kp_audit('agent','ticket_replied',$id,$status);
        kp_notify_ticket($id,'agent_reply',null);
        $db->commit();
        kp_api_activity('reply');
        api_send(['ok'=>true,'id'=>$id,'status'=>$status]);
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
} catch (ApiProblem $e) {
    api_send(['error'=>$e->getMessage()],$e->httpCode);
} catch (PDOException $e) {
    error_log('KP Helpdesk API DB: ' . $e->getMessage());
    api_send(['error'=>'Adatbázishiba.'],500);
} catch (Throwable $e) {
    error_log('KP Helpdesk API: ' . $e->getMessage());
    api_send(['error'=>'Belső hiba.'],500);
}
