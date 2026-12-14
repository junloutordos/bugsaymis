# Mockups for the digital walk-in queue. Run here, then screenshot each HTML file.
import random

CSS = '''
*{box-sizing:border-box;margin:0;padding:0}
:root{--page:#F4F8FC;--card:#fff;--line:#E2E8F0;--ink:#0F172A;--mut:#64748B;--blue:#0068D6;--tint:#EFF8FF;--soft:#F1F5F9;--amber:#B45309;--amberbg:#FFFBEB;--red:#B91C1C;--redbg:#FEF2F2;--green:#047857;--greenbg:#ECFDF5}
.dark{--page:#101113;--card:#18191C;--line:#292B2F;--ink:#F2F3F5;--mut:#9A9FA8;--blue:#3B93F0;--tint:#1B2430;--soft:#26282C;--amber:#FBBF24;--amberbg:#2A2313;--red:#F87171;--redbg:#2B1718;--green:#34D399;--greenbg:#10261F}
body{font-family:Inter,-apple-system,'Segoe UI',sans-serif;background:var(--page);color:var(--ink);font-size:14px;line-height:1.5}
.num{font-variant-numeric:tabular-nums;letter-spacing:-.02em}.mut{color:var(--mut)}.small{font-size:12px}
.card{background:var(--card);border:1px solid var(--line);border-radius:16px;padding:18px}
.btn{display:flex;align-items:center;justify-content:center;height:46px;border-radius:11px;font-weight:600;border:1px solid var(--line);background:var(--card);color:var(--ink);padding:0 18px;white-space:nowrap}
.pri{background:#0068D6;border-color:#0068D6;color:#fff}.ghost{border:0;background:none;color:var(--mut)}
.badge{display:inline-block;padding:2px 10px;border-radius:99px;font-size:12px;font-weight:600}
'''
PHONE = '''
.row{display:flex;gap:28px;padding:28px;align-items:flex-start}.col>p{font-weight:650;margin:0 0 10px 4px}
.phone{width:360px;height:720px;border-radius:34px;border:8px solid #111827;overflow:hidden;background:var(--page);display:flex;flex-direction:column;position:relative}
.bar{display:flex;gap:10px;align-items:center;padding:14px 16px;background:var(--card);border-bottom:1px solid var(--line)}.bar img{width:28px}.bar b{display:block;font-size:13px}.bar span{display:block;font-size:11px;color:var(--mut);line-height:1.2}
.body{flex:1;padding:16px;display:flex;flex-direction:column;gap:12px}.foot{margin-top:auto;display:flex;flex-direction:column;gap:8px}
.ticket{background:var(--card);border:1px solid var(--line);border-radius:20px;text-align:center;overflow:hidden}.ticket .top{padding:22px 16px 18px}.ticket .no{font-size:76px;font-weight:750;line-height:1.05}
.tear{border-top:2px dashed var(--line);display:grid;grid-template-columns:1fr 1fr;position:relative}.tear:before,.tear:after{content:"";position:absolute;top:-11px;width:20px;height:20px;border-radius:50%;background:var(--page);border:1px solid var(--line)}.tear:before{left:-11px}.tear:after{right:-11px}
.tear div{padding:14px 8px}.tear b{display:block;font-size:26px;font-weight:700}
.dots{display:flex;gap:6px;justify-content:center;margin-top:12px}.dots i{width:9px;height:9px;border-radius:50%;background:var(--line)}.dots i.me{width:26px;border-radius:9px;background:var(--blue)}.dots i.f{background:var(--mut);opacity:.45}
.note{border-radius:14px;padding:12px 14px;font-size:13px;background:var(--tint)}
.warn{background:var(--amberbg);color:var(--amber)}
.live{display:inline-flex;gap:6px;align-items:center;font-size:11px;color:var(--mut)}.live i{width:7px;height:7px;border-radius:50%;background:#10B981;box-shadow:0 0 0 3px #10B98133}
.opt{display:flex;justify-content:space-between;align-items:center;border:1px solid var(--line);background:var(--card);border-radius:16px;padding:16px}.opt b{display:block;font-size:15px}.opt.on{border-color:var(--blue);background:var(--tint)}
.chk{display:flex;gap:10px;font-size:13px}.chk i{width:18px;height:18px;border:1.5px solid var(--line);border-radius:5px;flex:none;margin-top:1px}
/* your turn */
.go{background:radial-gradient(120% 80% at 50% 30%,#10B981 0%,#047857 62%,#065F46 100%);color:#fff}
.go .bar{background:transparent;border:0;color:#fff}.go .bar span{color:#D1FAE5}.go .bar img{background:#fff;border-radius:8px;padding:2px}
.halo{width:270px;height:270px;border-radius:50%;margin:8px auto 0;display:flex;flex-direction:column;align-items:center;justify-content:center;background:#ffffff1f;box-shadow:0 0 0 14px #ffffff14,0 0 0 30px #ffffff0d,0 0 80px 20px #6EE7B7aa}
.halo .no{font-size:64px;font-weight:800;line-height:1}
.go .win{margin-top:44px;text-align:center}.go .win b{display:block;font-size:34px;line-height:1.15}.go .btn{background:#fff;border:0;color:#065F46}
.miss .no{color:var(--red)}
'''
def shell(body, cls=''):
    return f'<div class="phone {cls}"><div class="bar"><img src="atlas-mark.png" alt=""><div><b>Registrar Queue</b><span>PSHS Caraga Region Campus</span></div></div><div class="body">{body}</div></div>'

