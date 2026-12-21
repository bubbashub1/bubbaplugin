document.addEventListener('DOMContentLoaded',async()=>{
const form=document.getElementById('newListingForm');if(!form)return;
// Read-only individual Listing Health check, shown only when editing a saved activity.
const healthActivityId=Number(new URLSearchParams(location.search).get('id')||0);
if(healthActivityId>0){
 const panel=document.createElement('section');panel.className='bh-card';panel.id='bhIndividualListingHealth';
 panel.style.cssText='padding:16px;margin:16px 0;border:1px solid #d5e5d8;border-radius:14px;background:#f8fbf8';
 panel.innerHTML='<h2>Listing Health &amp; Checks</h2><p>Run the same read-only checks used by the scheduled Listing Checker. This never changes your listing.</p><div class="bh-health-status" role="status" aria-live="polite">Loading latest check…</div><div class="bh-health-findings"></div><div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:12px"><button type="button" class="button button-primary" data-bh-run-check>Run Check Now</button><button type="button" class="button button-soft" data-bh-refresh-check>Refresh results</button></div><p class="bh-health-note" style="font-size:13px;color:#617267;margin-bottom:0">A manual check is prioritised by the server worker. Results appear after the next scheduled worker invocation; the worker must be configured on the server.</p>';
 const identity=document.getElementById('adminListingIdentity');if(identity)identity.after(panel);else form.prepend(panel);
 const status=panel.querySelector('.bh-health-status'),findings=panel.querySelector('.bh-health-findings'),run=panel.querySelector('[data-bh-run-check]');
 let healthCsrf='';
 const escHealth=value=>String(value??'').replace(/[&<>"']/g,ch=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[ch]));
 async function loadIndividualHealth(){
  try{
   const response=await fetch('/api/admin-listing-checker-run-one.php?id='+encodeURIComponent(healthActivityId),{credentials:'same-origin',cache:'no-store'});
   const data=await response.json();if(!response.ok||!data.ok)throw Error(data.error||'Could not load listing check results.');
   healthCsrf=data.csrf||healthCsrf;
   status.textContent=data.queue?.is_due?'Check queued for the next server worker run.':(data.queue?.last_checked_at?'Last checked: '+data.queue.last_checked_at+(data.queue.status==='failed'?' · Last run failed':''):(data.queue?.status==='pending'?'Check queued for the next server worker run.':'This listing has not been checked yet.'));
   findings.innerHTML=data.findings?.length?'<ul style="padding-left:20px">'+data.findings.map(f=>'<li><strong>'+escHealth(f.label||f.finding_type)+'</strong> · '+escHealth(f.review_status||'new')+'</li>').join('')+'</ul>':'<p>No outstanding findings recorded for this listing.</p>';
   if(data.queue?.status==='pending'&&data.queue?.last_error)findings.insertAdjacentHTML('beforeend','<p>'+escHealth(data.queue.last_error)+'</p>');
  }catch(error){status.textContent=error.message;status.style.color='#9c302c';}
 }
 run.addEventListener('click',async()=>{
  run.disabled=true;status.textContent='Queueing an individual check…';
  try{
   const response=await fetch('/api/admin-listing-checker-run-one.php',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:healthActivityId,csrf:healthCsrf})});
   const data=await response.json();if(!response.ok||!data.ok)throw Error(data.error||'Could not queue this check.');
   status.textContent=data.message||'Individual check queued for the next server worker run.';
   panel.querySelector('.bh-health-note').textContent='This check is prioritised ahead of the normal batch and checks only this listing. Refresh results after the server worker has run.';
  }catch(error){status.textContent=error.message;status.style.color='#9c302c';}
  finally{run.disabled=false;}
 });
 panel.querySelector('[data-bh-refresh-check]').addEventListener('click',loadIndividualHealth);
 loadIndividualHealth();
}
const tidyStyle=document.createElement('style');
tidyStyle.textContent=[
 '.bh-wizard-layout{grid-template-columns:190px minmax(0,1fr);gap:24px}',
 '.bh-wizard-layout #adminListingSteps{background:#f4f8f4;border-radius:16px;padding:10px}',
 '#newListingForm .admin-form-grid{gap:16px;grid-template-columns:minmax(0,1fr)}',
 '#newListingForm .admin-form-grid>label{grid-column:1/-1;width:100%;max-width:100%}',
 '#newListingForm .admin-form-grid>label input,#newListingForm .admin-form-grid>label select{width:100%;box-sizing:border-box}',
 '#newListingForm .bh-category-options{max-height:230px;overflow:auto}',
 '#newListingForm .bh-category-picker{width:100%}',
 '#newListingForm .bh-card{border-radius:16px;border-color:#d5e5d8}',
 '#newListingForm .hero-actions{position:sticky;bottom:0;z-index:5;background:#fff;padding:12px 0;border-top:1px solid #d5e5d8}',
 '#adminExtraVenueRows{display:grid;gap:12px}',
 '#adminExtraVenueRows fieldset{min-width:0;display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px 16px}',
 '#adminExtraVenueRows fieldset label{min-width:0}',
 '#adminExtraVenueRows fieldset input{width:100%;box-sizing:border-box}',
 '.bh-registered-picker{background:#f8fbf8}',
 '.bh-registered-picker label:hover{background:#eef7f1}',
 '@media(max-width:760px){#adminExtraVenueRows fieldset{grid-template-columns:1fr}.bh-wizard-layout #adminListingSteps{padding:0}}'
].join('');
document.head.append(tidyStyle);
const venuePolish=document.createElement('style');
venuePolish.textContent=[
 '#newListingForm .admin-form-grid{max-width:850px;margin-inline:auto}',
 '#newListingForm .admin-form-grid>label{margin:0}',
 '#newListingForm .admin-form-grid>label input,#newListingForm .admin-form-grid>label select{max-width:none}',
 '#newListingForm .bh-category-picker .bh-category-options:empty{display:none}',
 '#newListingForm .bh-category-picker .bh-category-options{border:0;background:transparent;padding:0;max-height:190px}',
 '#newListingForm .bh-category-picker .bh-category-options label{background:#f4f9f4}',
 '#newListingForm .bh-venue-advanced{border:1px solid #d5e5d8;border-radius:14px;padding:12px 16px;margin:10px 0}',
 '#newListingForm .bh-venue-advanced summary{font-weight:700;cursor:pointer;color:#225944}',
 '#newListingForm .bh-venue-advanced label{display:block;margin:12px 0}',
 '#newListingForm #adminExtraVenueRows fieldset{grid-template-columns:1fr;max-width:100%}',
 '#newListingForm .bh-registered-picker{max-width:100%;box-sizing:border-box}',
 '#newListingForm #adminListingGallery{max-width:100%;box-sizing:border-box}',
 '#newListingForm .bh-venue-intro{padding:12px 16px;border-radius:12px;background:#f2f8f3;margin-bottom:16px}',
 '#newListingForm .bh-primary-venue>label{display:block!important;margin:0 0 16px!important;line-height:1.5;clear:both}',
 '#newListingForm .bh-primary-venue>label>input,#newListingForm .bh-primary-venue>label>select{display:block;width:100%;margin-top:8px;box-sizing:border-box}',
 '#newListingForm .bh-primary-venue>label>small{display:block;margin-top:6px;line-height:1.5}',
 '#newListingForm .bh-primary-venue .bh-venue-advanced{margin-top:20px}',
 '#newListingForm .bh-primary-location-editor{border:1px solid #d5e5d8;border-radius:14px;margin:14px 0;padding:14px;background:#fff}',
 '#newListingForm .bh-primary-location-editor>summary{cursor:pointer;font-weight:700;color:#205d45;padding:6px}',
 '#newListingForm .bh-primary-location-editor>.bh-primary-venue{margin-top:12px}',
 '@media(max-width:760px){.bh-wizard-layout{grid-template-columns:1fr!important}.bh-wizard-layout #adminListingSteps{display:flex;overflow-x:auto;gap:4px}}'
].join('');
document.head.append(venuePolish);
// Status is controlled from the admin listings page; keep its value in the form for save compatibility.
const statusLabel=form.elements.namedItem('status')?.closest('label');
if(statusLabel){statusLabel.hidden=true;statusLabel.style.display='none';}
const locationSection=document.getElementById('adminAdditionalVenues');
const extraVenueContainer=document.getElementById('adminExtraVenueRows');
if(locationSection&&extraVenueContainer){
 const primaryCard=document.createElement('fieldset');primaryCard.hidden=true;
 primaryCard.className='bh-card bh-primary-venue';
 primaryCard.style.cssText='padding:16px;margin:14px 0;border:1px solid #ced7c7;border-radius:14px';
 const heading=document.createElement('legend');heading.textContent='Main location';primaryCard.append(heading);
 const primaryFields=['venue_name','town','county','region','postcode','address'];
 for(const name of primaryFields){const label=form.elements.namedItem(name)?.closest('label');if(label)primaryCard.append(label);}
 const advanced=document.querySelector('.bh-venue-advanced');if(advanced)primaryCard.append(advanced);
 extraVenueContainer.before(primaryCard);
 const editPanel=document.createElement('details');editPanel.className='bh-primary-location-editor';editPanel.hidden=true;
 const editSummary=document.createElement('summary');editSummary.textContent='+ New location / Edit location details';
 editPanel.append(editSummary);primaryCard.before(editPanel);editPanel.append(primaryCard);
 primaryCard.hidden=false;

}
const venueNameInput=form.elements.namedItem('venue_name');
if(venueNameInput){
 const venueLabel=venueNameInput.closest('label');
 if(venueLabel){
  const intro=document.createElement('p');intro.className='bh-venue-intro';intro.textContent='Enter a new main location here if it is not in the registered location search.';
  venueLabel.before(intro);
 }
 const coordinateLabels=['latitude','longitude'].map(name=>form.elements.namedItem(name)?.closest('label')).filter(Boolean);
 if(coordinateLabels.length){
  const details=document.createElement('details');details.className='bh-venue-advanced';
  const summary=document.createElement('summary');summary.textContent='Advanced: map coordinates (optional)';
  details.append(summary);coordinateLabels[0].before(details);
  coordinateLabels.forEach(label=>details.append(label));
  const mainLocation=document.querySelector('.bh-primary-venue');if(mainLocation)mainLocation.append(details);
 }
}
const blockLengthLabel=form.elements.namedItem('block_length_weeks')?.closest('label');
const pricingUnit=form.elements.namedItem('pricing_unit');
if(blockLengthLabel&&pricingUnit){
 const refreshBlock=()=>{blockLengthLabel.hidden=pricingUnit.value!=='per_block';};
 pricingUnit.addEventListener('change',refreshBlock);refreshBlock();
}
const priceFree=form.elements.namedItem('price_free');
const priceAmount=form.elements.namedItem('price_from');
if(priceFree&&priceAmount){
 const refreshPrice=()=>{priceAmount.closest('label').hidden=priceFree.checked;};
 priceFree.addEventListener('change',refreshPrice);refreshPrice();
}


const status=document.getElementById('newListingStatus'),button=form.querySelector('button[type="submit"]'),id=new URLSearchParams(location.search).get('id');let original=null;let listingCsrf='';
const gallery=document.getElementById('adminGalleryFields');
if(gallery){for(let n=1;n<=10;n++){const label=document.createElement('label');label.textContent='Extra image '+n;const field=document.createElement('input');field.type='url';field.name='image_'+n;field.placeholder='https://example.co.uk/photo-'+n+'.jpg';label.append(field);const preview=document.createElement('img');preview.alt='Image '+n+' preview';preview.hidden=true;preview.loading='lazy';preview.style.cssText='display:block;max-width:180px;max-height:120px;object-fit:contain;margin-top:8px;border-radius:10px';preview.addEventListener('error',()=>{preview.hidden=true;});field.addEventListener('input',()=>{const value=field.value.trim();preview.hidden=!(value.startsWith('https://')||value.startsWith('http://'));if(!preview.hidden)preview.src=value;else preview.removeAttribute('src');});label.append(preview);gallery.append(label);}}
const decodePlainEntities=value=>{const el=document.createElement('textarea');el.innerHTML=String(value??'');return el.value;};
const organisationField=form.elements.namedItem('organisation_name');const organisationList=document.getElementById('adminOrganisationSuggestions');const organisationHint=document.getElementById('adminOrganisationHint');
if(organisationField&&organisationList){fetch('/api/admin-activities.php?action=organisations',{credentials:'same-origin',cache:'no-store'}).then(r=>r.json()).then(d=>{if(!d.ok||!Array.isArray(d.data))return;const seen=new Set();for(const item of d.data){const name=decodePlainEntities(item.organisation_name||'').trim();if(!name||seen.has(name.toLocaleLowerCase()))continue;seen.add(name.toLocaleLowerCase());const option=document.createElement('option');option.value=name;organisationList.append(option);}const refresh=()=>{const match=[...organisationList.options].some(o=>o.value.toLocaleLowerCase()===organisationField.value.trim().toLocaleLowerCase());if(organisationHint)organisationHint.textContent=match?'Existing organisation selected — this listing will use its organiser record.':'New organisation name — a new organiser may be created when saving.';};organisationField.addEventListener('input',refresh);refresh();}).catch(()=>{if(organisationHint)organisationHint.textContent='Suggestions unavailable. You can still enter the organisation manually.';});}
const preset=form.elements.namedItem('age_preset'),free=form.elements.namedItem('price_free'),price=form.elements.namedItem('price_from'),unit=form.elements.namedItem('pricing_unit');
let directoryVenues=[];
const blockWeeks=form.elements.namedItem('block_length_weeks'),blockField=document.getElementById('blockWeeksField');
const redirect=()=>location.replace('/admin-login.html?next='+encodeURIComponent(location.pathname+location.search));
button.disabled=true;
try{const auth=await fetch('/admin-auth.php?action=check',{credentials:'same-origin',cache:'no-store'});if(auth.status===401){redirect();return;}const check=await auth.json();if(!auth.ok||!check.ok)throw Error('Could not verify admin access.');
const presets={'0-6':[0,6,'0–6 months'],'6-12':[6,12,'6–12 months'],'0-12':[0,12,'0–12 months'],'12-48':[12,48,'1–4 years'],'48+':[48,null,'4+ years'],'pregnancy-postnatal':[null,null,'Pregnancy / Postnatal']};

const syncBlockWeeks=()=>{const show=unit.value==='per_block'&&!free.checked;blockField.hidden=!show;blockWeeks.required=show;blockWeeks.disabled=!show;if(!show)blockWeeks.value='';};unit.addEventListener('change',syncBlockWeeks);free.addEventListener('change',syncBlockWeeks);const applyPreset=()=>{const keys=[...preset.selectedOptions].map(o=>o.value).filter(v=>presets[v]);if(!keys.length)return;const values=keys.filter(k=>k!=='pregnancy-postnatal').map(k=>presets[k]);form.elements.namedItem('age_min_months').value=values.length?Math.min(...values.map(v=>v[0])):'';form.elements.namedItem('age_max_months').value=values.length&&!values.some(v=>v[1]===null)?Math.max(...values.map(v=>v[1])):'';form.elements.namedItem('age_range').value=keys.map(k=>presets[k][2]).join(', ');};
preset.addEventListener('change',applyPreset);
free.addEventListener('change',()=>{price.disabled=free.checked;if(free.checked)price.value='0';});
if(!id){syncBlockWeeks();[...preset.options].forEach(o=>o.selected=o.value==='0-12');applyPreset();}
if(id){status.textContent='Loading listing…';const r=await fetch('/api/admin-activities.php?id='+encodeURIComponent(id),{credentials:'same-origin',cache:'no-store'}),d=await r.json();if(!r.ok||!d.ok)throw Error(d.error||'Could not load listing.');original=d.data;listingCsrf=d.csrf||'';for(const el of form.elements){if(el.name&&el.type!=='checkbox'&&el.type!=='radio'&&Object.hasOwn(original,el.name))el.value=['title','organisation_name','venue_name','address','town','region','postcode','category','age_range','county'].includes(el.name)?decodePlainEntities(original[el.name]):(original[el.name]??'');}for(const input of gallery?.querySelectorAll('input')||[])input.dispatchEvent(new Event('input'));syncBlockWeeks();const lo=original.age_min_months,hi=original.age_max_months;

const existing=Object.entries(presets).find(([,v])=>lo!==null&&lo!==undefined&&lo!==''&&Number(lo)===v[0]&&((hi===null||hi===undefined||hi==='')?v[1]===null:Number(hi)===v[1]));
const savedLabels=String(original.age_range||'').split(',').map(s=>s.trim());const matches=Object.entries(presets).filter(([,v])=>savedLabels.includes(v[2])).map(([k])=>k);[...preset.options].forEach(o=>o.selected=matches.length?matches.includes(o.value):o.value===(existing?.[0]||''));
if(original.price_free!==undefined&&original.price_free!==null)free.checked=['1','true'].includes(String(original.price_free).toLowerCase());
else if(original.is_free!==undefined)free.checked=['1','true'].includes(String(original.is_free).toLowerCase());
if(original.pricing_unit)unit.value=original.pricing_unit;
else if(String(original.price_per_family)==='1')unit.value='per_family';
else if(String(original.price_per_session)==='1')unit.value='per_session';
price.disabled=free.checked;
free.dispatchEvent(new Event('change',{bubbles:true}));
document.querySelector('h1').textContent='Edit listing';document.title='Edit listing · Admin · Bubba Hub';status.textContent='';}
// Reuse existing category names, allowing multiple selections without duplicate listings.
const tagField=form.elements.namedItem('tags');
const suggestTags=(source)=>{
 if(!tagField||!source)return;
 const text=String(source).toLowerCase();
 const candidates=['sensory play','storytelling','messy play','baby massage','baby yoga','music and movement','singing','dance','arts and crafts','stay and play','playgroup','toddler group','baby development','outdoor activities','nature','swimming','pregnancy','parent support','soft play','early years'];
 const current=tagField.value.split(',').map(t=>t.trim()).filter(Boolean);
 const existing=new Set(current.map(t=>t.toLowerCase()));
 for(const tag of candidates){if(text.includes(tag)&&!existing.has(tag)){current.push(tag);existing.add(tag)}}
 tagField.value=current.slice(0,20).join(', ');
};
document.getElementById('adminPosterApply')?.addEventListener('click',()=>suggestTags(document.getElementById('adminPosterText')?.value||''));
document.getElementById('bhAutoFillRun')?.addEventListener('click',()=>setTimeout(()=>suggestTags([form.elements.namedItem('description')?.value,document.getElementById('bhAutoFillAboutText')?.value,document.getElementById('bhAutoFillTagInput')?.value].join(' ')),1200));
const categoryInput=form.querySelector('[name="category"]');
if(categoryInput){
 const wrapper=document.createElement('div');
 wrapper.className='bh-category-picker';
 wrapper.innerHTML='<div style="font-weight:600;margin-bottom:8px">Selected categories and search (multiple allowed)</div><div class="bh-category-options" style="display:flex;flex-wrap:wrap;gap:10px"></div><small>Selected categories are saved against this single activity.</small>';
 categoryInput.parentElement.appendChild(wrapper);
 categoryInput.type='hidden';
 const options=wrapper.querySelector('.bh-category-options');
 const selected=new Set(String(categoryInput.value||'').split(',').map(x=>x.trim()).filter(Boolean));
 const names=new Map();
 const decodeName=value=>{const el=document.createElement('textarea');el.innerHTML=String(value||'');return el.value;};
 const addName=name=>{name=decodeName(name).trim();if(name&&!names.has(name.toLowerCase()))names.set(name.toLowerCase(),name);};
 selected.forEach(addName);
 try{
  const response=await fetch('/api/admin-activities.php?action=categories',{credentials:'same-origin',cache:'no-store'});
  const payload=await response.json();
  if(response.ok&&payload.ok) (payload.data||[]).forEach(addName);
 }catch(error){console.warn('Categories unavailable:',error);}
 const sync=()=>{categoryInput.value=[...selected].join(', ');};
 // Website suggestions must update the picker state, not only its hidden input.
 categoryInput.addEventListener('bh:apply-categories',event=>{
  const incoming=Array.isArray(event.detail)?event.detail:[];
  incoming.forEach(value=>{const name=String(value||'').trim();if(!name)return;addName(name);selected.add(names.get(name.toLowerCase()));});
  render();sync();
 });
 let searchTerm='';
 const render=()=>{
  options.replaceChildren();
  [...names.values()].filter(name=>selected.has(name)||searchTerm.length>=2&&name.toLowerCase().includes(searchTerm)).sort((a,b)=>a.localeCompare(b)).slice(0,50).forEach(name=>{
   const label=document.createElement('label');label.style.cssText='display:inline-flex;align-items:center;gap:6px;border:1px solid #ced7c7;border-radius:18px;padding:7px 11px;cursor:pointer';
   const check=document.createElement('input');check.type='checkbox';check.checked=selected.has(name);check.addEventListener('change',()=>{if(check.checked)selected.add(name);else selected.delete(name);sync();});
   label.append(check,document.createTextNode(name));options.appendChild(label);
  });
 };
 render();sync();
 const search=document.createElement('input');search.type='search';search.placeholder='Search categories';search.setAttribute('aria-label','Search categories');wrapper.insertBefore(search,options);search.addEventListener('input',()=>{searchTerm=search.value.trim().toLowerCase();render();});
 const custom=document.createElement('input');custom.type='text';custom.placeholder='Add another category and press Enter';custom.style.marginTop='10px';
 custom.addEventListener('keydown',event=>{if(event.key!=='Enter')return;event.preventDefault();const values=custom.value.split(',').map(x=>x.trim()).filter(Boolean);if(!values.length)return;values.forEach(name=>{addName(name);selected.add(names.get(name.toLowerCase()));});custom.value='';render();sync();search.dispatchEvent(new Event('input'));});
 wrapper.appendChild(custom);
 form.addEventListener('submit',event=>{if(!selected.size){event.preventDefault();status.textContent='Choose at least one category.';status.classList.add('is-error');} },true);
}
// Suggest county and region only for recognised towns; never guess unknown locations.
const townField=form.elements.namedItem('town'),countyField=form.elements.namedItem('county'),regionField=form.elements.namedItem('region');

const areaByTown={
 'torquay':['Torbay','Torbay'],'paignton':['Torbay','Torbay'],'brixham':['Torbay','Torbay'],
 'newton abbot':['Devon','Teignbridge'],'teignmouth':['Devon','Teignbridge'],'dawlish':['Devon','Teignbridge'],'bovey tracey':['Devon','Teignbridge'],'kingsteignton':['Devon','Teignbridge'],'ashburton':['Devon','Teignbridge'],
 'exeter':['Devon','Exeter'],'whimple':['Devon','East Devon'],'exmouth':['Devon','East Devon'],'sidmouth':['Devon','East Devon'],
 'totnes':['Devon','South Hams'],'kingsbridge':['Devon','South Hams'],'dartmouth':['Devon','South Hams'],'ivybridge':['Devon','South Hams'],
 'plymouth':['Plymouth','Plymouth'],'truro':['Cornwall','Cornwall'],'falmouth':['Cornwall','Cornwall'],'newquay':['Cornwall','Cornwall']
};
function suggestArea(){
 if(!townField||!countyField||!regionField)return;
 const raw=townField.value.trim().toLowerCase();
 const key=raw.replace(/\s*,.*$/,'').replace(/\s+[a-z]{1,2}\\d.*$/,'').trim();
 const match=areaByTown[key];
 if(match){countyField.value=match[0];regionField.value=match[1];}
 else if(!raw){countyField.value='';regionField.value='';}
 else{countyField.value='';regionField.value='';}
}
townField?.addEventListener('change',suggestArea);
townField?.addEventListener('blur',suggestArea);
// Existing venues are searchable using the browser's built-in datalist.
const venueSelect=document.getElementById('existingVenueSelect');
if(venueSelect){const holder=venueSelect.closest('label');const venueField=form.elements.namedItem('venue_name');venueField?.closest('label')?.before(holder);}

const venueName=form.elements.namedItem('venue_name');
if(venueSelect){
 const venueSearch=document.createElement('input');venueSearch.type='search';venueSearch.placeholder='Filter venues by name, town or postcode';venueSearch.setAttribute('aria-label','Search existing venues');venueSelect.before(venueSearch);
 const venueMessage=document.createElement('small');venueSelect.after(venueMessage);
 let venues=[];
 const renderVenues=()=>{
  const query=venueSearch.value.trim().toLowerCase();const current=venueSelect.value;
  venueSelect.replaceChildren(new Option('Add new venue / enter manually',''));
  venues.filter(v=>[v.name,v.town,v.postcode,v.address].some(s=>String(s||'').toLowerCase().includes(query))).slice(0,200).forEach(v=>venueSelect.add(new Option([v.name,v.town,v.postcode].filter(Boolean).join(' · '),String(v.id))));
  if([...venueSelect.options].some(o=>o.value===current))venueSelect.value=current;
 };
 venueSearch.addEventListener('input',renderVenues);
 venueSelect.addEventListener('change',()=>{
  const v=venues.find(x=>String(x.id)===venueSelect.value);if(!v)return;
  const fields={venue_name:v.name,address:v.address,town:v.town,region:v.region,postcode:v.postcode};
  Object.entries(fields).forEach(([name,value])=>{const field=form.elements.namedItem(name);if(field)field.value=value||'';});
  suggestArea();
  venueMessage.textContent='✓ Existing venue details copied. You can review them before saving.';
 });
 try{
  const response=await fetch('/api/venues.php',{credentials:'same-origin',cache:'no-store'});
  const payload=await response.json();if(!response.ok||!payload.ok)throw Error(payload.error||'Could not load venues');
  venues=Array.isArray(payload.data)?payload.data:[];directoryVenues=venues;renderVenues();
  const suggestions=document.getElementById('adminVenueNameSuggestions');
  const hint=document.getElementById('adminVenueNameHint');
  if(suggestions&&venueName){
   const byName=new Map();
   for(const v of venues){const name=String(v.name||'').trim();if(!name)continue;const key=name.toLocaleLowerCase();if(!byName.has(key))byName.set(key,[]);byName.get(key).push(v);}
   for(const [key,rows] of byName){const option=document.createElement('option');option.value=rows[0].name;option.label=rows.length===1?[rows[0].town,rows[0].postcode].filter(Boolean).join(' · '):rows.length+' venues — use Choose existing venue to pick the right location';suggestions.append(option);}
   const chooseVenue=()=>{const name=venueName.value.trim().toLocaleLowerCase();const matches=byName.get(name)||[];if(matches.length===1){const v=matches[0];for(const [fieldName,value] of Object.entries({venue_name:v.name,address:v.address,town:v.town,postcode:v.postcode,region:v.region})){const field=form.elements.namedItem(fieldName);if(field&&value!=null)field.value=String(value);}suggestArea();venueSelect.value=String(v.id);if(hint)hint.textContent='✓ Existing venue selected. Address and postcode filled — review before saving.';}else if(matches.length>1){if(hint)hint.textContent='Multiple locations use this name. Choose the correct one in the existing venue dropdown above.';}else if(hint)hint.textContent='New venue name — complete the address fields manually.';};
   venueName.addEventListener('change',chooseVenue);
  }

  if(original){const current=venues.find(v=>String(v.name||'').trim().toLowerCase()===String(original.venue_name||'').trim().toLowerCase()&&String(v.postcode||'').trim().toLowerCase()===String(original.postcode||'').trim().toLowerCase());if(current)venueSelect.value=String(current.id);}
  venueMessage.textContent=venues.length+' existing venues available.';
 }catch(error){venueMessage.textContent='Venue lookup unavailable; you can still enter venue details manually.';renderVenues();}
}
button.disabled=false;
}catch(e){status.textContent=e.message;status.classList.add('is-error');return;}
// Master listing: edit any number of venues, each with its own sessions.
const extraVenueRows=document.getElementById('adminExtraVenueRows');
const venueOptions=()=>[{value:'0',label:'Main location: '+(form.elements.namedItem('venue_name')?.value||'Venue 1')},...[...extraVenueRows.children].map((row,i)=>({value:String(i+1),label:'Location '+(i+2)+': '+(row.querySelector('[data-vfield="venue_name"]')?.value||'New location')}))];
const syncVenueSelectors=()=>document.querySelectorAll('[data-session-venue]').forEach(select=>{const selected=select.value;select.replaceChildren(...venueOptions().map(o=>new Option(o.label,o.value)));select.value=venueOptions().some(o=>o.value===selected)?selected:'0';});
const addVenue=(venue={})=>{
 const row=document.createElement('fieldset');row.className='bh-card';row.style.cssText='padding:14px;margin:12px 0;border:1px solid #ced7c7;border-radius:14px';
 const legend=document.createElement('legend');legend.textContent='Class location';row.append(legend);row.dataset.savedId=String(venue.id||0);
 [['venue_name','Venue name','text'],['town','Town','text'],['region','Region','text'],['postcode','Postcode','text'],['address','Full address','text'],['latitude','Latitude (optional)','number'],['longitude','Longitude (optional)','number'],['booking_url','Booking URL for this location (optional)','url']].forEach(([key,label,type])=>{
 const wrap=document.createElement('label');wrap.textContent=label;wrap.style.cssText='display:block;margin:8px 0';const input=document.createElement('input');input.type=type;input.dataset.vfield=key;input.value=venue[key]??'';input.style.width='100%';if(type==='number'){input.step='any';input.min=key==='latitude'?'-90':'-180';input.max=key==='latitude'?'90':'180';}wrap.append(input);row.append(wrap);
 });
 const remove=document.createElement('button');remove.type='button';remove.className='button button-soft';remove.textContent='Remove location';remove.addEventListener('click',async()=>{
 const savedId=Number(row.dataset.savedId);
 if(!savedId){if(!window.confirm('Remove this unsaved location from the listing?'))return;row.remove();syncVenueSelectors();return;}
 const options=(original?.venues||[]).filter(v=>Number(v.id)!==savedId);
 const selected=options.find(v=>String(v.venue_name||'').trim().toLowerCase()===String(venue.venue_name||'').trim().toLowerCase())||options[0];
 if(!selected){status.textContent='No location available to retain.';return;}
 const choice=window.prompt('Sessions at this location will move to another location. Enter the destination ID:\\n'+options.map(v=>v.id+' — '+v.venue_name+' ('+v.postcode+')').join('\\n'),String(selected.id));
 if(choice===null)return;
 const targetId=Number(choice);
 if(!options.some(v=>Number(v.id)===targetId)){status.textContent='Choose one of the listed location IDs.';status.classList.add('is-error');return;}
 if(!window.confirm('Remove '+venue.venue_name+' and reassign its sessions to '+options.find(v=>Number(v.id)===targetId).venue_name+'? This changes saved records immediately.'))return;
 remove.disabled=true;
 try{
  const response=await fetch('/api/admin-activities.php',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'remove_saved_venue',id:original.id,venue_id:savedId,target_venue_id:targetId,csrf:listingCsrf})});
  const result=await response.json();if(!response.ok||!result.ok)throw Error(result.error||'Could not remove saved location.');
  location.reload();
 }catch(error){status.textContent=error.message;status.classList.add('is-error');remove.disabled=false;}
});row.append(remove);
 row.addEventListener('input',syncVenueSelectors);extraVenueRows.append(row);addLocationLookup(row,key=>row.querySelector('[data-vfield="'+key+'"]'));syncVenueSelectors();
};
(original?.venues||[]).slice(1).forEach(addVenue);
// Main venue is rendered separately from additional venues: give it the same removal control.
if(original?.venues?.length>1){
 const main=original.venues[0];
 const mainEditor=document.querySelector('.bh-primary-venue');
 if(mainEditor&&main?.id){
  const removeMain=document.createElement('button');removeMain.type='button';removeMain.className='button button-soft bh-remove-main-location';
  removeMain.textContent='Remove location';removeMain.style.cssText='margin:8px 0;padding:8px 12px;font-size:13px';
  removeMain.addEventListener('click',async()=>{
   const options=original.venues.filter(v=>Number(v.id)!==Number(main.id));
   const choice=window.prompt('Move sessions from this location to which location? Enter its ID:\\n'+options.map(v=>v.id+' — '+v.venue_name).join('\\n'),String(options[0].id));
   if(choice===null)return;
   const target=options.find(v=>Number(v.id)===Number(choice));
   if(!target){status.textContent='Choose a listed location ID.';return;}
   if(!window.confirm('Remove '+(main.venue_name||'main location')+' from this listing and move its sessions to '+target.venue_name+'?'))return;
   removeMain.disabled=true;
   try{
    const response=await fetch('/api/admin-activities.php',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'remove_saved_venue',id:original.id,venue_id:main.id,target_venue_id:target.id,csrf:listingCsrf})});
    const result=await response.json();if(!response.ok||!result.ok)throw Error(result.error||'Could not remove location.');
    location.reload();
   }catch(error){status.textContent=error.message;status.classList.add('is-error');removeMain.disabled=false;}
  });
  mainEditor.append(removeMain);
 }
}

