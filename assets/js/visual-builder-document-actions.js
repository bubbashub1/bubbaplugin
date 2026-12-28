(()=>{'use strict';
function duplicateSection(source,createId){
 if(!source||source.type!=='section'||!Array.isArray(source.children)||typeof createId!=='function')throw new TypeError('A valid section and ID factory are required.');
 const copy=JSON.parse(JSON.stringify(source));
 copy.id=createId('container-copy');
 copy.children=copy.children.map(child=>{
  if(!child||typeof child!=='object'||typeof child.type!=='string')throw new TypeError('Section contains an invalid child block.');
  return {...child,id:createId('block-copy')};
 });
 return copy;
}
function moveSection(sections,sourceId,targetId,position='before'){
 if(!Array.isArray(sections)||!['before','after'].includes(position)||sourceId===targetId)return sections;
 const sourceIndex=sections.findIndex(section=>section&&section.id===sourceId);
 const targetIndex=sections.findIndex(section=>section&&section.id===targetId);
 if(sourceIndex<0||targetIndex<0)return sections;
 const next=sections.slice(),moving=next.splice(sourceIndex,1)[0];
 const adjustedTarget=next.findIndex(section=>section&&section.id===targetId);
 if(adjustedTarget<0)return sections;
 next.splice(adjustedTarget+(position==='after'?1:0),0,moving);
 return next.every((section,index)=>section===sections[index])?sections:next;
}
function moveSectionByOffset(sections,sourceId,offset){
 if(!Array.isArray(sections)||!Number.isInteger(offset)||Math.abs(offset)!==1)return sections;
 const index=sections.findIndex(section=>section&&section.id===sourceId);
 const target=sections[index+offset];
 if(index<0||!target)return sections;
 return moveSection(sections,sourceId,target.id,offset<0?'before':'after');
}
function resizeSection(source,size,device='desktop'){
 if(!source||source.type!=='section'||!source.props||typeof source.props!=='object'||!size||typeof size!=='object')throw new TypeError('A valid section and size object are required.');
 const clamp=(value,min,max,fallback)=>{const number=Number(value);return Number.isFinite(number)?Math.max(min,Math.min(max,Math.round(number))):fallback;};
 const base=source.props,baseWidth=clamp(base.width,25,100,100),baseHeight=clamp(base.min_height,0,800,0);
 const oldMobile=base.mobile&&typeof base.mobile==='object'&&!Array.isArray(base.mobile)?base.mobile:{};
 const currentWidth=device==='mobile'?clamp(oldMobile.width,25,100,baseWidth):baseWidth;
 const currentHeight=device==='mobile'?clamp(oldMobile.min_height,0,800,baseHeight):baseHeight;
 const width=Object.prototype.hasOwnProperty.call(size,'width')?clamp(size.width,25,100,currentWidth):currentWidth;
 const height=Object.prototype.hasOwnProperty.call(size,'height')?clamp(size.height,0,800,currentHeight):currentHeight;
 const props={...base};
 if(device==='mobile'){
  const inherited={
   width:baseWidth,
   padding:clamp(base.padding,0,96,24),
   gap:clamp(base.gap,0,64,16),
   min_height:baseHeight,
   radius:clamp(base.radius,0,48,12),
   border_width:clamp(base.border_width,0,8,0),
   margin_bottom:clamp(base.margin_bottom,0,96,18),
   align:['left','center','right'].includes(base.align)?base.align:'center'
  };
  props.mobile={...inherited,...oldMobile,width,min_height:height};
 }else{
  if(Object.prototype.hasOwnProperty.call(size,'width'))props.width=width;
  if(Object.prototype.hasOwnProperty.call(size,'height'))props.min_height=height;
 }
 return {...source,props};
}
function resizeSectionByKeyboard(source,axis,key,device='desktop',accelerated=false){
 if(!source||source.type!=='section'||!source.props||!['width','height','both'].includes(axis))return source;
 const props=source.props,mobile=device==='mobile'&&props.mobile&&typeof props.mobile==='object'&&!Array.isArray(props.mobile)?props.mobile:{};
 const width=Number.isInteger(mobile.width)?mobile.width:(Number.isInteger(props.width)?props.width:100);
 const height=Number.isInteger(mobile.min_height)?mobile.min_height:(Number.isInteger(props.min_height)?props.min_height:0);
 const size={},widthStep=accelerated?20:5,heightStep=accelerated?80:20;
 if((axis==='width'||axis==='both')&&(key==='ArrowLeft'||key==='ArrowRight'))size.width=width+(key==='ArrowRight'?widthStep:-widthStep);
 if((axis==='height'||axis==='both')&&(key==='ArrowUp'||key==='ArrowDown'))size.height=height+(key==='ArrowDown'?heightStep:-heightStep);
 return Object.keys(size).length?resizeSection(source,size,device):source;
}
function createHistory(limit=50){
 const max=Number.isInteger(limit)?Math.max(1,Math.min(100,limit)):50;
 const undoStack=[],redoStack=[];
 const clone=value=>JSON.parse(JSON.stringify(value));
 const same=(a,b)=>JSON.stringify(a)===JSON.stringify(b);
 const hasDifferent=(stack,current)=>stack.some(snapshot=>!same(snapshot,current));
 return Object.freeze({
  checkpoint(document){
   const snapshot=clone(document),last=undoStack[undoStack.length-1];
   if(!last||!same(last,snapshot))undoStack.push(snapshot);
   if(undoStack.length>max)undoStack.shift();
   redoStack.length=0;
  },
  undo(current){
   const currentSnapshot=clone(current);
   while(undoStack.length){
    const previous=undoStack.pop();
    if(same(previous,currentSnapshot))continue;
    redoStack.push(currentSnapshot);
    if(redoStack.length>max)redoStack.shift();
    return clone(previous);
   }
   return null;
  },
  redo(current){
   const currentSnapshot=clone(current);
   while(redoStack.length){
    const next=redoStack.pop();
    if(same(next,currentSnapshot))continue;
    undoStack.push(currentSnapshot);
    if(undoStack.length>max)undoStack.shift();
    return clone(next);
   }
   return null;
  },
  reset(){undoStack.length=0;redoStack.length=0;},
  canUndo(current){return !!current&&hasDifferent(undoStack,current);},
  canRedo(current){return !!current&&hasDifferent(redoStack,current);}
 });
}
function normaliseImagePresentation(props){
 const source=props&&typeof props==='object'&&!Array.isArray(props)?props:{};
 const fits=['contain','cover'],ratios=['auto','16:9','4:3','1:1','3:4'];
 const clamp=value=>Number.isInteger(value)?Math.max(0,Math.min(100,value)):50;
 return Object.freeze({
  fit:fits.includes(source.fit)?source.fit:'contain',
  aspectRatio:ratios.includes(source.aspect_ratio)?source.aspect_ratio:'auto',
  positionX:clamp(source.position_x),
  positionY:clamp(source.position_y)
 });
}
function imagePresentationStyle(props){
 const value=normaliseImagePresentation(props);
 const ratio=value.aspectRatio==='auto'?'':value.aspectRatio.replace(':',' / ');
 const frame=ratio?'display:block;width:100%;height:auto;aspect-ratio:'+ratio+';':'';
 return frame+'object-fit:'+value.fit+';object-position:'+value.positionX+'% '+value.positionY+'%;';
}
function canInlineEdit(type){return ['heading','paragraph','button'].includes(type);}
function normaliseInlineText(value,maxLength){
 const limit=Number.isInteger(maxLength)&&maxLength>=0?maxLength:10000;
 return String(value??'').replace(/\r\n?/g,'\n').replace(/[\u0000-\u0008\u000b\u000c\u000e-\u001f\u007f]/g,'').slice(0,limit);
}
function commitInlineText(block,value){
 if(!block||typeof block!=='object'||!canInlineEdit(block.type))return {ok:false,changed:false,error:'This element cannot be edited inline.'};
 const max=block.type==='heading'?500:block.type==='button'?120:10000;
 const text=normaliseInlineText(value,max);
 if(block.type==='button'&&!text.trim())return {ok:false,changed:false,error:'Button text cannot be empty.'};
 if(!block.props||typeof block.props!=='object'||Array.isArray(block.props))block.props={};
 const changed=String(block.props.text??'')!==text;
 block.props.text=text;
 return {ok:true,changed,text};
}
const api=Object.freeze({duplicateSection,moveSection,moveSectionByOffset,resizeSection,resizeSectionByKeyboard,createHistory,canInlineEdit,normaliseInlineText,commitInlineText,normaliseImagePresentation,imagePresentationStyle});
if(typeof window!=='undefined')window.BHVisualBuilderDocumentActions=api;
if(typeof module!=='undefined'&&module.exports)module.exports=api;
})();