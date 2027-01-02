"""Read only the public guest map on production. Report aggregates only."""
import json
import math
import shutil
import sys
from urllib.parse import urlsplit, parse_qs

from playwright.sync_api import sync_playwright

SITE = 'https://ablakin.ru'
API = 'https://api.ablakin.ru'
SHA = '1156279992414bd6ed17794b05cab8a98435d134'
stage = 'start'


def mark(name):
    global stage
    stage = name
    print(name, flush=True)


def read(http, query):
    response = http.get(API + '/v1/world/atlas' + query, timeout=12000, max_redirects=0)
    assert response.status == 200 and 'no-store' in response.headers.get('cache-control', '')
    return response.json()


def yard(http):
    queue = ['']
    for query in queue:
        if len(queue) > 64:
            break
        data = read(http, query)
        queue.extend('?id=' + str(n['id']) for n in data['items'] if n['type'] in ('COUNTRY','REGION','SETTLEMENT'))
        for n in data['items']:
            if n.get('plot_kind') != 'campsite' or 'бота' not in n['label'].lower():
                continue
            for item in read(http, '?id=' + str(n['id']))['items']:
                if item['type'] == 'BUILDING' and item['status'] == 'active':
                    page = read(http, '?id=' + str(item['id']))
                    assert page['path'][-2]['id'] == n['id']
                    return item['id'], n['id']
    raise AssertionError('public campsite unavailable')


def check_pan(page, width, focus):
    # Only aggregate counts leave the browser. Compare SVG origins, not animated feet.
    def sample():
        return page.evaluate("""id => {
            const xy = el => { const p=el.getScreenCTM(); return [p.e,p.f]; };
            const map = document.querySelector('.pan-map').getBoundingClientRect();
            return {centre: xy(document.querySelector('g.centre[data-source-id="'+id+'"]')),
              walkers: [...document.querySelectorAll('g.walker:not(.walking)')].map(xy),
              box: [map.left,map.top,map.width,map.height]};
        }""",focus)
    initial = sample()
    left, top, w, h = initial['box']
    x, y = left + w*.72, top + h*.66
    cdp = page.context.new_cdp_session(page) if width < 600 else None
    if cdp:
        cdp.send('Input.dispatchTouchEvent',dict(type='touchStart',touchPoints=[dict(x=x,y=y)]))
    else:
        page.mouse.move(x,y)
        page.mouse.down()
    checks = 0
    for i in range(1,11):
        a,b = x-w*.37*i/10,y-w*.19*i/10
        if cdp:
            cdp.send('Input.dispatchTouchEvent',dict(type='touchMove',touchPoints=[dict(x=a,y=b)]))
        else:
            page.mouse.move(a,b)
        page.wait_for_timeout(65)
        if i not in (4,8,10):
            continue
        live=sample()
        dx,dy = (u-v for u,v in zip(live['centre'],initial['centre']))
        assert dx < -5
        for u,v in initial['walkers']:
            if left+10 < u+dx < left+w-10 and top+10 < v+dy < top+h-10:
                assert any(math.hypot(px-u-dx,py-v-dy)<2 for px,py in live['walkers'])
                checks += 1
    if cdp:
        cdp.send('Input.dispatchTouchEvent',dict(type='touchEnd',touchPoints=[]))
        cdp.detach()
    else:
        page.mouse.up()
    print('Passed pan',width,'stationary samples',checks)


