<?php
declare(strict_types=1);
// Copyright (C) 2026 Rózsár Gábor – Kernel Pánik YouTube csatorna
// SPDX-License-Identifier: GPL-2.0-only
if(PHP_SAPI!=='cli') { exit(1); }
require_once __DIR__.'/../src/mailer.php';

function kp_in_window(string $at): bool {
    if (!preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/D',$at)) { throw new RuntimeException('Hibás HH:MM konfiguráció: '.$at); }
    $now=date('H:i');
    $a=explode(':',$at);$n=explode(':',$now);
    $expected=(int)$a[0]*60+(int)$a[1];$actual=(int)$n[0]*60+(int)$n[1];
    return $actual >= $expected && $actual < $expected + 5;
}
function kp_daily_reminders(): int {
    $config=kp_config();
    if (empty($config['smtp']['enabled']) || empty($config['daily_reminder']['enabled']) ||
        !kp_in_window((string)$config['daily_reminder']['send_at'])) { return 0; }
    $tickets=kp_query("SELECT id,title,status FROM tickets WHERE status<>'lezart' ORDER BY created_at ASC")->fetchAll();
    if (!$tickets) { return 0; }
    $admins=kp_query("SELECT id,email FROM users WHERE role='admin' AND active=1 AND notify_daily=1 AND email<>''")->fetchAll();
    $day=date('Y-m-d');$queued=0;
    foreach($admins as $admin) {
        $db=kp_db();$db->exec('BEGIN IMMEDIATE');
        try {
            $insert=kp_query('INSERT OR IGNORE INTO daily_reminder_runs(day,admin_user_id,created_at) VALUES (?,?,?)',[$day,$admin['id'],kp_now()]);
            if ($insert->rowCount()>0) {
                $body='Jelenleg '.count($tickets)." megoldatlan hibajegy van.\n\n";
                foreach($tickets as $ticket) {
                    $body.='#'.$ticket['id'].' '.str_replace(["\r","\n"],' ',$ticket['title']).' ['.kp_status($ticket['status'])."]\n"
                        .kp_app_url().'/?page=ticket&id='.$ticket['id']."\n\n";
                }
                $body.="A részletekhez jelentkezz be az adminfelületre.\n";
                kp_queue_email($admin['email'],kp_title().' – napi megoldatlan hibajegyek',$body);
                $queued++;
            }
            $db->commit();
        } catch(Throwable $e) { $db->rollBack();throw $e; }
    }
    return $queued;
}
function kp_sqlite_backup(): bool {
    $config=kp_config();$settings=$config['backup'] ?? [];
    if (empty($settings['enabled']) || !kp_in_window((string)$settings['at'])) { return false; }
    $dir=(string)$settings['directory'];
    if (!str_starts_with($dir,'/var/lib/kp-helpdesk/')) { throw new RuntimeException('Biztonsági okból a backup könyvtár a /var/lib/kp-helpdesk alatt legyen.'); }
    if (!is_dir($dir) && !mkdir($dir,0700,true)) { throw new RuntimeException('Mentési könyvtár nem hozható létre.'); }
    $day=date('Y-m-d');$dest=$dir.'/helpdesk-'.$day.'.sqlite';
    if (!is_file($dest)) {
        $tmp=tempnam($dir,'.backup-');
        if ($tmp===false) { throw new RuntimeException('Nem lehet létrehozni backup állományt.'); }
        try {
            $source=new SQLite3((string)$config['db_path'],SQLITE3_OPEN_READONLY);
            $target=new SQLite3($tmp,SQLITE3_OPEN_READWRITE|SQLITE3_OPEN_CREATE);
            if (!$source->backup($target)) { throw new RuntimeException('SQLite3::backup sikertelen.'); }
            $target->close();$source->close();
            chmod($tmp,0600);
            if (!rename($tmp,$dest)) { throw new RuntimeException('Backup átnevezése sikertelen.'); }
        } finally { if (is_file($tmp)) { unlink($tmp); } }
    }
    $keep=max(1,min(365,(int)($settings['keep_days']??7)));
    $threshold=strtotime('-'.($keep-1).' days',strtotime($day.' 00:00:00'));
    foreach(glob($dir.'/helpdesk-????-??-??.sqlite') ?: [] as $file) {
        if (preg_match('/helpdesk-(\d{4}-\d{2}-\d{2})\.sqlite$/',$file,$match) && strtotime($match[1].' 00:00:00')<$threshold) { unlink($file); }
    }
    return true;
}
try {
    kp_config();
    $daily=kp_daily_reminders();
    $backup=kp_sqlite_backup();
    $mail=kp_mail_queue_process();
    kp_query("DELETE FROM mail_queue WHERE status='sent' AND sent_at<?",[kp_now()-30*86400]);
    echo 'daily='.$daily.' backup='.(int)$backup.' sent='.$mail['sent'].' retry='.$mail['failed']."\n";
} catch(Throwable $e) {
    error_log('KP housekeeping error: '.$e->getMessage());
    exit(1);
}
