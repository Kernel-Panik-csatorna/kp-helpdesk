#!/usr/bin/env python3
"""Full HTTP integration test on an installed Debian 13 demo (creates 2 users + 1 ticket).

Usage: python3 tests/integration_http.py http://HELPDESK_IP:8080
Admin password and bot token are entered interactively, never printed.
Run only on a disposable TEST instance. Python standard library only.
"""
import getpass
import http.cookiejar
import json
import re
import secrets
import ssl
import sys
import urllib.error
import urllib.parse
import urllib.request


class Http:
    def __init__(self, base, ca_file=None):
        self.base = base.rstrip('/')
        self.jar = http.cookiejar.CookieJar()
        handlers=[urllib.request.HTTPCookieProcessor(self.jar)]
        if ca_file:
            handlers.append(urllib.request.HTTPSHandler(context=ssl.create_default_context(cafile=ca_file)))
        self.opener = urllib.request.build_opener(*handlers)

    def get(self, path):
        return self.call('GET', path)

    def post_form(self, fields):
        return self.call('POST', '/', urllib.parse.urlencode(fields).encode(),
                         {'Content-Type': 'application/x-www-form-urlencoded'})

    def call(self, method, path, body=None, headers=None):
        req = urllib.request.Request(self.base+path, data=body, headers=headers or {}, method=method)
        try:
            with self.opener.open(req, timeout=15) as result:
                return result.status, result.url, result.read().decode('utf-8', 'replace')
        except urllib.error.HTTPError as error:
            return error.code, error.url, error.read().decode('utf-8', 'replace')


def csrf(page):
    match = re.search(r'name="csrf" value="([a-z0-9]{64})"', page)
    if not match:
        raise AssertionError('CSRF token not found')
    return match.group(1)


def check(cond, msg):
    if not cond:
        raise AssertionError(msg)
    print('OK:', msg)


