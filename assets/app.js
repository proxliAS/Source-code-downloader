(() => {
  let currentJobId = null;
  let polling = false;
  let cooldownInterval = null;
  let cooldownUntilMs = 0;

  const apiStatusEl = document.getElementById('api-status');
  const apiHintEl = document.getElementById('api-hint');
  const crawlForm = document.getElementById('crawl-form');
  const targetUrlInput = document.getElementById('target-url');
  const sameOriginInput = document.getElementById('same-origin-only');
  const crawlModeInput = document.getElementById('crawl-mode');
  const startBtn = document.getElementById('start-btn');
  const resumeBtn = document.getElementById('resume-btn');
  const downloadLink = document.getElementById('download-link');
  const manifestBody = document.getElementById('manifest-body');
  const assetLibraryBody = document.getElementById('asset-library-body');
  const assetCounts = document.getElementById('asset-counts');
  const assetSearch = document.getElementById('asset-search');
  const assetTypeFilter = document.getElementById('asset-type-filter');
  let latestManifest = [];
  let activeSourceGroup = 'html';
  const sourceGroups = [['html','HTML'],['css','CSS'],['js','JavaScript'],['php','PHP'],['json','JSON'],['xml','XML'],['txt','TXT'],['md','Markdown'],['svg','SVG'],['sql','SQL'],['other','Other']];
  let sourceGroupCounts = {};
  let activeSourceContent = '';

  // Same-origin API: works automatically whether installed at / or /source-viewer/.
  function getApiBase() {
    return new URL('./api', document.baseURI).href.replace(/\/+$/, '');
  }

  async function checkHealth() {
    try {
      const res = await fetch(getApiBase() + '/health.php', { cache: 'no-store' });
      const data = await res.json();
      if (!res.ok || !data || data.ok !== true) throw new Error('Health check failed');
      apiStatusEl.textContent = 'API Connected';
      apiHintEl.textContent = 'Backend connected automatically. No configuration needed.';
    } catch (err) {
      apiStatusEl.textContent = 'API Unreachable';
      apiHintEl.textContent = 'Could not reach the local API. Check that the full ZIP was extracted into htdocs/source-viewer.';
    }
  }

  function formatBytes(bytes) {
    const n = Number(bytes || 0);
    if (n < 1024) return n + ' B';
    if (n < 1048576) return (n / 1024).toFixed(1) + ' KB';
    return (n / 1048576).toFixed(2) + ' MB';
  }

  function startCooldown(seconds) {
    const box=document.getElementById('cooldown-box'), timer=document.getElementById('cooldown-timer');
    cooldownUntilMs=Date.now()+Math.max(0,Number(seconds)||0)*1000;
    if(box) box.hidden=false;
    if(cooldownInterval) clearInterval(cooldownInterval);
    const tick=()=>{const left=Math.max(0,Math.ceil((cooldownUntilMs-Date.now())/1000)); if(timer) timer.textContent=String(Math.floor(left/60)).padStart(2,'0')+':'+String(left%60).padStart(2,'0'); if(left===0){clearInterval(cooldownInterval);cooldownInterval=null;if(box)box.hidden=true;const warning=document.getElementById('crawl-warning');if(warning)warning.textContent='Cooldown complete. Crawler automatically resume ho raha hai.';resumeBtn.disabled=true;}};
    tick(); cooldownInterval=setInterval(tick,1000);
  }

  function updateProgress(data) {
    const stats = data.stats || {};
    const discovered = Math.max(0, Number(stats.discovered || 0));
    const downloaded = Math.max(0, Number(stats.downloaded || 0));
    const failed = Math.max(0, Number(stats.failed || 0));
    const queued = Math.max(0, Number(data.remaining_queue || 0));
    const processed = Math.min(discovered, downloaded + failed);
    const isFinished = ['completed', 'complete', 'done', 'finished'].includes(String(data.status || '').toLowerCase()) || (queued === 0 && discovered > 0 && !['running', 'working', 'processing'].includes(String(data.status || '').toLowerCase()));
    const percent = discovered > 0 ? Math.min(100, Math.round((processed / discovered) * 100)) : 0;
    const finalPercent = isFinished ? 100 : percent;
    const fill = document.getElementById('progress-fill');
    const label = document.getElementById('progress-label');
    const percentEl = document.getElementById('progress-percent');
    const detail = document.getElementById('progress-detail');
    const track = document.getElementById('progress-track');
    if (fill) fill.style.width = finalPercent + '%';
    if (label) label.textContent = isFinished ? 'Crawl finished' : (discovered ? 'Crawling website…' : 'Crawl progress');
    if (percentEl) percentEl.textContent = finalPercent + '%';
    if (detail) detail.textContent = `${downloaded} downloaded · ${failed} failed · ${queued} remaining · ${discovered} discovered`;
    if (track) track.setAttribute('aria-valuenow', String(finalPercent));
  }


  function classifyFile(path) {
    const ext = (String(path).split('?')[0].split('.').pop() || '').toLowerCase();
    const groups = {
      code: ['html','htm','php','css','js','mjs','cjs','json','xml','txt','md','svg','webmanifest','map'],
      image: ['png','jpg','jpeg','gif','webp','avif','svg','ico'],
      video: ['mp4','webm','mov','m4v','mkv','m3u8','mpd','ts','m4s'],
      audio: ['mp3','wav','aac','ogg','oga','flac','m4a'],
      font: ['woff','woff2','ttf','otf','eot'],
      document: ['pdf','doc','docx','xls','xlsx','ppt','pptx','zip']
    };
    for (const [kind, exts] of Object.entries(groups)) if (exts.includes(ext)) return kind;
    return 'other';
  }

  function renderSourceTabs() {
    const tabs = document.getElementById('source-tabs'); if (!tabs) return;
    tabs.innerHTML = sourceGroups.map(([key,label]) => `<button type="button" role="tab" aria-selected="${key===activeSourceGroup}" class="source-tab ${key===activeSourceGroup?'active':''}" data-source-tab="${key}">${label}<span class="tab-count">${sourceGroupCounts[key]||0}</span></button>`).join('');
  }

  async function loadSourceGroup(group) {
    activeSourceGroup = group; renderSourceTabs();
    const editor = document.getElementById('source-code-view');
    const meta = document.getElementById('source-category-meta');
    const copyBtn = document.getElementById('copy-active-source');
    const status = document.getElementById('source-copy-status');
    if (!currentJobId) { if(editor) editor.value='Start a crawl to load source files.'; return; }
    if(editor) editor.value='Loading complete source…'; if(copyBtn) copyBtn.disabled=true;
    try {
      const res=await fetch(getApiBase()+'/fetch.php?action=group&job_id='+encodeURIComponent(currentJobId)+'&group='+encodeURIComponent(group),{cache:'no-store'});
      const data=parseApiResponse(await res.text(),res.status);
      if(!res.ok||data.ok!==true) throw new Error(data.error?.message||data.error||'No source available in this category.');
      activeSourceContent=String(data.content||'');
      if(editor) editor.value=activeSourceContent;
      if(meta) meta.textContent=`${(sourceGroupCounts[group]||0)} file(s) · ${formatBytes(new Blob([activeSourceContent]).size)} · ${sourceGroups.find(x=>x[0]===group)?.[1]||group}`;
      if(copyBtn) copyBtn.disabled=!activeSourceContent;
      if(status) status.textContent=activeSourceContent?'Complete category source loaded.':'No downloaded files in this category.';
    } catch(e) { activeSourceContent=''; if(editor) editor.value=e.message; if(meta) meta.textContent='0 files'; if(status) status.textContent=''; }
  }

  function renderAssetLibrary(manifest) {
    latestManifest = Array.isArray(manifest) ? manifest : [];
    const counts = {code:0,image:0,video:0,audio:0,font:0,document:0,other:0};
    latestManifest.forEach(item => { const kind = classifyFile(item.archive_path || ''); counts[kind]++; });
    const extGroup = {html:'html',htm:'html',css:'css',js:'js',mjs:'js',cjs:'js',php:'php',phtml:'php',json:'json',webmanifest:'json',xml:'xml',txt:'txt',md:'md',markdown:'md',svg:'svg',sql:'sql',yaml:'other',yml:'other',ini:'other',conf:'other',csv:'other',map:'other'};
    sourceGroupCounts = Object.fromEntries(sourceGroups.map(([g])=>[g,0]));
    latestManifest.filter(x=>x.status==='downloaded').forEach(item=>{const ext=String(item.archive_path||'').split('.').pop().toLowerCase();const g=extGroup[ext];if(g)sourceGroupCounts[g]++;});
    renderSourceTabs();
    assetCounts.innerHTML = Object.entries(counts).map(([kind,count]) =>
      '<div class="asset-count"><strong>' + count + '</strong><span>' + escapeHtml(kind === 'audio' ? 'Music / Audio' : kind[0].toUpperCase()+kind.slice(1)) + '</span></div>'
    ).join('');
    filterAssetLibrary();
  }

  function filterAssetLibrary() {
    if (!assetLibraryBody) return;
    const term = (assetSearch?.value || '').toLowerCase();
    const filter = assetTypeFilter?.value || 'all';
    const rows = latestManifest.filter(item => {
      const path = String(item.archive_path || '');
      const kind = classifyFile(path);
      const matchesType = filter === 'all' || (filter === 'code' ? kind === 'code' : kind === filter);
      const matchesText = !term || (path + ' ' + (item.url || '') + ' ' + kind).toLowerCase().includes(term);
      return matchesType && matchesText;
    });
    if (!rows.length) {
      assetLibraryBody.innerHTML = '<tr><td colspan="5" class="empty">No matching files found.</td></tr>';
      return;
    }
    assetLibraryBody.innerHTML = rows.map(item => {
      const path = String(item.archive_path || '');
      const kind = classifyFile(path);
      const ok = item.status === 'downloaded';
      const canCopy = ok && kind === 'code';
      return '<tr><td>' + escapeHtml(path) + '</td><td class="file-kind">' + escapeHtml(kind === 'audio' ? 'Music / Audio' : kind) +
        '</td><td><span class="' + (ok ? 'badge-ok' : 'badge-err') + '">' + escapeHtml(item.status || 'unknown') +
        '</span></td><td>' + formatBytes(item.bytes || 0) + '</td><td>' +
        (canCopy ? '<button class="copy-code-btn" data-copy-path="' + escapeHtml(path) + '">Copy</button> <button class="view-code-btn" data-view-path="' + escapeHtml(path) + '">View</button>' :
          (ok ? '<span class="hint">Binary asset</span>' : '<span class="hint">Unavailable</span>')) + '</td></tr>';
    }).join('');
  }

  async function copyAssetCode(path, button) {
    button.disabled = true;
    const oldLabel = button.textContent;
    button.textContent = 'Loading…';
    try {
      const res = await fetch(getApiBase() + '/fetch.php?action=file&job_id=' + encodeURIComponent(currentJobId) + '&path=' + encodeURIComponent(path), {cache:'no-store'});
      const raw = await res.text();
      const clean = raw.replace(/^\\uFEFF/, '').trim();
      let data;
      try { data = JSON.parse(clean); }
      catch (_) { throw new Error('Source API returned invalid JSON. HTTP ' + res.status + ': ' + clean.slice(0, 220)); }
      if (!res.ok || data.ok !== true || typeof data.content !== 'string') throw new Error(data.error?.message || data.error || 'Could not read this source file.');
      await navigator.clipboard.writeText(data.content);
      button.textContent = 'Copied!';
    } catch (err) {
      button.textContent = 'Copy failed';
      alert(err.message);
    } finally {
      setTimeout(() => { button.textContent = oldLabel; button.disabled = false; }, 1500);
    }
  }

  async function viewAssetCode(path, button) {
    const old = button.textContent; button.disabled = true; button.textContent = 'Loading…';
    try {
      const res = await fetch(getApiBase() + '/fetch.php?action=file&job_id=' + encodeURIComponent(currentJobId) + '&path=' + encodeURIComponent(path), {cache:'no-store'});
      const raw = await res.text(); const data = parseApiResponse(raw, res.status);
      if (!res.ok || data.ok !== true || typeof data.content !== 'string') throw new Error(data.error?.message || 'Could not read source.');
      // Prompt provides a selectable full-text view on mobile and desktop without truncating the source.
      window.prompt('Source: ' + path + ' (select and copy)', data.content);
    } catch (e) { alert(e.message); }
    finally { button.disabled=false; button.textContent=old; }
  }

  async function copySourceGroup(group, button) {
    const old = button.textContent; button.disabled = true; button.textContent = 'Preparing…';
    try {
      const res = await fetch(getApiBase() + '/fetch.php?action=group&job_id=' + encodeURIComponent(currentJobId) + '&group=' + encodeURIComponent(group), {cache:'no-store'});
      const raw = await res.text(); const data = parseApiResponse(raw, res.status);
      if (!res.ok || data.ok !== true) throw new Error(data.error?.message || data.error || 'Could not prepare source.');
      await navigator.clipboard.writeText(data.content); button.textContent = 'Copied!';
    } catch (e) { alert(e.message); button.textContent = old; }
    finally { setTimeout(()=>{button.disabled=false;button.textContent=old;},1500); }
  }

  function parseApiResponse(raw, status) {
    const clean = String(raw || '').replace(/^\\uFEFF/, '').trim();
    try { return JSON.parse(clean); } catch (_) {}
    // Accept newline-delimited JSON diagnostic output or a JSON envelope surrounded by PHP output.
    const first = clean.indexOf('{'), last = clean.lastIndexOf('}');
    if (first >= 0 && last > first) {
      const envelope = clean.slice(first, last + 1);
      try { return JSON.parse(envelope); } catch (_) {}
    }
    throw new Error('API returned invalid JSON (HTTP ' + status + '): ' + clean.slice(0, 240));
  }

  async function showZipPreview() {
    const box = document.getElementById('zip-preview'); if (!currentJobId || !box) return;
    box.hidden = false; box.textContent = 'Loading ZIP contents…';
    try {
      const res = await fetch(getApiBase() + '/fetch.php?action=zip-preview&job_id=' + encodeURIComponent(currentJobId), {cache:'no-store'});
      const raw = await res.text();
      const data = parseApiResponse(raw, res.status);
      if (!res.ok || data.ok !== true) throw new Error(data.error?.message || data.error || 'Preview unavailable.');
      const p = data.preview; const counts = Object.entries(p.counts).map(([k,v])=>k+': '+v).join(' · ');
      box.innerHTML = '<strong>ZIP Preview — '+p.file_count+' files · '+formatBytes(p.total_bytes)+'</strong><p>'+escapeHtml(counts)+'</p><div class="zip-file-list">'+p.files.map(f=>'<div><span>'+escapeHtml(f.path)+'</span><small>'+escapeHtml(f.type)+' · '+formatBytes(f.bytes)+'</small></div>').join('')+'</div><p class="hint">ZIP includes only successfully downloaded files plus as-studio-manifest.json. The start page is saved as index.html.</p>';
    } catch(e) { box.textContent = 'ZIP preview failed: '+e.message; }
  }

  async function refreshErrorLogs() {
    const output = document.getElementById('error-log-output');
    if (!output || !currentJobId) { if (output) output.textContent = 'Pehle crawl start karo.'; return; }
    output.textContent = 'Loading logs…';
    try {
      const res = await fetch(getApiBase() + '/fetch.php?action=logs&job_id=' + encodeURIComponent(currentJobId), {
        cache:'no-store',
        headers: {'Accept':'application/json, text/plain;q=0.9, */*;q=0.8'}
      });
      const raw = await res.text();
      const clean = raw.replace(/^\\uFEFF/, '').trim();
      let data = null;
      try {
        data = JSON.parse(clean);
      } catch (_) {
        // Some shared hosts append PHP notices or return newline-delimited log records.
        // Preserve the raw diagnostic text instead of failing the entire log viewer.
        output.textContent = clean || ('Log endpoint returned an empty response (HTTP ' + res.status + ').');
        return;
      }
      if (!res.ok || data.ok !== true) {
        const msg = data && data.error && (data.error.message || data.error);
        throw new Error(msg || ('Could not load logs (HTTP ' + res.status + ')'));
      }
      const logs = data.logs;
      output.textContent = Array.isArray(logs) ? logs.join('\\n') : (String(logs || '').trim() || 'No diagnostic errors recorded.');
    } catch (err) { output.textContent = 'Log load failed: ' + err.message; }
  }

  async function copyErrorLogs() {
    const output = document.getElementById('error-log-output');
    if (!output) return;
    try { await navigator.clipboard.writeText(output.textContent || ''); alert('Logs copied.'); }
    catch (_) { alert('Copy failed. Select the log text and copy manually.'); }
  }

  async function clearErrorLogs() {
    if (!currentJobId) { alert('Pehle crawl start karo.'); return; }
    if (!window.confirm('Is crawl ke saare diagnostic logs clear kar dein?')) return;
    const button = document.getElementById('clear-logs-btn');
    if (button) button.disabled = true;
    try {
      const data = await postFetch({action: 'clear-logs', job_id: currentJobId});
      if (data.ok !== true) throw new Error(data.error?.message || data.error || 'Could not clear logs.');
      const output = document.getElementById('error-log-output');
      if (output) output.textContent = 'No diagnostic errors recorded for this crawl job.';
    } catch (err) {
      alert('Clear logs failed: ' + err.message);
    } finally {
      if (button) button.disabled = false;
    }
  }

  function renderSummary(data) {
    currentJobId = data.job_id || currentJobId;
    if(currentJobId) { try { localStorage.setItem('asstudio_current_job_id', currentJobId); } catch(_){} }
    updateProgress(data);
    const stats = data.stats || {};
    document.getElementById('st-status').textContent = data.status || 'unknown';
    document.getElementById('st-discovered').textContent = stats.discovered ?? 0;
    document.getElementById('st-downloaded').textContent = stats.downloaded ?? 0;
    document.getElementById('st-queue').textContent = data.remaining_queue ?? 0;
    document.getElementById('st-bytes').textContent = formatBytes(stats.total_bytes ?? 0);
    document.getElementById('st-failed').textContent = stats.failed ?? 0;

    const base = getApiBase();
    if (currentJobId && base) {
      downloadLink.href = base + '/download.php?job_id=' + encodeURIComponent(currentJobId);
      downloadLink.classList.remove('disabled');
    }
    resumeBtn.disabled = !(data.status === 'paused' || data.status === 'rate_limited' || (data.remaining_queue || 0) > 0);
    const warn=document.getElementById('crawl-error-warning'); if(warn){const failed=Number(stats.failed||0);warn.hidden=failed===0 && data.status!=='rate_limited';warn.textContent=data.status==='rate_limited'?'HTTP 429: server ne requests limit ki hain. Crawl pause hai; timer khatam hone ke baad Resume karein.':(failed?`${failed} file(s) download nahi hui. Asset Library mein failed status aur reason check karein.`:'');}
    if(data.status==='rate_limited') startCooldown(Number(data.retry_after_seconds||60));

    const list = Array.isArray(data.manifest) ? data.manifest : [];
    renderAssetLibrary(list);
    if (currentJobId) loadSourceGroup(activeSourceGroup);
    refreshErrorLogs();
    if (list.length === 0) {
      manifestBody.innerHTML = '<tr><td colspan="4" class="empty">No files recorded yet.</td></tr>';
      return;
    }

    manifestBody.innerHTML = list.map((item) => {
      const ok = item.status === 'downloaded';
      const detail = ok ? (item.url || '') : (item.reason || item.url || 'Failed');
      return '<tr>' +
        '<td>' + escapeHtml(item.archive_path || '') + '</td>' +
        '<td><span class="' + (ok ? 'badge-ok' : 'badge-err') + '">' + escapeHtml(item.status || '') + '</span></td>' +
        '<td>' + formatBytes(item.bytes || 0) + '</td>' +
        '<td>' + escapeHtml(detail) + '</td>' +
        '</tr>';
    }).join('');
  }

  function escapeHtml(str) {
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  async function postFetch(payload) {
    const base = getApiBase();
    if (!base) throw new Error('Backend API URL is not configured.');
    const res = await fetch(base + '/fetch.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload),
    });
    const text = await res.text();
    let json;
    const cleanText = text.replace(/^\uFEFF/, '').trim();
    try {
      json = JSON.parse(cleanText);
    } catch (_) {
      // Recover a JSON envelope if the shared host prepends PHP notices or appends output.
      const first = cleanText.indexOf('{');
      const last = cleanText.lastIndexOf('}');
      if (first >= 0 && last > first) {
        try { json = JSON.parse(cleanText.slice(first, last + 1)); } catch (_) {}
      }
      if (!json) {
        const preview = cleanText.slice(0, 500).replace(/\s+/g, ' ');
        throw new Error('API response is not valid JSON (HTTP ' + res.status + '). ' + (preview || '[empty response]'));
      }
    }
    if (!res.ok || json.ok !== true) {
      const message = json && json.error && (json.error.message || json.error);
      throw new Error(message || ('Request failed with HTTP ' + res.status));
    }
    // API contract is {ok:true,data:{job_id,stats,manifest,...}}.
    const result = json.data && typeof json.data === 'object' ? json.data : json;
    if (!result.job_id && payload.action === 'start') {
      throw new Error('Crawl API returned success but no job_id.');
    }
    return result;
  }

  async function continueLoop() {
    if (polling || !currentJobId) return;
    polling = true;
    try {
      let data = null;
      let safetyTicks = 0;
      do {
        data = await postFetch({ action: 'tick', job_id: currentJobId });
        renderSummary(data);
        safetyTicks++;
        if (data.status === 'rate_limited') {
          const wait = Math.max(1, Number(data.retry_after_seconds || 60));
          document.getElementById('st-status').textContent = `HTTP 429: ${wait}s cooldown. Automatic resume enabled.`;
          startCooldown(wait);
          await new Promise(resolve => setTimeout(resolve, wait * 1000 + 300));
          // Recheck server state before resuming; the server enforces its own cooldown.
          continue;
        }
        if (data.status === 'completed' || data.status === 'failed' || !(data.remaining_queue > 0)) break;
        if (safetyTicks >= 2000) throw new Error('Safety limit reached. Press Resume to continue this large crawl.');
        // A server tick intentionally pauses after its time/item budget; immediately continue it.
        await new Promise(resolve => setTimeout(resolve, 180));
      } while (true);
    } catch (err) {
      document.getElementById('st-status').textContent = 'paused/error: ' + err.message;
      resumeBtn.disabled = false;
    } finally {
      polling = false;
    }
  }

  crawlForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    startBtn.disabled = true;
    try {
      const data = await postFetch({
        action: 'start',
        url: targetUrlInput.value.trim(),
        same_origin_only: sameOriginInput.checked,
        template_only: crawlModeInput ? crawlModeInput.value !== 'full' : true,
      });
      renderSummary(data);
      await continueLoop();
    } catch (err) {
      document.getElementById('st-status').textContent = 'error: ' + err.message;
    } finally {
      startBtn.disabled = false;
    }
  });

  resumeBtn.addEventListener('click', async () => {
    await continueLoop();
  });

  document.getElementById('refresh-logs-btn')?.addEventListener('click', refreshErrorLogs);
  document.getElementById('zip-preview-btn')?.addEventListener('click', showZipPreview);
  document.getElementById('source-tabs')?.addEventListener('click', e => { const tab=e.target.closest('[data-source-tab]'); if(tab) loadSourceGroup(tab.dataset.sourceTab); });
  document.getElementById('copy-active-source')?.addEventListener('click', async e => { const btn=e.currentTarget; if(!activeSourceContent)return; try { await navigator.clipboard.writeText(activeSourceContent); btn.textContent='Copied!'; document.getElementById('source-copy-status').textContent='Selected category ka complete code copy ho gaya.'; } catch(err) { document.getElementById('source-copy-status').textContent='Copy failed: '+err.message; } setTimeout(()=>btn.textContent='Copy',1400); });
  document.getElementById('copy-logs-btn')?.addEventListener('click', copyErrorLogs);
  document.getElementById('clear-logs-btn')?.addEventListener('click', clearErrorLogs);
  assetSearch?.addEventListener('input', filterAssetLibrary);
  assetTypeFilter?.addEventListener('change', filterAssetLibrary);
  assetLibraryBody?.addEventListener('click', (event) => {
    const copyButton = event.target.closest('[data-copy-path]');
    if (copyButton) { copyAssetCode(copyButton.getAttribute('data-copy-path'), copyButton); return; }
    const viewButton = event.target.closest('[data-view-path]');
    if (viewButton) viewAssetCode(viewButton.getAttribute('data-view-path'), viewButton);
  });

  try { const saved=localStorage.getItem('asstudio_current_job_id'); if(saved) currentJobId=saved; } catch(_){}
  checkHealth();
})();
