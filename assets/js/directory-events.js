/* Embedded Events view for the existing Directory.
 * The dedicated event API and event-management workflow are not yet live.
 * Do not query the Listings API for event records: it serves activities/sessions.
 */
(function(){
  const $=id=>document.getElementById(id);
  let loaded=false;
  function card(title,description,href,date,image){
    const item=document.createElement('article');item.className='directory-event-card';
    if(image){const img=document.createElement('img');img.className='event-image';img.loading='lazy';img.alt='';img.src=image;item.append(img);}
    else{const badge=document.createElement('div');badge.className='event-date';badge.textContent=date||'EVENT';item.append(badge);}
    const body=document.createElement('div');body.className='event-content';
    const h=document.createElement('h3');h.textContent=title;body.append(h);
    const p=document.createElement('p');p.textContent=description;body.append(p);
    const link=document.createElement('a');link.className='button button-primary';link.href=href;link.textContent='View event →';body.append(link);
    item.append(body);return item;
  }
  function loadEvents(){
    const list=$('directoryEventsList');if(!list||loaded)return;
    loaded=true;list.replaceChildren();
    list.append(card('Bubba & Me — Baby & Pregnancy Expo','CANCELLED · Planned for Saturday 9 January 2027 · Acorn Centre, Torquay. We’re sorry for any disappointment.','/expo.html','CANCELLED'));
    const note=document.createElement('p');
    note.className='directory-events-notice';
    note.textContent='The dedicated Events Directory is being prepared. For regular weekly classes and groups, browse Listings.';
    list.append(note);
  }
  function init(){
    const button=$('directoryShowEvents');if(!button)return;
    button.addEventListener('click',loadEvents);
    if(new URLSearchParams(location.search).get('view')==='events')loadEvents();
  }
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',init,{once:true});else init();
})();