if(original?.id){
 const duplicates=new Map();
 for(const venue of original.venues||[]){
  const key=String(venue.venue_name||'').trim().toLowerCase()+'|'+String(venue.postcode||'').replace(/\\s+/g,'').toUpperCase();
  if(key.split('|')[0]&&key.split('|')[1])duplicates.set(key,(duplicates.get(key)||0)+1);
 }
 if([...duplicates.values()].some(n=>n>1)){
  const consolidate=document.createElement('button');consolidate.type='button';consolidate.className='button button-soft';consolidate.textContent='Consolidate duplicate saved locations';
  consolidate.addEventListener('click',async()=>{
   if(!window.confirm('Merge saved locations with identical names and postcodes? Their sessions will be moved to the earliest venue record. Reload after completion.'))return;
   consolidate.disabled=true;
   try{
    const response=await fetch('/api/admin-activities.php',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'consolidate_duplicate_venues',id:original.id,csrf:listingCsrf})});
    const result=await response.json();if(!response.ok||!result.ok)throw Error(result.error||'Could not consolidate locations.');
    status.textContent='Consolidated '+result.removed+' duplicate location(s); reassigned '+result.sessions_reassigned+' session(s). Reloading…';
    location.reload();
   }catch(error){status.textContent=error.message;status.classList.add('is-error');consolidate.disabled=false;}
  });
  extraVenueRows.parentElement.insertBefore(consolidate,extraVenueRows);
 }
}


