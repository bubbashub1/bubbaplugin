(() => {
  'use strict';
  // Selection is independent of the visible search results.
  const $ = id => document.getElementById(id);
  const dialog = $('bhAssignDialog'), holder = $('bhAssignListingOptions'), list = $('bhLocationResults');
  if (!dialog || !holder || !list) return;
  let csrf = '', state = null, selected = new Set(), sequence = 0;
  const status = message => { $('bhAssignMessage').textContent = message; };
  const submit = $('bhAssignSubmit');
  async function api(data) {
    const response = await fetch('/api/admin-location-manage.php', {
      method: data ? 'POST' : 'GET', credentials: 'same-origin', cache: 'no-store',
      headers: data ? {'Content-Type':'application/json'} : {},
      body: data ? JSON.stringify({...data, csrf}) : undefined
    });
    const result = await response.json();
    if (!response.ok || !result.ok) throw Error(result.error || 'Venue request failed.');
    return result;
  }
  function render() {
    holder.replaceChildren();
    if (!state) return;
    const search = $('bhAssignSearch').value.trim().toLowerCase();
    for (const activity of state.activities || []) {
      const id = Number(activity.id);
      if (search && !String(activity.title || '').toLowerCase().includes(search) && !String(id).includes(search)) continue;
      const label = document.createElement('label'), check = document.createElement('input'), name = document.createElement('span');
      check.type = 'checkbox'; check.checked = selected.has(id); check.value = id;
      const protectedReason = state.protected?.[id];
      const archived = ['archived','closed','trash','deleted'].includes(String(activity.status || '').toLowerCase());
      check.disabled = !!protectedReason || (archived && !check.checked);
      name.textContent = String(activity.title || 'Untitled')+' (#'+id+')'+(protectedReason?' — '+protectedReason:archived?' — archived':'');
      check.addEventListener('change', () => {
        if (check.checked) selected.add(id); else selected.delete(id);
        status(selected.size+' listing(s) selected, including those hidden by search.');
      });
      label.className = 'bh-assign-listing-option'; label.append(check,name); holder.append(label);
    }
    if (!holder.children.length) holder.textContent = 'No matching listings.';
    status(selected.size+' listing(s) selected, including those hidden by search.');
  }
  async function open(id) {
    const seq = ++sequence;
    state = null; selected = new Set(); holder.replaceChildren(); $('bhAssignSearch').value = '';
    $('bhAssignVenueName').textContent = 'Loading venue…'; status('Loading listings…'); submit.disabled = true;
    if (!dialog.open) dialog.showModal();
    try {
      if (!csrf) csrf = (await api()).csrf;
      const result = await api({action:'listing_assignments',venue_id:id});
      if (seq !== sequence || !dialog.open) return;
      state = result; selected = new Set((result.assigned_ids || []).map(Number));
      $('bhAssignVenueName').textContent = result.venue.venue_name+' (#'+result.venue.id+')';
      render(); submit.disabled = false;
    } catch (error) { if (seq === sequence) status(error.message); }
  }
  $('bhAssignSearch').addEventListener('input',render);
  $('bhAssignCancel').addEventListener('click',() => { ++sequence; dialog.close(); });
  $('bhAssignForm').addEventListener('submit',async event => {
    event.preventDefault(); if (!state || submit.disabled) return;
    submit.disabled = true;
    const snapshot = state;
    try {
      const result = await api({action:'assign_listings',venue_id:Number(snapshot.venue.id),listing_ids:[...selected],version:snapshot.version});
      status(result.message); dialog.close(); location.reload();
    } catch (error) { status(error.message+' Reopen the dialog if the assignments have changed.'); submit.disabled = false; }
  });
  list.addEventListener('click',event => { const b=event.target.closest('[data-venue-assign]'); if (b) open(Number(b.dataset.venueAssign)); });
  function install() {
    for (const article of list.querySelectorAll('.bh-location-item')) {
      if (article.querySelector('[data-venue-assign]')) continue;
      const actions=article.querySelector('.bh-location-actions'), link=article.querySelector('a[href*="/venue.html?id="]');
      if (!actions || !link) continue;
      const id=new URL(link.href).searchParams.get('id'); if (!id) continue;
      const button=document.createElement('button');button.type='button';button.className='button button-soft';button.dataset.venueAssign=id;button.textContent='Assign listings';actions.append(button);
    }
  }
  new MutationObserver(install).observe(list,{childList:true,subtree:true});
  install();
})();
