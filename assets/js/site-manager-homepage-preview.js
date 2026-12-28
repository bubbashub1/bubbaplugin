(function(){
  "use strict";
  const SECTION_KEYS = Object.freeze(["ticker","categories","quick_links","latest","regions","cta"]);
  const DEFAULT_ORDER = Object.freeze([...SECTION_KEYS]);

  function normaliseOrder(order){
    if(!Array.isArray(order) || order.length!==SECTION_KEYS.length) return [...DEFAULT_ORDER];
    const seen=new Set(order);
    if(seen.size!==SECTION_KEYS.length || order.some(key=>typeof key!=="string" || !SECTION_KEYS.includes(key))) return [...DEFAULT_ORDER];
    return [...order];
  }

  function buildPreviewModel(sections, order){
    const visibility=sections && typeof sections==="object" && !Array.isArray(sections) ? sections : {};
    return normaliseOrder(order).map(key=>Object.freeze({key,visible:visibility[key]!==false}));
  }

  const api=Object.freeze({sectionKeys:SECTION_KEYS,normaliseOrder,buildPreviewModel});
  if(typeof window!=="undefined") window.BHSiteManagerHomepagePreview=api;
  if(typeof module!=="undefined" && module.exports) module.exports=api;
})();
