#!/usr/bin/env python3
"""End-to-end config generator tests using system php8.4 + OpenSSL, no DB needed."""
import os, pathlib, shutil, subprocess, tempfile, unittest

ROOT=pathlib.Path(__file__).parent.parent

@unittest.skipUnless(shutil.which('openssl') and shutil.which('php8.4'), 'openssl and php8.4 required')
class ConfigTests(unittest.TestCase):
    def setUp(self):
        self.tmp=tempfile.TemporaryDirectory()
        self.dir=pathlib.Path(self.tmp.name)
        for name in ('a','b'):
            subprocess.run(['openssl','req','-x509','-newkey','rsa:2048','-nodes','-days','1',
                            '-keyout',str(self.dir/f'{name}.key'),'-out',str(self.dir/f'{name}.crt'),
                            '-subj','/CN=localhost'], stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,check=True)
        self.config=self.dir/'config.php'
        self.nginx=self.dir/'kp.conf'
        self.theme=self.dir/'theme.css'
        self.text=(ROOT/'config/config.php.dist').read_text().replace('@@PUBLIC_URL@@','https://localhost:8443')
        self.text=self.text.replace('/etc/ssl/kp-helpdesk/server.crt',str(self.dir/'a.crt'))
        self.text=self.text.replace('/etc/ssl/kp-helpdesk/server.key',str(self.dir/'a.key'))
    def tearDown(self): self.tmp.cleanup()
    def generate(self):
        self.config.write_text(self.text)
        env=dict(os.environ,KP_CONFIG=str(self.config),KP_NGINX_OUTPUT=str(self.nginx),KP_THEME_OUTPUT=str(self.theme))
        return subprocess.run(['php8.4',str(ROOT/'bin/apply-config.php')],env=env,capture_output=True,text=True)
    def test_https_config_and_theme(self):
        out=self.generate()
        self.assertEqual(out.returncode,0,out.stdout+out.stderr)
        nginx=self.nginx.read_text()
        self.assertIn('listen 443 ssl;',nginx)
        self.assertIn('return 308 https://$host$request_uri;',nginx)
        self.assertIn('ssl_certificate_key '+str(self.dir/'a.key')+';',nginx)
        self.assertIn('var(', (ROOT/'public/assets/style.css').read_text())
        self.assertIn('--title-size:22px',self.theme.read_text())
        self.assertIn('--status-new-bg:#fff0d9',self.theme.read_text())
        self.assertIn('--note-bg:#fffbf2',self.theme.read_text())
    def test_mismatched_certificate_rejected(self):
        self.text=self.text.replace(str(self.dir/'a.key'),str(self.dir/'b.key'))
        out=self.generate()
        self.assertNotEqual(out.returncode,0)
        self.assertFalse(self.nginx.exists())
    def test_css_injection_rejected(self):
        self.text=self.text.replace("'title_color' => '#ffffff'","'title_color' => 'red;--oops:1'")
        out=self.generate()
        self.assertNotEqual(out.returncode,0)
    def test_https_mandatory(self):
        self.text=self.text.replace("'enabled' => true,\n        'port' => 443", "'enabled' => false,\n        'port' => 443")
        out=self.generate()
        self.assertNotEqual(out.returncode,0)

if __name__=='__main__': unittest.main()
