<?php
declare(strict_types=1);
// Copyright (C) 2026 Rózsár Gábor – Kernel Pánik YouTube csatorna
// SPDX-License-Identifier: GPL-2.0-only
if (PHP_SAPI!=='cli') { exit(1); }
$configFile=getenv('KP_CONFIG') ?: '/etc/kp-helpdesk/config.php';
$config=require $configFile;
if (!is_array($config)) { throw new RuntimeException('Hibás központi konfiguráció.'); }
$https=$config['https'] ?? [];
if (($https['enabled'] ?? null)!==true) { throw new RuntimeException('HTTPS nem tiltható le.'); }
$port=(int)($https['port'] ?? 0);
$httpPort=(int)($https['http_redirect_port'] ?? 0);
if ($port<1 || $port>65535 || $httpPort<1 || $httpPort>65535 || $port===$httpPort) { throw new RuntimeException('Hibás HTTPS/HTTP port.'); }
$certificate=$https['certificate'] ?? '';
$privateKeyPath=$https['private_key'] ?? '';
foreach([$certificate,$privateKeyPath] as $path) {
    if (!is_string($path) || !preg_match('~^/[a-zA-Z0-9._/+\-]+$~D',$path) || !is_readable($path)) {
        throw new RuntimeException('Érvénytelen vagy nem olvasható tanúsítvány/kulcs útvonal: '.$path);
    }
}
$certObj=openssl_x509_read(file_get_contents($certificate));
$keyObj=openssl_pkey_get_private(file_get_contents($privateKeyPath));
if (!$certObj || !$keyObj || !openssl_x509_check_private_key($certObj,$keyObj)) {
    throw new RuntimeException('A tanúsítvány és a privát kulcs nem illik egymáshoz.');
}
$appUrl=$config['app']['url'] ?? '';
if (!is_string($appUrl) || !preg_match('~^https://[a-zA-Z0-9._:\-]+$~D',$appUrl)) {
    throw new RuntimeException('Az app.url érvényes https://host[:port] legyen, útvonal nélkül.');
}
$appearance=$config['appearance'] ?? [];
$vars=[];
$colors=[
    'title_color'=>'title-color', 'header_background'=>'header-bg','header_text'=>'header-text',
    'background'=>'bg','surface'=>'surface','text'=>'ink','muted_text'=>'muted',
    'border_color'=>'border','accent'=>'accent','accent_hover'=>'accent-dark',
    'link_color'=>'link-color','input_border'=>'input-border','focus_ring'=>'focus-ring',
    'button_border'=>'button-border','button_hover_bg'=>'button-hover-bg','secondary_text'=>'secondary-text',
    'footer_text'=>'footer-text','nav_button_border'=>'nav-button-border','table_divider'=>'table-divider',
    'message_border'=>'message-border','agent_border'=>'agent-border','agent_background'=>'agent-background',
    'status_default_bg'=>'status-default-bg','status_default_text'=>'status-default-text',
    'status_new_bg'=>'status-new-bg','status_new_text'=>'status-new-text',
    'status_processing_bg'=>'status-processing-bg','status_processing_text'=>'status-processing-text',
    'status_waiting_bg'=>'status-waiting-bg','status_waiting_text'=>'status-waiting-text',
    'status_closed_bg'=>'status-closed-bg','status_closed_text'=>'status-closed-text',
    'success_bg'=>'success-bg','success_text'=>'success-text','error_bg'=>'error-bg','error_text'=>'error-text',
    'token_bg'=>'token-bg','token_border'=>'token-border','danger_bg'=>'danger-bg',
    'danger_text'=>'danger-text','danger_border'=>'danger-border','danger_hover_bg'=>'danger-hover-bg',
    'note_bg'=>'note-bg','note_border'=>'note-border','note_mark'=>'note-mark',
    'notice_bg'=>'notice-bg','notice_border'=>'notice-border',
    'top_shadow'=>'top-shadow','panel_shadow'=>'panel-shadow',
];
foreach($colors as $key=>$name) {
    $value=$appearance[$key] ?? null;
    if (!is_string($value) || !preg_match('/^#[0-9a-fA-F]{6}([0-9a-fA-F]{2})?$/D',$value)) {
        throw new RuntimeException('Érvénytelen megjelenési szín: '.$key);
    }
    $vars[]='--'.$name.':'.$value;
}
foreach(['title_font_size'=>['title-size',12,48],'base_font_size'=>['base-size',12,24],
         'border_radius'=>['radius',0,40],'max_width'=>['max-width',600,1800],
         'heading_font_size'=>['heading-size',18,48],'section_heading_font_size'=>['section-heading-size',14,32],
         'small_font_size'=>['small-size',10,20],'input_border_radius'=>['control-radius',0,32],
         'button_border_radius'=>['button-radius',0,32]] as $key=>[$name,$min,$max]) {
    $value=$appearance[$key] ?? null;
    if (!is_int($value) || $value<$min || $value>$max) { throw new RuntimeException('Hibás megjelenési méret: '.$key); }
    $vars[]='--'.$name.':'.$value.'px';
}
$siteTitle=$appearance['site_title'] ?? '';
if (!is_string($siteTitle) || trim($siteTitle)==='' || strlen($siteTitle)>225) { throw new RuntimeException('Hibás oldalfelirat.'); }
$template=file_get_contents(__DIR__.'/../nginx/kp-helpdesk.conf.template');
$nginx=strtr($template,[
    '@@HTTP_PORT@@'=>(string)$httpPort,'@@HTTPS_PORT@@'=>(string)$port,
    '@@HTTPS_PORT_SUFFIX@@'=>$port===443?'':':'.$port,
    '@@CERT_FILE@@'=>$certificate,'@@KEY_FILE@@'=>$privateKeyPath,
]);
$target=getenv('KP_NGINX_OUTPUT') ?: '/etc/nginx/sites-available/kp-helpdesk';
$theme=getenv('KP_THEME_OUTPUT') ?: '/opt/kp-helpdesk/public/assets/theme.css';
file_put_contents($target,$nginx);
file_put_contents($theme,':root{'.implode(';',$vars).';}' . "\n");
chmod($theme,0644);
echo "Nginx-konfiguráció és megjelenés legenerálva.\n";
