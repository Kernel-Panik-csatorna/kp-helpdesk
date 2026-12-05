<?php
declare(strict_types=1);
// Copyright (C) 2026 Rózsár Gábor – Kernel Pánik YouTube csatorna
// SPDX-License-Identifier: GPL-2.0-only
require_once __DIR__ . '/../src/web.php';
kp_web_init();

function form_string(string $key): string {
    return is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
}
function password_input(string $name,string $label,string $autocomplete='new-password',bool $required=true): string {
    static $counter=0;
    $id='pw_'.(++$counter);
    return '<label>'.kp_h($label).'<span class="password-box"><input id="'.$id.'" name="'.kp_h($name).'" type="password" autocomplete="'.kp_h($autocomplete).'" '.($required?'required ':'').'minlength="10" maxlength="256"><button type="button" class="password-eye" data-password-toggle="'.$id.'" aria-label="Jelszó megjelenítése" title="Jelszó megjelenítése" aria-pressed="false"><svg class="eye-open" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M2 12s3.7-7 10-7 10 7 10 7-3.7 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg><svg class="eye-closed" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M3 3l18 18M10.5 5.2c.5-.1 1-.2 1.5-.2 6.3 0 10 7 10 7a18 18 0 0 1-3.6 4.2M6.5 6.5C3.6 8.6 2 12 2 12s3.7 7 10 7c1.7 0 3.2-.5 4.6-1.3"/></svg></button></span></label>';
}
function show_error(string $message, string $redirect = ''): never {
    kp_flash('error', $message);
    kp_redirect($redirect ?: '/');
}

