const $=id=>document.getElementById(id);
let source={html:'',css:'',js:'',full:''}, files=[], active='html', selectedFile=-1, exportToken='';
const escapeHtml=s=>String(s).replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
function render(){
  const browser=active==='files';
  $('mainCodeArea').hidden=browser;
  $('fileBrowser').hidden=!browser;
  if(browser){renderFileBrowser();return;}
  let value=source[active]||'No source available for this tab.';
  const q=$('codeSearch').value.trim();
  if(q){const i=value.toLowerCase().indexOf(q.toLowerCase());if(i>=0)value=value.slice(Math.max(0,i-250),Math.min(value.length,i+q.length+350));else value='No match found for: '+q;}
  const lang=active==='html'?'html':active==='css'?'css':active==='js'?'javascript':'plaintext';
  const code=$('codeOutput');code.className='language-'+lang;code.textContent=value;
  if(window.hljs)hljs.highlightElement(code);
  const lines=value.split('\n').length;
  $('gutter').textContent=Array.from({length:lines},(_,i)=>i+1).join('\n');
  $('lineInfo').textContent=lines+' lines · '+value.length.toLocaleString()+' characters';
  $('copyBtn').disabled=!source[active];
}
function renderFileBrowser(){
  $('lineInfo').textContent=files.length+' collected files';
  if(selectedFile<0 && files.length) selectedFile=0;
  $('fileList').innerHTML=files.length?files.map((f,i)=>`<button class="file-entry ${i===selectedFile?'selected':''}" data-file="${i}"><span class="file-kind">${escapeHtml(f.kind||'FILE')}</span><span class="file-name">${escapeHtml(f.name)}</span><small>${escapeHtml(f.size_label||'')}</small></button>`).join(''):'<div class="file-empty">No linked files were discovered on this page.</div>';
  document.querySelectorAll('.file-entry').forEach(b=>b.addEventListener('click',()=>{selectedFile=Number(b.dataset.file);renderFileBrowser()}));
  if(selectedFile<0||!files[selectedFile])return;
  const f=files[selectedFile];
  $('filePreviewHead').textContent=f.name+' · '+(f.mime||f.kind||'file')+' · '+(f.size_label||'');
  $('assetPreview').hidden=true;$('fileCodeWrap').hidden=false;
  const code=$('fileCode');
  if(f.encoding==='base64'){
    $('assetPreview').hidden=false;$('fileCodeWrap').hidden=true;
    if((f.mime||'').startsWith('image/')) $('assetPreview').innerHTML=`<img alt="${escapeHtml(f.name)}" src="data:${escapeHtml(f.mime)};base64,${f.content}">`;
    else $('assetPreview').textContent='Binary asset. Included in the ZIP download.';
  }else{
    code.className='language-'+(f.kind==='CSS'?'css':f.kind==='JS'?'javascript':f.kind==='HTML'?'html':'plaintext');
    code.textContent=f.content||'This file has no readable text content.';
    if(window.hljs)hljs.highlightElement(code);
  }
}
document.querySelectorAll('.tab').forEach(b=>b.addEventListener('click',()=>{
  document.querySelector('.tab.active')?.classList.remove('active');b.classList.add('active');active=b.dataset.tab;render();
}));
function setFetchProgress(percent,label,indeterminate=false){
 const box=$('fetchProgress'),fill=$('progressFill'),track=$('progressTrack');
 box.hidden=false;$('progressLabel').textContent=label;$('progressPercent').textContent=Math.round(percent)+'%';
 fill.classList.toggle('indeterminate',indeterminate);if(!indeterminate)fill.style.width=Math.max(0,Math.min(100,percent))+'%';
 track.setAttribute('aria-valuenow',String(Math.round(percent)));
}
function hideFetchProgress(){$('fetchProgress').hidden=true;$('progressFill').classList.remove('indeterminate');$('progressFill').style.width='0%';}
$('lookupForm').addEventListener('submit',async e=>{
 e.preventDefault();const url=$('urlInput').value.trim();exportToken='';files=[];$('downloadZipBtn').disabled=true;$('status').textContent='';$('analyzeBtn').disabled=true;$('analyzeBtn').textContent='Analyzing…';
 setFetchProgress(4,'Checking URL…');let progress=4,stage=0;
 const stages=[[18,'Connecting to website…'],[38,'Downloading HTML source…'],[61,'Finding linked CSS, JavaScript and assets…'],[78,'Collecting public resources…'],[88,'Preparing source viewer…']];
 const ticker=setInterval(()=>{if(stage<stages.length&&progress>=stages[stage][0]-5)stage++;progress=Math.min(88,progress+(progress<35?2.4:progress<65?1.3:.55));setFetchProgress(progress,stages[Math.min(stage,stages.length-1)][1],true);},420);
 try{
  const result=await new Promise((resolve,reject)=>{
   const xhr=new XMLHttpRequest();xhr.open('POST','api/fetch.php',true);xhr.timeout=90000;xhr.setRequestHeader('Content-Type','application/json');xhr.setRequestHeader('Accept','application/json');
   xhr.onreadystatechange=()=>{if(xhr.readyState!==4)return;const raw=xhr.responseText||'';let data=null;
    try{data=JSON.parse(raw)}catch(parseError){const snippet=raw.replace(/\s+/g,' ').slice(0,240);reject(new Error('Server ne JSON response nahi diya (HTTP '+xhr.status+'). '+(snippet?'Response: '+snippet:'Response bilkul khaali hai. cPanel PHP error log check karein; /api/health.php bhi open karein.')));return;}
    if(!data||typeof data!=='object'){reject(new Error('API response format galat hai.'));return;}
    if(xhr.status<200||xhr.status>=300||data.success!==true){reject(new Error(data.error||('Request failed (HTTP '+xhr.status+')')));return;}resolve(data);
   };
   xhr.onerror=()=>reject(new Error('Network error: API endpoint tak connection nahi hua. Hosting SSL, .htaccess aur api/fetch.php path check karein.'));
   xhr.ontimeout=()=>reject(new Error('Request timeout: website ya uske assets fetch karne mein 90 seconds se zyada lage.'));
   xhr.send(JSON.stringify({url}));
  });
  clearInterval(ticker);setFetchProgress(94,'Rendering source code…');source=result.source||{html:'',css:'',js:'',full:''};files=Array.isArray(result.files)?result.files:[];exportToken=result.export_token||'';selectedFile=files.length?0:-1;
  $('resultTitle').textContent=result.title||result.final_url||url;$('resultMeta').textContent=(result.final_url||url)+' · HTTP '+(result.status||'—')+' · '+Number(result.bytes||0).toLocaleString()+' bytes · '+files.length+' files';$('resultUrl').textContent=result.final_url||url;
  $('htmlCount').textContent=(source.html||'').length.toLocaleString();$('cssCount').textContent=(source.css||'').length.toLocaleString();$('jsCount').textContent=(source.js||'').length.toLocaleString();$('fileCount').textContent=files.length;
  $('copyBtn').disabled=!(source.html||source.css||source.js||source.full);$('downloadZipBtn').disabled=!files.length||!exportToken;$('status').textContent='Source loaded: '+files.length+' files collected'+(result.warning_count?' · '+result.warning_count+' resources skipped':'')+(exportToken?' · ZIP ready':' · ZIP storage unavailable')+'.';active='html';
  document.querySelector('.tab.active')?.classList.remove('active');document.querySelector('[data-tab="html"]').classList.add('active');render();
  setFetchProgress(100,'Complete — source loaded');$('progressFill').classList.remove('indeterminate');$('progressFill').style.width='100%';$('progressTrack').setAttribute('aria-valuenow','100');setTimeout(hideFetchProgress,1800);
 }catch(err){clearInterval(ticker);$('status').textContent=err&&err.message?err.message:'Unknown API error.';setFetchProgress(100,'Failed — see error message below');$('progressFill').classList.remove('indeterminate');$('progressFill').style.width='100%';}
 finally{clearInterval(ticker);$('analyzeBtn').disabled=false;$('analyzeBtn').innerHTML='Analyze source <span>↗</span>';}
});
$('tryExample').onclick=()=>{$('urlInput').value='https://example.com';$('lookupForm').requestSubmit()};
$('copyBtn').onclick=async()=>{await navigator.clipboard.writeText(source[active]||'');$('copyBtn').textContent='Copied ✓';setTimeout(()=>$('copyBtn').textContent='Copy code',1200)};
$('downloadZipBtn').onclick=async()=>{
 const b=$('downloadZipBtn');b.disabled=true;b.textContent='Preparing ZIP…';
 try{
  const r=await fetch('api/download.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({token:exportToken})});
  if(!r.ok){let e={};try{e=await r.json()}catch{};throw new Error(e.error||'ZIP creation failed');}
  const blob=await r.blob(),url=URL.createObjectURL(blob),a=document.createElement('a');
  a.href=url;a.download='ASStudio-Website-Source.zip';document.body.appendChild(a);a.click();a.remove();URL.revokeObjectURL(url);
  b.textContent='ZIP downloaded ✓';
 }catch(e){$('status').textContent=e.message;b.textContent='Download ZIP ↓';}
 b.disabled=false;if(b.textContent==='ZIP downloaded ✓')setTimeout(()=>b.textContent='Download ZIP ↓',1800);
};
$('wrapToggle').onchange=e=>$('codeOutput').closest('.codearea').classList.toggle('wrap',e.target.checked);
$('codeSearch').oninput=render;$('mobileMenu').onclick=()=>document.querySelector('.top nav').classList.toggle('open');
