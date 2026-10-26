<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Library Attendance Kiosk</title>
  <meta name="csrf-token" content="<?php echo e(csrf_token()); ?>">
  <style>
    html,body{height:100%;margin:0;font-family:Inter,system-ui,Arial,sans-serif;background:#000080;color:#fff}
    .wrap{height:100%;display:flex;align-items:center;justify-content:center;flex-direction:column}
    .card{background:rgba(255,255,255,0.03);padding:36px;border-radius:12px;min-width:320px;max-width:900px;text-align:center}
    .title{font-size:32px;margin-bottom:8px}
    .message{font-size:22px;margin:18px 0;color:#a7f3d0}
    .sub{font-size:14px;color:#9ca3af;margin-bottom:12px}
    input.scanner{font-size:20px;padding:12px 16px;border-radius:8px;border:0;outline:none;width:100%;box-sizing:border-box}
    .hidden{opacity:0;height:0;border:0;padding:0;margin:0}
  </style>
</head>
<body>
  <div class="wrap">
    <div class="card">
      <div>
        <img src="/images/pshs.png" alt="PSHS Logo" style="height:400px;margin-bottom:12px">
      </div>
      <div class="title">Library Attendance Kiosk</div>
      <div class="sub">Please scan your school or employee ID</div>
      <div id="net-badge" style="display:none;margin:8px 0;padding:6px 12px;border-radius:999px;background:#fef3c7;color:#92400e;font-size:14px"></div>
      <div id="message" class="message">Ready to scan</div>
      <input id="scanner" class="scanner" autofocus autocomplete="off" autocorrect="off" autocapitalize="off" spellcheck="false" />
      <div id="student-info" style="margin-top:16px;min-height:48px;font-size:18px;color:#a7f3d0;display:none;">
        <div id="student-id" style="font-size:14px;color:#9ca3af;"></div>
        <div id="student-name" style="font-weight:bold;"></div>
      </div>
    </div>
  </div>

  <script>
    (function(){
      const input = document.getElementById('scanner');
      const message = document.getElementById('message');
      const studentInfo = document.getElementById('student-info');
      const studentIdEl = document.getElementById('student-id');
      const studentNameEl = document.getElementById('student-name');
      const csrf = document.querySelector('meta[name="csrf-token"]').getAttribute('content');

      // Focus immediately and keep focus
      function focusInput(){ input.focus(); input.select(); }
      window.addEventListener('load', focusInput);
      window.addEventListener('click', focusInput);
      setInterval(()=>{ if(document.activeElement !== input) focusInput(); }, 1000);

      let processing = false;

      // ── Offline queue ────────────────────────────────────────────────────────
      // If the internet is down the scan is kept in this browser and replayed to
      // /library/kiosk/sync once the connection returns (idempotent on uuid).
      const QUEUE_KEY = 'libKioskQueue';
      const badge = document.getElementById('net-badge');
      function readQueue(){ try { return JSON.parse(localStorage.getItem(QUEUE_KEY) || '[]'); } catch(e){ return []; } }
      function writeQueue(q){ try { localStorage.setItem(QUEUE_KEY, JSON.stringify(q)); } catch(e){} paintBadge(); }
      function uuid(){
        return (crypto.randomUUID ? crypto.randomUUID() : Date.now().toString(36) + Math.random().toString(36).slice(2, 10));
      }
      function paintBadge(){
        const n = readQueue().length;
        if (!navigator.onLine || n > 0) {
          badge.style.display = 'block';
          badge.textContent = (navigator.onLine ? 'Syncing' : 'Offline') + ' — ' + n + ' scan' + (n === 1 ? '' : 's') + ' saved on this device';
        } else {
          badge.style.display = 'none';
        }
      }
      let syncing = false;
      async function flushQueue(){
        if (syncing) return;
        const q = readQueue();
        if (!q.length) { paintBadge(); return; }
        syncing = true;
        try {
          const res = await fetch('/library/kiosk/sync', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
            body: JSON.stringify({ scans: q.slice(0, 100) })
          });
          if (res.ok) {
            const data = await res.json();
            const done = new Set(data.synced || []);
            writeQueue(readQueue().filter(s => !done.has(s.uuid)));
          }
        } catch(e) { /* still offline — try again later */ }
        syncing = false;
        paintBadge();
      }
      window.addEventListener('online', flushQueue);
      window.addEventListener('offline', paintBadge);
      setInterval(flushQueue, 30000);
      paintBadge();
      flushQueue();

      if ('serviceWorker' in navigator) {
        navigator.serviceWorker.register('/library/kiosk-sw.js', { scope: '/library/' }).catch(()=>{});
      }

      function queueOffline(val, id, at){
        const q = readQueue();
        q.push({ uuid: id, value: val, scanned_at: at });
        writeQueue(q);
        message.textContent = 'ID recorded — saved offline';
        studentIdEl.textContent = `ID: ${val}`;
        studentNameEl.textContent = 'Will sync when the connection is back';
        studentInfo.style.display = 'block';
      }

      async function submitValue(val){
        if (!val) return reset();
        if (processing) return;
        processing = true;
        const id = uuid();
        const at = new Date().toISOString();
        try{
          if (!navigator.onLine) throw new Error('offline');
          const res = await fetch("/library/kiosk/scan", {
            method: 'POST',
            headers: {
              'Content-Type': 'application/json',
              'X-CSRF-TOKEN': csrf,
              'X-Requested-With': 'XMLHttpRequest'
            },
            body: JSON.stringify({ pisay: val, uuid: id })
          });
          if (res.status === 422) {
            const data = await res.json();
            message.textContent = data.error || 'Invalid scan';
            studentInfo.style.display = 'none';
          } else if (!res.ok) {
            throw new Error('server ' + res.status);
          } else {
            const data = await res.json();
            if (data.student_name) {
              message.textContent = `Welcome!`;
              studentIdEl.textContent = `ID: ${val}`;
              studentNameEl.textContent = data.student_name.toUpperCase();
            } else {
              message.textContent = `Scan recorded`;
              studentIdEl.textContent = `ID: ${val}`;
              studentNameEl.textContent = 'ID not matched to a student or employee';
            }
            studentInfo.style.display = 'block';
            flushQueue();
          }
        }catch(e){
          queueOffline(val, id, at);
        }
        // briefly show message then reset
        setTimeout(()=>{ reset(); processing = false; }, 1800);
      }

      function reset(){
        input.value = '';
        message.textContent = 'Ready to scan';
        studentInfo.style.display = 'none';
        studentIdEl.textContent = '';
        studentNameEl.textContent = '';
        focusInput();
      }

      input.addEventListener('keydown', function(e){
        if (e.key === 'Enter'){
          e.preventDefault();
          const val = input.value.trim();
          submitValue(val);
        }
      });

      // Some scanners send a suffix (CR) or paste; handle paste event
      input.addEventListener('paste', function(e){
        setTimeout(()=>{
          const val = input.value.trim();
          if (val) submitValue(val);
        }, 50);
      });

      // Keep page minimal: prevent double clicks
      document.addEventListener('touchstart', ()=>{}, {passive:true});
    })();
  </script>
</body>
</html>