$action = form_string('action');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    kp_verify_csrf();
    try {
        if ($action === 'login') {
            $username = trim(form_string('username'));
            $password = form_string('password');
            $ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 0, 60);
            $window = kp_now() - 900;
            $fails = (int) kp_query('SELECT COUNT(*) FROM login_failures WHERE ip=? AND created_at>=?', [$ip, $window])->fetchColumn();
            if ($fails >= 10) { throw new InvalidArgumentException('Túl sok sikertelen próbálkozás. Próbáld újra 15 perc múlva.'); }
            $candidate = kp_query('SELECT * FROM users WHERE username=? COLLATE NOCASE AND active=1', [$username])->fetch();
            if (!$candidate || !password_verify($password, $candidate['password_hash'])) {
                kp_query('INSERT INTO login_failures(ip,created_at) VALUES (?,?)', [$ip,kp_now()]);
                throw new InvalidArgumentException('Hibás felhasználónév vagy jelszó.');
            }
            kp_query('DELETE FROM login_failures WHERE ip=? OR created_at<?', [$ip,$window]);
            session_regenerate_id(true);
            $_SESSION['uid'] = (int) $candidate['id'];
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            kp_audit('user', 'login', null, $candidate['username'], (int)$candidate['id']);
            kp_redirect(!empty($candidate['must_change_password'])?'?page=profile':'/');
        }
        $user = kp_require_login();
        if ($action === 'logout') {
            $_SESSION = [];
            session_destroy();
            kp_redirect('?page=login');
        }
        if (!empty($user['must_change_password']) && !in_array($action,['change_password','logout'],true)) {
            throw new InvalidArgumentException('Előbb változtasd meg a kezdeti jelszavadat.');
        }
        if ($action === 'change_password') {
            $candidate=kp_query('SELECT password_hash FROM users WHERE id=?',[$user['id']])->fetch();
            if (!$candidate || !password_verify(form_string('old_password'),$candidate['password_hash'])) {
                throw new InvalidArgumentException('A régi jelszó hibás.');
            }
            $new=form_string('new_password');
            kp_password_valid($new,form_string('new_password_confirm'));
            if (hash_equals(form_string('old_password'),$new)) { throw new InvalidArgumentException('Az új jelszó különbözzön a régitől.'); }
            kp_query('UPDATE users SET password_hash=?,must_change_password=0 WHERE id=?',[password_hash($new,PASSWORD_DEFAULT),$user['id']]);
            session_regenerate_id(true);
            kp_audit('user','password_changed',null,'',(int)$user['id']);
            kp_flash('ok','A jelszavad megváltozott.');
            kp_redirect('?page=profile');
        }
        if ($action === 'save_profile') {
            $email=kp_email_valid(form_string('email'));
            $notify=form_string('notify_changes')==='1'?1:0;
            $daily=$user['role']==='admin' && form_string('notify_daily')==='1'?1:0;
            kp_query('UPDATE users SET email=?,notify_changes=?,notify_daily=? WHERE id=?',[$email,$notify,$daily,$user['id']]);
            kp_audit('user','profile_updated',null,'',(int)$user['id']);
            kp_flash('ok','Értesítési beállítások elmentve.');
            kp_redirect('?page=profile');
        }
        if ($action === 'send_test_email') {
            kp_require_admin();
            if (empty(kp_config()['smtp']['enabled'])) { throw new InvalidArgumentException('Az SMTP küldés le van tiltva a konfigurációban.'); }
            if (!$user['email']) { throw new InvalidArgumentException('Előbb adj meg saját e-mail-címet a profilodban.'); }
            kp_queue_email((string)$user['email'],kp_title().' – SMTP teszt',"Ez egy tesztlevél a KP Helpdesk 1.1 rendszertől.\n");
            kp_flash('ok','A tesztlevél bekerült a küldési sorba. Az eredményt a levélnaplóban ellenőrizd.');
            kp_redirect('?page=profile');
        }
        if ($action === 'add_internal_note') {
            kp_require_admin();
            $id=kp_request_id(form_string('id'));
            kp_ticket_access($id,$user);
            $body=kp_text(form_string('body'),2000);
            kp_query("INSERT INTO internal_notes(ticket_id,author_type,author_user_id,body,created_at) VALUES (?,'admin',?,?,?)",[$id,$user['id'],$body,kp_now()]);
            kp_audit('admin','internal_note_added',$id,'',(int)$user['id']);
            kp_flash('ok','Belső jegyzet mentve.');
            kp_redirect('?page=ticket&id='.$id);
        }
        if ($action === 'create_ticket') {
            $title = kp_text(form_string('title'), 140);
            $body = kp_text(form_string('body'));
            $db = kp_db();
            $db->beginTransaction();
            try {
                kp_query('INSERT INTO tickets(user_id,title,status,revision,created_at,updated_at) VALUES (?, ?, ?, 1, ?, ?)',
                    [(int)$user['id'], $title, 'uj', kp_now(), kp_now()]);
                $id = (int)$db->lastInsertId();
                kp_query('INSERT INTO messages(ticket_id,author_type,author_user_id,body,created_at) VALUES (?,?,?,?,?)',
                    [$id, $user['role']==='admin' ? 'admin' : 'user',(int)$user['id'],$body,kp_now()]);
                kp_audit('user', 'ticket_created', $id, '', (int)$user['id']);
                kp_notify_ticket($id,'created',(int)$user['id']);
                $db->commit();
            } catch (Throwable $e) { $db->rollBack(); throw $e; }
            kp_flash('ok', 'A hibajegy létrejött.');
            kp_redirect('?page=ticket&id=' . $id);
        }
        if ($action === 'message') {
            $id = kp_request_id(form_string('id'));
            kp_ticket_access($id,$user);
            $body = kp_text(form_string('body'));
            $db = kp_db();
            $db->exec('BEGIN IMMEDIATE');
            try {
                $current = kp_ticket($id);
                $activeClaim = $current['claim_hash'] !== null && (int) $current['claimed_until'] >= kp_now();
                $status = $user['role'] === 'admin' ? 'valaszra_var' : ($activeClaim ? 'folyamatban' : 'uj');
                kp_query('INSERT INTO messages(ticket_id,author_type,author_user_id,body,created_at) VALUES (?,?,?,?,?)',
                    [$id, $user['role']==='admin' ? 'admin' : 'user', (int)$user['id'], $body,kp_now()]);
                // Admin válasza érvényteleníti az esetleg futó agent-foglalást.
                if ($user['role'] === 'admin') {
                    kp_query('UPDATE tickets SET revision=revision+1,status=?,updated_at=?,closed_at=NULL,claim_hash=NULL,claimed_until=NULL,claimed_by=NULL WHERE id=?',
                        [$status,kp_now(),$id]);
                } else {
                    kp_query('UPDATE tickets SET revision=revision+1,status=?,updated_at=?,closed_at=NULL WHERE id=?',[$status,kp_now(),$id]);
                }
                kp_audit('user','message_added',$id,'',(int)$user['id']);
                kp_notify_ticket($id,$user['role']==='admin'?'admin_message':'customer_message',(int)$user['id']);
                $db->commit();
            } catch (Throwable $e) { $db->rollBack(); throw $e; }
            kp_flash('ok','Az üzenet elküldve.');
            kp_redirect('?page=ticket&id=' . $id);
        }
        if ($action === 'close_ticket') {
            $id = kp_request_id(form_string('id'));
            kp_ticket_access($id, $user);
            $db = kp_db();
            $db->exec('BEGIN IMMEDIATE');
            try {
                $current = kp_ticket_access($id, $user);
                if ($current['status'] !== 'lezart') {
                    // A felhasználó lezárása megszünteti a foglalást, és új revíziót ad.
                    // Így a közben futó agent régi claim_token-je és revíziója érvénytelen.
                    kp_query("UPDATE tickets SET status='lezart',closed_at=?,updated_at=?,revision=revision+1,"
                        . "claim_hash=NULL,claimed_until=NULL,claimed_by=NULL WHERE id=?",
                        [kp_now(), kp_now(), $id]);
                    kp_audit('user', 'ticket_closed_by_user', $id, '', (int)$user['id']);
                    kp_notify_ticket($id,$user['role']==='admin'?'admin_change':'customer_closed',(int)$user['id']);
                }
                $db->commit();
            } catch (Throwable $e) { $db->rollBack(); throw $e; }
            kp_flash('ok', 'A hibajegy lezárva.');
            kp_redirect('?page=ticket&id=' . $id);
        }
        if (in_array($action, ['api_key_generate','api_key_revoke'], true)) {
            kp_require_admin();
            if ($action === 'api_key_generate') {
                $_SESSION['new_api_token'] = kp_api_key_generate();
                kp_audit('admin', 'api_key_generated', null, 'Az előző kulcs érvénytelenítve.', (int)$user['id']);
                kp_flash('ok', 'Új API-kulcs létrehozva. Másold ki most, később nem jeleníthető meg.');
            } else {
                if (form_string('confirm') !== 'yes') {
                    throw new InvalidArgumentException('A visszavonást meg kell erősíteni.');
                }
                kp_api_key_revoke();
                unset($_SESSION['new_api_token']);
                kp_audit('admin', 'api_key_revoked', null, 'Az API-kulcs visszavonva.', (int)$user['id']);
                kp_flash('ok', 'Az API-kulcs visszavonva. A Hermes jelenleg nem tud csatlakozni.');
            }
            kp_redirect('?page=api-key');
        }
        if ($action === 'set_status') {
            kp_require_admin();
            $id = kp_request_id(form_string('id'));
            kp_ticket_access($id,$user);
            $status = form_string('status');
            if (!in_array($status, ['uj','valaszra_var','lezart'], true)) { throw new InvalidArgumentException('Érvénytelen állapot.'); }
            kp_query('UPDATE tickets SET status=?,closed_at=?,updated_at=?,revision=revision+1,claim_hash=NULL,claimed_until=NULL,claimed_by=NULL WHERE id=?',
                [$status,$status==='lezart' ? kp_now() : null,kp_now(),$id]);
            kp_audit('admin','status_changed',$id,kp_status($status),(int)$user['id']);
            kp_notify_ticket($id,'admin_change',(int)$user['id']);
            kp_flash('ok','Az állapot módosítva.');
            kp_redirect('?page=ticket&id=' . $id);
        }
        if (in_array($action, ['create_user','reset_password','toggle_user'], true)) {
            kp_require_admin();
            if ($action === 'create_user') {
                $username = trim(form_string('username'));
                $display = kp_text(form_string('display_name'),100);
                $password = form_string('password');
                $role = form_string('role');
                if (!preg_match('/^[a-zA-Z0-9._-]{3,32}$/D', $username)) { throw new InvalidArgumentException('Felhasználónév: 3–32 angol betű, szám, pont, kötőjel vagy aláhúzás.'); }
                kp_password_valid($password,form_string('password_confirm'));
                if (!in_array($role,['user','admin'],true)) { throw new InvalidArgumentException('Érvénytelen szerepkör.'); }
                $email=kp_email_valid(form_string('email'));
                kp_query('INSERT INTO users(username,display_name,password_hash,role,active,created_at,email,must_change_password) VALUES (?,?,?,?,1,?,?,1)',
                    [$username,$display,password_hash($password,PASSWORD_DEFAULT),$role,kp_now(),$email]);
                kp_audit('admin','user_created',null,$username,(int)$user['id']);
                kp_flash('ok','Felhasználó létrehozva: ' . $username);
            } else {
                $id = kp_request_id(form_string('id'));
                $target = kp_query('SELECT * FROM users WHERE id=?', [$id])->fetch();
                if (!$target) { throw new InvalidArgumentException('Nincs ilyen felhasználó.'); }
                if ($action === 'reset_password') {
                    $password = form_string('password');
                    kp_password_valid($password,form_string('password_confirm'));
                    kp_query('UPDATE users SET password_hash=?,must_change_password=1 WHERE id=?',[password_hash($password,PASSWORD_DEFAULT),$id]);
                    kp_audit('admin','password_reset',null,$target['username'],(int)$user['id']);
                    kp_flash('ok','A jelszó módosítva.');
                } else {
                    if ((int)$id === (int)$user['id']) { throw new InvalidArgumentException('A saját fiókodat nem tilthatod le.'); }
                    if ($target['role']==='admin' && $target['active']) {
                        $admins=(int)kp_query("SELECT COUNT(*) FROM users WHERE role='admin' AND active=1")->fetchColumn();
                        if ($admins<=1) { throw new InvalidArgumentException('Az utolsó aktív admin nem tiltható le.'); }
                    }
                    $new=(int)!$target['active'];
                    kp_query('UPDATE users SET active=? WHERE id=?',[$new,$id]);
                    kp_audit('admin','user_active_changed',null,$target['username'].'=' . $new,(int)$user['id']);
                    kp_flash('ok','A fiók állapota módosítva.');
                }
            }
            kp_redirect('?page=users');
        }
        throw new InvalidArgumentException('Ismeretlen művelet.');
    } catch (PDOException $e) {
        error_log('KP DB error: ' . $e->getMessage());
        $msg = str_contains($e->getMessage(), 'UNIQUE constraint') ? 'Ez a felhasználónév már foglalt.' : 'Adatbázishiba. Ellenőrizd a szervernaplót.';
        show_error($msg, $action === 'login' ? '?page=login' : ($action === 'create_user' ? '?page=users' : '/'));
    } catch (InvalidArgumentException $e) {
        show_error($e->getMessage(),$action === 'login' ? '?page=login' : (in_array($action,['create_user','reset_password','toggle_user'],true) ? '?page=users' : (in_array($action,['api_key_generate','api_key_revoke'],true) ? '?page=api-key' : (in_array($action,['change_password','save_profile','send_test_email'],true) ? '?page=profile' : '/'))));
    }
}