join = '''<div><h2 style="font-size:20px">Get your number</h2><p class="mut small">Choose what you came for.</p></div>
<div class="opt on"><div><b>Registrar</b><span class="small mut">Records and certificates</span></div><span class="badge" style="background:var(--card)">4 waiting</span></div>
<div class="opt"><div><b>Cashier</b><span class="small mut">Payments</span></div><span class="badge" style="background:var(--soft)">No wait</span></div>
<div class="chk" style="margin-top:6px"><i></i><span>Priority lane: senior citizen, person with disability or pregnant</span></div>
<div class="foot"><div class="btn pri">Get my number</div><p class="small mut" style="text-align:center">No name or account needed.</p></div>'''

def ticket(no, ahead, mins, dots, extra='', head='Registrar', cls=''):
    return f'<div class="ticket {cls}"><div class="top"><p class="mut small">Your number for {head}</p><div class="no num">{no}</div>{dots}</div><div class="tear"><div><b class="num">{ahead}</b><span class="small mut">ahead of you</span></div><div><b class="num">{mins}</b><span class="small mut">about, minutes</span></div></div></div>{extra}'

waiting = ticket('R-014', 5, 12, '<div class="dots"><i class="f"></i><i class="f"></i><i class="f"></i><i class="f"></i><i class="f"></i><i class="me"></i></div>') + '''
<p style="text-align:center"><span class="live"><i></i>Updating live. Now serving R-009.</span></p>
<div class="note"><b>Keep this page open.</b><br>It turns green and sounds when it is your turn.</div>
<div class="foot"><div class="btn">Notify me if my screen is off</div><div class="btn ghost">Leave the line</div></div>'''

almost = ticket('R-014', 1, 2, '<div class="dots"><i class="f"></i><i class="me"></i></div>') + '''
<div class="note warn"><b>Almost your turn.</b><br>Please stay near the Registrar windows.</div>
<p style="text-align:center"><span class="live"><i></i>Updating live. Now serving R-012.</span></p>
<div class="foot"><div class="btn ghost">Leave the line</div></div>'''

turn = '''<div class="halo"><span style="font-weight:600">Your turn</span><span class="no num">R-014</span></div>
<div class="win"><span>Please go to</span><b>Window 2</b><span class="small">Registrar. Have your ID ready.</span></div>
<div class="foot"><div class="btn">I am on my way</div></div>'''

