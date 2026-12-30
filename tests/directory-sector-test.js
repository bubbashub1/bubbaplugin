'use strict';
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const script = fs.readFileSync('assets/js/directory-sector-filter.js','utf8');
const page = fs.readFileSync('directory.html','utf8');
for(const id of ['directorySectorContent','directorySectorComingSoon','directoryBusinessesView','directorySectorEmptyTitle','directorySectorEmptyIcon','directorySectorEmptyText']) assert.ok(page.includes('id="'+id+'"'),id+' must exist in Directory page');
assert.match(page,/assets\/js\/directory-sector-filter\.js/);
class Node {
  constructor(){this.hidden=false;this.children=[];this.value='';this.textContent='';this.listeners={};}
  appendChild(n){this.children.push(n);}
  addEventListener(name,fn){(this.listeners[name]??=[]).push(fn);}
  setAttribute(){}
  fire(name){for(const fn of this.listeners[name]||[])fn();}
  click(){this.fire('click');}
}
async function fixture(sector){
  const ids=Object.fromEntries(['directorySectorContent','directorySectorComingSoon','directoryBusinessesView','directorySectorEmptyTitle','directorySectorEmptyIcon','directorySectorEmptyText','directoryShowList','directoryShowCalendar','directoryShowPlanner','directoryShowMap'].map(id=>[id,new Node()]));
  const column=new Node(),label=new Node();ids.directorySectorContent.querySelector=()=>column;
  label.appendChild=n=>{ids[n.id]=n;label.children.push(n);};
  const document={readyState:'complete',getElementById:id=>ids[id],createElement:()=>new Node(),querySelector:()=>({closest:()=>label})};
  const events=[],location=new URL('https://fixture.example/directory.html?sector='+encodeURIComponent(sector)+'&q=music');
  const window={location,bhDirectoryHeroReady:Promise.resolve(),dispatchEvent:e=>events.push(e),history:{replaceState:(_a,_b,path)=>{window.location=new URL(path,location);}}};
  vm.runInNewContext(script,{window,document,URL,URLSearchParams,CustomEvent:class{constructor(type,options){this.type=type;this.detail=options?.detail;}}});
  await new Promise(resolve=>setImmediate(resolve));
  const select=ids.directorySectorSelect;
  const choose=key=>{select.value=key;select.fire('change');};
  return {ids,select,column,window,events,choose};
}
(async()=>{
  const f=await fixture('listings');
  const names=f.select.children.map(x=>x.textContent);
  assert.deepEqual(names,['Listings','Events','Businesses','Childcare & Schools','Places & Days Out','School Clubs']);
  assert.equal(f.ids.directorySectorContent.hidden,false);assert.equal(f.ids.directoryBusinessesView.hidden,true);
  f.choose('events');assert.equal(f.ids.directorySectorContent.hidden,false);assert.ok(f.events.some(e=>e.type==='bh:directory-show-events'));
  f.choose('businesses');assert.equal(f.ids.directoryBusinessesView.hidden,false);assert.equal(f.column.hidden,true);
  for(const [key,title] of [['childcare','Childcare & Schools'],['places','Places & Days Out'],['clubs','School Clubs']]){
    f.choose(key);assert.equal(f.ids.directorySectorContent.hidden,true);assert.equal(f.ids.directorySectorComingSoon.hidden,false);assert.equal(f.ids.directorySectorEmptyTitle.textContent,title);
  }
  f.ids.directoryShowMap.click();assert.equal(f.select.value,'listings');assert.equal(f.column.hidden,false);assert.equal(f.window.location.searchParams.get('sector'),null);assert.equal(f.window.location.searchParams.get('q'),'music');
  const alias=await fixture('childcare-schools');assert.equal(alias.select.value,'childcare');
  const alias2=await fixture('places-days-out');assert.equal(alias2.select.value,'places');
  const alias3=await fixture('school-clubs');assert.equal(alias3.select.value,'clubs');
  for(const key of ['__proto__','constructor','invalid']){const invalid=await fixture(key);assert.equal(invalid.select.value,'listings');}
  console.log('Six-sector Directory switching, URL aliases and unavailable-sector states passed.');
})().catch(e=>{console.error(e);process.exitCode=1;});
