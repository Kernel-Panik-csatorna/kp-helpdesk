#!/usr/bin/env python3
"""Optional destructive API key rotation test.

WARNING: revokes the existing key, creates and revokes an intermediate key,
then generates a FINAL key and prints it. You must update Hermes manually.
Run only on disposable lab installations.
"""
import getpass
import json
import re
import sys

from integration_http import Http, csrf, check


def main():
    if len(sys.argv) not in (2,3) or not sys.argv[1].startswith('https://'):
        sys.exit('Usage: python3 tests/test_token_rotation_http.py https://HELPDESK_IP [server.crt]')
    print('WARNING: replaces the active API token. Hermes must be reconfigured afterward.')
    print('This test will print a new final token. Store it safely.')
    if input('Continue? Type ROTATE: ').strip() != 'ROTATE':
        sys.exit('Cancelled')
    pw = getpass.getpass('Admin password: ')
    old_token = getpass.getpass('Current API token (64 hex): ')
    h=Http(sys.argv[1],sys.argv[2] if len(sys.argv)==3 else None)
    status, _, page = h.get('/')
    check(status == 200, 'Login page reachable')
    status, _, page = h.post_form({'action':'login','csrf':csrf(page),
                                     'username':'admin','password':pw})
    check(status == 200 and 'Hibajegyek' in page, 'Admin login')
    status, _, keypage = h.get('/?page=api-key')
    check(status == 200 and 'API-hozzáférés' in keypage, 'API settings available')
    def api_status(token):
        s,_,_=h.call('GET','/api.php?action=pending',headers={'Authorization':'Bearer '+token})
        return s
    check(api_status(old_token)==200, 'Old token works before rotation')
    s,_,page=h.post_form({'action':'api_key_generate','csrf':csrf(keypage)})
    match=re.search(r'<code id="new-api-token">([a-f0-9]{64})</code>',page)
    check(s==200 and match is not None, 'Rotation generates a visible one-time key')
    new=match.group(1)
    check(api_status(old_token)==401, 'Old token invalid immediately after rotation')
    check(api_status(new)==200, 'New token works')
    s,_,page=h.get('/?page=api-key')
    check(s==200 and 'id="new-api-token"' not in page, 'Token shown only once')
    s,_,page=h.post_form({'action':'api_key_revoke','confirm':'yes','csrf':csrf(page)})
    check(s==200 and api_status(new)==401, 'Token deletion revokes access')
    s,_,page=h.get('/?page=api-key')
    check(s==200 and 'Nincs aktív API-kulcs' in page, 'API settings show no active token')
    s,_,page=h.post_form({'action':'api_key_generate','csrf':csrf(page)})
    match=re.search(r'<code id="new-api-token">([a-f0-9]{64})</code>',page)
    check(s==200 and match is not None, 'New key can be created after deletion')
    final=match.group(1)
    check(api_status(final)==200, 'Final key works')
    print('\nALL TOKEN ROTATION TESTS PASSED')
    print('NEW ACTIVE API KEY (save it, update Hermes):', final)

if __name__ == '__main__':
    main()