// Registered venue picker: copy details into a NEW activity-specific venue row.
// Existing venue IDs belong to their original activity and must not be reused across listings.
const registeredVenuePicker=document.createElement('section');
registeredVenuePicker.className='bh-card bh-registered-picker';
registeredVenuePicker.style.cssText='padding:16px;margin:12px 0;border:1px solid #ced7c7;border-radius:14px';
const pickerTitle=document.createElement('h3');pickerTitle.textContent='Use a registered location';
const pickerHelp=document.createElement('p');pickerHelp.textContent='Search existing locations and select one or more. The address is copied into this listing; its sessions and original listing stay unchanged.';
const pickerSearch=document.createElement('input');pickerSearch.type='search';pickerSearch.placeholder='Search venue, town or postcode';pickerSearch.setAttribute('aria-label','Search registered venues');pickerSearch.style.width='100%';
const pickerStatus=document.createElement('small');pickerStatus.setAttribute('role','status');pickerStatus.textContent='Loading registered venues…';
const pickerTable=document.createElement('div');pickerTable.style.cssText='max-height:220px;overflow:auto;margin:10px 0;border:1px solid #d9e2d5;border-radius:10px';pickerTable.hidden=true;
// Explicit main-location selector, distinct from adding extra locations.
const mainPickerLabel=document.createElement('label');mainPickerLabel.textContent='Change main venue';
const mainPicker=document.createElement('select');mainPicker.style.cssText='display:block;width:100%;margin:6px 0 10px';
mainPicker.append(new Option('Choose venue · town · postcode',''));
mainPickerLabel.append(mainPicker);
mainPicker.addEventListener('change',()=>{
 const v=registeredVenues.find(v=>String(v.id)===mainPicker.value);if(!v)return;
 const fields={venue_name:v.venue_name,town:v.town,postcode:v.postcode,address:v.address,region:v.region,latitude:v.latitude,longitude:v.longitude};
 for(const [key,value] of Object.entries(fields)){const input=form.elements.namedItem(key);if(input)input.value=value??'';}
 suggestArea();syncVenueSelectors();
 const summary=document.querySelector('.bh-primary-location-editor>summary');if(summary)summary.textContent='Main location: '+v.venue_name+' · '+(v.town||'')+' — Edit details';
 pickerStatus.textContent='Main venue selected. Save listing to apply changes.';
});
const pickerAdd=document.createElement('button');pickerAdd.type='button';pickerAdd.className='button button-soft';pickerAdd.textContent='Add selected locations';pickerAdd.disabled=true;
registeredVenuePicker.append(pickerTitle,pickerHelp,mainPickerLabel,pickerSearch,pickerStatus,pickerTable,pickerAdd);
extraVenueRows.parentElement.insertBefore(registeredVenuePicker,extraVenueRows);
const mainLocationCard=document.querySelector('.bh-primary-location-editor');if(mainLocationCard)registeredVenuePicker.after(mainLocationCard);
let registeredVenues=[];
const chosenRegistered=new Set();
const renderRegistered=()=>{
 pickerTable.replaceChildren();
 const term=pickerSearch.value.trim().toLocaleLowerCase();
 const matching=term.length<2?[]:registeredVenues.filter(v=>[v.venue_name,v.town,v.postcode,v.address].some(value=>String(value||'').toLocaleLowerCase().includes(term))).slice(0,30);pickerTable.hidden=!matching.length;
 for(const venue of matching){
  const label=document.createElement('label');label.style.cssText='display:flex;align-items:center;gap:12px;padding:9px 12px;border-bottom:1px solid #e4e9e0;cursor:pointer';
  const checkbox=document.createElement('input');checkbox.type='checkbox';checkbox.checked=chosenRegistered.has(Number(venue.id));checkbox.addEventListener('change',()=>{if(checkbox.checked)chosenRegistered.add(Number(venue.id));else chosenRegistered.delete(Number(venue.id));pickerAdd.disabled=!chosenRegistered.size;});
  const detail=document.createElement('span');detail.textContent=[venue.venue_name,venue.town,venue.postcode].filter(Boolean).join(' · ');
  label.append(checkbox,detail);pickerTable.append(label);
 }
 pickerStatus.textContent=term.length<2?'Type at least 2 characters to find a venue. '+chosenRegistered.size+' selected.':matching.length+' matching venues (up to 30 shown). '+chosenRegistered.size+' selected.';
};
pickerSearch.addEventListener('input',renderRegistered);
pickerAdd.addEventListener('click',()=>{
 const existing=[{venue_name:form.elements.namedItem('venue_name')?.value,postcode:form.elements.namedItem('postcode')?.value},...collectVenues()];
 const key=v=>String(v.venue_name||'').trim().toLocaleLowerCase()+'|'+String(v.postcode||'').replace(/\\s+/g,'').toUpperCase();
 const seen=new Set(existing.map(key));
 let added=0;
 for(const venue of registeredVenues.filter(v=>chosenRegistered.has(Number(v.id)))){
  if(seen.has(key(venue)))continue;
  const primaryName=form.elements.namedItem('venue_name');
  if(primaryName&&!primaryName.value.trim()){
   for(const fieldName of ['venue_name','town','region','postcode','address','latitude','longitude']){
    const field=form.elements.namedItem(fieldName);
    if(field)field.value=venue[fieldName]??'';
   }
   suggestArea();syncVenueSelectors();
   const locationSummary=document.querySelector('.bh-primary-location-editor>summary');if(locationSummary)locationSummary.textContent='Selected location: '+venue.venue_name+' — Edit details';
  }else{
   addVenue({venue_name:venue.venue_name,town:venue.town,region:venue.region,postcode:venue.postcode,address:venue.address,latitude:venue.latitude,longitude:venue.longitude});
  }
  seen.add(key(venue));added++;
 }
 chosenRegistered.clear();pickerAdd.disabled=true;renderRegistered();
 pickerSearch.value='';renderRegistered();pickerStatus.textContent=added+' location(s) added. Review details and save the listing to keep them.';
});
fetch('/api/admin-activities.php?action=registered_venues',{credentials:'same-origin',cache:'no-store'})
 .then(r=>r.json()).then(payload=>{if(!payload.ok)throw Error(payload.error||'Venue list unavailable');registeredVenues=Array.isArray(payload.data)?payload.data:[];mainPicker.replaceChildren(new Option('Choose venue · town · postcode',''));registeredVenues.forEach(v=>mainPicker.add(new Option([v.venue_name,v.town,v.postcode].filter(Boolean).join(' · '),String(v.id))));renderRegistered();})
 .catch(error=>{pickerStatus.textContent='Registered venues unavailable: '+error.message;pickerAdd.disabled=true;});

