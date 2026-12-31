const {readFileSync}=require('node:fs');
const vm=require('node:vm');
const assert=require('node:assert/strict');
const html=readFileSync('admin/admin-listing-health.html','utf8');
const js=html.match(/<script>([\s\S]*?)<\/script>/)[1];
const elements=new Map(),listeners=new Map();
function get(id){
  if(!elements.has(id))elements.set(id,{value:({filter:'needs_attention',letterFilter:'all'})[id]||'',add(){},addEventListener(type,fn){listeners.set(id+':'+type,fn);}});
  return elements.get(id);
}
const base={title:'Music',missing:[],validation_issues:[],health_score:100};
const data=[
  {...base,id:1,title:'<img src=x onerror=alert(1)>',category:'Baby & play',category_variant:true,missing:['Price'],possible_duplicate:true,duplicate_review:{level:'stronger',evidence:'Same title and postcode',other_ids:[11],other_count:1}},
  {...base,id:11,missing:['Booking link']},
  {...base,id:2,missing:['Timetable']}
];
let exported='';
class FakeBlob{constructor(parts){exported=parts.join('');}}
const document={getElementById:get,addEventListener(){},createElement(){return{click(){}}}};
const d={ok:true,data,totals:{listings:3,with_missing:3,description_missing:0,average_health:50,possible_duplicates:1,category_variants:1},category_groups:[{labels:[{label:'<script>bad</script>',count:1}],label_count:1}],category_group_count:1};
vm.runInNewContext(js,{document,Option:class{},fetch:async()=>({ok:true,json:async()=>d}),Blob:FakeBlob,URL:{createObjectURL(){return 'blob:test'},revokeObjectURL(){}}});
setImmediate(()=>{
  assert.match(get('rows').innerHTML,/&lt;img src=x/);
  assert.doesNotMatch(get('rows').innerHTML,/<img src=x/);
  assert.match(get('categoryGroups').innerHTML,/&lt;script&gt;bad/);
  assert.match(get('rows').innerHTML,/Other listing IDs: #11/);
  for(const label of ['Activity','Completeness','Missing information','Health check','Description suggestion'])assert.ok(get('rows').innerHTML.includes('data-label="'+label+'"'));
  assert.match(html,/\.bh-health-table\s*\{display:block;min-width:0\}/);
  for(const [filter,id] of [['gap_price',1],['gap_booking',11],['gap_timetable',2],['strong_duplicates',1],['categories',1]]){
    get('filter').value=filter;listeners.get('filter:change')();
    assert.match(get('status').textContent,/of 1 matching listings/);
    assert.match(get('rows').innerHTML,new RegExp('data-research-form="'+id+'"'));
  }
  get('filter').value='all';get('search').value='#1';listeners.get('search:input')();
  assert.match(get('status').textContent,/of 1 matching listings/);
  data[0].title=' \t=HYPERLINK("example")';
  listeners.get('export:click')();
  assert.match(exported,/"' \t=HYPERLINK/);
  console.log('Listing health interface tests passed');
});