missed = '''<div class="ticket miss"><div class="top"><p class="mut small">Your number for Registrar</p><div class="no num">R-014</div><span class="badge" style="background:var(--redbg);color:var(--red)">You were called</span></div></div>
<div class="note"><b>We called you at 10:42 AM.</b><br>Go to Window 2 and show this screen, or get a new number.</div>
<div class="foot"><div class="btn pri">Get a new number</div></div>'''

def phones(dark):
    items = [('1. Scan the QR', join, ''), ('2. Waiting', waiting, ''), ('3. Almost', almost, ''), ('4. Your turn', turn, 'go'), ('5. Missed', missed, '')]
    cols = ''.join(f'<div class="col"><p>{t}</p>{shell(b, c)}</div>' for t, b, c in items)
    return f'<!doctype html><meta charset="utf-8"><style>{CSS}{PHONE}</style><body class="{"dark" if dark else ""}"><div class="row">{cols}</div>'

def qr(size):
    random.seed(39)
    n, cells = 29, []
    def finder(x, y): return (x < 7 and y < 7) or (x > n - 8 and y < 7) or (x < 7 and y > n - 8)
    for y in range(n):
        for x in range(n):
            if not finder(x, y) and random.random() < .47: cells.append(f'<rect x="{x}" y="{y}" width="1" height="1"/>')
    for fx, fy in ((0, 0), (n - 7, 0), (0, n - 7)):
        cells.append(f'<path fill-rule="evenodd" d="M{fx} {fy}h7v7h-7zM{fx+1} {fy+1}v5h5v-5zM{fx+2} {fy+2}h3v3h-3z"/>')
    return f'<svg viewBox="0 0 {n} {n}" width="{size}" height="{size}" fill="#0F172A" shape-rendering="crispEdges">{"".join(cells)}</svg>'

TV = '''
body{width:1440px;height:810px;display:flex;flex-direction:column;overflow:hidden}
.hd{display:flex;align-items:center;gap:12px;padding:16px 28px;background:var(--card);border-bottom:1px solid var(--line)}.hd img{width:38px}.hd b{font-size:18px;display:block}.hd .r{margin-left:auto;font-size:18px;color:var(--mut)}
.main{flex:1;display:grid;grid-template-columns:1fr 400px;gap:20px;padding:20px}
.now{display:grid;grid-template-rows:1fr 190px;gap:20px}.serve{display:grid;grid-template-columns:1fr 1fr;gap:20px}
.win{border-radius:24px;display:flex;flex-direction:column;align-items:center;justify-content:center;background:var(--card);border:1px solid var(--line)}
.win .no{font-size:112px;font-weight:800;line-height:1.05}.win span{font-size:22px;color:var(--mut)}.win b{font-size:36px}
.win.new{background:radial-gradient(120% 90% at 50% 30%,#10B981,#047857 65%,#065F46);border:0;color:#fff;box-shadow:0 0 50px #10B98166}.win.new span{color:#D1FAE5}
.wait{display:grid;grid-template-columns:1fr 1fr;gap:20px}.wait .card{border-radius:24px}.wait .n{display:flex;gap:26px;font-size:40px;font-weight:700;margin-top:8px}
.join{border-radius:24px;text-align:center;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:14px}.qr{background:#fff;padding:18px;border-radius:18px;border:1px solid #E2E8F0}
.meter{width:220px;height:6px;border-radius:9px;background:var(--soft);overflow:hidden}.meter i{display:block;width:62%;height:100%;background:var(--blue)}
'''
tv = f'''<!doctype html><meta charset="utf-8"><style>{CSS}{TV}</style><body><div class="hd"><img src="atlas-mark.png" alt=""><div><b>Registrar Request Center</b><span class="mut">PSHS Caraga Region Campus</span></div><div class="r">Monday, December 14, 10:42 AM</div></div>
<div class="main"><div class="now"><div class="serve">
<div class="win new"><span>Now calling</span><div class="no num">R-014</div><b>Window 2</b></div>
<div class="win"><span>Now serving</span><div class="no num">R-013</div><b>Window 1</b></div></div>
<div class="wait"><div class="card"><span class="mut">Next for Registrar</span><div class="n num"><span>R-015</span><span>R-016</span><span class="mut">R-017</span></div></div><div class="card"><span class="mut">Cashier, now serving</span><div class="n num"><span>C-004</span><span class="mut" style="font-size:22px;align-self:center">Cashier window</span></div></div></div></div>
<div class="card join"><b style="font-size:28px">Get your number<br>on your phone</b><div class="qr">{qr(260)}</div><span class="mut" style="font-size:17px">Point your camera at the code</span><div class="meter"><i></i></div><span class="small mut">The code changes every few minutes</span></div></div>'''