const addVenueButton=document.getElementById('adminAddVenue');
if(addVenueButton&&locationSection){
 const topAction=document.createElement('button');topAction.type='button';topAction.className='button button-primary';topAction.id='adminAddVenueTop';topAction.textContent='+ Add another location';
 topAction.style.cssText='margin:10px 0 16px;display:inline-flex';
 const heading=locationSection.querySelector('h2');
 if(heading)heading.after(topAction);else locationSection.prepend(topAction);
 topAction.addEventListener('click',()=>{
  addVenue();const last=extraVenueContainer?.lastElementChild;
  if(last){last.scrollIntoView({behavior:'smooth',block:'center'});const name=last.querySelector('[name="venue_name"],input');if(name)name.focus({preventScroll:true});}
 });
 addVenueButton.textContent='+ Add another location';
}
addVenueButton?.addEventListener('click',()=>addVenue());
form.elements.namedItem('venue_name')?.addEventListener('input',syncVenueSelectors);
// Postcode geocoding: user may override the coordinates at any time.
function addLocationLookup(container,field){if(!container)return;const postcode=field('postcode'),lat=field('latitude'),lon=field('longitude');if(!postcode||!lat||!lon)return;
 const town=field('town'),region=field('region'),address=field('address'),venueName=field('venue_name');
 const populateRegion=record=>{
  if(!region||region.value.trim())return;
  const district=String(record.admin_district||'').trim(),county=String(record.admin_county||'').trim(),ward=String(record.admin_ward||'').trim();
  const label=[district,county,ward].join(' ').toLowerCase();
  if(/torbay|torquay|paignton|brixham/.test(label))region.value='Torbay';
  else if(/teignbridge|newton abbot|dawlish|teignmouth/.test(label))region.value='Teignbridge';
  else if(/south hams/.test(label))region.value='South Hams';
  else if(/north devon/.test(label))region.value='North Devon';
  else if(/torridge/.test(label))region.value='Torridge';
  else if(/mid devon/.test(label))region.value='Mid Devon';
  else if(/east devon/.test(label))region.value='East Devon';
  else if(/west devon/.test(label))region.value='West Devon';
  else if(/exeter/.test(label))region.value='Exeter';
  else if(/plymouth/.test(label))region.value='Plymouth';
  else if(district)region.value=district;
  if(region.value)region.dispatchEvent(new Event('change',{bubbles:true}));
 };
 const button=document.createElement('button');button.type='button';button.className='button button-soft';button.textContent='Find map location from postcode';
 const message=document.createElement('small');message.setAttribute('role','status');const map=document.createElement('iframe');map.title='Venue location preview';map.loading='lazy';map.style.cssText='width:100%;height:220px;border:0;border-radius:12px;margin-top:10px';map.hidden=true;
 const preview=()=>{const a=Number(lat.value),b=Number(lon.value);if(!lat.value||!lon.value||!Number.isFinite(a)||!Number.isFinite(b)||Math.abs(a)>90||Math.abs(b)>180){map.hidden=true;return;}const delta=.008;map.src='https://www.openstreetmap.org/export/embed.html?bbox='+encodeURIComponent([b-delta,a-delta,b+delta,a+delta].join(','))+'&layer=mapnik&marker='+encodeURIComponent(a+','+b);map.hidden=false;};
 button.addEventListener('click',async()=>{const value=postcode.value.trim();if(!value){message.textContent='Enter a postcode first.';return;}button.disabled=true;message.textContent='Finding coordinates…';try{const response=await fetch('https://api.postcodes.io/postcodes/'+encodeURIComponent(value));const result=await response.json();if(!response.ok||!result.result)throw Error('Postcode not found');lat.value=result.result.latitude;lon.value=result.result.longitude;
 const district=String(result.result.admin_district||'').trim();
 if(town&&!town.value.trim()&&district){town.value=district;town.dispatchEvent(new Event('change',{bubbles:true}));}
 populateRegion(result.result);
 if(address&&!address.value.trim()){
  const r=result.result;
  const parts=[String(r.admin_ward||'').trim(),String(r.admin_district||'').trim(),String(r.admin_county||'').trim(),String(r.country||'').trim()].filter(Boolean);
  const unique=parts.filter((part,i)=>parts.findIndex(p=>p.toLowerCase()===part.toLowerCase())===i);
  const townName=String(town?.value||'').trim();
  const area=[String(venueName?.value||'').trim(),...(townName?[townName,...unique.filter(p=>p.toLowerCase()!==townName.toLowerCase())]:unique)].filter(Boolean);
  address.value=[...area,String(r.postcode||value).toUpperCase()].join(', ');
  address.dispatchEvent(new Event('input',{bubbles:true}));
 }
 message.textContent='Coordinates and available address area found. Confirm the street and building manually; postcode lookup cannot identify a full property address.';preview();}catch(error){message.textContent='Could not look up this postcode. Enter latitude and longitude manually.';}finally{button.disabled=false;}});
 lat.addEventListener('change',preview);lon.addEventListener('change',preview);container.append(button,message,map);preview();
}
addLocationLookup(document.getElementById('adminAdditionalVenues'), key=>form.elements.namedItem(key));
extraVenueRows?.addEventListener('click',event=>{if(event.target.id!=='adminAddVenue')return;});
const collectVenues=()=>[...extraVenueRows.children].map(row=>({id:Number(row.dataset.savedId)||0,...Object.fromEntries([...row.querySelectorAll('[data-vfield]')].map(input=>[input.dataset.vfield,input.value.trim()]))}));
const duplicateVenueWarning=()=>{
 const venues=[{venue_name:form.elements.namedItem('venue_name')?.value,postcode:form.elements.namedItem('postcode')?.value},...collectVenues()];
 const seen=new Set();
 for(const venue of venues){
  const name=String(venue.venue_name||'').trim().toLowerCase().replace(/\s+/g,' ');
  const postcode=String(venue.postcode||'').toUpperCase().replace(/\s+/g,'');
  if(!name)continue;
  const key=name+'|'+postcode;
  if(seen.has(key))return 'Duplicate location: '+venue.venue_name+'. Reuse the existing location rather than saving another copy.';
  seen.add(key);
 }
 return '';
};

// Schedule editor: preserves existing sessions and supports multiple new sessions.
const scheduleSection=document.getElementById('adminListingSchedule'),scheduleRows=document.getElementById('adminScheduleRows');
const addSession=(s={})=>{
 const row=document.createElement('div');row.dataset.sessionId=String(s.id||'');row.className='bh-card';row.style.cssText='padding:14px;margin:12px 0;display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:12px';
 const fields=[['class_name','Class name (optional)','text'],['day_of_week','Day','select'],['start_time','Start time','time'],['end_time','End time','time'],['frequency','Frequency','select'],['start_date','First date (optional)','date'],['end_date','Last date (optional)','date'],['price','Session price (£)','number']];
 for(const [name,label,type] of fields){
  const wrap=document.createElement('label');wrap.textContent=label;
  let control;
  if(type==='select'){control=document.createElement('select');const options=name==='day_of_week'?[['','Choose day'],['1','Monday'],['2','Tuesday'],['3','Wednesday'],['4','Thursday'],['5','Friday'],['6','Saturday'],['7','Sunday']]:[['weekly','Weekly'],['seven_weeks','7-week block'],['fortnightly','Fortnightly'],['monthly','Monthly'],['once','One-off']];options.forEach(([value,text])=>control.add(new Option(text,value)));}
  else{control=document.createElement('input');control.type=type;if(name==='class_name'){control.maxLength=160;control.placeholder='e.g. Baby Explorers';}if(type==='number'){control.min='0';control.step='0.01';}}
  control.dataset.sessionField=name;control.value=s[name]??(name==='frequency'?'weekly':'');control.required=false;wrap.appendChild(control);row.appendChild(wrap);
 }
 const term=document.createElement('label');const checkbox=document.createElement('input');checkbox.type='checkbox';checkbox.dataset.sessionField='term_time_only';checkbox.checked=String(s.term_time_only??'0')==='1';term.append(checkbox,document.createTextNode(' Term-time only (school term dates)'));row.appendChild(term);
 const frequency=row.querySelector('[data-session-field="frequency"]');const first=row.querySelector('[data-session-field="start_date"]');const last=row.querySelector('[data-session-field="end_date"]');
 const updateBlockEnd=()=>{if(frequency.value!=='seven_weeks'||!first.value)return;const date=new Date(first.value+'T12:00:00');if(Number.isNaN(date.getTime()))return;date.setDate(date.getDate()+48);const value=[date.getFullYear(),String(date.getMonth()+1).padStart(2,'0'),String(date.getDate()).padStart(2,'0')].join('-');if(!last.value||last.dataset.autoBlockEnd==='1'){last.value=value;last.dataset.autoBlockEnd='1';}};
 last.addEventListener('input',()=>{last.dataset.autoBlockEnd='0';});first.addEventListener('change',updateBlockEnd);frequency.addEventListener('change',updateBlockEnd);
 const remove=document.createElement('button');remove.type='button';remove.className='button button-soft';remove.textContent='Remove session';remove.onclick=()=>row.remove();row.appendChild(remove);const locationLabel=document.createElement('label');locationLabel.textContent='Location';const locationSelect=document.createElement('select');locationSelect.dataset.sessionVenue='1';venueOptions().forEach(o=>locationSelect.add(new Option(o.label,o.value)));locationSelect.value=String(s.venue_index??0);locationLabel.append(locationSelect);row.prepend(locationLabel);scheduleRows.appendChild(row);
};
(original?.sessions||[]).forEach(session=>{const index=(original?.venues||[]).findIndex(venue=>Number(venue.id)===Number(session.venue_id));addSession({...session,venue_index:index>=0?index:0});});
document.getElementById('adminAddSession')?.addEventListener('click',()=>addSession());