def run(browser, width, focus, camp, *, check_focus=False):
    page = browser.new_page(viewport={'width':width, 'height':840}, is_mobile=width < 600,
                            has_touch=width < 600, service_workers='block')
    errors, frames, subs, signals = [], [], [], []

    def gate(route):
        req = route.request
        if not req.url.startswith((SITE+'/', API+'/')):
            route.abort()
        elif req.method not in ('GET','OPTIONS') or 'authorization' in req.headers:
            errors.append(1)
            route.abort()
        else:
            route.continue_()

    def track(ws):
        def sent(raw):
            data = json.loads(raw)
            if data.get('op') == 'sub':
                subs.append(data['channel'])
                if data['channel'] == 'figures':
                    frames.append(data['key'])
                    if data['node'] != camp:
                        errors.append(2)
            elif data.get('op') not in ('guest', 'unsub'):
                errors.append(3)

        def received(raw):
            data = json.loads(raw)
            if data.get('key') in frames:
                if data.get('data') not in ({'ready':True}, {'changed':True}):
                    errors.append(4)
                signals.append(True)
        ws.on('framesent', sent)
        ws.on('framereceived', received)

    page.route('**/*', gate)
    page.on('websocket', track)
    page.on('pageerror', lambda _: errors.append(5))
    with page.expect_response(lambda r: 'view=figures' in r.url and r.request.method=='GET', timeout=24000) as result:
        page.goto(SITE+'/?atlas='+str(focus)+'&utm_source=qa_figures', wait_until='domcontentloaded')
        page.locator('#atlas.spectator .pan-map').first.wait_for(timeout=16000)
    response = result.value
    assert response.status == 200 and 'no-store' in response.headers.get('cache-control','')
    data = response.json()
    assert set(data) == {'figures'} and len(data['figures']) <= 100
    for figure in data['figures']:
        assert set(figure) <= {'at','legs'} and len(figure['at']) == 3
        assert all(isinstance(x,int) for x in figure['at'])
        for leg in figure.get('legs', []):
            assert len(leg) == 7 and all(math.isfinite(x) for x in leg)
    for _ in range(50):
        if signals and 'chronicle' in subs:
            break
        page.wait_for_timeout(200)
    page.wait_for_timeout(1300)
    print('width', width, 'frame bytes',len(response.body()),'figures',len(data['figures']),
          'in transit',sum('legs' in r for r in data['figures']), 'drawn',page.locator('.walker').count(),
          'socket ready',bool(signals), 'errors',len(errors))
    assert signals and 'chronicle' in subs and not errors
    assert set(subs) <= {'figures','chronicle','online'}
    assert parse_qs(urlsplit(page.url).query).get('utm_source') == ['qa_figures']
    assert page.locator('g.walkers').count() <= 1
    assert not page.locator('.walk-to').count()
    if check_focus:
        here = sum(1 for row in data['figures'] if 'legs' not in row and row['at'][0] == focus)
        print('focused yard', 'stationary',here,'drawn', page.locator('.walker').count())
        assert page.locator('.walker').count() >= here
        if here:
            check_pan(page,width,focus)
            assert not errors and not page.locator('.walk-to').count()
    if width == 320 and not check_focus:
        level = page.locator('#atlas .viewport .level')
        old = int(level.text_content().strip().split()[-1])
        start = page.evaluate('performance.now()')
        page.locator('.trail button').last.click()
        page.wait_for_function("id=>new URL(location.href).searchParams.get('atlas')===id", arg=str(camp))
        # History changes first. The page keeps the previous frame until the map arrives.
        page.wait_for_function("d=>document.querySelector('#atlas .viewport .level')?.textContent.trim().endsWith(' '+d)", arg=old-1,timeout=18000)
        print('Time to parent map in ms', round(page.evaluate('performance.now()')-start))
        assert not page.locator('.walker, .walk-to').count()
        page.go_back()
        page.wait_for_function("id=>new URL(location.href).searchParams.get('atlas')===id", arg=str(focus))
        page.wait_for_selector(f'g.centre[data-source-id="{focus}"]', timeout=14000)
        assert int(level.text_content().strip().split()[-1]) == old
        assert not page.locator('.walk-to').count() and not errors
        assert parse_qs(urlsplit(page.url).query).get('utm_source') == ['qa_figures']
        print('Passed guest 6-5-6 and back without commands')
    page.close()


def main():
    with sync_playwright() as pw:
        http = pw.request.new_context()
        mark('Read current production version')
        res = http.get(SITE+'/deploy-version.txt?deploy='+SHA, max_redirects=0)
        assert res.status == 200 and res.text().strip() == SHA
        print('production release', SHA)
        mark('Discover a public exterior in production')
        focus, camp = yard(http)
        assert http.get(API+'/v1/world/activity?scope=personal', max_redirects=0).status in (401,403)
        for path in ('/v1/world/nodes/1/estate','/v1/world/economy/kitchen/1'):
            assert http.get(API+path,max_redirects=0).status in (401,403)
        print('Guest denied personal history, estate and kitchen')
        browser = pw.chromium.launch(executable_path=shutil.which('google-chrome'),headless=True)
        for width in (390,320,1280):
            mark('Check guest UI '+str(width))
            run(browser,width,focus,camp)
        browser.close()
        mark('Passed read-only guest check on production')


if __name__ == '__main__':
    try:
        main()
    except Exception as exc:
        print('Failed stage:',stage, type(exc).__name__, 'line',__import__('traceback').extract_tb(sys.exc_info()[2])[-1].lineno)
        sys.exit(1)
