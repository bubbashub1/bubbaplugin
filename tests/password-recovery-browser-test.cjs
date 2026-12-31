const assert = require("node:assert/strict");
const fs = require("node:fs");
const vm = require("node:vm");
const source = fs.readFileSync("assets/js/reset-password.js","utf8");
const token = "v2.1."+"a".repeat(64);
async function run(search,hash,valid) {
    let domReady, submit, sent, scrubbed, redirected;
    const button = {disabled:false};
    const message = {};
    const form = {addEventListener(type,callback){assert.equal(type,"submit");submit=callback},reset(){}};
    const document = {
        addEventListener(type,callback){assert.equal(type,"DOMContentLoaded");domReady=callback},
        getElementById(id){return {resetForm:form,resetMessage:message,resetSubmit:button}[id]}
    };
    vm.runInNewContext(source,{
        URLSearchParams, document, location:{search,hash,pathname:"/reset-password.html",replace(path){redirected=path}},
        history:{replaceState(_a,_b,path){scrubbed=path}},
        FormData:class { *[Symbol.iterator](){yield ["password","Example-password"];yield ["confirm_password","Example-password"]}},
        fetch:async(url,options)=>{sent={url,options};return {ok:true,json:async()=>({ok:true})}},
        setTimeout(fn){fn()}
    });
    assert.equal(scrubbed,"/reset-password.html");
    domReady();
    if(!valid){assert.equal(button.disabled,true);assert.equal(submit,undefined);return;}
    await submit({preventDefault(){}});
    assert.equal(JSON.parse(sent.options.body).token,token);
    assert.equal(sent.options.referrerPolicy,"no-referrer");
    assert.equal(redirected,"auth.html");
}
(async()=>{
    await run("","#token="+token,true);
    await run("?token="+token,"",true);
    await run("?token="+"a".repeat(64),"",false);
    console.log("PASS: fragment and query recovery tokens scrubbed; legacy rejected; secure form submit");
})().catch(e=>{console.error(e);process.exitCode=1});