const importButton=document.getElementById('adminIcalPreview');
const importMessage=document.getElementById('adminIcalMessage'),importResults=document.getElementById('adminIcalResults');
const venueKey=value=>String(value||'').toLowerCase().replace(/[^a-z0-9]/g,'');
const postcodeKey=value=>String(value||'').toUpperCase().replace(/\\s+/g,'');
const findDirectoryVenue=(name,postcode)=>directoryVenues.find(v=>venueKey(v.name)===venueKey(name)&&postcodeKey(v.postcode)===postcodeKey(postcode)&&name&&postcode);
const matchImportedVenue=(event)=>{
 const name=String(event.venue_name||'').trim(),postcode=String(event.postcode||'').replace(/\s+/g,'').toUpperCase();
 if(!name&&!postcode)return 0;
 const normal=value=>String(value||'').toLowerCase().replace(/[^a-z0-9]/g,'');
 const existing=[{venue_name:form.elements.namedItem('venue_name')?.value||'',postcode:form.elements.namedItem('postcode')?.value||''},...collectVenues()];
 const index=existing.findIndex(v=>name&&normal(v.venue_name)===normal(name)&&(!postcode||!postcodeKey(v.postcode)||postcodeKey(v.postcode)===postcode));
 if(index>=0)return index;
 const directoryMatch=findDirectoryVenue(name,event.postcode);
 addVenue({id:directoryMatch?.id||0,venue_name:directoryMatch?.name||name,postcode:event.postcode||'',town:directoryMatch?.town||'',region:directoryMatch?.region||'',address:directoryMatch?.address||'',latitude:directoryMatch?.latitude??'',longitude:directoryMatch?.longitude??'',booking_url:event.source_url||event.url||''});
 return existing.length;
};
const previewImportedSessions=(entries,note='')=>{
 importResults.replaceChildren();
 importMessage.textContent=entries.length+' possible class record(s) found. Review every field before adding.'+(note?' '+note:'');
 const checks=[],list=document.createElement('div');
 const field=(parent,label,value,type='text')=>{
  const wrap=document.createElement('label');wrap.textContent=label;wrap.style.cssText='display:flex;flex-direction:column;gap:4px;font-size:13px';
  const input=document.createElement('input');input.type=type;input.value=value??'';input.style.cssText='width:100%;min-width:0';wrap.append(input);parent.append(wrap);return input;
 };
 entries.forEach((event,index)=>{
  try{
  const card=document.createElement('fieldset');card.style.cssText='border:1px solid #ced7c7;border-radius:12px;padding:12px;margin:10px 0';
  const legend=document.createElement('legend');legend.textContent='Class '+(index+1);card.append(legend);
  const selected=document.createElement('label');const check=document.createElement('input');check.type='checkbox';check.checked=!/confirm/i.test(event.title||'');selected.append(check,document.createTextNode(' Include this class'));card.append(selected);
  const grid=document.createElement('div');grid.style.cssText='display:grid;grid-template-columns:repeat(auto-fit,minmax(145px,1fr));gap:10px;margin-top:10px';
  const title=field(grid,'Class name',event.class_name||event.title);
  const venue=document.createElement('label');venue.textContent='Venue';venue.style.cssText='display:flex;flex-direction:column;gap:4px;font-size:13px';
  const directoryMatch=findDirectoryVenue(event.venue_name,event.postcode);
  if(directoryMatch){
   const warning=document.createElement('p');warning.style.cssText='padding:8px;border:1px solid #c68b36;border-radius:8px';
   warning.textContent='Possible existing venue match: '+directoryMatch.name+' · '+(directoryMatch.town||'')+' · '+(directoryMatch.postcode||'')+'. Existing address and map coordinates will be suggested. Confirm before saving.';
   card.append(warning);
  }
  let matchedVenueIndex=0;
  try{const candidate=[{venue_name:form.elements.namedItem('venue_name')?.value||'',postcode:form.elements.namedItem('postcode')?.value||''},...collectVenues()];const found=candidate.findIndex(v=>event.venue_name&&event.postcode&&venueKey(v.venue_name)===venueKey(event.venue_name)&&postcodeKey(v.postcode)===postcodeKey(event.postcode));matchedVenueIndex=found>=0?found:0;}
  catch(error){const warning=document.createElement('p');warning.textContent='Venue could not be prepared automatically: '+error.message+'. You can still review the class.';card.append(warning);}
  const location=document.createElement('select');location.style.width='100%';
  venueOptions().forEach(o=>location.add(new Option(o.label,o.value)));
  location.value=String(matchedVenueIndex);
  if(event.venue_name&&matchedVenueIndex===0){
   const primaryName=String(form.elements.namedItem('venue_name')?.value||'').trim().toLowerCase();
   const incomingName=String(event.venue_name).trim().toLowerCase();
   if(!primaryName||primaryName!==incomingName){
    location.value='';check.checked=false;
    const warning=document.createElement('p');warning.style.cssText='font-size:13px;color:#9a4b12';
    warning.textContent='Venue needs confirmation: '+event.venue_name+'. This class is unchecked until you choose or create the correct location.';
    card.append(warning);
   }
  }
  venue.append(location);grid.append(venue);
  const day=document.createElement('label');day.textContent='Day';day.style.cssText='display:flex;flex-direction:column;gap:4px;font-size:13px';const daySelect=document.createElement('select');['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'].forEach((name,i)=>daySelect.add(new Option(name,String(i+1))));daySelect.value=String(event.day_of_week||1);day.append(daySelect);grid.append(day);
  const startTime=field(grid,'Start time',event.start_time,'time');
  const endTime=field(grid,'End time (confirm)',event.end_time,'time');
  const from=field(grid,'First date',event.start_date,'date');
  const to=field(grid,'Last date',event.end_date,'date');
  const price=field(grid,'Price per session (£)',event.price||'','number');price.step='0.01';
  if(event.block_price){const note=document.createElement('p');note.textContent='Source block price: £'+event.block_price+' (not a per-session price)';card.append(note);}
  card.append(grid);list.append(card);
  checks.push({check,title,location,daySelect,startTime,endTime,from,to,price,event});
  }catch(error){
   const warning=document.createElement('p');warning.textContent='Class '+(index+1)+' could not be displayed: '+error.message;list.append(warning);
  }
 });
 importResults.append(list);
 if(!entries.length)return;
 const add=document.createElement('button');add.type='button';add.className='button button-primary';add.textContent='Add reviewed classes';
 add.addEventListener('click',()=>{
  const selected=checks.filter(row=>row.check.checked);
  if(!selected.length){importMessage.textContent='Select at least one class to add.';return;}
  const invalid=selected.find(row=>!row.title.value.trim()||/confirm/i.test(row.title.value.trim())||!row.startTime.value||!row.endTime.value||row.endTime.value<=row.startTime.value||!row.location.value||(row.from.value&&row.to.value&&row.to.value<row.from.value)||(row.from.value&&row.daySelect.value&&new Date(row.from.value+'T12:00:00').getDay()!==Number(row.daySelect.value)%7));
  if(invalid){invalid.check.closest('fieldset').style.borderColor='#b42318';importMessage.textContent='Class '+(checks.indexOf(invalid)+1)+' needs a class name, confirmed venue, valid start/end times and valid dates. Correct the highlighted class and try again.';return;}
  const known=new Set([...scheduleRows.children].map(row=>{
   const v={};row.querySelectorAll('[data-session-field]').forEach(el=>v[el.dataset.sessionField]=el.value);
   return [row.querySelector('[data-session-venue]')?.value||'0',v.start_date,v.end_date,v.start_time,v.day_of_week,String(v.class_name||'').trim().toLowerCase()].join('|');
  }));
  let count=0,duplicates=0;
  for(const row of selected){
   const title=row.title.value.trim(),start=row.startTime.value,from=row.from.value,to=row.to.value;
   const venueIndex=Number(row.location.value)===0&&row.event.venue_name&&row.event.postcode?matchImportedVenue(row.event):Number(row.location.value);
   const key=[venueIndex,from,to,start,row.daySelect.value,title.toLowerCase()].join('|');
   if(known.has(key)){duplicates++;continue;}
   addSession({...row.event,title,class_name:title,venue_index:venueIndex,day_of_week:Number(row.daySelect.value),start_time:start,end_time:row.endTime.value,start_date:from,end_date:to,price:row.price.value});
   known.add(key);count++;
  }
  if(count||duplicates){
   importResults.replaceChildren();step=3;renderStep();
   importMessage.textContent=count+' reviewed classes added to Schedule'+(duplicates?' ('+duplicates+' already present).':'')+'.';
   status.textContent=count+' imported session(s) ready to save. Continue to Review and Save listing.';
   scheduleRows.lastElementChild?.scrollIntoView({behavior:'smooth',block:'center'});
  }else importMessage.textContent='No new classes were added.';
 });
 importResults.append(add);
};
importButton?.addEventListener('click',async()=>{
 const urls=[...new Set(document.getElementById('adminIcalUrl').value.split(/[\s,]+/).map(v=>v.trim()).filter(Boolean))];
 importResults.replaceChildren();if(!urls.length){importMessage.textContent='Enter at least one booking URL.';return;}
 importButton.disabled=true;const all=[],errors=[];
 try{
  for(let i=0;i<urls.length;i++){
   const url=urls[i];importMessage.textContent='Checking booking page '+(i+1)+' of '+urls.length+'…';
   try{
    const response=await fetch('/api/admin-ical-preview.php',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},body:JSON.stringify({url})});
    const contentType=response.headers.get('content-type')||'';
    if(!contentType.toLowerCase().includes('application/json'))throw Error('Importer returned HTTP '+response.status+' but not JSON. Check the server PHP endpoint and admin session.');
    let data;try{data=await response.json();}catch(_){throw Error('Importer returned invalid JSON (HTTP '+response.status+'). Check server PHP errors.');}
    if(!response.ok||!data.ok)throw Error(data.error||'Importer returned HTTP '+response.status+' without session data.');
    if(!Array.isArray(data.data)||data.data.length===0)throw Error('Page loaded, but no session dates or times were recognised.');
    for(const entry of data.data||[])all.push({...entry,url:entry.url||url,source_url:url});
   }catch(error){errors.push('URL '+(i+1)+': '+error.message);}
  }
  const seen=new Set(),unique=all.filter(event=>{const key=[event.title,event.start_date,event.end_date,event.start_time,event.day_of_week,event.venue_name,event.postcode].map(v=>String(v||'').toLowerCase().trim()).join('|');if(seen.has(key))return false;seen.add(key);return true;});
  if(!unique.length){
   importResults.replaceChildren();
   const help=document.createElement('div');help.style.cssText='padding:14px;border:1px solid #d5e5d8;border-radius:12px;background:#f8fbf8';
   const heading=document.createElement('strong');heading.textContent='No verified classes yet — your listing has not been changed.';help.append(heading);
   const hint=document.createElement('p');hint.textContent='This booking page may load its timetable dynamically. Copy the visible class timetable from the public booking page and paste it below. A public calendar feed can be used if one is explicitly provided, but it is not required.';help.append(hint);
   if(urls.some(value=>{try{return /(^|\\.)bookwhen\\.com$/i.test(new URL(value).hostname);}catch{return false;}})){
    const specific=document.createElement('p');specific.textContent='Bookwhen: use the normal public booking URL. If automatic reading finds no sessions, copy the public timetable and paste it below; you do not need an iCalendar feed.';help.append(specific);
   }
   const go=document.createElement('button');go.type='button';go.className='button button-soft';go.textContent='Paste visible timetable instead';go.addEventListener('click',()=>{const paste=document.getElementById('adminBookwhenText');if(paste){paste.closest('details')?.setAttribute('open','');paste.scrollIntoView({behavior:'smooth',block:'center'});paste.focus();}});help.append(go);
   importResults.append(help);
   importMessage.textContent='No verified sessions found across '+urls.length+' URL(s). '+errors.join(' | ');
   return;
  }
  previewImportedSessions(unique,urls.length+' URL(s) checked. '+(errors.length?errors.join(' | '):''));
 }finally{importButton.disabled=false;}
});
document.getElementById('adminBookwhenPastePreview')?.addEventListener('click',()=>{
 const field=document.getElementById('adminBookwhenText'),rows=field.value.split(/\r?\n/);
 const button=document.getElementById('adminBookwhenPastePreview');
 let feedback=document.getElementById('adminPastePreviewMessage');
 if(!feedback){feedback=document.createElement('p');feedback.id='adminPastePreviewMessage';feedback.setAttribute('role','status');button.after(feedback);}

 // Rendered-page reader fallback: copy visible text from a booking page into the
 // existing Paste Timetable field. Reuse the existing editable preview/save pipeline.
 // ThinkSmart cards contain labelled fields, not reliably parseable HTML tables.
 const visible=field.value.replace(/\r/g,'').replace(/\u00a0/g,' ');
 const labels=visible.split(/(?=\bTime\s*:?\s*\d{1,2}:\d{2}\s*(?:AM|PM)\b)/i);
 if(labels.length>1){
  const dayNumbers={monday:1,tuesday:2,wednesday:3,thursday:4,friday:5,saturday:6,sunday:7};
  let day=0;const extracted=[],skipped=[];
  const getDay=chunk=>{let found=0;for(const [name,number] of Object.entries(dayNumbers))if(new RegExp('\\b'+name+'\\b','i').test(chunk))found=number;return found;};
  day=getDay(labels[0]);
  const dateISO=(dd,mm,yyyy)=>{const d=new Date(Date.UTC(+yyyy,+mm-1,+dd));return d.getUTCFullYear()===+yyyy&&d.getUTCMonth()===+mm-1&&d.getUTCDate()===+dd?d.toISOString().slice(0,10):'';};
  for(const chunk of labels.slice(1)){
   const tm=chunk.match(/^\s*Time\s*:?\s*(\d{1,2}):(\d{2})\s*(AM|PM)/i);
   const title=chunk.match(/\bLesson\s+Format\s*:?\s*([\s\S]*?)\s+Duration\s*:?/i);
   const duration=chunk.match(/\bDuration\s*:?\s*(\d{1,3})\s*(?:minutes?|mins?)\b/i);
   const from=chunk.match(/\bNext\s+session\s*:?\s*(\d{1,2})\/(\d{1,2})\/(\d{4})\b/i);
   const to=chunk.match(/\bLast\s+session\s*:?\s*(\d{1,2})\/(\d{1,2})\/(\d{4})\b/i);
   if(!tm||!title||!duration||!from||!to||!day){skipped.push('Missing labelled class field or weekday');day=getDay(chunk)||day;continue;}
   let hour=+tm[1];const minute=+tm[2],minutes=+duration[1];
   if(hour<1||hour>12||minute>59||minutes<1||minutes>240){skipped.push('Invalid time or duration');continue;}
   hour=hour%12+(tm[3].toLowerCase()==='pm'?12:0);
   const start=String(hour).padStart(2,'0')+':'+String(minute).padStart(2,'0');
   const endDate=new Date(Date.UTC(2000,0,1,hour,minute+minutes));
   const end=String(endDate.getUTCHours()).padStart(2,'0')+':'+String(endDate.getUTCMinutes()).padStart(2,'0');
   const startDate=dateISO(from[1],from[2],from[3]),endDateText=dateISO(to[1],to[2],to[3]);
   if(!startDate||!endDateText||endDateText<startDate){skipped.push('Invalid class dates');continue;}
   const name=title[1].replace(/\s+/g,' ').trim();
   if(!name){skipped.push('Missing class name');continue;}
   const price=chunk.match(/\bPrice\s+Per\s+Class\s*:?\s*£\s*(\d+(?:\.\d{1,2})?)/i);
   const waitlist=/register\s+for\s+waitlist/i.test(chunk);
   extracted.push({title:name,class_name:name,day_of_week:day,start_time:start,end_time:end,start_date:startDate,end_date:endDateText,frequency:'weekly',price:price?.[1]||'',availability:waitlist?'waitlist':'bookable'});
   day=getDay(chunk)||day;
  }
  if(extracted.length){
   const unique=[...new Map(extracted.map(x=>[[x.day_of_week,x.start_time,x.title,x.start_date,x.end_date].join('|'),x])).values()];
   feedback.textContent=unique.length+' rendered-page class(es) recognised.'+(skipped.length?' '+skipped.length+' incomplete record(s) skipped.':'')+' Review all details before adding.';
   previewImportedSessions(unique,'Read from pasted visible booking-page text. Check venues, dates, prices and booking status.');
   return;
  }
 }
 // Accept ordinary one-session-per-line CSV and weekday-first timetable rows.
 const simpleSessions=[];
 const unrecognisedLines=[];
 const simpleDays={mon:1,monday:1,tue:2,tues:2,tuesday:2,wed:3,wednesday:3,thu:4,thur:4,thurs:4,thursday:4,fri:5,friday:5,sat:6,saturday:6,sun:7,sunday:7};
 const normaliseClock=value=>{
  const match=String(value).trim().match(/^(\d{1,2})(?:[:.](\d{2}))?\s*(am|pm)?$/i);
  if(!match)return '';
  let hour=Number(match[1]);const minute=Number(match[2]||0),meridiem=(match[3]||'').toLowerCase();
  if(minute>59||hour>23||(meridiem&&(hour<1||hour>12)))return '';
  if(meridiem)hour=hour%12+(meridiem==='pm'?12:0);
  return String(hour).padStart(2,'0')+':'+String(minute).padStart(2,'0');
 };
 for(const raw of rows){
  const line=raw.trim();if(!line)continue;
  let day='',title='',start='',end='';
  const parts=line.split(',').map(v=>v.trim());
  if(parts.length>=3){
   if(simpleDays[parts[0].toLowerCase()]){day=parts[0];title=parts.slice(2).join(',');[start,end]=parts[1].split(/\s*[-–—]\s*/);}
   else if(simpleDays[parts[1].toLowerCase()]){title=parts[0];day=parts[1];if(parts.length>=4){start=parts[2];end=parts[3];}else [start,end]=parts[2].split(/\s*[-–—]\s*/);}
  }
  if(!day){
   const match=line.match(/^(Monday|Tuesday|Wednesday|Thursday|Friday|Saturday|Sunday)s?\s*[,|:]?\s*(\d{1,2}(?:[:.]\d{2})?\s*(?:am|pm)?)\s*[-–—]\s*(\d{1,2}(?:[:.]\d{2})?\s*(?:am|pm)?)\s*[|,]\s*(.+)$/i);
   if(match){day=match[1];start=match[2];end=match[3];title=match[4];}
  }
  // Allow pasted spreadsheet rows with separate start and finish columns.
  if(day&&parts.length>=4&&simpleDays[parts[0].toLowerCase()]){
   const candidateStart=normaliseClock(parts[1]),candidateEnd=normaliseClock(parts[2]);
   if(candidateStart&&candidateEnd){start=parts[1];end=parts[2];title=parts.slice(3).join(',');}
  }
  const from=normaliseClock(start),to=normaliseClock(end),weekday=simpleDays[day.toLowerCase()];
  if(weekday&&from&&to&&from<to&&title){
   simpleSessions.push({title,class_name:title,day_of_week:weekday,start_time:from,end_time:to,start_date:'',end_date:'',frequency:'weekly'});
  }else if(line.includes(',')||/^(Monday|Tuesday|Wednesday|Thursday|Friday|Saturday|Sunday)/i.test(line))unrecognisedLines.push(line);
 }
 if(simpleSessions.length){
  const unique=[...new Map(simpleSessions.map(s=>[[s.day_of_week,s.start_time,s.end_time,s.title].join('|'),s])).values()];
  feedback.textContent=unique.length+' session(s) recognised. Review all sessions before adding.'+(unrecognisedLines.length?' '+unrecognisedLines.length+' line(s) need manual review: '+unrecognisedLines.slice(0,3).join(' | '):'');
  previewImportedSessions(unique,'Weekly timetable detected. Review venue and dates before saving.');
  return;
 }
 // Natural-language schedules: title, date/weekday + time, optional Location.
 const blocks=field.value.split(/\n\s*\n/).map(s=>s.split(/\r?\n/).map(x=>x.trim()).filter(Boolean)).filter(b=>b.length>=2);
 const dayNames={monday:1,tuesday:2,wednesday:3,thursday:4,friday:5,saturday:6,sunday:7};
 const monthNames=['january','february','march','april','may','june','july','august','september','october','november','december'];
 const natural=[],warnings=[];
 const parseTime=(raw,defaultMeridiem)=>{
  const m=raw.trim().match(/^(\d{1,2})(?:[:.](\d{1,2}))?\s*(am|pm)?$/i);
  if(!m)return '';
  let h=Number(m[1]),minute=Number(m[2]||0),amp=(m[3]||defaultMeridiem||'').toLowerCase();
  if(h>23||minute>59)return '';
  if(amp){if(h<1||h>12)return '';h=h%12+(amp==='pm'?12:0);}
  return String(h).padStart(2,'0')+':'+String(minute).padStart(2,'0');
 };
 const dateFor=(d,mon,yr)=>{
  const monthIndex=monthNames.indexOf(mon.toLowerCase());if(monthIndex<0)return '';
  const date=new Date(Date.UTC(Number(yr),monthIndex,Number(d)));
  return date.getUTCDate()===Number(d)&&date.getUTCMonth()===monthIndex?date.toISOString().slice(0,10):'';
 };
 for(const block of blocks){
  const title=block[0],venue=(block.find(s=>/^location\s*:/i.test(s))||'').replace(/^location\s*:\s*/i,'');
  const schedule=block.slice(1).filter(s=>!/^location\s*:/i.test(s)).join(' ');
  const times=schedule.match(/(\d{1,2}(?:[:.]\d{1,2})?\s*(?:am|pm)?)\s*(?:-|–|—|to|till)\s*(\d{1,2}(?:[:.]\d{1,2})?\s*(?:am|pm)?)/i);
  if(!times){warnings.push(title+': time not recognised');continue;}
  const endingMeridiem=(times[2].match(/(am|pm)/i)||[])[1]||'';
  let start=parseTime(times[1],endingMeridiem),end=parseTime(times[2],(times[1].match(/(am|pm)/i)||[])[1]||'');
  // Handle 12:15-1:30 (afternoon) and 7-8pm; never silently accept negative durations.
  if(start&&end&&start>=end&&!/(am|pm)/i.test(times[1])){
   const alternative=parseTime(times[1],endingMeridiem==='pm'?'am':'pm');
   if(alternative&&alternative<end)start=alternative;
  }
  if(!start||!end||start>=end){warnings.push(title+': confirm start/end times');continue;}
  const dayMatch=schedule.match(/\b(Mondays?|Tuesdays?|Wednesdays?|Thursdays?|Fridays?|Saturdays?|Sundays?)\b/i);
  const dayIndex=dayMatch?dayNames[dayMatch[1].toLowerCase().replace(/s$/,'')]:0;
  const dateRegex=/(\d{1,2})(?:st|nd|rd|th)?\s*(?:of\s+)?(January|February|March|April|May|June|July|August|September|October|November|December)|\b(January|February|March|April|May|June|July|August|September|October|November|December)\s+(\d{1,2})(?:st|nd|rd|th)?/gi;
  const found=[...schedule.matchAll(dateRegex)];
  if(found.length){
   for(const match of found){
    const d=match[1]||match[4],mon=match[2]||match[3];
    const explicit=schedule.slice(match.index+match[0].length).match(/^\s*(20\d{2})\b/);
    const yr=explicit?Number(explicit[1]):new Date().getFullYear();
    const iso=dateFor(d,mon,yr);if(!iso){warnings.push(title+': invalid date');continue;}
    const actual=((new Date(iso+'T12:00:00Z').getUTCDay()+6)%7)+1;
    if(dayIndex&&dayIndex!==actual){warnings.push(title+': weekday/date mismatch on '+iso);continue;}
    natural.push({title,class_name:title,day_of_week:actual,start_time:start,end_time:end,start_date:iso,end_date:iso,frequency:'once',venue_hint:venue,venue_name:venue});
    if(iso<new Date().toISOString().slice(0,10))warnings.push(title+': past date '+iso+' — review before adding');
   }
  }else if(dayIndex){
   natural.push({title,class_name:title,day_of_week:dayIndex,start_time:start,end_time:end,start_date:'',end_date:'',frequency:'weekly',venue_hint:venue,venue_name:venue});
  }else warnings.push(title+': no weekday or date recognised');
 }
 if(natural.length){
  feedback.textContent=natural.length+' session(s) recognised. Review dates, venues and times before adding. '+warnings.join(' | ');
  previewImportedSessions(natural,'Natural-language timetable detected. '+warnings.join(' | '));
  return;
 }
 const months=['january','february','march','april','may','june','july','august','september','october','november','december'];
 let month=-1,year=new Date().getFullYear(),day=null,assumedMonth=false;const events=[],seen=new Set();
 const clock=(h,m,ampm)=>String(Number(h)%12+(ampm.toLowerCase()==='pm'?12:0)).padStart(2,'0')+':'+String(Number(m||0)).padStart(2,'0');
 // Weekly block text, including Bloom Baby Classes copied timetables.
 const weeklyEvents=[];let currentTitle='',currentVenue='',currentBlockPrice='',termStart='',termEnd='';
 const days={monday:1,tuesday:2,wednesday:3,thursday:4,friday:5,saturday:6,sunday:7};
 const dateISO=(day,month,year)=>{const index=months.indexOf(month.toLowerCase());if(index<0)return '';const date=new Date(Date.UTC(Number(year),index,Number(day)));return date.getUTCMonth()===index&&date.getUTCDate()===Number(day)?date.toISOString().slice(0,10):'';};
 for(const raw of rows){
  const line=raw.trim();if(!line)continue;
  if(/^[^,]+,\s*[A-Z]{1,2}[0-9][A-Z0-9]?\s*[0-9][A-Z]{2}$/i.test(line))currentVenue=line;
  const priceMatch=line.match(/^Cost:\s*£\s*([0-9]+(?:\.[0-9]{1,2})?)/i);if(priceMatch)currentBlockPrice=priceMatch[1];
  if(/CLASS|BUSY BEES|CATERPILLARS|BLOOM BABY/i.test(line)&&!/Remaining Classes/i.test(line))currentTitle=line;
  const range=line.match(/([0-9]{1,2})\s+([A-Za-z]+)\s+(20[0-9]{2})\s*[-–]\s*([0-9]{1,2})\s+([A-Za-z]+)\s+(20[0-9]{2})/);
  if(range){termStart=dateISO(range[1],range[2],range[3]);termEnd=dateISO(range[4],range[5],range[6]);}
  const weekly=line.match(/Every\s+(Monday|Tuesday|Wednesday|Thursday|Friday|Saturday|Sunday)\s+at\s+([0-9]{1,2})(?::([0-9]{2}))?\s*(am|pm)/i);
  if(weekly&&termStart&&termEnd){
   const start=clock(weekly[2],weekly[3],weekly[4]),day=days[weekly[1].toLowerCase()],key=termStart+'|'+day+'|'+start;
   if(!seen.has(key)){seen.add(key);weeklyEvents.push({title:currentTitle||'Class name to confirm',class_name:currentTitle||'Class name to confirm',day_of_week:day,start_time:start,end_time:'',start_date:termStart,end_date:termEnd,frequency:'weekly',price:'',venue_hint:currentVenue,block_price:currentBlockPrice});}
   termStart='';termEnd='';
  }
 }
 if(weeklyEvents.length){
  feedback.textContent=weeklyEvents.length+' weekly class block(s) recognised. Check the class name, location and end time. Block prices are not session prices.';
  previewImportedSessions(weeklyEvents,'Weekly timetable detected. Select the correct venue for each class before saving.');
  return;
 }
 for(const raw of rows){
  const line=raw.replace(/[|]/g,' ').replace(/\s+/g,' ').trim();if(!line)continue;
  const heading=line.match(/\b(January|February|March|April|May|June|July|August|September|October|November|December)\s*,?\s*(20\d{2})?\b/i);
  if(heading){const nextMonth=months.indexOf(heading[1].toLowerCase());if(month===11&&nextMonth===0&&!heading[2])year++;month=nextMonth;if(heading[2])year=Number(heading[2]);day=null;continue;}
  // Bookwhen calendar rows: "12 Mon 10am BST", followed by "11:30am BST" and "1pm BST".
  const dated=line.match(/^(\d{1,2})\s+(Mon|Tue|Wed|Thu|Fri|Sat|Sun)\w*\s+(\d{1,2})(?::(\d{2}))?\s*(am|pm)\b\s*(?:BST|GMT)?\s*(.*)$/i);
  const continuation=line.match(/^(\d{1,2})(?::(\d{2}))?\s*(am|pm)\b\s*(?:BST|GMT)?\s*(.*)$/i);
  if(!dated&&!continuation)continue;
  if(dated){day=Number(dated[1]);if(month<0){month=new Date().getMonth();assumedMonth=true;}}
  if(month<0||!day||day<1||day>31)continue;
  const match=dated||continuation,h=dated?3:1,m=h+1,ap=h+2,tail=h+3;
  const date=new Date(Date.UTC(year,month,day));
  if(date.getUTCMonth()!==month||date.getUTCDate()!==day)continue;
  if(dated){const weekday=['Sun','Mon','Tue','Wed','Thu','Fri','Sat'][date.getUTCDay()];if(weekday.toLowerCase()!==dated[2].slice(0,3).toLowerCase())continue;}
  const title=(match[tail]||'').replace(/^\[Button:\s*/,'').replace(/\]$/,'').trim()||'Class name to confirm';
  const start_time=clock(match[h],match[m],match[ap]),start_date=date.toISOString().slice(0,10),key=start_date+'|'+start_time;
  if(seen.has(key))continue;seen.add(key);
  events.push({title,day_of_week:((date.getUTCDay()+6)%7)+1,start_time,end_time:'',start_date,end_date:start_date,frequency:'once'});
  if(events.length>=150)break;
 }
 feedback.textContent=events.length?events.length+' possible session(s) found. '+(assumedMonth?'Month was missing from the first rows, so the current month was assumed; verify every date. ':'')+'Class names and end times must be confirmed before saving.':'No sessions recognised. Use a screenshot showing the month and rows such as 12 Mon 10am BST, or enter sessions manually.';
 previewImportedSessions(events,'Please confirm all dates, class names and finishing times. No sessions have been saved.'+(assumedMonth?' Initial month was assumed.':''));
 if(events.length)document.getElementById('adminIcalResults')?.scrollIntoView({behavior:'smooth',block:'nearest'});
});
// Optional on-device poster OCR. No image is uploaded to a third-party OCR service.
document.getElementById('adminPosterRead')?.addEventListener('click',async()=>{
 const file=document.getElementById('adminPosterImage').files?.[0],message=document.getElementById('adminPosterMessage'),preview=document.getElementById('adminPosterPreview');
 if(!file){message.textContent='Choose a poster first.';return;}
 if(!['image/png','image/jpeg','image/webp'].includes(file.type)||file.size>5*1024*1024){message.textContent='Choose PNG, JPEG or WebP under 5 MB.';return;}
 const url=URL.createObjectURL(file);preview.src=url;preview.hidden=false;preview.onload=()=>URL.revokeObjectURL(url);
 if(typeof window.TextDetector!=='function'){
 message.textContent='Loading poster text reader…';
 try{
  if(!window.Tesseract){
   await new Promise((resolve,reject)=>{
    const script=document.createElement('script');
    script.src='https://cdn.jsdelivr.net/npm/tesseract.js@5.1.1/dist/tesseract.min.js';
    script.onload=resolve;script.onerror=()=>reject(new Error('OCR library could not load'));
    document.head.appendChild(script);
   });
  }
  message.textContent='Reading poster… this may take a moment.';
  const result=await window.Tesseract.recognize(file,'eng',{logger:progress=>{
   if(progress.status==='recognizing text')message.textContent='Reading poster… '+Math.round((progress.progress||0)*100)+'%';
  }});
  const recognised=String(result?.data?.text||'').trim();
  if(!recognised)throw new Error('No text detected');
  document.getElementById('adminPosterText').value=recognised;
  message.textContent='Poster text recognised. Review it and choose Apply recognised details.';
 }catch(error){message.textContent='Automatic poster reading was unavailable ('+String(error.message||error)+'). You can paste poster text below instead.';}
 return;
}
 message.textContent='Reading poster…';
 try{const bitmap=await createImageBitmap(file);let blocks;try{blocks=await new TextDetector().detect(bitmap);}finally{bitmap.close?.();}
 document.getElementById('adminPosterText').value=blocks.map(x=>x.rawValue).filter(Boolean).join('\n');
 message.textContent='Poster text recognised. Review it and choose Apply recognised details.';
 }catch(error){message.textContent='Could not recognise text from this image. You can paste the text manually.';}
});
document.getElementById('adminPosterApply')?.addEventListener('click',()=>{
 const message=document.getElementById('adminPosterMessage'),text=document.getElementById('adminPosterText').value.trim();
 if(!text){message.textContent='No poster text to apply.';return;}
 const lines=text.split(/\n/).map(x=>x.trim()).filter(Boolean);
 const setEmpty=(name,value)=>{const field=form.elements.namedItem(name);if(field&&value&&!field.value.trim()){field.value=value;field.dispatchEvent(new Event('input',{bubbles:true}));}};
 const title=lines.find(x=>/stay\s*(?:&|and)\s*play|baby\s*class|toddler\s*group|sensory|playgroup|music\s*class/i.test(x)&&x.length<85);
 setEmpty('title',title);
 const age=text.match(/(?:suitable\s*for\s*)?(\d+)\s*[-–]\s*(\d+)\s*(years?|months?)/i);
 if(age)setEmpty('age_range',age[1]+'–'+age[2]+' '+age[3]);
 const phone=text.match(/(?:\+44\s?\d|0\d)[\d\s]{8,15}/);if(phone)setEmpty('phone',phone[0].trim());
 const postcode=text.match(/\b[A-Z]{1,2}\d[A-Z\d]?\s*\d[A-Z]{2}\b/i);if(postcode)setEmpty('postcode',postcode[0].toUpperCase());
 const website=text.match(/(?:https?:\/\/)?(?:www\.)?[a-z0-9-]+\.(?:co\.uk|org\.uk|com|uk)(?:\/[^\s]*)?/i);if(website)setEmpty('website',website[0].startsWith('http')?website[0]:'https://'+website[0]);
 const price=text.match(/£\s*(\d+(?:\.\d{1,2})?)/);if(price)setEmpty('price_from',price[1]);
 if(/per\s+family/i.test(text)){const unit=form.elements.namedItem('pricing_unit');if(unit)unit.value='per_family';}
 const dayNames=['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'];
 const day=dayNames.find(d=>new RegExp('\\b'+d+'s?\\b','i').test(text));
 const times=text.match(/(\d{1,2}(?:[:.]\d{2})?\s*(?:am|pm))\s*[-–to]+\s*(\d{1,2}(?:[:.]\d{2})?\s*(?:am|pm))/i);
 const parseTime=value=>{const m=value.match(/(\d{1,2})(?:[:.](\d{2}))?\s*(am|pm)/i);if(!m)return '';let h=Number(m[1])%12;if(m[3].toLowerCase()==='pm')h+=12;return String(h).padStart(2,'0')+':'+(m[2]||'00');};
 if(day&&times){addSession({class_name:title||'',day_of_week:String(dayNames.indexOf(day)+1),start_time:parseTime(times[1]),end_time:parseTime(times[2]),frequency:'weekly'});}
 const description=lines.filter(x=>x.length>38&&!/https?:|www\.|£|postcode|registered charity|telephone/i.test(x)).slice(0,5).join('\n\n');
 setEmpty('description',description);
 message.textContent='Recognised details applied where fields were empty'+(day&&times?'; one session added':'')+'. Review every field before saving.';
});
const collectSessions=()=>[...scheduleRows.children].map(row=>{const s={id:Number(row.dataset.sessionId||0),venue_index:Number(row.querySelector('[data-session-venue]')?.value||0)};row.querySelectorAll('[data-session-field]').forEach(el=>s[el.dataset.sessionField]=el.type==='checkbox'?(el.checked?1:0):el.value);return s;}).filter(s=>s.day_of_week||s.start_time);
 // Seven-step admin editor, matching the class leader's new listing workflow.
