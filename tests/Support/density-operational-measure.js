async () => {
if(location.origin!=='http://127.0.0.1:8129'||!/^\/(admin|purchasing|finance|accounting|qc|ga|supplier|local-supplier)\//.test(location.pathname))throw new Error('Isolated operational QA only');
await document.fonts.ready; await new Promise(r=>setTimeout(r,700));
const read=s=>[...document.querySelectorAll(s)].slice(0,4).map(e=>{const r=e.getBoundingClientRect(),c=getComputedStyle(e);return {height:r.height,width:r.width,padding:c.padding,gap:c.gap,minHeight:c.minHeight};});
let draws=0; const draw=()=>draws++;document.addEventListener('adasi:ag-grid:loaded',draw);
const beforeRows=document.querySelectorAll(':is(.ui-data-table table, .ui-table) tbody tr, .ui-ag-grid .ag-center-cols-container .ag-row').length;
const lengths=()=>[...document.querySelectorAll('.ui-ag-pager__length-select')].map(s=>Number(s.value));
const lengthBefore=lengths(),start=performance.now(),levels=[];
for(const density of ['spacious','comfortable','balanced','compact','dense']){
AdasiPreferences.previewDensity(density);await new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)));
levels.push({density,page:read('.content-area'),dashboard:read('.ui-dashboard-layout'),metric:read('.ui-metric-card'),card:read('.ui-card'),table:read('.ui-data-table'),cell:read(':is(.ui-data-table table, .ui-table) tbody td'),toolbar:read('.ui-toolbar'),form:read('.ui-form-section'),sidebar:read('.sidebar-menu .sidebar-link'),documentHeight:document.documentElement.scrollHeight,overflow:document.documentElement.scrollWidth-innerWidth});
}
const result={route:location.pathname,title:document.title,viewport:[innerWidth,innerHeight],saved:AdasiPreferences.density,levels,draws,beforeRows,afterRows:document.querySelectorAll(':is(.ui-data-table table, .ui-table) tbody tr, .ui-ag-grid .ag-center-cols-container .ag-row').length,lengthBefore,lengthAfter:lengths(),requests:performance.getEntriesByType('resource').filter(e=>e.startTime>=start&&['fetch','xmlhttprequest'].includes(e.initiatorType)).length};
document.removeEventListener('adasi:ag-grid:loaded',draw);AdasiPreferences.restoreSaved();return result;
}