$user = kp_current_user();
$page = is_string($_GET['page'] ?? null) ? $_GET['page'] : 'tickets';
if (!$user) {
    kp_page_start('Bejelentkezés',null);
    echo '<section class="panel login-panel"><p class="muted">A hibajegyek megtekintéséhez jelentkezz be.</p>';
    echo '<form method="post" action="/"><input type="hidden" name="action" value="login">' . kp_csrf_input();
    echo '<label>Felhasználónév<input name="username" autocomplete="username" maxlength="32" required autofocus></label>';
    echo password_input('password','Jelszó','current-password');
    echo '<button class="btn primary" type="submit">Belépés</button></form></section>';
    kp_page_end(); exit;
}
if (!empty($user['must_change_password']) && $page!=='profile') {
    kp_redirect('?page=profile');
}
if ($page==='profile') {
    kp_page_start('Saját profil',$user);
    if (!empty($user['must_change_password'])) {
        echo '<div class="notice">Első belépés: kötelező megváltoztatni az admin által beállított kezdeti jelszót.</div>';
    }
    echo '<div class="profile-grid"><section class="panel"><h2>Jelszó módosítása</h2><form method="post" action="/">'
        .'<input type="hidden" name="action" value="change_password">'.kp_csrf_input();
    echo password_input('old_password','Régi jelszó','current-password')
        .password_input('new_password','Új jelszó (min. 10 karakter)')
        .password_input('new_password_confirm','Új jelszó még egyszer');
    echo '<button class="btn primary" type="submit">Jelszó megváltoztatása</button></form></section>';
    if (empty($user['must_change_password'])) {
        echo '<section class="panel"><h2>E-mail-értesítések</h2><form method="post" action="/">'
            .'<input type="hidden" name="action" value="save_profile">'.kp_csrf_input();
        echo '<label>E-mail-cím<input type="email" name="email" maxlength="254" value="'.kp_h($user['email']).'" placeholder="nev@pelda.hu"></label>';
        echo '<label class="checkbox-line"><input type="checkbox" name="notify_changes" value="1" '.($user['notify_changes']?'checked':'').'> Értesítést kérek a hibajegyek változásairól</label>';
        if ($user['role']==='admin') {
            echo '<label class="checkbox-line"><input type="checkbox" name="notify_daily" value="1" '.($user['notify_daily']?'checked':'').'> Napi összefoglalót kérek a megoldatlan hibajegyekről</label>';
            echo '<p class="muted">A küldés időpontját a rendszergazda a központi konfigurációban állíthatja be.</p>';
        }
        echo '<button class="btn primary" type="submit">Beállítások mentése</button></form>';
        if ($user['role']==='admin') {
            echo '<hr><form method="post" action="/"><input type="hidden" name="action" value="send_test_email">'
                .kp_csrf_input().'<button class="btn" type="submit">SMTP tesztlevél küldése</button></form>';
        }
        echo '</section>';
    }
    echo '</div>';kp_page_end();exit;
}
if ($page==='new') {
    kp_page_start('Új hibajegy',$user);
    echo '<section class="panel"><form method="post" action="/"><input type="hidden" name="action" value="create_ticket">'.kp_csrf_input();
    echo '<label>Tárgy<input name="title" maxlength="140" required placeholder="Például: Nem tölthetők le a dokumentumok"></label>';
    echo '<label>Hiba leírása<textarea name="body" rows="8" maxlength="5000" required placeholder="Mi nem működik? Mit látsz? Korábban működött?"></textarea></label>';
    echo '<button class="btn primary" type="submit">Hibajegy beküldése</button> <a class="btn" href="/">Mégsem</a></form></section>';
    kp_page_end(); exit;
}
if ($page==='ticket') {
    $id=kp_request_id($_GET['id'] ?? null);
    $ticket=kp_ticket_access($id,$user);
    kp_page_start('Hibajegy #' . $id,$user);
    echo '<div class="panel"><div class="ticket-heading"><div><h2>'.kp_h($ticket['title']).'</h2><p class="muted">Beküldte: '.kp_h($ticket['owner_name']).' · '.kp_date((int)$ticket['created_at']).'</p></div>'.kp_badge($ticket['status']).'</div></div>';
    echo '<h2 class="section-heading">Üzenetváltás</h2><section class="messages">';
    foreach(kp_messages($id) as $msg) {
        $name=$msg['author_type']==='agent'?'Hermes AI':($msg['author_name'] ?: 'Felhasználó');
        echo '<article class="message '.kp_h($msg['author_type']).'"><div class="message-meta"><strong>'.kp_h($name).'</strong><span>'.kp_date((int)$msg['created_at']).'</span></div><div class="message-text">'.nl2br(kp_h($msg['body'])).'</div></article>';
    }
    echo '</section>';
    if ($user['role']==='admin') {
        echo '<section class="panel"><h2>Belső rendszergazdai napló – csak adminnak</h2>';
        foreach (kp_internal_notes($id) as $note) {
            echo '<article class="note"><div class="note-meta">'.kp_h($note['author_type']==='agent'?'Hermes AI':($note['author_name'] ?: 'Admin')).' · '.kp_date((int)$note['created_at']).'</div>'
                .'<div>'.nl2br(kp_h($note['body'])).'</div></article>';
        }
        echo '<form method="post" action="/"><input type="hidden" name="action" value="add_internal_note"><input type="hidden" name="id" value="'.$id.'">'.kp_csrf_input();
        echo '<label>Új belső jegyzet<textarea name="body" maxlength="2000" rows="3" required></textarea></label><button class="btn" type="submit">Belső jegyzet hozzáadása</button></form></section>';
    }
    if ($user['role'] !== 'admin' && $ticket['status'] !== 'lezart') {
        echo '<section class="panel"><h2>Megoldódott a probléma?</h2>';
        echo '<p class="muted">Ha már minden működik, a hibajegyet te is lezárhatod. Ezzel az esetleg folyamatban lévő AI-feldolgozás is megszakad a jegyen.</p>';
        echo '<form method="post" action="/"><input type="hidden" name="action" value="close_ticket">'
            . '<input type="hidden" name="id" value="'.$id.'">'.kp_csrf_input()
            . '<button class="btn primary" type="submit">Megoldódott, lezárom</button></form></section>';
    }
    echo '<section class="panel"><h2>Válasz írása</h2><form method="post" action="/"><input type="hidden" name="action" value="message"><input type="hidden" name="id" value="'.$id.'">'.kp_csrf_input();
    echo '<label>Üzenet<textarea name="body" maxlength="5000" rows="5" required></textarea></label><button class="btn primary" type="submit">Válasz küldése</button></form></section>';
    if($user['role']==='admin') {
        echo '<section class="panel"><h2>Adminisztrátori állapotkezelés</h2><p class="muted">Az állapot kézi módosítása érvényteleníti az esetleg futó AI-foglalást.</p>';
        echo '<form class="inline-form" method="post" action="/"><input type="hidden" name="action" value="set_status"><input type="hidden" name="id" value="'.$id.'">'.kp_csrf_input();
        echo '<select name="status"><option value="uj">Új (újrafeldolgozás)</option><option value="valaszra_var">Válaszra vár</option><option value="lezart">Lezárt</option></select><button class="btn" type="submit">Állapot mentése</button></form></section>';
    }
    kp_page_end();exit;
}
if ($page==='api-key') {
    kp_require_admin();
    kp_page_start('API-hozzáférés', $user);
    $key = kp_api_key();
    $justCreated = $_SESSION['new_api_token'] ?? null;
    unset($_SESSION['new_api_token']);
    echo '<section class="panel"><h2>Hermes API-kulcs</h2>';
    echo '<p class="muted">A webes felhasználók nem ezt a kulcsot használják. A kulcs törlése vagy cseréje azonnal letiltja a régi tokent; a Hermes gépén külön frissíteni kell.</p>';
    echo '<p><strong>Állapot:</strong> ' . ($key ? 'Aktív · létrehozva: '.kp_date((int)$key['created_at']) : 'Nincs aktív API-kulcs') . '</p>';
    if (is_string($justCreated)) {
        echo '<div class="api-token-result"><p><strong>Új API-kulcs – csak most látható:</strong></p>';
        echo '<code id="new-api-token">'.kp_h($justCreated).'</code>';
        echo '<p class="muted">Másold ki, majd írd be a Hermes gépének helyi konfigurációjába. Frissítés után ellenőrizd az API-kapcsolatot.</p></div>';
    }
    echo '<form method="post" action="/"><input type="hidden" name="action" value="api_key_generate">'.kp_csrf_input();
    echo '<button class="btn primary" type="submit">'.($key ? 'Új kulcs generálása (régi cseréje)' : 'API-kulcs létrehozása').'</button></form>';
    if ($key) {
        echo '<hr><form method="post" action="/"><input type="hidden" name="action" value="api_key_revoke">'.kp_csrf_input();
        echo '<label class="confirm"><input type="checkbox" name="confirm" value="yes" required> Megerősítem, hogy az aktuális API-kulcsot visszavonom, így a Hermes hozzáférése megszűnik.</label>';
        echo '<button class="btn danger" type="submit">Aktuális API-kulcs törlése</button></form>';
    }
    echo '</section>';
    kp_page_end(); exit;
}
if ($page==='users') {
    kp_require_admin();kp_page_start('Felhasználók',$user);
    echo '<section class="panel"><h2>Új felhasználó</h2><form method="post" action="/"><input type="hidden" name="action" value="create_user">'.kp_csrf_input();
    echo '<div class="form-grid"><label>Felhasználónév<input name="username" maxlength="32" required placeholder="pl. kovacs.anna"></label><label>Teljes név<input name="display_name" maxlength="100" required></label></div>';
    echo '<div class="form-grid">'.password_input('password','Kezdeti jelszó (min. 10 karakter)').password_input('password_confirm','Jelszó még egyszer').'</div>';
    echo '<div class="form-grid"><label>E-mail-cím (nem kötelező)<input type="email" name="email" maxlength="254"></label><label>Szerepkör<select name="role"><option value="user">Felhasználó</option><option value="admin">Admin</option></select></label></div>';
    echo '<p class="muted">Az új felhasználó az első belépéskor köteles jelszót változtatni.</p>';
    echo '<button class="btn primary">Felhasználó létrehozása</button></form></section>';
    $users=kp_query('SELECT id,username,display_name,role,active,created_at,email FROM users ORDER BY id')->fetchAll();
    echo '<section class="panel"><h2>Fiókok</h2><div class="user-grid">';
    foreach($users as $u) {
        echo '<article class="user-card"><div><strong>'.kp_h($u['display_name']).'</strong><div class="muted">'.kp_h($u['username']).' · '.($u['role']==='admin'?'Admin':'Felhasználó').' · '.($u['active']?'Aktív':'Letiltva').' · '.kp_h($u['email']).'</div></div>';
        echo '<form method="post" action="/" class="inline-form"><input type="hidden" name="action" value="reset_password"><input type="hidden" name="id" value="'.$u['id'].'">'.kp_csrf_input();
        echo password_input('password','Új jelszó').password_input('password_confirm','Jelszó még egyszer').'<button class="btn btn-small" type="submit">Admin jelszó-visszaállítás</button></form>';
        if((int)$u['id']!==(int)$user['id']) {
            echo '<form method="post" action="/"><input type="hidden" name="action" value="toggle_user"><input type="hidden" name="id" value="'.$u['id'].'">'.kp_csrf_input();
            echo '<button class="btn btn-small ghost" type="submit">'.($u['active']?'Letiltás':'Aktiválás').'</button></form>';
        }
        echo '</article>';
    }
    echo '</div></section>'; kp_page_end();exit;
}
if($page==='activity') {
    kp_require_admin();kp_page_start('Tevékenység',$user);
    $a=kp_query('SELECT * FROM api_activity WHERE id=1')->fetch();
    echo '<div class="stats"><div class="stat"><div class="stat-value">'.kp_date($a['last_seen_at'] === null ? null : (int)$a['last_seen_at']).'</div><div class="stat-label">Legutóbbi API lekérdezés</div></div>';
    echo '<div class="stat"><div class="stat-value">'.(int)$a['last_pending_count'].'</div><div class="stat-label">Legutóbbi függő jegyek száma</div></div>';
    echo '<div class="stat"><div class="stat-value">'.kp_date($a['last_action_at'] === null ? null : (int)$a['last_action_at']).'</div><div class="stat-label">Legutóbbi API művelet</div></div></div>';
    $mailstats=kp_query("SELECT status,COUNT(*) n FROM mail_queue GROUP BY status")->fetchAll();
    echo '<section class="panel"><h2>E-mail-küldési sor</h2><p class="muted">';
    foreach($mailstats as $m) { echo kp_h($m['status']).': '.(int)$m['n'].' · '; }
    echo '</p><p class="muted">Sikertelen levélküldés nem akadályozza a hibajegy feldolgozását.</p></section>';
    $logs=kp_query('SELECT a.*,u.display_name FROM audit_log a LEFT JOIN users u ON a.actor_user_id=u.id ORDER BY a.id DESC LIMIT 100')->fetchAll();
    echo '<section class="panel"><h2>Utolsó 100 esemény</h2><div class="table-scroll"><table><thead><tr><th>Időpont</th><th>Ki</th><th>Esemény</th><th>Hibajegy</th><th>Részletek</th></tr></thead><tbody>';
    foreach($logs as $log) {
        echo '<tr><td>'.kp_date((int)$log['created_at']).'</td><td>'.kp_h($log['display_name'] ?: $log['actor_type']).'</td><td>'.kp_h($log['action']).'</td><td>'.($log['ticket_id']?'<a href="/?page=ticket&id='.(int)$log['ticket_id'].'">#'.(int)$log['ticket_id'].'</a>':'–').'</td><td>'.kp_h($log['details']).'</td></tr>';
    }
    echo '</tbody></table></div></section>';kp_page_end();exit;
}
if($page!=='tickets') { http_response_code(404);kp_page_start('Az oldal nem található',$user);kp_page_end();exit; }
kp_page_start('Hibajegyek',$user);
$where=$user['role']==='admin'?'':'WHERE t.user_id=?';
$params=$user['role']==='admin'?[]:[(int)$user['id']];
$filter=(string)($_GET['status'] ?? '');
if($user['role']==='admin' && array_key_exists($filter,KP_STATUSES)) {
    $where='WHERE t.status=?';$params=[$filter];
}
$tickets=kp_query('SELECT t.*,u.display_name AS owner_name FROM tickets t JOIN users u ON u.id=t.user_id '.$where.' ORDER BY t.updated_at DESC LIMIT 200',$params)->fetchAll();
echo '<div class="toolbar"><p class="muted">'.($user['role']==='admin'?'Összes hibajegy és feldolgozási állapot.':'A saját hibajegyeid és az üzenetváltások.').'</p><a class="btn primary" href="/?page=new">+ Új hibajegy</a></div>';
if($user['role']==='admin') {
    $stats=kp_query('SELECT status,COUNT(*) AS n FROM tickets GROUP BY status')->fetchAll();$counts=array_fill_keys(array_keys(KP_STATUSES),0);
    foreach($stats as $s){$counts[$s['status']] = (int)$s['n'];}
    echo '<div class="stats">';foreach(KP_STATUSES as $key=>$name){echo '<a class="stat" href="/?status='.$key.'"><div class="stat-value">'.$counts[$key].'</div><div class="stat-label">'.kp_h($name).'</div></a>';}
    echo '</div>';
    echo '<div class="filters"><a href="/">Összes</a>';foreach(KP_STATUSES as $key=>$name){echo '<a href="/?status='.$key.'">'.kp_h($name).'</a>';};echo '</div>';
}
echo '<section class="panel"><div class="table-scroll"><table><thead><tr><th>Azonosító</th><th>Tárgy</th>'.($user['role']==='admin'?'<th>Felhasználó</th>':'').'<th>Állapot</th><th>Frissítve</th></tr></thead><tbody>';
foreach($tickets as $t) {
    echo '<tr><td><a href="/?page=ticket&id='.(int)$t['id'].'">#'.(int)$t['id'].'</a></td><td><a class="ticket-link" href="/?page=ticket&id='.(int)$t['id'].'">'.kp_h($t['title']).'</a></td>';
    if($user['role']==='admin'){echo '<td>'.kp_h($t['owner_name']).'</td>';}
    echo '<td>'.kp_badge($t['status']).'</td><td>'.kp_date((int)$t['updated_at']).'</td></tr>';
}
if(!$tickets){echo '<tr><td colspan="5" class="empty">Nincs megjeleníthető hibajegy.</td></tr>';}
echo '</tbody></table></div></section>';
kp_page_end();