const steps=[['Basics',['title','organisation_name']],['About',['category','tags','age_preset','age_range','price_from','pricing_unit','block_length_weeks','price_free']],['Description',[]],['Contact Details',['email','phone','website','facebook_url','instagram_url','booking_url']],['Schedule',[]],['Venue',['venue_name','town','county','region','postcode','address','latitude','longitude']],['Photos',['image_path']],['Review',[]]];
const stepNav=document.getElementById('adminListingSteps');
const back=document.getElementById('adminListingBack'),next=document.getElementById('adminListingNext'),save=document.getElementById('adminListingSubmit');
document.getElementById('adminSaveNow')?.addEventListener('click',()=>form.requestSubmit(save));

// Make contact details a focused, easy-to-scan step.

// Keep optional photo slots out of the way until needed.
if(gallery){
 const photoFields=[...gallery.querySelectorAll('label')];
 photoFields.forEach((label,index)=>{
  label.classList.add('bh-photo-slot');
  const input=label.querySelector('input');
  const refresh=()=>{label.hidden=index>0&&!input.value.trim()&&!gallery.classList.contains('bh-show-all-photos');};
  input?.addEventListener('input',refresh);
  refresh();
 });
 const expandPhotos=document.createElement('button');expandPhotos.type='button';expandPhotos.className='button button-soft';expandPhotos.textContent='Show all 10 photo slots';
 expandPhotos.addEventListener('click',()=>{
  gallery.classList.toggle('bh-show-all-photos');
  expandPhotos.textContent=gallery.classList.contains('bh-show-all-photos')?'Show only used photo slots':'Show all 10 photo slots';
  photoFields.forEach((label,index)=>{const input=label.querySelector('input');label.hidden=!gallery.classList.contains('bh-show-all-photos')&&index>0&&!input.value.trim();});
 });
 gallery.before(expandPhotos);
 const photoStyle=document.createElement('style');
 photoStyle.textContent='#adminGalleryFields{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:12px}#adminGalleryFields .bh-photo-slot{padding:12px;border:1px solid #d8e6db;border-radius:12px;background:#fff}#adminGalleryFields .bh-photo-slot input{width:100%}';
 document.head.append(photoStyle);
}
const contactHeading=document.createElement('div');
contactHeading.className='bh-contact-intro';
contactHeading.innerHTML='<h2>Contact details</h2><p>How can families contact you or book a place? Add the links you use; leave anything irrelevant blank.</p>';
const contactStyles=document.createElement('style');
contactStyles.textContent='.bh-contact-intro{grid-column:1/-1;margin:0 0 8px;padding:16px 18px;background:#f2f8f3;border:1px solid #d6e6d9;border-radius:14px}.bh-contact-intro h2{margin:0 0 4px;font-size:1.35rem;color:#194b36}.bh-contact-intro p{margin:0;color:#456353}.bh-contact-step .admin-form-grid>label:not([hidden]){background:#fff;border:1px solid #e0ebe2;border-radius:14px;padding:12px 14px}.bh-contact-step .admin-form-grid>label:not([hidden]) input{margin-top:6px}.bh-contact-step .admin-form-grid>label:not([hidden]) input:focus{outline:2px solid #148c7b;outline-offset:2px}';
document.head.append(contactStyles);
const labels=[...form.querySelectorAll('.admin-form-grid > label')].filter(label=>!label.closest('#adminListingGallery'));
let step=0;
const review=document.createElement('div');review.className='bh-review';review.hidden=true;form.querySelector('.admin-form-grid:last-of-type').after(review);
const descriptionField=form.elements.namedItem('description');const richEditor=document.getElementById('adminDescriptionEditor');const descriptionSection=document.getElementById('adminDescriptionSection');
const cleanDescription=html=>{const doc=new DOMParser().parseFromString(html,'text/html');const allowed=new Set(['P','BR','STRONG','B','EM','I','U','H2','H3','H4','BLOCKQUOTE','UL','OL','LI','A']);const walk=node=>{for(const child of [...node.childNodes]){if(child.nodeType===8){child.remove();continue;}if(child.nodeType!==1)continue;if(!allowed.has(child.tagName)){if(['SCRIPT','STYLE','IFRAME','OBJECT','SVG','FORM'].includes(child.tagName)){child.remove();continue;}walk(child);child.replaceWith(...child.childNodes);continue;}for(const attr of [...child.attributes]){if(child.tagName==='A'&&attr.name==='href'&&(attr.value.toLowerCase().startsWith('https://')||attr.value.toLowerCase().startsWith('http://')))continue;child.removeAttribute(attr.name);}walk(child);}};walk(doc.body);return doc.body.innerHTML;};
let classicEditorInitialised=false;
const initClassicEditor=()=>{
 if(!richEditor||!descriptionField||classicEditorInitialised)return;
 classicEditorInitialised=true;
 if(window.tinymce&&typeof window.tinymce.init==='function'){
  window.tinymce.init({target:richEditor,license_key:'gpl',menubar:false,branding:false,promotion:false,plugins:'lists link',toolbar:'undo redo | blocks | bold italic underline | bullist numlist | blockquote | link unlink | removeformat',block_formats:'Paragraph=p; Heading 2=h2; Heading 3=h3; Heading 4=h4; Quote=blockquote',height:280,resize:true,statusbar:true,convert_urls:false,relative_urls:false,remove_script_host:false,valid_elements:'p,br,strong/b,em/i,u,h2,h3,h4,blockquote,ul,ol,li,a[href|title]',setup(editor){
   const syncDescription=()=>{descriptionField.value=cleanDescription(editor.getContent());};
   editor.on('init',()=>{editor.setContent(cleanDescription(descriptionField.value||''));syncDescription();});
   editor.on('input change undo redo keyup',syncDescription);
   editor.on('paste',()=>setTimeout(syncDescription,0));
  }});
  descriptionField.addEventListener('input',()=>{const editor=window.tinymce?.get('adminDescriptionEditor');if(editor&&editor.getContent()!==descriptionField.value)editor.setContent(cleanDescription(descriptionField.value||''));});
 }else{
  richEditor.insertAdjacentHTML('afterend','<p class="bh-editor-warning" role="status">The visual editor could not load. You can still enter a plain-text description below.</p>');
 }
};
const identity=document.getElementById('adminListingIdentity');
const websiteImport=document.getElementById('bhAutoFillRun')?.closest('section');
const posterImport=document.getElementById('adminPosterImage')?.closest('.bh-card');
form.noValidate=true;
const renderStep=()=>{
 const current=steps[step];
 form.classList.toggle('bh-contact-step',step===3);
 contactHeading.hidden=step!==3;
 const advancedVenue=document.querySelector('.bh-venue-advanced');if(advancedVenue)advancedVenue.hidden=step!==5;
 const venueIntro=document.querySelector('.bh-venue-intro');if(venueIntro)venueIntro.hidden=step!==5;
 const primaryVenueCard=document.querySelector('.bh-primary-location-editor');if(primaryVenueCard)primaryVenueCard.hidden=step!==5;

 if(identity)identity.hidden=step!==0;
 if(descriptionSection)descriptionSection.hidden=step!==2;
 if(step===2)initClassicEditor();
 const suggestedImage=document.getElementById('bhSuggestedImage');if(suggestedImage)suggestedImage.style.display=step===6?'':'none';
 const gallerySection=document.getElementById('adminListingGallery');if(gallerySection)gallerySection.hidden=step!==6;
 if(websiteImport)websiteImport.hidden=step!==0;
 if(posterImport)posterImport.hidden=step!==0;
 if(!contactHeading.isConnected){const firstContact=labels.find(label=>label.querySelector('[name="booking_url"]'));if(firstContact)firstContact.before(contactHeading);}
 labels.forEach(label=>{const field=label.querySelector('[name]');const name=field?.name;label.hidden=step===7||(!current[1].includes(name)&&!(step===5&&label.querySelector('#existingVenueSelect')));label.style.display=label.hidden?'none':'';});
 review.hidden=step!==7;const extraSection=document.getElementById('adminAdditionalVenues');if(extraSection)extraSection.hidden=step!==5;if(scheduleSection)scheduleSection.hidden=step!==4;
 if(step===7){review.replaceChildren();labels.forEach(label=>{const el=label.querySelector('[name]');if(!el)return;const line=document.createElement('p');const strong=document.createElement('strong');strong.textContent=label.textContent.trim()+': ';line.append(strong,document.createTextNode(el.value||'—'));review.append(line);});}
 back.hidden=step===0;next.hidden=step===7;save.hidden=step!==7;
 [...stepNav.children].forEach((b,i)=>{b.classList.toggle('active',i===step);b.setAttribute('aria-current',i===step?'step':'false');});
};
steps.forEach(([name],i)=>{const b=document.createElement('button');b.type='button';b.className='bh-step';b.innerHTML='<span>'+(i+1)+'</span>'+name;b.addEventListener('click',()=>{step=i;renderStep();});stepNav.append(b);});
back.addEventListener('click',()=>{step=Math.max(0,step-1);renderStep();});
next.addEventListener('click',()=>{
 const hasImported=step===4&&collectVenues().some(v=>v.venue_name.trim()&&v.town.trim());
 const required=labels.filter(l=>!l.hidden).map(l=>l.querySelector('[required]')).filter(Boolean).filter(el=>!(hasImported&&['venue_name','town'].includes(el.name)));
 const invalid=required.find(el=>!String(el.value||'').trim());
 if(invalid){invalid.reportValidity();return;}
 step=Math.min(7,step+1);renderStep();
 document.getElementById('adminListingSteps')?.scrollIntoView({block:'start',behavior:'smooth'});
});
renderStep();
form.addEventListener('submit',async e=>{e.preventDefault();if(richEditor&&descriptionField){const editor=window.tinymce?.get('adminDescriptionEditor');if(editor)editor.save();descriptionField.value=cleanDescription(descriptionField.value);}status.textContent='Checking listing…';try{status.classList.remove('is-error');const importedLocations=collectVenues().filter(v=>v.venue_name);
if(importedLocations.length&&!String(form.elements.namedItem('town')?.value||'').trim()){
 const first=importedLocations[0];
 if(!first.town){status.textContent='Please confirm the town for '+first.venue_name+' in Additional locations before saving.';status.classList.add('is-error');step=5;renderStep();return;}
 for(const key of ['venue_name','town','region','postcode','address','latitude','longitude']){
  const field=form.elements.namedItem(key);if(field)field.value=first[key]||'';
 }
 const firstRow=[...extraVenueRows.children].find(row=>row.querySelector('[data-vfield="venue_name"]')?.value===first.venue_name&&postcodeKey(row.querySelector('[data-vfield="postcode"]')?.value)===postcodeKey(first.postcode));
 if(firstRow){firstRow.remove();scheduleRows.querySelectorAll('[data-session-venue]').forEach(select=>{const previous=Number(select.value);select.value=String(previous===1?0:previous>1?previous-1:0);});syncVenueSelectors();}
}
const requiredNames=['title','organisation_name','category',...(collectVenues().some(v=>v.venue_name)?[]:['venue_name','town'])];const missing=requiredNames.find(name=>!String(form.elements.namedItem(name)?.value||'').trim());if(missing){status.textContent='Please complete '+missing.replaceAll('_',' ')+' before saving.';status.classList.add('is-error');step=['title','organisation_name'].includes(missing)?0:missing==='category'?1:5;renderStep();return;}const body={...(original||{}),...Object.fromEntries(new FormData(form).entries())};delete body.age_preset;body.tags=String(form.elements.namedItem("tags")?.value||"").split(",").map(t=>t.trim()).filter(Boolean).slice(0,20).join(", ");
body.price_free=free.checked?1:0;body.is_free=free.checked?1:0;body.price_per_family=!free.checked&&unit.value==='per_family'?1:0;body.price_per_session=!free.checked&&unit.value==='per_session'?1:0;body.pricing_unit=unit.value;body.block_length_weeks=unit.value==='per_block'&&!free.checked?Number(blockWeeks.value):null;body.id=original?.id||null;// When the review is still open, transfer the selected classes before collecting
// the payload. The user should not have to click a second button to save them.
if(importResults.querySelector('fieldset')){
 const accept=Array.from(importResults.querySelectorAll('button')).find(button=>button.textContent.trim()==='Add reviewed classes');
 if(accept){
  accept.click();
  if(importResults.querySelector('fieldset')){
   status.textContent=importMessage.textContent||'Please correct the highlighted imported class before saving.';
   status.classList.add('is-error');step=4;renderStep();return;
  }
 }
}
const duplicateWarning=duplicateVenueWarning();if(duplicateWarning){status.textContent=duplicateWarning;status.classList.add('is-error');step=4;renderStep();return;}body.sessions=collectSessions();body.venues=collectVenues();body.import_source_urls=[...new Set((document.getElementById('adminIcalUrl')?.value||'').split(/[\s,]+/).map(v=>v.trim()).filter(v=>/^https:\/\//i.test(v)))];if(importResults.querySelector('fieldset')&&body.sessions.length===0){status.textContent='Imported classes are awaiting review. Click Add reviewed classes before saving.';status.classList.add('is-error');step=3;renderStep();return;}if(importResults.querySelector('fieldset')&&body.sessions.length>0){importMessage.textContent='Imported preview remains open, but the '+body.sessions.length+' timetable rows below will be saved. Preview-only classes will not be included.';}body.accessibility=original?.accessibility||[];
body.latitude=form.elements.namedItem('latitude')?.value||'';body.longitude=form.elements.namedItem('longitude')?.value||'';body.sessions=body.sessions.map(s=>({...s,price:s.price??'',start_date:s.start_date??'',end_date:s.end_date??''}));
if(body.sessions.some(s=>!s.day_of_week||!s.start_time||s.end_time&&s.end_time<=s.start_time)){status.textContent='Each session needs a day and start time, and its end time must be later than its start time.';status.classList.add('is-error');step=3;renderStep();return;}if(original?.id&&body.sessions.length===0&&!window.confirm('No sessions are included in this save. Existing sessions will be kept, but no new timetable will be added. Continue?'))return;button.disabled=true;status.textContent='Saving listing and '+body.sessions.length+' session(s)…';status.classList.remove('is-error');
try{const r=await fetch('/api/admin-activities.php',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json',Accept:'application/json'},body:JSON.stringify(body)});if(r.status===401){redirect();return;}const raw=await r.text();let d;try{d=JSON.parse(raw);}catch{throw Error('Server returned an invalid response (HTTP '+r.status+').');}if(!r.ok||!d.ok)throw Error(d.error||'Could not save listing (HTTP '+r.status+').');status.textContent='Checking saved timetable against the editor…';
const check=await fetch('/api/admin-activities.php?id='+encodeURIComponent(d.id||body.id),{credentials:'same-origin',cache:'no-store'});
const saved=await check.json();
if(!check.ok||!saved.ok)throw Error('Listing saved, but timetable verification failed. Please reload before editing again.');
const savedSessions=Array.isArray(saved.data?.sessions)?saved.data.sessions:[];
const normalTime=value=>{const v=String(value||'').trim();const match=v.match(/^(\d{1,2}):(\d{2})/);return match?match[1].padStart(2,'0')+':'+match[2]:v;};
const normalName=value=>String(value||'').trim().replace(/\s+/g,' ').toLowerCase();
const expected=body.sessions.map((row,index)=>({index:index+1,name:normalName(row.class_name),day:Number(row.day_of_week),time:normalTime(row.start_time),venue:Number(row.venue_index||0),date:String(row.start_date||'').slice(0,10)}));
const actual=savedSessions.map(row=>({name:normalName(row.class_name),day:Number(row.day_of_week),time:normalTime(row.start_time),venue:Number(row.venue_index||0),date:String(row.start_date||'').slice(0,10)}));
const remaining=actual.slice();
const unmatched=[];
for(const row of expected){
 const match=remaining.findIndex(savedRow=>savedRow.name===row.name&&savedRow.day===row.day&&savedRow.time===row.time&&savedRow.venue===row.venue&&savedRow.date===row.date);
 if(match<0)unmatched.push(row);
 else remaining.splice(match,1);
}
if(savedSessions.length!==body.sessions.length||unmatched.length){
 const example=unmatched.slice(0,3).map(row=>{
 const candidates=actual.filter(savedRow=>savedRow.day===row.day&&savedRow.time===row.time);
 const found=candidates[0];
 return '#'+row.index+' expected '+JSON.stringify({name:row.name,venue:row.venue,date:row.date,time:row.time})+'; returned '+(found?JSON.stringify({name:found.name,venue:found.venue,date:found.date,time:found.time}):'no matching day/time');
}).join('; ');
 status.textContent='⚠ Timetable saved: '+body.sessions.length+' submitted / '+savedSessions.length+' returned. '+unmatched.length+' row(s) differ in class name, venue, date or time.'+(example?' Examples: '+example:'')+' Reload the editor before making further changes.';
 status.classList.add('is-error');
}else{
 status.textContent='✓ Timetable verified: '+savedSessions.length+' sessions match the editor, including class names, venues, dates and times.';
 status.classList.remove('is-error');
}
if(!original){original={id:d.id};location.href='/admin/admin-activities-add-listing.html?id='+encodeURIComponent(d.id);}
}catch(err){status.textContent=err.message;status.classList.add('is-error');}finally{button.disabled=false;}}catch(err){console.error('Listing preparation failed',err);status.textContent='Could not prepare listing: '+(err?.message||'Unknown error')+'. Please review the form and try again.';status.classList.add('is-error');button.disabled=false;}});
});