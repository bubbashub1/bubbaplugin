const assert=require("node:assert/strict");
const {sectionKeys,normaliseOrder,buildPreviewModel}=require("../assets/js/site-manager-homepage-preview.js");

const defaults=["ticker","categories","quick_links","latest","regions","cta"];
assert.deepEqual([...sectionKeys],defaults,"the preview exposes only the six approved optional homepage sections");
assert.deepEqual(normaliseOrder(defaults),defaults,"the default section order is preserved");
assert.deepEqual(normaliseOrder(["cta","ticker","categories","quick_links","latest","regions"]),["cta","ticker","categories","quick_links","latest","regions"],"a complete custom order is preserved");
assert.deepEqual(normaliseOrder(["cta","ticker"]),defaults,"an incomplete order falls back safely");
assert.deepEqual(normaliseOrder(["cta","ticker","categories","quick_links","latest","cta"]),defaults,"a duplicate section key falls back safely");
assert.deepEqual(normaliseOrder(["cta","ticker","categories","quick_links","latest","unknown"]),defaults,"an unknown section key falls back safely");
assert.deepEqual(buildPreviewModel({},defaults).map(item=>item.visible),[true,true,true,true,true,true],"missing visibility settings keep every section visible");
assert.deepEqual(buildPreviewModel({ticker:false,latest:false},defaults).map(item=>item.visible),[false,true,true,false,true,true],"only explicit false hides a section");
assert.deepEqual(buildPreviewModel({ticker:false},["cta","ticker","categories","quick_links","latest","regions"]).map(item=>item.key),["cta","ticker","categories","quick_links","latest","regions"],"the preview model follows the selected order");
assert.deepEqual(buildPreviewModel({ticker:false},["cta","ticker","categories","quick_links","latest","regions"]).map(item=>item.visible),[true,false,true,true,true,true],"visibility is retained after reordering");
console.log("Site Manager homepage preview model tests passed.");
