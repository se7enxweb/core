"""Signs in to the administration and opens every page its pages link to, two steps deep. Prints status and message."""
import http.cookiejar, html, re, sys, urllib.error, urllib.parse, urllib.request
base, admin = sys.argv[1], sys.argv[2]
jar = http.cookiejar.CookieJar()
opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))
# What a browser sends; the protection of the sign-in form looks at it
opener.addheaders += [('Origin', base), ('Referer', f'{base}/{admin}/login')]
def get(path, data=None):
    try:
        r = opener.open(base + path, urllib.parse.urlencode(data).encode() if data else None, timeout=120)
        return r.status, r.geturl(), r.read().decode('utf8', 'replace')
    except urllib.error.HTTPError as e:
        return e.code, e.geturl(), e.read().decode('utf8', 'replace')
    except Exception as e:
        return 0, path, str(e)
def message(t):
    m = re.search(r'<title>(.*?)</title>', t, re.S)
    return re.sub(r'\s+', ' ', html.unescape(m[1])).strip()[:330] if m else t[:200]
code, url, text = get(f'/{admin}/login')
token = re.search(r'name="_csrf_token"[^>]*value="([^"]*)"', text)
print('sign-in form', code)
code, url, text = get(f'/{admin}/login_check', {'_username': 'admin', '_password': 'publish', '_csrf_token': token[1] if token else ''})
print('signed in', code, url, '' if code < 400 else message(text))
if '/login' in url:
    print('NOT SIGNED IN', re.sub(r'\s+', ' ', ' '.join(re.findall(r'(?s)class="[^"]*(?:alert|error)[^"]*"[^>]*>(.*?)</', text)))[:600])
    print('csrf token', (token[1] if token else 'none')[:12], 'cookies', [c.name for c in jar])
    sys.exit(1)
seen, queue = {}, [(f'/{admin}/dashboard', 0)] + [(f'/{admin}{p}', 1) for p in ('/view/content/1/full/1/2', '/section/list', '/role/list', '/contenttypegroup/list', '/language/list', '/state/groups', '/url-management', '/search', '/systeminfo', '/bookmark/list', '/user/settings/list', '/notifications/render/all', '/tags/admin', '/nglayouts/admin/layouts', '/nglayouts/admin/mappings')]
skip = re.compile(r'logout|/delete|/remove|_wdt|_profiler|javascript:|/translations|\.(js|css|png|jpg|svg|ico|pdf)$')
bad = 0
while queue and len(seen) < 140:
    path, depth = queue.pop(0)
    if path in seen: continue
    code, url, text = get(path)
    seen[path] = code
    if code >= 500 or code == 0:
        bad += 1
        print(code, path, '|', message(text))
    if depth < 2 and code < 400:
        for h in re.findall(r'href="([^"#]+)"', text):
            h = html.unescape(h)
            if h.startswith(base): h = h[len(base):]
            if h.startswith(f'/{admin}/') and not skip.search(h): queue.append((h, depth + 1))
print(len(seen), 'pages opened,', bad, 'with an error')
print('codes', {c: list(seen.values()).count(c) for c in set(seen.values())})
print('404', [p for p, c in seen.items() if c == 404][:20])
