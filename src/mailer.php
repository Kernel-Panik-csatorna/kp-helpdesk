<?php
declare(strict_types=1);
// Copyright (C) 2026 Rózsár Gábor – Kernel Pánik YouTube csatorna
// SPDX-License-Identifier: GPL-2.0-only
require_once __DIR__.'/core.php';

final class KpSmtp {
    private $socket;
    private int $timeout;
    public function __construct(private array $settings) {
        $host=(string)($settings['host'] ?? '');
        $port=(int)($settings['port'] ?? 0);
        $mode=(string)($settings['encryption'] ?? 'starttls');
        $this->timeout=max(3,min(60,(int)($settings['timeout'] ?? 15)));
        if (!$host || preg_match('/[\r\n\s\/]/',$host) || $port<1 || $port>65535 || !in_array($mode,['none','starttls','tls'],true)) {
            throw new RuntimeException('Hibás SMTP-szerverbeállítás.');
        }
        if ($mode==='none' && (string)($settings['username'] ?? '')!=='') {
            throw new RuntimeException('Jelszavas SMTP csak titkosított kapcsolaton engedélyezett.');
        }
        $tlsOpts=['verify_peer'=>true,'verify_peer_name'=>true,'peer_name'=>$host,'SNI_enabled'=>true];
        if (!empty($settings['ca_file'])) { $tlsOpts['cafile']=(string)$settings['ca_file']; }
        $ctx=stream_context_create(['ssl'=>$tlsOpts]);
        $address=($mode==='tls'?'ssl://':'tcp://').$host.':'.$port;
        $code=0;$err='';
        $this->socket=@stream_socket_client($address,$code,$err,$this->timeout,STREAM_CLIENT_CONNECT,$ctx);
        if (!$this->socket) { throw new RuntimeException('SMTP csatlakozás sikertelen: '.$code); }
        stream_set_timeout($this->socket,$this->timeout);
        $this->expect([220]);
        $this->ehlo();
        if ($mode==='starttls') {
            $this->cmd('STARTTLS',[220]);
            if (@stream_socket_enable_crypto($this->socket,true,STREAM_CRYPTO_METHOD_TLS_CLIENT)!==true) {
                throw new RuntimeException('SMTP STARTTLS sikertelen.');
            }
            $this->ehlo();
        }
        $user=(string)($settings['username'] ?? '');
        if ($user!=='') {
            $path=(string)($settings['password_file'] ?? '');
            $password=@file_get_contents($path);
            if ($password===false) { throw new RuntimeException('Az SMTP-jelszófájl nem olvasható.'); }
            $password=rtrim($password,"\r\n");
            if ($password==='') { throw new RuntimeException('Üres SMTP-jelszó.'); }
            // AUTH PLAIN: TLS után. Az adatot nem naplózzuk.
            $this->cmd('AUTH PLAIN '.base64_encode("\0".$user."\0".$password),[235]);
        }
    }
    private function expect(array $codes): string {
        $last=''; $text='';
        for($i=0;$i<120;$i++) {
            $line=fgets($this->socket,4096);
            if ($line===false) { throw new RuntimeException('SMTP szerver megszakította a kapcsolatot.'); }
            $text.=$line;$last=$line;
            if (preg_match('/^[0-9]{3} /',$line)) { break; }
            if (!preg_match('/^[0-9]{3}-/',$line)) { throw new RuntimeException('Hibás SMTP-válasz.'); }
        }
        $status=(int)substr($last,0,3);
        if (!in_array($status,$codes,true)) { throw new RuntimeException('SMTP válaszkód: '.$status); }
        return $text;
    }
    private function cmd(string $cmd,array $codes): string {
        if (fwrite($this->socket,$cmd."\r\n")===false) { throw new RuntimeException('SMTP írási hiba.'); }
        return $this->expect($codes);
    }
    private function ehlo(): void { $this->cmd('EHLO kp-helpdesk',[250]); }
    public function send(string $to,string $subject,string $body): void {
        $from=(string)($this->settings['from_email'] ?? '');
        foreach([$to,$from] as $address) {
            if (!filter_var($address,FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/',$address)) {
                throw new RuntimeException('Érvénytelen küldő vagy címzett.');
            }
        }
        $fromName=(string)($this->settings['from_name'] ?? 'KP Helpdesk');
        $this->cmd('MAIL FROM:<'.$from.'>',[250]);
        $this->cmd('RCPT TO:<'.$to.'>',[250,251]);
        $this->cmd('DATA',[354]);
        $headers=[
            'From: '.mb_encode_mimeheader($fromName,'UTF-8','B')." <{$from}>",
            'To: <'.$to.'>',
            'Subject: '.mb_encode_mimeheader($subject,'UTF-8','B'),
            'Date: '.date(DATE_RFC2822),
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: quoted-printable',
            'X-Auto-Response-Suppress: All',
        ];
        $content=implode("\r\n",$headers)."\r\n\r\n".quoted_printable_encode($body);
        $content=str_replace(["\r\n","\r"],"\n",$content);
        $lines=explode("\n",$content);
        $content=implode("\r\n",array_map(static fn(string $line):string => str_starts_with($line,'.')?'.'.$line:$line,$lines));
        if (fwrite($this->socket,$content."\r\n.\r\n")===false) { throw new RuntimeException('SMTP levéltörzs írási hiba.'); }
        $this->expect([250]);
    }
    public function close(): void {
        if (is_resource($this->socket)) { @fwrite($this->socket,"QUIT\r\n"); @fclose($this->socket); }
    }
    public function __destruct() { $this->close(); }
}

function kp_mail_queue_process(int $max=15): array {
    if (empty(kp_config()['smtp']['enabled'])) { return ['sent'=>0,'failed'=>0]; }
    $sent=0;$failed=0;
    for($i=0;$i<$max;$i++) {
        $db=kp_db();$db->exec('BEGIN IMMEDIATE');
        try {
            $now=kp_now();
            $job=kp_query("SELECT * FROM mail_queue WHERE ((status='queued' AND next_attempt_at<=?) OR (status='sending' AND locked_at<?)) ORDER BY id LIMIT 1",
                [$now,$now-300])->fetch();
            if (!$job) { $db->commit();break; }
            kp_query("UPDATE mail_queue SET status='sending',locked_at=?,attempts=attempts+1 WHERE id=?",[$now,$job['id']]);
            $db->commit();
        } catch(Throwable $e) { $db->rollBack();throw $e; }
        try {
            $smtp=new KpSmtp(kp_config()['smtp']);
            $smtp->send($job['recipient'],$job['subject'],$job['body']);
            $smtp->close();
            kp_query("UPDATE mail_queue SET status='sent',sent_at=?,locked_at=NULL,last_error='' WHERE id=?",[kp_now(),$job['id']]);
            $sent++;
        } catch(Throwable $e) {
            $attempts=(int)$job['attempts']+1;
            $reason=mb_substr($e->getMessage(),0,180);
            $delay=min(86400,(int)(60*pow(2,min($attempts,10))));
            kp_query('UPDATE mail_queue SET status=?,locked_at=NULL,next_attempt_at=?,last_error=? WHERE id=?',
                [$attempts>=8?'failed':'queued',kp_now()+$delay,$reason,$job['id']]);
            $failed++;
            error_log('KP SMTP queue #'.$job['id'].': '.$reason);
        }
    }
    return ['sent'=>$sent,'failed'=>$failed];
}
