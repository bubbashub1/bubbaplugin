(()=>{'use strict';
const $=id=>document.getElementById(id);
const frame=$('pageCanvas');
let pages=[],page=null,device='desktop',layerNodes=[],draft=null,csrf='',revisionRows=[],currentBlock=null,currentSection=null,previewMode='published',draftHasValidationError=false,mediaFolderLoaded='';
let idCounter=0,canvasGesture=null;
const draftHistory=window.BHVisualBuilderDocumentActions?.createHistory?.(50)||null;
function updateHistoryControls(){
 const undo=$('undoDraft'),redo=$('redoDraft');
 if(!undo||!redo)return;
 undo.disabled=!draftHistory||!draft||!draftHistory.canUndo(draft);
 redo.disabled=!draftHistory||!draft||!draftHistory.canRedo(draft);
}
function resetDraftHistory(){draftHistory?.reset();updateHistoryControls();}
function checkpointDraft(){
 if(!draft||previewMode!=='draft'||!draftHistory)return;
 draftHistory.checkpoint(draft);updateHistoryControls();
}
function applyHistorySnapshot(snapshot,message){
 if(!snapshot)return;
 draft=snapshot;currentBlock=null;currentSection=null;draftHasValidationError=false;
 renderDraft();
 $('selectedName').textContent='Draft updated';
 $('selectedDescription').textContent='Select an element in the preview or Layers to continue editing.';
 $('selectedDetails').hidden=true;$('editControls').hidden=true;$('imageControls').hidden=true;$('sectionControls').hidden=true;
 draftStatus(message);updateHistoryControls();
}
function undoDraft(){
 if(!draft||!draftHistory)return;
 applyHistorySnapshot(draftHistory.undo(draft),'Undid the last draft change. Save draft to keep this version.');
}
function redoDraft(){
 if(!draft||!draftHistory)return;
 applyHistorySnapshot(draftHistory.redo(draft),'Redid the last draft change. Save draft to keep this version.');
}
function handleHistoryShortcut(event){
 if(!(event.ctrlKey||event.metaKey)||event.altKey)return;
 const target=event.target,tag=String(target?.tagName||'').toUpperCase();
 if(target?.isContentEditable||['INPUT','TEXTAREA','SELECT'].includes(tag))return;
 const key=String(event.key||'').toLowerCase();
 if(key==='z'){event.preventDefault();event.shiftKey?redoDraft():undoDraft();}
 else if(key==='y'){event.preventDefault();redoDraft();}
}
function newElementId(prefix){idCounter++;return prefix+'-'+Date.now()+'-'+idCounter;}
const esc=value=>String(value??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
function status(message){$('builderStatus').textContent=message;}
function draftStatus(message){$('draftStatus').textContent=message;}
function readableName(node){const tag=node.tagName.toLowerCase();const text=(node.getAttribute('data-bh-media-name')||node.getAttribute('alt')||node.innerText||node.textContent||'').trim().replace(/\s+/g,' ').slice(0,54);return (tag==='a'?'Button / link':tag==='img'?'Image':tag==='button'?'Button':tag==='section'?'Section':tag==='article'?'Content block':tag.toUpperCase())+(text?' · '+text:'');}
function updateSelectionDetails(node){
 draftHasValidationError=false;$('saveDraft').disabled=!draft||!page;
 $('selectedName').textContent=node.getAttribute('aria-label')||readableName(node);
 $('selectedDescription').textContent=previewMode==='draft'?'Edit in the inspector or double-click supported text in the canvas. Changes remain in this private draft.':'This is the published page preview. Prepare a structured draft before editing.';
 $('selectedDetails').hidden=false;$('selectedTag').textContent=node.tagName.toLowerCase();
 $('selectedText').textContent=String(node.getAttribute('alt')||node.innerText||node.textContent||'').trim().replace(/\s+/g,' ').slice(0,240)||'No text content';
 const editable=previewMode==='draft'&&currentBlock&&['heading','paragraph','button'].includes(currentBlock.type);
 const imageEditable=previewMode==='draft'&&currentBlock?.type==='image';
 $('editControls').hidden=!editable;$('imageControls').hidden=!imageEditable;
 const sectionEditable=previewMode==='draft'&&currentSection;
 $('sectionControls').hidden=!sectionEditable;
 if(imageEditable){$('imageAlt').value=String(currentBlock.props?.alt||'');populateImageControls(currentBlock.props||{});}
 if(sectionEditable){const p=currentSection.props||{};const set=(id,v)=>{if($(id))$(id).value=v;};set('sectionBackground',/^#[0-9a-f]{6}$/i.test(p.background||'')?p.background:'#ffffff');set('sectionPadding',Number.isInteger(p.padding)?p.padding:24);set('sectionGap',Number.isInteger(p.gap)?p.gap:16);set('containerWidth',Number.isInteger(p.width)?p.width:100);set('containerHeight',Number.isInteger(p.min_height)?p.min_height:0);set('containerRadius',Number.isInteger(p.radius)?p.radius:12);set('containerBorderWidth',Number.isInteger(p.border_width)?p.border_width:0);set('containerBorderColor',/^#[0-9a-f]{6}$/i.test(p.border_color||'')?p.border_color:'#dce8df');set('containerAlign',p.align||'center');set('containerSpacing',Number.isInteger(p.margin_bottom)?p.margin_bottom:18);['sectionPadding','sectionGap','containerWidth','containerHeight','containerRadius','containerBorderWidth','containerSpacing'].forEach(id=>{const o=$(id+'Value');if(o)o.textContent=$(id).value+(id==='containerWidth'?'%':'px');});
 const mobile=p.mobile&&typeof p.mobile==='object'?p.mobile:{};
 $('mobileOverrideEnabled').checked=Object.keys(mobile).length>0;
 $('mobileOverrideControls').hidden=!$('mobileOverrideEnabled').checked;
 populateMobileControls(mobile);
}
 if(editable){
  const props=currentBlock.props||{};
  $('editText').value=props.text||'';
  $('editText').maxLength=currentBlock.type==='heading'?500:(currentBlock.type==='button'?120:10000);
  const isButton=currentBlock.type==='button';
  $('editHref').hidden=!isButton;$('editHrefLabel').hidden=!isButton;
  $('editHref').value=isButton?(props.href||''):'';
 }
}
function syncResizeInspector(section,selectedDevice){
 if(!section)return;
 const p=section.props||{};
 const set=(id,value,suffix)=>{const control=$(id);if(control)control.value=String(value);const output=$(id+'Value');if(output)output.textContent=String(value)+(suffix||'px');};
 if(selectedDevice==='mobile'){
  const mobile=p.mobile&&typeof p.mobile==='object'?p.mobile:{};
  const enabled=Object.keys(mobile).length>0;
  $('mobileOverrideEnabled').checked=enabled;$('mobileOverrideControls').hidden=!enabled;
  populateMobileControls({
   width:mobile.width??p.width??100,
   padding:mobile.padding??p.padding??24,
   gap:mobile.gap??p.gap??16,
   min_height:mobile.min_height??p.min_height??0,
   radius:mobile.radius??p.radius??12,
   border_width:mobile.border_width??p.border_width??0,
   margin_bottom:mobile.margin_bottom??p.margin_bottom??18,
   align:mobile.align??p.align??'center'
  });
 }else{
  set('containerWidth',Number.isInteger(p.width)?p.width:100,'%');
  set('containerHeight',Number.isInteger(p.min_height)?p.min_height:0,'px');
 }
}
function syncCanvasControls(doc,sectionNode){
 if(!doc)return;
 doc.querySelectorAll('.bhvb-canvas-controls').forEach(control=>control.remove());
 if(previewMode!=='draft'||!sectionNode||!currentSection)return;
 sectionNode.style.position='relative';
 const overlay=doc.createElement('div');overlay.className='bhvb-canvas-controls';overlay.setAttribute('data-bh-builder-control','true');
 const makeButton=(className,label,text,attribute,value,shortcuts)=>{
  const button=doc.createElement('button');button.type='button';button.className=className;button.textContent=text;button.setAttribute('aria-label',label);button.setAttribute('title',label);button.setAttribute('data-bh-builder-control','true');button.setAttribute(attribute,value);if(shortcuts)button.setAttribute('aria-keyshortcuts',shortcuts);return button;
 };
 overlay.append(
  makeButton('bhvb-drag-grip','Move container · Up/Down arrows','⠿','data-bh-drag-handle','true','ArrowUp ArrowDown'),
  makeButton('bhvb-resize-width','Resize width · Left/Right arrows','↔','data-bh-resize','width','ArrowLeft ArrowRight'),
  makeButton('bhvb-resize-height','Resize height · Up/Down arrows','↕','data-bh-resize','height','ArrowUp ArrowDown'),
  makeButton('bhvb-resize-corner','Resize width and height · Arrow keys','◢','data-bh-resize','both','ArrowLeft ArrowRight ArrowUp ArrowDown')
 );
 sectionNode.append(overlay);
}
function clearCanvasDropMarkers(doc){
 doc?.querySelectorAll('.bhvb-drop-before,.bhvb-drop-after').forEach(node=>node.classList.remove('bhvb-drop-before','bhvb-drop-after'));
}
function canvasSectionNode(doc,id){
 return doc?.querySelector('section[data-bh-section-id="'+CSS.escape(id)+'"]')||null;
}
function reorderCanvasDom(doc,sections){
 const main=doc.querySelector('main');if(!main)return;
 sections.forEach(section=>{const node=canvasSectionNode(doc,section.id);if(node)main.appendChild(node);});
}
function handleCanvasPointerDown(event,doc){
 if(previewMode!=='draft'||!draft||canvasGesture)return;
 const requested=event.target?.closest?.('button[data-bh-resize],button[data-bh-drag-handle]');
 if(!requested)return;
 const sectionNode=requested.closest('section[data-bh-section-id]'),sectionId=sectionNode?.dataset.bhSectionId;
 if(!sectionNode||!sectionId||!findSection(sectionId))return;
 event.preventDefault();event.stopPropagation();
 const mode=requested.hasAttribute('data-bh-drag-handle')?'move':'resize';
 const axis=requested.getAttribute('data-bh-resize')||'';
 selectNode(sectionNode);
 const handle=mode==='move'?sectionNode.querySelector('[data-bh-drag-handle]'):sectionNode.querySelector('[data-bh-resize="'+axis+'"]');
 if(!handle)return;
 checkpointDraft();
 const section=findSection(sectionId),props=section.props||{},mobile=device==='mobile'?(props.mobile&&typeof props.mobile==='object'?props.mobile:{}):{};
 const rect=sectionNode.getBoundingClientRect(),main=doc.querySelector('main');
 canvasGesture={
  mode,axis,sectionId,sectionNode,handle,doc,pointerId:event.pointerId,device,
  startX:event.clientX,startY:event.clientY,
  startWidth:Number.isInteger(mobile.width)?mobile.width:(Number.isInteger(props.width)?props.width:100),
  startHeight:Math.max(Number.isInteger(mobile.min_height)?mobile.min_height:(Number.isInteger(props.min_height)?props.min_height:0),Math.round(rect.height)),
  mainWidth:Math.max(1,main?.getBoundingClientRect().width||rect.width),
  originalSection:JSON.parse(JSON.stringify(section)),
  originalOrder:draft.sections.slice(),started:false,moved:false,changed:false
 };
 sectionNode.classList.toggle('bhvb-container-dragging',mode==='move');
 handle.classList.add('bhvb-gesture-active');
 try{if(typeof handle.setPointerCapture==='function')handle.setPointerCapture(event.pointerId);}catch(error){}
}
function handleCanvasPointerMove(event,doc){
 const gesture=canvasGesture;if(!gesture||gesture.doc!==doc||gesture.pointerId!==event.pointerId)return;
 if(gesture.mode==='resize'){
  event.preventDefault();
  const size={};
  if(gesture.axis==='width'||gesture.axis==='both')size.width=gesture.startWidth+(event.clientX-gesture.startX)/gesture.mainWidth*100;
  if(gesture.axis==='height'||gesture.axis==='both')size.height=gesture.startHeight+(event.clientY-gesture.startY);
  const index=draft.sections.findIndex(section=>section.id===gesture.sectionId),actions=window.BHVisualBuilderDocumentActions;
  if(index<0||!actions?.resizeSection)return;
  const updated=actions.resizeSection(draft.sections[index],size,gesture.device);
  if(JSON.stringify(updated.props)===JSON.stringify(draft.sections[index].props))return;
  draft.sections[index]=updated;currentSection=updated;gesture.changed=true;
  if(gesture.device==='mobile')updateMobilePreviewStyle();
  else{gesture.sectionNode.style.width=updated.props.width+'%';gesture.sectionNode.style.minHeight=updated.props.min_height+'px';}
  syncResizeInspector(updated,gesture.device);
  draftHasValidationError=false;$('saveDraft').disabled=false;updateHistoryControls();
  return;
 }
 if(!gesture.started&&Math.hypot(event.clientX-gesture.startX,event.clientY-gesture.startY)<5)return;
 gesture.started=true;event.preventDefault();
 const hit=doc.elementFromPoint(event.clientX,event.clientY),target=hit?.closest?.('section[data-bh-section-id]');
 if(!target||target.dataset.bhSectionId===gesture.sectionId){clearCanvasDropMarkers(doc);return;}
 const rect=target.getBoundingClientRect(),position=event.clientY<rect.top+rect.height/2?'before':'after';
 const actions=window.BHVisualBuilderDocumentActions;
 if(!actions?.moveSection)return;
 const next=actions.moveSection(draft.sections,gesture.sectionId,target.dataset.bhSectionId,position);
 if(next!==draft.sections){draft.sections=next;gesture.moved=true;reorderCanvasDom(doc,next);}
 clearCanvasDropMarkers(doc);target.classList.add(position==='before'?'bhvb-drop-before':'bhvb-drop-after');
}
function handleCanvasPointerEnd(event,doc,cancelled){
 const gesture=canvasGesture;if(!gesture||gesture.doc!==doc||gesture.pointerId!==event.pointerId)return;
 canvasGesture=null;event.preventDefault();event.stopPropagation();
 clearCanvasDropMarkers(doc);gesture.sectionNode.classList.remove('bhvb-container-dragging');
 gesture.handle.classList.remove('bhvb-gesture-active');
 try{if(gesture.handle.hasPointerCapture?.(event.pointerId))gesture.handle.releasePointerCapture(event.pointerId);}catch(error){}
 if(cancelled){
  if(gesture.mode==='move')draft.sections=gesture.originalOrder;
  else{
   const index=draft.sections.findIndex(section=>section.id===gesture.sectionId);
   if(index>=0)draft.sections[index]=gesture.originalSection;
   currentSection=findSection(gesture.sectionId);
  }
  if(gesture.mode==='move')reorderCanvasDom(doc,draft.sections);
  else if(gesture.device==='mobile')updateMobilePreviewStyle();
  else{gesture.sectionNode.style.width=(gesture.originalSection.props.width??100)+'%';gesture.sectionNode.style.minHeight=(gesture.originalSection.props.min_height??0)+'px';}
  buildLayers(doc);const restored=canvasSectionNode(doc,gesture.sectionId);if(restored)selectNode(restored);
  draftStatus('Container gesture cancelled. The original draft layout was restored.');
  updateHistoryControls();return;
 }
 const selected=canvasSectionNode(doc,gesture.sectionId);
 if(gesture.mode==='move'&&gesture.moved){
  buildLayers(doc);if(selected)selectNode(selected);
  draftStatus('Container moved in the private draft. Save draft to keep this order.');
 }else if(gesture.mode==='resize'){
  if(selected)selectNode(selected);
  draftStatus(gesture.changed?'Container resized in the private draft. Save draft to keep the new size.':'No size change was made.');
 }else if(selected)selectNode(selected);
 updateHistoryControls();
}
function handleCanvasKeyboard(event,doc){
 if(previewMode!=='draft'||!draft||event.altKey||event.ctrlKey||event.metaKey||event.isComposing)return;
 const control=event.target?.closest?.('button[data-bh-resize],button[data-bh-drag-handle]');
 if(!control||!doc.contains(control))return;
 const sectionNode=control.closest('section[data-bh-section-id]'),sectionId=sectionNode?.dataset.bhSectionId;
 if(!sectionNode||!sectionId||!findSection(sectionId))return;
 const actions=window.BHVisualBuilderDocumentActions;
 if(control.hasAttribute('data-bh-drag-handle')){
  const offset=event.key==='ArrowUp'?-1:event.key==='ArrowDown'?1:0;
  if(!offset)return;
  event.preventDefault();event.stopPropagation();
  const next=actions?.moveSectionByOffset?.(draft.sections,sectionId,offset);
  if(!Array.isArray(next)||next===draft.sections){draftStatus(offset<0?'Container is already at the top.':'Container is already at the bottom.');return;}
  checkpointDraft();draft.sections=next;reorderCanvasDom(doc,next);buildLayers(doc);
  const selected=canvasSectionNode(doc,sectionId);
  if(selected){selectNode(selected);selected.querySelector('[data-bh-drag-handle]')?.focus();}
  draftStatus('Container moved with the keyboard in the private draft. Save draft to keep this order.');
  return;
 }
 const axis=control.getAttribute('data-bh-resize')||'',section=findSection(sectionId);
 if(!section||!actions?.resizeSectionByKeyboard)return;
 const updated=actions.resizeSectionByKeyboard(section,axis,event.key,device,event.shiftKey);
 if(updated===section)return;
 event.preventDefault();event.stopPropagation();
 if(JSON.stringify(updated.props)===JSON.stringify(section.props)){
  draftStatus('Container size is already at the allowed limit.');
  return;
 }
 const index=draft.sections.findIndex(item=>item.id===sectionId);
 if(index<0)return;
 checkpointDraft();draft.sections[index]=updated;currentSection=updated;
 if(device==='mobile')updateMobilePreviewStyle();
 else{sectionNode.style.width=updated.props.width+'%';sectionNode.style.minHeight=updated.props.min_height+'px';}
 syncResizeInspector(updated,device);
 draftHasValidationError=false;$('saveDraft').disabled=false;updateHistoryControls();
 draftStatus('Container resized with the keyboard in the private draft. Save draft to keep the new size.');
}
function selectNode(node){
 if(!node)return;
 try{
  const doc=frame.contentDocument;
  doc?.querySelectorAll('.bhvb-selected-preview').forEach(n=>n.classList.remove('bhvb-selected-preview'));
  node.classList.add('bhvb-selected-preview');
  currentBlock=draft&&node.dataset.bhBlockId?findBlock(node.dataset.bhBlockId):null;
  currentSection=draft&&node.dataset.bhSectionId?findSection(node.dataset.bhSectionId):null;
  const canAddBlocks=!!currentSection&&previewMode==='draft'&&(currentSection.children||[]).length<80;['addHeading','addParagraph','addButtonBlock','openMediaPicker'].forEach(id=>$(id).disabled=!canAddBlocks);$('duplicateContainer').disabled=!currentSection||previewMode!=='draft'||(draft?.sections||[]).length>=40;
  updateMediaAddButtons();updateSelectionDetails(node);syncResizeInspector(currentSection,device);syncCanvasControls(doc,currentSection?canvasSectionNode(doc,currentSection.id):null);
  const index=layerNodes.indexOf(node);
  document.querySelectorAll('.bhvb-layer-button').forEach((button,i)=>button.classList.toggle('active',i===index));
 }catch(error){$('selectedName').textContent='Preview unavailable';$('selectedDescription').textContent='The page could not be inspected safely.';}
}
function insertInlineTextAtCaret(doc,node,text){
 const selection=doc.getSelection();let range=selection&&selection.rangeCount?selection.getRangeAt(0):null;
 if(!range||!node.contains(range.commonAncestorContainer)){range=doc.createRange();range.selectNodeContents(node);range.collapse(false);}
 range.deleteContents();const textNode=doc.createTextNode(text);range.insertNode(textNode);range.setStartAfter(textNode);range.collapse(true);
 if(selection){selection.removeAllRanges();selection.addRange(range);}
}
function startInlineEdit(node){
 if(previewMode!=='draft'){draftStatus('Prepare a draft before editing text directly.');return;}
 const block=node&&node.dataset&&node.dataset.bhBlockId?findBlock(node.dataset.bhBlockId):null;
 const actions=window.BHVisualBuilderDocumentActions;
 if(!block||!actions||!actions.canInlineEdit(block.type)||node.isContentEditable)return;
 checkpointDraft();selectNode(node);
 const original=String(block.props&&block.props.text||''),oldTitle=node.getAttribute('title'),doc=frame.contentDocument;let finished=false;
 node.setAttribute('contenteditable','plaintext-only');node.setAttribute('spellcheck','true');node.classList.add('bhvb-inline-editing');
 node.setAttribute('title','Editing text · Enter to finish · Escape to cancel');
 const finish=commit=>{
  if(finished)return;finished=true;
  node.removeEventListener('blur',onBlur);node.removeEventListener('keydown',onKeydown);node.removeEventListener('paste',onPaste);
  node.removeAttribute('contenteditable');node.removeAttribute('spellcheck');node.classList.remove('bhvb-inline-editing');
  if(oldTitle===null)node.removeAttribute('title');else node.setAttribute('title',oldTitle);
  if(!commit){node.textContent=original;$('editText').value=original;draftStatus('Inline edit cancelled.');updateHistoryControls();return;}
  const result=actions.commitInlineText(block,node.textContent);
  if(!result.ok){node.textContent=original;$('editText').value=original;draftStatus(result.error||'This text could not be saved.');updateHistoryControls();return;}
  node.textContent=result.text;$('editText').value=result.text;
  $('selectedText').textContent=result.text.slice(0,240)||'No text content';$('selectedName').textContent=readableName(node);
  const layerButton=document.querySelectorAll('.bhvb-layer-button')[layerNodes.indexOf(node)];if(layerButton)layerButton.textContent=readableName(node);
  draftHasValidationError=false;$('saveDraft').disabled=false;
  draftStatus(result.changed?'Unsaved inline text edit. Save draft when ready.':'No text changes were made.');
  updateHistoryControls();
 };
 const onBlur=()=>finish(true);
 const onKeydown=event=>{
  if(event.key==='Escape'){event.preventDefault();finish(false);node.blur();return;}
  if(event.key==='Enter'){
   if(block.type==='paragraph'&&event.shiftKey){event.preventDefault();insertInlineTextAtCaret(doc,node,'\n');return;}
   if(!event.shiftKey||block.type!=='paragraph'){event.preventDefault();finish(true);node.blur();}
  }
 };
 const onPaste=event=>{event.preventDefault();insertInlineTextAtCaret(doc,node,event.clipboardData&&event.clipboardData.getData('text/plain')||'');};
 node.addEventListener('blur',onBlur);node.addEventListener('keydown',onKeydown);node.addEventListener('paste',onPaste);
 node.focus();const selection=doc.getSelection();if(selection){const range=doc.createRange();range.selectNodeContents(node);range.collapse(false);selection.removeAllRanges();selection.addRange(range);}
}
function findBlock(id){
 for(const section of draft?.sections||[])for(const block of section.children||[])if(block.id===id)return block;
 return null;
}
function findSection(id){return (draft?.sections||[]).find(section=>section.id===id)||null;}
function populateMobileControls(m){
 const set=(id,v)=>{if($(id))$(id).value=v;};
 set('mobileContainerWidth',Number.isInteger(m.width)?m.width:100);
 set('mobileContainerPadding',Number.isInteger(m.padding)?m.padding:16);
 set('mobileContainerGap',Number.isInteger(m.gap)?m.gap:12);
 set('mobileContainerHeight',Number.isInteger(m.min_height)?m.min_height:0);
 set('mobileContainerRadius',Number.isInteger(m.radius)?m.radius:12);
 set('mobileContainerBorderWidth',Number.isInteger(m.border_width)?m.border_width:0);
 set('mobileContainerSpacing',Number.isInteger(m.margin_bottom)?m.margin_bottom:16);
 set('mobileContainerAlign',m.align||'center');
 ['mobileContainerWidth','mobileContainerPadding','mobileContainerGap','mobileContainerHeight','mobileContainerRadius','mobileContainerBorderWidth','mobileContainerSpacing'].forEach(id=>{const o=$(id+'Value');if(o)o.textContent=$(id).value+(id==='mobileContainerWidth'?'%':'px');});
}
function mobileOverridesCss(){
 const rules=[];
 for(const section of draft?.sections||[]){
  const p=section.props||{},m=p.mobile;if(!m||typeof m!=='object')continue;
  const align=['left','center','right'].includes(m.align)?m.align:'center';
  const self=align==='left'?'flex-start':align==='right'?'flex-end':'center';
  const selector='section[data-bh-section-id="'+section.id+'"]';
  rules.push(selector+'{width:'+Math.min(100,Math.max(25,Number(m.width??100)))+'%!important;min-height:'+Math.min(800,Math.max(0,Number(m.min_height??0)))+'px!important;padding:'+Math.min(96,Math.max(0,Number(m.padding??16)))+'px!important;gap:'+Math.min(64,Math.max(0,Number(m.gap??12)))+'px!important;border-radius:'+Math.min(48,Math.max(0,Number(m.radius??12)))+'px!important;border-width:'+Math.min(8,Math.max(0,Number(m.border_width??0)))+'px!important;margin-bottom:'+Math.min(96,Math.max(0,Number(m.margin_bottom??16)))+'px!important;align-self:'+self+'!important;}');
 }
 return rules.length?'@media(max-width:600px){'+rules.join('')+'}':'';
}
function updateMobilePreviewStyle(){const style=frame.contentDocument?.getElementById('bhvb-mobile-overrides');if(style)style.textContent=mobileOverridesCss();}
function buildLayers(doc){
 const list=$('builderLayers');list.replaceChildren();layerNodes=[];
 const nodes=[...doc.querySelectorAll('main h1,main h2,main h3,main h4,main p,main a,main button,main img,main section,main article')].slice(0,120);
 layerNodes=nodes;
 if(!nodes.length){const empty=document.createElement('p');empty.className='bhvb-layers-empty';empty.textContent='No supported content elements were found on this page.';list.append(empty);return;}
 nodes.forEach(node=>{
  const button=document.createElement('button');button.type='button';button.className='bhvb-layer-button';button.textContent=readableName(node);button.setAttribute('aria-label','Select '+readableName(node));button.addEventListener('click',()=>selectNode(node));list.append(button);
 });
}
function attachCanvas(){
 try{
  const doc=frame.contentDocument;if(!doc||!doc.body)throw new Error('Page not ready');
  const style=doc.createElement('style');style.textContent='.bhvb-selected-preview{outline:3px solid #0f8b83!important;outline-offset:2px!important;cursor:pointer!important}[data-bh-inline-editable="true"]{cursor:text!important}.bhvb-inline-editing{outline:3px solid #0f8b83!important;outline-offset:3px!important;cursor:text!important;white-space:pre-wrap!important;min-width:1em}.bhvb-canvas-controls{position:absolute;inset:0;z-index:1000;pointer-events:none}.bhvb-canvas-controls button{position:absolute;display:grid;place-items:center;box-sizing:border-box;min-width:0;min-height:0;padding:0;border:2px solid #fff;border-radius:7px;background:#0f8b83;color:#fff;font:700 14px/1 sans-serif;box-shadow:0 1px 5px #123b2b55;pointer-events:auto;touch-action:none;user-select:none;-webkit-user-select:none;cursor:pointer}.bhvb-canvas-controls button:focus-visible{outline:3px solid #1c2930;outline-offset:3px}.bhvb-drag-grip{top:-13px;left:12px;width:34px;height:25px;cursor:grab!important}.bhvb-drag-grip:active,.bhvb-gesture-active.bhvb-drag-grip{cursor:grabbing!important}.bhvb-resize-width{right:-8px;top:50%;width:17px;height:44px;transform:translateY(-50%);cursor:ew-resize!important}.bhvb-resize-height{bottom:-8px;left:50%;width:44px;height:17px;transform:translateX(-50%);cursor:ns-resize!important}.bhvb-resize-corner{right:-8px;bottom:-8px;width:21px;height:21px;cursor:nwse-resize!important}.bhvb-container-dragging{opacity:.72;outline:2px dashed #0f8b83!important}.bhvb-drop-before{box-shadow:0 -5px 0 #0f8b83}.bhvb-drop-after{box-shadow:0 5px 0 #0f8b83}';doc.head.appendChild(style);
  buildLayers(doc);
  doc.addEventListener('keydown',handleHistoryShortcut,true);
  doc.addEventListener('keydown',event=>handleCanvasKeyboard(event,doc),true);
  doc.addEventListener('pointerdown',event=>handleCanvasPointerDown(event,doc),true);
  doc.addEventListener('pointermove',event=>handleCanvasPointerMove(event,doc),true);
  doc.addEventListener('pointerup',event=>handleCanvasPointerEnd(event,doc,false),true);
  doc.addEventListener('pointercancel',event=>handleCanvasPointerEnd(event,doc,true),true);
  doc.addEventListener('click',event=>{
   const node=event.target.closest('h1,h2,h3,h4,p,a,button,img,section,article');
   if(!node||node===doc.body||event.target.closest('[data-bh-builder-control]'))return;
   event.preventDefault();event.stopPropagation();selectNode(node);
  },true);
  doc.addEventListener('dblclick',event=>{const target=event.target;if(target?.closest?.('[data-bh-builder-control]'))return;const node=target&&target.closest?target.closest('[data-bh-inline-editable="true"]'):null;if(!node)return;event.preventDefault();event.stopPropagation();startInlineEdit(node);},true);
  status(previewMode==='draft'?'Draft preview ready · unpublished · double-click text to edit':'Published page preview · read-only');
 }catch(error){status('Preview loaded · selection unavailable');}
}
function setDevice(next){
 device=next;
 document.querySelectorAll('.bhvb-device-switch [data-device]').forEach(button=>{const active=button.dataset.device===device;button.classList.toggle('active',active);button.setAttribute('aria-pressed',String(active));});
 frame.dataset.device=device;
 if(currentSection)syncResizeInspector(currentSection,device);
 $('canvasDimensions').textContent=(page?.title||'Page')+' · '+device+(previewMode==='draft'?' · Draft':'');
}
function setTab(tab){
 const properties=tab==='properties',layers=tab==='layers',media=tab==='media';
 [['propertiesTab',properties],['layersTab',layers],['mediaTab',media]].forEach(([id,active])=>{$(id).classList.toggle('active',active);$(id).setAttribute('aria-selected',String(active));});
 $('propertiesPanel').hidden=!properties;$('layersPanel').hidden=!layers;$('mediaPanel').hidden=!media;
 if(media)loadMedia();
}
function safeMediaPath(path){
 return typeof path==='string'&&path.length<=512&&!path.includes('..')&&!path.includes(String.fromCharCode(92))&&/^\/images\/(?:general|home|listings|logos)\/[A-Za-z0-9][A-Za-z0-9._-]{0,180}\.(?:jpg|jpeg|png|webp|gif)$/.test(path);
}
function updateMediaAddButtons(){
 const canAdd=!!draft&&previewMode==='draft'&&!!currentSection&&(currentSection.children||[]).length<80;
 document.querySelectorAll('.bhvb-media-add').forEach(button=>{button.disabled=!canAdd;});
}
function renderMediaFiles(files){
 const grid=$('mediaGrid');grid.replaceChildren();
 const safeFiles=(Array.isArray(files)?files:[]).filter(file=>safeMediaPath(file.path));
 if(!safeFiles.length){const empty=document.createElement('p');empty.className='bhvb-layers-empty';empty.textContent='No supported images were found in this deployment folder. The current File Manager writes to GitHub main; do not use it for staging uploads.';grid.append(empty);updateMediaAddButtons();return;}
 safeFiles.forEach(file=>{
  const card=document.createElement('article');card.className='bhvb-media-card';
  const preview=document.createElement('div');preview.className='bhvb-media-preview';
  const image=document.createElement('img');image.src=file.path;image.alt='';image.loading='lazy';preview.append(image);
  const body=document.createElement('div');body.className='bhvb-media-card-body';
  const name=document.createElement('strong');name.textContent=file.name;
  const details=document.createElement('small');details.textContent=(Number(file.width)||0)+' × '+(Number(file.height)||0)+' · '+Math.round((Number(file.size)||0)/1024)+' KB';
  const add=document.createElement('button');add.type='button';add.className='bhvb-media-add';add.textContent='Add to selected container';add.addEventListener('click',()=>addImageBlock(file));
  body.append(name,details,add);card.append(preview,body);grid.append(card);
 });
 updateMediaAddButtons();
}
async function loadMedia(force=false){
 const folder=$('mediaFolder').value||'home';
 if(!force&&mediaFolderLoaded===folder)return;
 $('mediaStatus').textContent='Loading '+folder+' images from this deployment…';
 try{
  const response=await fetch('/api/admin-visual-media.php?folder='+encodeURIComponent(folder),{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'}});
  const data=await response.json();
  if(!response.ok||!data.ok||!Array.isArray(data.files))throw new Error(data.error||'Media list unavailable.');
  mediaFolderLoaded=folder;renderMediaFiles(data.files);
  $('mediaStatus').textContent=data.files.length+' image'+(data.files.length===1?'':'s')+' available in this deployment. The picker cannot upload or delete files.';
 }catch(error){mediaFolderLoaded='';$('mediaGrid').replaceChildren();$('mediaStatus').textContent=error.message;}
}
function imagePresentationValues(props){
 const actions=window.BHVisualBuilderDocumentActions;
 return actions?.normaliseImagePresentation?.(props)||{fit:'contain',aspectRatio:'auto',positionX:50,positionY:50};
}
function imagePresentationCss(props){
 const actions=window.BHVisualBuilderDocumentActions;
 return actions?.imagePresentationStyle?.(props)||'object-fit:contain;object-position:50% 50%;';
}
function safeHref(value){
 const href=String(value||'').trim();
 if(!href||/[\\u0000-\\u0020\\u007f\\\\]/.test(href)||href.startsWith('//'))return false;
 if(/^https?:\/\//i.test(href)){
  try{const parsed=new URL(href);return (parsed.protocol==='http:'||parsed.protocol==='https:')&&Boolean(parsed.hostname)&&!parsed.username&&!parsed.password;}
  catch(error){return false;}
 }
 if(/^mailto:[^\\s@]+@[^\\s@]+\\.[^\\s@]+$/i.test(href))return true;
 if(/^tel:\\+?[0-9().-]{3,32}$/i.test(href))return true;
 return href.startsWith('/')||((href.startsWith('#')||href.startsWith('?'))&&href.length>1);
}
function renderDraft(){
 if(!draft)return;
 previewMode='draft';
 const sections=(draft.sections||[]).map(section=>{
  const sectionId=esc(section.id);
  const children=(section.children||[]).map(block=>{
   const p=block.props||{},id=esc(block.id),sectionAttr=' data-bh-section-id="'+sectionId+'"';
   if(block.type==='heading'){const level=Math.max(1,Math.min(4,Number(p.level)||2));return '<h'+level+' data-bh-block-id="'+id+'"'+sectionAttr+' data-bh-inline-editable="true" title="Double-click to edit" style="text-align:'+esc(p.align||'left')+'">'+esc(p.text)+'</h'+level+'>';}
   if(block.type==='paragraph')return '<p data-bh-block-id="'+id+'"'+sectionAttr+' data-bh-inline-editable="true" title="Double-click to edit" style="text-align:'+esc(p.align||'left')+'">'+esc(p.text)+'</p>';
   if(block.type==='button'&&safeHref(p.href))return '<p><a class="cta" data-bh-block-id="'+id+'"'+sectionAttr+' data-bh-inline-editable="true" title="Double-click to edit" href="'+esc(p.href)+'">'+esc(p.text)+'</a></p>';
   if(block.type==='image'&&safeMediaPath(p.src)){const mediaName=String(p.src).split('/').pop();return '<img class="bhvb-image-block" src="'+esc(p.src)+'" alt="'+esc(p.alt||'')+'" style="'+esc(imagePresentationCss(p))+'" data-bh-block-id="'+id+'"'+sectionAttr+' data-bh-media-name="'+esc(mediaName)+'" loading="lazy">';}
   return '';
  }).join('');
  const p=section.props||{};const w=Math.min(100,Math.max(25,Number(p.width??100))),h=Math.min(800,Math.max(0,Number(p.min_height??0))),rad=Math.min(48,Math.max(0,Number(p.radius??12))),bw=Math.min(8,Math.max(0,Number(p.border_width??0))),al=['left','center','right'].includes(p.align)?p.align:'center',bc=/^#[0-9a-f]{6}$/i.test(p.border_color||'')?p.border_color:'#dce8df';
  return '<section data-bh-section-id="'+sectionId+'" style="position:relative;display:flex;flex-direction:column;width:'+w+'%;min-height:'+h+'px;align-self:'+(al==='left'?'flex-start':al==='right'?'flex-end':'center')+';margin:0 0 '+Math.min(96,Math.max(0,Number(p.margin_bottom??18)))+'px;padding:'+Math.min(96,Math.max(0,Number(p.padding??24)))+'px;gap:'+Math.min(64,Math.max(0,Number(p.gap??16)))+'px;background:'+( /^#[0-9a-f]{6}$/i.test(p.background||'')?p.background:'#ffffff')+';border:'+bw+'px solid '+bc+';border-radius:'+rad+'px">'+children+'</section>';
 }).join('');
 const mobileCss=mobileOverridesCss();
 const title=esc(draft.page?.title||page?.title||'Draft preview');
 const hasPageHeading=(draft.sections||[]).some(section=>(section.children||[]).some(block=>block.type==='heading'&&Number(block.props?.level)===1));
 const titleMarkup=hasPageHeading?'':'<h1>'+title+'</h1>';
 frame.srcdoc='<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><base href="/"><style>*{box-sizing:border-box}body{margin:0;padding:32px;background:#f4f8f7;color:#17221c;font:16px Calibri,Arial,sans-serif}main{max-width:960px;margin:auto}h1,h2,h3,h4{font-family:Quicksand,Arial,sans-serif;color:#244d37}section{margin:0 0 18px;border-radius:14px}p{line-height:1.7;white-space:pre-wrap}.bhvb-image-block{display:block;max-width:100%;height:auto;align-self:flex-start}.cta{display:inline-block;padding:12px 20px;background:#416651;color:white;border-radius:999px;text-decoration:none;font-weight:700}@media(max-width:600px){body{padding:14px}}</style><style id="bhvb-mobile-overrides">'+mobileCss+'</style></head><body><main>'+titleMarkup+sections+'</main></body></html>';
 $('canvasEmpty').hidden=true;frame.hidden=false;
 $('canvasDimensions').textContent=(page?.title||title)+' · '+device+' · Draft';
 $('saveDraft').disabled=false;$('addContainer').disabled=(draft.sections||[]).length>=40;updateHistoryControls();
}
function convertPage(){
 const doc=frame.contentDocument;
 if(!doc||!doc.querySelector('main')){draftStatus('The selected page has no readable main content to convert.');return;}
 const main=doc.querySelector('main');
 const nodes=[...main.querySelectorAll('h1,h2,h3,h4,p,a[href]')].filter(node=>{
  if(node.tagName==='A'&&node.closest('p,h1,h2,h3,h4'))return false;
  return true;
 }).slice(0,80);
 const children=[];let skipped=0;
 nodes.forEach((node,index)=>{
  const text=(node.innerText||node.textContent||'').trim().replace(/\s+/g,' ');
  if(!text){skipped++;return;}
  const id='block-'+(index+1);
  if(/^H[1-4]$/.test(node.tagName))children.push({id,type:'heading',props:{text:text.slice(0,500),level:Number(node.tagName.slice(1))}});
  else if(node.tagName==='P')children.push({id,type:'paragraph',props:{text:text.slice(0,10000)}});
  else if(node.tagName==='A'&&safeHref(node.getAttribute('href')))children.push({id,type:'button',props:{text:text.slice(0,120),href:node.getAttribute('href')}});
  else skipped++;
 });
 const images=main.querySelectorAll('img').length;
 draft={schema_version:1,page:{title:page.title,slug:page.slug},settings:{max_width:'960px'},sections:[{id:'main-content',type:'section',props:{padding:24,gap:16},children}]};resetDraftHistory();
 const message='Conversion preview: '+children.length+' supported text/link blocks. '+skipped+' empty or unsupported items skipped; '+images+' images are not converted. Original layout and styling are not carried over. Review this simplified draft before saving.';
 draftStatus(message);
 renderDraft();
 $('prepareDraft').disabled=true;
 $('editControls').hidden=true;
 $('selectedName').textContent='Draft prepared';
 $('selectedDescription').textContent='Choose a heading, paragraph or button in the draft preview to edit it.';
 $('selectedDetails').hidden=true;
}
async function api(path,body){
 const response=await fetch(path,{method:body?'POST':'GET',credentials:'same-origin',cache:'no-store',headers:body?{'Content-Type':'application/json','Accept':'application/json'}:{Accept:'application/json'},body:body?JSON.stringify({...body,csrf}):undefined});
 const data=await response.json();
 if(!response.ok||!data.ok)throw new Error(data.error||'Visual Builder request failed.');
 return data;
}
async function loadDraft(){
 if(!page)return;
 try{
  const data=await api('/api/admin-visual-page-drafts.php?page_id='+encodeURIComponent(page.id));
  csrf=data.csrf||csrf;
  $('setupDraftStorage').hidden=!data.setup_required;
  $('prepareDraft').disabled=false;
  if(data.setup_required){draftStatus('One-time draft storage setup is required. This creates separate builder-only tables.');$('saveDraft').disabled=true;return;}
  revisionRows=data.revisions||[];
  const select=$('revisionSelect');select.innerHTML=revisionRows.map(r=>'<option value="'+esc(r.id)+'">Revision '+esc(r.id)+' · '+esc(r.created_at)+'</option>').join('');
  $('revisionControls').hidden=!revisionRows.length;
  if(data.draft){draft=data.draft;resetDraftHistory();renderDraft();draftStatus('Existing unpublished draft loaded. You can edit and save it.');}
  else{draft=null;resetDraftHistory();previewMode='published';draftStatus('No builder draft exists yet. Prepare a simplified draft from this page to begin.');}
 }catch(error){draftStatus(error.message);$('saveDraft').disabled=true;}
}
async function loadPage(slug){
 page=pages.find(item=>item.slug===slug)||null;draft=null;previewMode='published';currentBlock=null;currentSection=null;layerNodes=[];resetDraftHistory();
 $('selectedName').textContent='Nothing selected';$('selectedDescription').textContent='Choose a page to begin.';$('selectedDetails').hidden=true;$('editControls').hidden=true;$('imageControls').hidden=true;$('sectionControls').hidden=true;
 $('builderLayers').replaceChildren();$('saveDraft').disabled=true;$('prepareDraft').disabled=!page;$('setupDraftStorage').hidden=true;$('revisionControls').hidden=true;
 if(!page){frame.hidden=true;$('canvasEmpty').hidden=false;return;}
 frame.hidden=false;$('canvasEmpty').hidden=true;
 $('canvasDimensions').textContent=page.title+' · '+device;
 const loaded=new Promise(resolve=>frame.addEventListener('load',resolve,{once:true}));
 frame.src='/page.php?slug='+encodeURIComponent(page.slug);
 await loaded;
 await loadDraft();
}
$('builderPage').addEventListener('change',event=>loadPage(event.target.value));
document.querySelectorAll('.bhvb-device-switch [data-device]').forEach(button=>button.addEventListener('click',()=>setDevice(button.dataset.device)));
$('propertiesTab').addEventListener('click',()=>setTab('properties'));$('layersTab').addEventListener('click',()=>setTab('layers'));$('mediaTab').addEventListener('click',()=>setTab('media'));
$('mediaFolder').addEventListener('change',()=>loadMedia(true));$('mediaRefresh').addEventListener('click',()=>loadMedia(true));$('openMediaPicker').addEventListener('click',()=>setTab('media'));
frame.addEventListener('load',attachCanvas);
$('undoDraft').addEventListener('click',undoDraft);$('redoDraft').addEventListener('click',redoDraft);
document.addEventListener('keydown',handleHistoryShortcut,true);
$('prepareDraft').addEventListener('click',convertPage);
$('setupDraftStorage').addEventListener('click',async()=>{
 try{const data=await api('/api/admin-visual-page-drafts.php',{action:'setup'});csrf=data.csrf||csrf;draftStatus(data.message||'Draft storage is ready.');$('setupDraftStorage').hidden=true;await loadDraft();}
 catch(error){draftStatus(error.message);}
});
$('saveDraft').addEventListener('click',async()=>{
 if(!draft||!page||draftHasValidationError)return;
 $('saveDraft').disabled=true;
 try{const data=await api('/api/admin-visual-page-drafts.php',{action:'save_draft',page_id:page.id,document:draft});draft=data.document||draft;draftStatus(data.message||'Draft saved.');await loadDraft();}
 catch(error){draftStatus(error.message);}
 finally{$('saveDraft').disabled=false;}
});
$('restoreRevision').addEventListener('click',async()=>{
 const revisionId=Number($('revisionSelect').value);if(!revisionId||!page)return;
 if(!window.confirm('Restore this previous builder draft? Your current draft will first be saved as a revision. The published page will remain unchanged.'))return;
 try{const data=await api('/api/admin-visual-page-drafts.php',{action:'restore_revision',page_id:page.id,revision_id:revisionId});draft=data.document||null;renderDraft();draftStatus(data.message||'Draft restored.');await loadDraft();}
 catch(error){draftStatus(error.message);}
});
function applyEdit(){
 if(!currentBlock||previewMode!=='draft')return;
 const nextText=$('editText').value;
 const nextHref=currentBlock.type==='button' ? $('editHref').value.trim() : '';
 if(currentBlock.type==='button'&&!safeHref(nextHref)){
  draftHasValidationError=true;$('saveDraft').disabled=true;
  draftStatus('Link not saved: enter a valid http(s) website, email, phone or same-site link. Correct the address before saving.');
  return;
 }
 const props=currentBlock.props;
 props.text=nextText;
 if(currentBlock.type==='button')props.href=nextHref;
 draftHasValidationError=false;$('saveDraft').disabled=false;
 const node=frame.contentDocument?.querySelector('[data-bh-block-id="'+CSS.escape(currentBlock.id)+'"]');
 if(node){node.textContent=props.text;if(currentBlock.type==='button')node.setAttribute('href',props.href);}
 if(node){$('selectedText').textContent=props.text;$('selectedName').textContent=readableName(node);}
 draftStatus('Unsaved draft changes. Save draft when ready.');updateHistoryControls();
}
$('editText').addEventListener('input',applyEdit);$('editHref').addEventListener('change',applyEdit);
function applyImageAlt(){
 if(!currentBlock||currentBlock.type!=='image'||previewMode!=='draft')return;
 const alt=String($('imageAlt').value||'').slice(0,300);currentBlock.props.alt=alt;
 const node=frame.contentDocument?.querySelector('[data-bh-block-id="'+CSS.escape(currentBlock.id)+'"]');
 if(node)node.setAttribute('alt',alt);
 $('selectedText').textContent=alt||'No alternative text set';
 draftHasValidationError=false;$('saveDraft').disabled=false;
 draftStatus('Unsaved image alternative text. Save draft when ready.');updateHistoryControls();
}
function populateImageControls(props){
 const value=imagePresentationValues(props);
 $('imageFit').value=value.fit;$('imageAspectRatio').value=value.aspectRatio;
 $('imagePositionX').value=value.positionX;$('imagePositionY').value=value.positionY;
 $('imagePositionXValue').textContent=value.positionX+'%';$('imagePositionYValue').textContent=value.positionY+'%';
 updateImageControlAvailability();
}
function updateImageControlAvailability(){
 const enabled=$('imageFit').value==='cover'&&$('imageAspectRatio').value!=='auto';
 $('imagePositionX').disabled=!enabled;$('imagePositionY').disabled=!enabled;
 $('imageFocalHelp').textContent=enabled?'Move the focal point towards the important subject. The preview crops the opposite edges to fill the selected frame.':'Choose “Fill the frame and crop” and a fixed frame shape to enable focal-point positioning.';
}
function applyImagePresentation(){
 if(!currentBlock||currentBlock.type!=='image'||previewMode!=='draft')return;
 const props=currentBlock.props||(currentBlock.props={});
 props.fit=$('imageFit').value;props.aspect_ratio=$('imageAspectRatio').value;
 props.position_x=Number($('imagePositionX').value);props.position_y=Number($('imagePositionY').value);
 const value=imagePresentationValues(props),node=frame.contentDocument?.querySelector('[data-bh-block-id="'+CSS.escape(currentBlock.id)+'"]');
 $('imagePositionXValue').textContent=value.positionX+'%';$('imagePositionYValue').textContent=value.positionY+'%';
 updateImageControlAvailability();
 if(node){
  node.style.objectFit=value.fit;node.style.objectPosition=value.positionX+'% '+value.positionY+'%';
  if(value.aspectRatio==='auto'){node.style.removeProperty('display');node.style.removeProperty('width');node.style.removeProperty('height');node.style.removeProperty('aspect-ratio');}
  else{node.style.display='block';node.style.width='100%';node.style.height='auto';node.style.aspectRatio=value.aspectRatio.replace(':',' / ');}
 }
 draftHasValidationError=false;$('saveDraft').disabled=false;
 draftStatus('Unsaved image layout changes. Save draft when ready.');updateHistoryControls();
}
$('imageAlt').addEventListener('focus',checkpointDraft);
$('imageAlt').addEventListener('input',applyImageAlt);
['imageFit','imageAspectRatio'].forEach(id=>{$(id).addEventListener('focus',checkpointDraft);$(id).addEventListener('change',applyImagePresentation);});
['imagePositionX','imagePositionY'].forEach(id=>{$(id).addEventListener('focus',checkpointDraft);$(id).addEventListener('input',applyImagePresentation);});
function applySectionEdit(){if(!currentSection||previewMode!=='draft')return;const p=currentSection.props||(currentSection.props={});p.background=$('sectionBackground').value;p.padding=Number($('sectionPadding').value);p.gap=Number($('sectionGap').value);p.width=Number($('containerWidth').value);p.min_height=Number($('containerHeight').value);p.radius=Number($('containerRadius').value);p.border_width=Number($('containerBorderWidth').value);p.border_color=$('containerBorderColor').value;p.align=$('containerAlign').value;p.margin_bottom=Number($('containerSpacing').value);['sectionPadding','sectionGap','containerWidth','containerHeight','containerRadius','containerBorderWidth','containerSpacing'].forEach(id=>{const o=$(id+'Value');if(o)o.textContent=$(id).value+(id==='containerWidth'?'%':'px');});const node=frame.contentDocument?.querySelector('[data-bh-section-id="'+CSS.escape(currentSection.id)+'"]');if(node){node.style.background=p.background;node.style.padding=p.padding+'px';node.style.gap=p.gap+'px';node.style.width=p.width+'%';node.style.minHeight=p.min_height+'px';node.style.borderRadius=p.radius+'px';node.style.border=p.border_width+'px solid '+p.border_color;node.style.alignSelf=p.align==='left'?'flex-start':p.align==='right'?'flex-end':'center';node.style.marginBottom=p.margin_bottom+'px';}draftHasValidationError=false;$('saveDraft').disabled=false;draftStatus('Unsaved container changes. Save draft when ready.');updateHistoryControls();}
function applyMobileEdit(){if(!currentSection||previewMode!=='draft'||!$('mobileOverrideEnabled').checked)return;const p=currentSection.props||(currentSection.props={});p.mobile={width:Number($('mobileContainerWidth').value),padding:Number($('mobileContainerPadding').value),gap:Number($('mobileContainerGap').value),min_height:Number($('mobileContainerHeight').value),radius:Number($('mobileContainerRadius').value),border_width:Number($('mobileContainerBorderWidth').value),margin_bottom:Number($('mobileContainerSpacing').value),align:$('mobileContainerAlign').value};['mobileContainerWidth','mobileContainerPadding','mobileContainerGap','mobileContainerHeight','mobileContainerRadius','mobileContainerBorderWidth','mobileContainerSpacing'].forEach(id=>{const o=$(id+'Value');if(o)o.textContent=$(id).value+(id==='mobileContainerWidth'?'%':'px');});updateMobilePreviewStyle();draftHasValidationError=false;$('saveDraft').disabled=false;draftStatus('Unsaved mobile layout changes. Save draft when ready.');updateHistoryControls();}
function toggleMobileOverrides(){if(!currentSection||previewMode!=='draft')return;const p=currentSection.props||(currentSection.props={});if($('mobileOverrideEnabled').checked){p.mobile={width:100,padding:16,gap:12,min_height:0,radius:12,border_width:0,margin_bottom:16,align:'center'};populateMobileControls(p.mobile);$('mobileOverrideControls').hidden=false;applyMobileEdit();}else{delete p.mobile;$('mobileOverrideControls').hidden=true;updateMobilePreviewStyle();draftStatus('Mobile overrides removed. The container now inherits its desktop settings.');updateHistoryControls();}}
['editText','editHref','sectionBackground','sectionPadding','sectionGap','containerWidth','containerHeight','containerRadius','containerBorderWidth','containerBorderColor','containerAlign','containerSpacing','mobileOverrideEnabled','mobileContainerWidth','mobileContainerPadding','mobileContainerGap','mobileContainerHeight','mobileContainerRadius','mobileContainerBorderWidth','mobileContainerSpacing','mobileContainerAlign'].forEach(id=>$(id).addEventListener('focus',checkpointDraft));
['sectionBackground','sectionPadding','sectionGap','containerWidth','containerHeight','containerRadius','containerBorderWidth','containerBorderColor','containerAlign','containerSpacing'].forEach(id=>$(id).addEventListener('input',applySectionEdit));
$('mobileOverrideEnabled').addEventListener('change',toggleMobileOverrides);
['mobileContainerWidth','mobileContainerPadding','mobileContainerGap','mobileContainerHeight','mobileContainerRadius','mobileContainerBorderWidth','mobileContainerSpacing','mobileContainerAlign'].forEach(id=>$(id).addEventListener('input',applyMobileEdit));
function addContainer(){if(!draft)return;if(draft.sections.length>=40){draftStatus('The draft can contain up to 40 containers.');return;}checkpointDraft();draft.sections.push({id:newElementId('container'),type:'section',props:{background:'#ffffff',padding:24,gap:16,width:100,min_height:120,radius:12,border_width:1,border_color:'#dce8df',align:'center',margin_bottom:18},children:[]});currentSection=null;currentBlock=null;renderDraft();draftStatus('New container added. Select it in the canvas or Layers to style it.');}
function addBlock(type){if(!currentSection||!draft)return;if((currentSection.children||[]).length>=80){draftStatus('A container can hold up to 80 elements.');return;}checkpointDraft();const id=newElementId('block');let block;if(type==='heading')block={id,type,props:{text:'New heading',level:2}};else if(type==='paragraph')block={id,type,props:{text:'Add your text here.'}};else block={id,type:'button',props:{text:'Learn more',href:'/index.html'}};currentSection.children.push(block);renderDraft();draftStatus('Element added to selected container. Select it in the preview to edit its content.');}
function addImageBlock(file){
 if(!draft||previewMode!=='draft'||!currentSection){$('mediaStatus').textContent='Select a container in the draft preview before adding an image.';return;}
 if((currentSection.children||[]).length>=80){$('mediaStatus').textContent='This container already has 80 elements.';return;}
 if(!safeMediaPath(file?.path)){$('mediaStatus').textContent='This image is not an approved local media file.';return;}
 checkpointDraft();
 const block={id:newElementId('image'),type:'image',props:{src:file.path,alt:''}},section=currentSection;
 section.children.push(block);
 frame.addEventListener('load',()=>{const node=frame.contentDocument?.querySelector('[data-bh-block-id="'+CSS.escape(block.id)+'"]');if(node)selectNode(node);},{once:true});
 renderDraft();setTab('properties');
 $('mediaStatus').textContent='Image added to the private draft. Add alternative text in Properties, then save when ready.';
 draftStatus('Image added to the selected container. The published page is unchanged.');
}
function duplicateContainer(){if(!draft||!currentSection||previewMode!=='draft')return;if(draft.sections.length>=40){draftStatus('The draft can contain up to 40 containers.');return;}const index=draft.sections.indexOf(currentSection);if(index<0)return;checkpointDraft();const actions=window.BHVisualBuilderDocumentActions;if(!actions?.duplicateSection){draftStatus('Container duplication is unavailable. Refresh the editor and try again.');return;}const copy=actions.duplicateSection(currentSection,newElementId);draft.sections.splice(index+1,0,copy);currentSection=copy;currentBlock=null;frame.addEventListener('load',()=>{const node=frame.contentDocument?.querySelector('[data-bh-section-id="'+copy.id+'"]');if(node)selectNode(node);},{once:true});renderDraft();draftStatus('Container duplicated with its content, style and mobile settings. Save draft to keep the copy.');}
function moveContainer(direction){if(!currentSection||!draft)return;const index=draft.sections.indexOf(currentSection),next=index+direction;if(next<0||next>=draft.sections.length)return;checkpointDraft();[draft.sections[index],draft.sections[next]]=[draft.sections[next],draft.sections[index]];renderDraft();draftStatus('Container moved. Save draft to keep this order.');}
function deleteContainer(){if(!currentSection||!draft||draft.sections.length<2){draftStatus('A page must keep at least one container.');return;}if(!window.confirm('Delete this container and its contents from the private draft?'))return;checkpointDraft();draft.sections=draft.sections.filter(section=>section!==currentSection);currentSection=null;renderDraft();$('sectionControls').hidden=true;draftStatus('Container removed from the private draft. Save draft to keep the change.');}
$('addContainer').addEventListener('click',addContainer);$('duplicateContainer').addEventListener('click',duplicateContainer);$('addHeading').addEventListener('click',()=>addBlock('heading'));$('addParagraph').addEventListener('click',()=>addBlock('paragraph'));$('addButtonBlock').addEventListener('click',()=>addBlock('button'));$('moveContainerUp').addEventListener('click',()=>moveContainer(-1));$('moveContainerDown').addEventListener('click',()=>moveContainer(1));$('deleteContainer').addEventListener('click',deleteContainer);
async function init(){
 try{
  const auth=await fetch('/admin-auth.php?action=check',{credentials:'same-origin',cache:'no-store'});
  if(!auth.ok)throw new Error('Admin sign-in required.');
  const response=await fetch('/api/admin-pages.php',{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'}});
  const data=await response.json();
  if(!response.ok||!data.ok)throw new Error(data.error||'Could not load pages.');
  if(data.setup_required){status('Page Manager setup required');$('canvasEmpty').textContent='Complete Page Manager setup before selecting pages.';return;}
  csrf=data.csrf||'';pages=(data.pages||[]).filter(item=>item.status==='published');
  const select=$('builderPage');select.innerHTML='<option value="">Choose a published page…</option>'+pages.map(item=>'<option value="'+esc(item.slug)+'">'+esc(item.title)+'</option>').join('');select.disabled=false;
  status(pages.length?'Connected · '+pages.length+' published pages':'Connected · no published pages yet');
  if(!pages.length)$('canvasEmpty').textContent='There are no published managed pages to preview yet. Your existing homepage and system pages are not modified by this first prototype.';
 }catch(error){status(error.message);$('canvasEmpty').textContent=error.message;}
}
init();
})();