def main():
    if len(sys.argv) not in (2,3) or not sys.argv[1].startswith('https://'):
        sys.exit('Usage: python3 tests/integration_http.py https://HELPDESK_IP [server.crt]')
    base = sys.argv[1].rstrip('/')
    print('WARNING: creates two users and one ticket on', base)
    print('Use only on an empty test install. The data is not deleted automatically.')
    if input('Continue? Type TEST: ').strip() != 'TEST':
        sys.exit('Cancelled')
    admin_password = getpass.getpass('Admin password: ')
    token = getpass.getpass('Hermes API token (64 hex): ')
    if len(token) != 64:
        sys.exit('Invalid token length')
    ca_file = sys.argv[2] if len(sys.argv)==3 else None
    admin = Http(base,ca_file)
    code, _, page = admin.get('/')
    check(code == 200 and 'Bejelentkezés' in page, 'Login page reachable')
    code, url, _ = admin.post_form({'action':'login','csrf':csrf(page),'username':'admin','password':admin_password})
    check(code == 200 and 'Hibajegyek' in _, 'Admin login')
    _, _, users_page = admin.get('/?page=users')
    check('Új felhasználó' in users_page, 'Admin user management')
    postfix = secrets.token_hex(4)
    pw = secrets.token_urlsafe(15)
    usernames = ['test_'+postfix+'a', 'test_'+postfix+'b']
    for uname in usernames:
        code, _, page = admin.post_form({'action':'create_user','csrf':csrf(users_page),
                                        'username':uname,'display_name':'Teszt '+uname,
                                        'password':pw,'password_confirm':pw,'role':'user'})
        check(code == 200 and uname in page, f'Created {uname}')
        _, _, users_page = admin.get('/?page=users')
    u1, u2 = Http(base,ca_file), Http(base,ca_file)
    for obj, name in [(u1,usernames[0]),(u2,usernames[1])]:
        _, _, page = obj.get('/')
        code, _, body = obj.post_form({'action':'login','csrf':csrf(page),'username':name,'password':pw})
        check(code == 200 and 'Első belépés' in body, f'First login password change required: {name}')
        new_pw = pw + '_changed'
        code, _, body = obj.post_form({'action':'change_password','csrf':csrf(body),
                                        'old_password':pw,'new_password':new_pw,
                                        'new_password_confirm':new_pw})
        check(code == 200 and 'A jelszavad megváltozott' in body, f'First password change: {name}')
        _, _, body = obj.get('/')
        check('Hibajegyek' in body, f'Login {name}')
    _, _, new_page = u1.get('/?page=new')
    code, url, page = u1.post_form({'action':'create_ticket','csrf':csrf(new_page),'title':'Teszt jegy '+postfix,
                                   'body':'A dokumentumok letöltése nem működik.'})
    match = re.search(r'[?&]id=(\d+)', url)
    check(code == 200 and match is not None, 'User 1 created ticket')
    ticket_id = int(match.group(1))
    code, _, _ = u2.get(f'/?page=ticket&id={ticket_id}')
    check(code == 404, 'User 2 CANNOT open user 1 ticket by URL')
    code, _, body = admin.get(f'/?page=ticket&id={ticket_id}')
    check(code == 200 and 'A dokumentumok letöltése' in body, 'Admin can view user 1 ticket')
    auth = {'Authorization': 'Bearer '+token, 'Content-Type': 'application/json'}
    def api(action, data=None):
        if data is None:
            status, _, text = admin.call('GET', '/api.php?action='+action,
                                         headers={'Authorization':'Bearer '+token})
        else:
            status, _, text = admin.call('POST', '/api.php?action='+action,
                                         json.dumps(data).encode(), auth)
        return status, json.loads(text)
    status, _, _ = admin.call('GET','/api.php?action=pending')
    check(status == 401, 'Missing API key rejected')
    status, pending = api('pending')
    check(status == 200 and any(int(t['id'])==ticket_id for t in pending['tickets']), 'Ticket in pending list')
    status, claim = api('claim', {'id':ticket_id})
    check(status == 200 and len(claim['claim_token'])==64, 'Ticket claimed')
    status, _ = api('claim', {'id':ticket_id})
    check(status == 409, 'Second claim denied')
    private_text = 'INTERNAL_ONLY_' + postfix
    status, _ = api('note', {'id':ticket_id,'claim_token':claim['claim_token'],
                              'expected_revision':claim['ticket']['revision'],
                              'note':private_text})
    check(status == 200, 'Agent creates private admin note')
    _, _, body = u1.get(f'/?page=ticket&id={ticket_id}')
    check(private_text not in body, 'Private note hidden from ticket owner')
    _, _, body = admin.get(f'/?page=ticket&id={ticket_id}')
    check(private_text in body, 'Private note visible to administrator')
    status, _ = api('reply', {'id':ticket_id,'claim_token':'f'*64,'expected_revision':claim['ticket']['revision'],
                              'message':'Nem','status':'lezart'})
    check(status == 409, 'Wrong claim token denied')
    _, _, ticket_page = u1.get(f'/?page=ticket&id={ticket_id}')
    code, _, _ = u1.post_form({'action':'message','csrf':csrf(ticket_page),'id':str(ticket_id),
                                'body':'Új információ a feldolgozás alatt.'})
    check(code == 200, 'Customer can reply while ticket is claimed')
    status, _ = api('reply', {'id':ticket_id,'claim_token':claim['claim_token'],
                               'expected_revision':claim['ticket']['revision'],
                               'message':'Elavult válasz','status':'lezart'})
    check(status == 409, 'Stale agent reply rejected when customer has responded')
    status, _ = api('release', {'id':ticket_id,'claim_token':claim['claim_token']})
    check(status == 200, 'Claim released')
    status, claim = api('claim', {'id':ticket_id})
    check(status == 200 and claim['ticket']['revision'] > 1, 'Ticket reclaim has new revision')
    status, _ = api('reply', {'id':ticket_id,'claim_token':claim['claim_token'],
                               'expected_revision':claim['ticket']['revision'],
                               'message':'Tesztjavítás megtörtént.','status':'lezart'})
    check(status == 200, 'Agent reply closes ticket')
    status, _ = api('get&id='+str(ticket_id))
    check(status == 200, 'API can read closed ticket')
    _, _, ticket_page = u1.get(f'/?page=ticket&id={ticket_id}')
    code, _, _ = u1.post_form({'action':'message','csrf':csrf(ticket_page),'id':str(ticket_id),
                               'body':'Újabb kérdésem van.'})
    status, pending = api('pending')
    check(code == 200 and any(t['id']==ticket_id for t in pending['tickets']),
          'Customer reply reopens closed ticket')
    # Felhasználói lezárás, és az éppen futó agent-foglalás érvénytelenítése.
    status, claimed = api('claim', {'id':ticket_id})
    check(status == 200, 'Agent claimed reopened ticket before user closure')
    _, _, ticket_page = u1.get(f'/?page=ticket&id={ticket_id}')
    code, _, _ = u1.post_form({'action':'close_ticket','csrf':csrf(ticket_page),'id':str(ticket_id)})
    check(code == 200, 'Ticket owner can close their ticket')
    status, state = api('get&id='+str(ticket_id))
    check(status == 200 and state['ticket']['status'] == 'lezart', 'Owner closure persists')
    status, pending = api('pending')
    check(status == 200 and not any(t['id']==ticket_id for t in pending['tickets']),
          'Owner-closed ticket disappears from pending')
    status, _ = api('reply', {'id':ticket_id,'claim_token':claimed['claim_token'],
                               'expected_revision':claimed['ticket']['revision'],
                               'message':'A háttérben futó agent elavult válasza','status':'lezart'})
    check(status == 409, 'Owner closure invalidates an in-flight agent claim')
    code, _, ticket_page = u2.get(f'/?page=ticket&id={ticket_id}')
    check(code == 404, 'Other user cannot view or close owner ticket')
    _, _, ticket_page = u1.get(f'/?page=ticket&id={ticket_id}')
    code, _, _ = u1.post_form({'action':'message','csrf':csrf(ticket_page),'id':str(ticket_id),
                               'body':'A hibajegy a lezárás után újra megnyílik.'})
    status, pending = api('pending')
    check(code == 200 and any(t['id']==ticket_id for t in pending['tickets']),
          'Customer reply reopens owner-closed ticket')
    print('\nALL INTEGRATION TESTS PASSED. Test ticket ID:', ticket_id)


if __name__ == '__main__':
    main()