COUNTER = '''
.wrap{padding:28px;display:grid;grid-template-columns:minmax(0,1fr) 360px;gap:18px;align-items:start}
h1{font-size:24px}.hd{grid-column:1/-1;display:flex;justify-content:space-between;align-items:end}
.seg{display:inline-flex;gap:6px;margin-bottom:14px}.serving{text-align:center;padding:28px}.serving .no{font-size:88px;font-weight:750;line-height:1.1}
.acts{display:flex;gap:8px;justify-content:center;margin-top:18px}.acts .btn{height:40px}
.li{display:flex;justify-content:space-between;align-items:center;padding:11px 0;border-bottom:1px solid var(--line)}.li b{font-size:16px}
.sw{width:42px;height:24px;border-radius:99px;background:#0068D6;position:relative}.sw:after{content:"";position:absolute;right:3px;top:3px;width:18px;height:18px;border-radius:50%;background:#fff}
.stats{display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin-top:14px}.stats b{display:block;font-size:24px}
'''
def li(no, meta, badge=''):
    return f'<div class="li"><div><b class="num">{no}</b><div class="small mut">{meta}</div></div>{badge}</div>'
amber = '<span class="badge" style="background:var(--amberbg);color:var(--amber)">Priority</span>'
counter = f'''<!doctype html><meta charset="utf-8"><style>{CSS}{COUNTER}</style><body><div class="wrap">
<div class="hd"><div><h1>Counter</h1><p class="mut">Walk-in queue for today</p></div><div style="display:flex;gap:8px"><div class="btn">Show joining QR</div><div class="btn pri">Give a number</div></div></div>
<div><div class="seg"><div class="btn">Window 1</div><div class="btn pri">Window 2</div></div>
<div class="card serving"><p class="mut">Now serving at Window 2, Registrar line</p><div class="no num">R-014</div><p><span class="badge" style="background:var(--greenbg);color:var(--green)">Client says they are on the way</span></p><div class="acts"><div class="btn pri">Done, call next</div><div class="btn">Call again</div><div class="btn">Send to Cashier</div><div class="btn ghost">Did not come</div></div></div>
<div class="stats"><div class="card"><span class="mut small">Served today</span><b class="num">13</b></div><div class="card"><span class="mut small">Average service time</span><b class="num">4 min</b></div><div class="card"><span class="mut small">Longest wait now</span><b class="num">11 min</b></div></div></div>
<div style="display:flex;flex-direction:column;gap:14px"><div class="card" style="display:flex;justify-content:space-between;align-items:center"><div><b>Registrar line is open</b><div class="small mut">Clients can get a number</div></div><div class="sw"></div></div>
<div class="card"><b>Waiting 3</b>{li("R-015", "On phone, 11 min", amber)}{li("R-016", "On phone, 7 min")}{li("R-017", "Printed, 2 min", '<span class="small" style="color:var(--blue);font-weight:600">Print</span>')}</div></div></div>'''

for name, html in (('1-phone', phones(False)), ('2-phone-dark', phones(True)), ('3-tv', tv), ('4-counter', counter)):
    open(name + '.html', 'w').write(html)
